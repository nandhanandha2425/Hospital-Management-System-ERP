#!/usr/bin/env bash
# restore-db-test.sh - prove that the latest backup restores, without touching the live DB.
#
# It decrypts the newest file from backup-db.sh, loads it into a SCRATCH database,
# prints table names with row counts (no row data), then drops the scratch database.
#
# Usage:
#   DB_DATABASE=hms BACKUP_PASSPHRASE_FILE="$HOME/.config/hms/backup-passphrase" \
#     bash scripts/restore-db-test.sh
#
# Run this at least monthly, and after changing the backup setup. A backup that has
# never been restored is not a backup.
#
# Environment:
#   DB_DATABASE              Required. Name of the live database. Used only to build
#                            the backup filename prefix and the safety check below.
#   BACKUP_PASSPHRASE_FILE   Required.
#   BACKUP_DIR               Default: $HOME/backups/hms
#   RESTORE_DB               Scratch database name. Default: ${DB_DATABASE}_restore_test.
#                            The script refuses to run if this equals DB_DATABASE.
#   KEEP_SCRATCH             Set to 1 to keep the scratch database after the test.
#   DB_HOST, DB_PORT         Default: 127.0.0.1, 3306
#   MYSQL_DEFAULTS_FILE      Default: ~/.my.cnf. Must have [client] user and password,
#                            with rights to CREATE and DROP the scratch database.
#
# Output contains table names and row counts only. Never row data, so it is safe to
# paste into a ticket. The restored data itself is still sensitive.

set -euo pipefail

log() { printf '[restore-test] %s\n' "$*"; }
die() { printf '[restore-test] ERROR: %s\n' "$*" >&2; exit 1; }

for bin in mysql openssl gzip; do
    command -v "$bin" >/dev/null || die "$bin not found on PATH."
done

: "${DB_DATABASE:?DB_DATABASE must be set}"
: "${BACKUP_PASSPHRASE_FILE:?BACKUP_PASSPHRASE_FILE must point to the passphrase file}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/backups/hms}"
RESTORE_DB="${RESTORE_DB:-${DB_DATABASE}_restore_test}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
KEEP_SCRATCH="${KEEP_SCRATCH:-0}"
OPENSSL_ITER=200000   # must match backup-db.sh

# Safety: never restore over the live database.
[ "$RESTORE_DB" != "$DB_DATABASE" ] || die "RESTORE_DB must differ from DB_DATABASE."
case "$RESTORE_DB" in
    *[!A-Za-z0-9_]*) die "RESTORE_DB may contain only letters, digits and underscores." ;;
esac

defaults_file="${MYSQL_DEFAULTS_FILE:-$HOME/.my.cnf}"
[ -r "$defaults_file" ] || die "No readable MySQL defaults file at $defaults_file."
[ -s "$BACKUP_PASSPHRASE_FILE" ] || die "Passphrase file is missing or empty."
if [ -n "${DB_PASSWORD:-}" ]; then
    export MYSQL_PWD="$DB_PASSWORD"
fi

mysql_cmd() {
    mysql --defaults-extra-file="$defaults_file" --host="$DB_HOST" --port="$DB_PORT" "$@"
}

# ------------------------------------------------------------- find latest backup
shopt -s nullglob
backups=( "$BACKUP_DIR/${DB_DATABASE}"-*.sql.gz.enc )
shopt -u nullglob
[ "${#backups[@]}" -gt 0 ] || die "No backups matching ${DB_DATABASE}-*.sql.gz.enc in $BACKUP_DIR."
latest="${backups[-1]}"   # names embed a UTC timestamp, so the last one is the newest
log "Latest backup: $(basename "$latest")"

# ------------------------------------------------------------- scratch database
cleanup() {
    if [ "$KEEP_SCRATCH" != "1" ]; then
        mysql_cmd -e "DROP DATABASE IF EXISTS \`$RESTORE_DB\`" >/dev/null 2>&1 || true
        log "Scratch database dropped."
    else
        log "KEEP_SCRATCH=1: scratch database '$RESTORE_DB' left in place."
    fi
}
trap cleanup EXIT

log "Creating scratch database '$RESTORE_DB'"
mysql_cmd -e "DROP DATABASE IF EXISTS \`$RESTORE_DB\`; CREATE DATABASE \`$RESTORE_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

# ------------------------------------------------------------------ restore
log "Decrypting and restoring (streamed, no plaintext file on disk)"
openssl enc -d -aes-256-cbc -pbkdf2 -iter "$OPENSSL_ITER" \
        -pass "file:$BACKUP_PASSPHRASE_FILE" -in "$latest" \
  | gzip -dc \
  | mysql_cmd "$RESTORE_DB"

# ------------------------------------------------------------ table counts
log "Table row counts in '$RESTORE_DB' (counts only, no data)"
tables=$(mysql_cmd -N -B -e "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$RESTORE_DB' AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")
[ -n "$tables" ] || die "Restore produced no tables. The backup may be empty or corrupt."

total=0
printf '    %-40s %s\n' "TABLE" "ROWS"
while IFS= read -r t; do
    [ -n "$t" ] || continue
    # </dev/null: the client must never read the table list this loop is iterating over.
    n=$(mysql_cmd -N -B -e "SELECT COUNT(*) FROM \`$RESTORE_DB\`.\`$t\`" </dev/null)
    printf '    %-40s %s\n' "$t" "$n"
    total=$(( total + n ))
done <<< "$tables"

log "Restore test PASSED. Tables restored: $(printf '%s\n' "$tables" | grep -c .). Total rows: $total."
