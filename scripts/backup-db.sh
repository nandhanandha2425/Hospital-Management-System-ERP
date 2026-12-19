#!/usr/bin/env bash
# backup-db.sh - encrypted, compressed MySQL/MariaDB backup for shared hosting.
#
# Pipeline: mysqldump --single-transaction | gzip -9 | openssl aes-256-cbc (pbkdf2)
# Output:   $BACKUP_DIR/<DB_DATABASE>-<UTC timestamp>.sql.gz.enc
#
# Usage (from cron, or by hand over SSH):
#   DB_DATABASE=hms BACKUP_PASSPHRASE_FILE="$HOME/.config/hms/backup-passphrase" \
#     bash scripts/backup-db.sh
#
# Credentials are never put on the command line:
#   - DB user and password come from a defaults file: MYSQL_DEFAULTS_FILE if set,
#     otherwise ~/.my.cnf. The file must contain [client] with user and password.
#   - If DB_PASSWORD is exported, it is passed through the MYSQL_PWD environment
#     variable (not argv). Prefer the defaults file.
#   - The encryption passphrase is read from BACKUP_PASSPHRASE_FILE via openssl
#     "-pass file:". It is not an argument and not an environment value.
#
# The passphrase file must be kept OFF the repository and outside the web root, for
# example in $HOME/.config/hms/. Store a second copy in a password manager. Without
# it, the backups cannot be restored.
#
# Environment:
#   DB_DATABASE              Required. Database to dump.
#   DB_HOST                  Default: 127.0.0.1
#   DB_PORT                  Default: 3306
#   BACKUP_PASSPHRASE_FILE   Required. Path to the encryption passphrase file.
#   BACKUP_DIR               Default: $HOME/backups/hms
#   BACKUP_KEEP              Number of newest backups to keep. Default: 14.
#   MYSQL_DEFAULTS_FILE      Optional. Defaults file with [client] user/password.
#
# Exit status is non-zero on any failure, including a failing mysqldump in the pipe.

set -euo pipefail

umask 077   # backups are readable only by the owner

log()  { printf '[backup-db] %s\n' "$*"; }
die()  { printf '[backup-db] ERROR: %s\n' "$*" >&2; exit 1; }

command -v mysqldump >/dev/null || die "mysqldump not found on PATH."
command -v openssl   >/dev/null || die "openssl not found on PATH."
command -v gzip      >/dev/null || die "gzip not found on PATH."

: "${DB_DATABASE:?DB_DATABASE must be set}"
: "${BACKUP_PASSPHRASE_FILE:?BACKUP_PASSPHRASE_FILE must point to the passphrase file}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/backups/hms}"
BACKUP_KEEP="${BACKUP_KEEP:-14}"
OPENSSL_ITER=200000   # restore-db-test.sh must use the same value

[ -s "$BACKUP_PASSPHRASE_FILE" ] || die "Passphrase file is missing or empty: $BACKUP_PASSPHRASE_FILE"
# Warn (do not fail) if the passphrase file is readable by group or others.
perm=$(stat -c '%a' "$BACKUP_PASSPHRASE_FILE" 2>/dev/null || echo "?")
case "$perm" in
    600|400) ;;
    *) log "WARNING: passphrase file permissions are $perm; recommend chmod 600." ;;
esac

defaults_file="${MYSQL_DEFAULTS_FILE:-$HOME/.my.cnf}"
[ -r "$defaults_file" ] || die "No readable MySQL defaults file at $defaults_file (set MYSQL_DEFAULTS_FILE)."

if [ -n "${DB_PASSWORD:-}" ]; then
    export MYSQL_PWD="$DB_PASSWORD"
fi

mkdir -p "$BACKUP_DIR"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
final="$BACKUP_DIR/${DB_DATABASE}-${stamp}.sql.gz.enc"
partial="${final}.partial"

log "Dumping '$DB_DATABASE' from $DB_HOST:$DB_PORT"
# --single-transaction: consistent InnoDB snapshot without locking tables.
# --no-tablespaces: avoids needing the PROCESS privilege, which shared hosts often deny.
# --routines/--triggers/--events: keep stored logic in the dump.
rm -f "$partial"
mysqldump \
    --defaults-extra-file="$defaults_file" \
    --host="$DB_HOST" --port="$DB_PORT" \
    --single-transaction --quick --no-tablespaces \
    --routines --triggers --events \
    --default-character-set=utf8mb4 \
    "$DB_DATABASE" \
  | gzip -9 \
  | openssl enc -aes-256-cbc -pbkdf2 -iter "$OPENSSL_ITER" -salt \
        -pass "file:$BACKUP_PASSPHRASE_FILE" -out "$partial"

# Only a complete file gets the final name, so a half-written backup is never mistaken
# for a good one.
[ -s "$partial" ] || die "Backup produced an empty file; nothing was kept."
mv "$partial" "$final"
log "Wrote $(basename "$final") ($(du -h "$final" | cut -f1))"

# -------------------------------------------------------------- prune old backups
shopt -s nullglob
all=( "$BACKUP_DIR/${DB_DATABASE}"-*.sql.gz.enc )
count=${#all[@]}
if [ "$count" -gt "$BACKUP_KEEP" ]; then
    # Names embed a UTC timestamp, so the glob is already in chronological order.
    to_delete=$(( count - BACKUP_KEEP ))
    for ((i = 0; i < to_delete; i++)); do
        rm -f -- "${all[$i]}"
        log "Pruned $(basename "${all[$i]}")"
    done
fi
log "Done. ${BACKUP_KEEP} newest kept in $BACKUP_DIR."
