#!/usr/bin/env bash
# backup-files.sh - encrypted backup of the files the database does not hold.
#
# What it saves (paths relative to APP_DIR):
#   .env          settings and secrets. APP_KEY is in it: without the SAME key a restored
#                 database cannot decrypt staff two-factor secrets, so every doctor, billing
#                 and admin account would need its 2FA reset.
#   storage/app   everything the app writes to its own disk: the daily audit exports
#                 (audit-YYYY-MM-DD.jsonl.gz) and any patient/attachment files if uploads are
#                 ever added. The app has no patient uploads today.
# Not saved (rebuilt by deploy): vendor/, public/build/, caches, sessions, logs.
#
# Pipeline: tar | gzip | openssl aes-256-cbc (pbkdf2), the same passphrase file as backup-db.sh.
# Output:   $BACKUP_DIR/files-<UTC timestamp>.tar.gz.enc
#
# Usage:
#   APP_DIR="$HOME/hms" BACKUP_PASSPHRASE_FILE="$HOME/.config/hms/backup-passphrase" \
#     bash scripts/backup-files.sh
#
# Environment:
#   APP_DIR                  Required. The Laravel app root.
#   BACKUP_PASSPHRASE_FILE   Required.
#   BACKUP_DIR               Default: $HOME/backups/hms
#   BACKUP_KEEP              Number of newest file backups to keep. Default: 14.

set -euo pipefail
umask 077

log() { printf '[backup-files] %s\n' "$*"; }
die() { printf '[backup-files] ERROR: %s\n' "$*" >&2; exit 1; }

for bin in tar gzip openssl; do command -v "$bin" >/dev/null || die "$bin not found on PATH."; done

: "${APP_DIR:?APP_DIR must be set to the Laravel app root}"
: "${BACKUP_PASSPHRASE_FILE:?BACKUP_PASSPHRASE_FILE must point to the passphrase file}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/backups/hms}"
BACKUP_KEEP="${BACKUP_KEEP:-14}"
OPENSSL_ITER=200000   # restore-files-test.sh must use the same value

[ -f "$APP_DIR/artisan" ] || die "No artisan file in APP_DIR ($APP_DIR)."
[ -f "$APP_DIR/.env" ] || die "No .env in APP_DIR."
[ -s "$BACKUP_PASSPHRASE_FILE" ] || die "Passphrase file is missing or empty: $BACKUP_PASSPHRASE_FILE"

paths=( .env )
[ -d "$APP_DIR/storage/app" ] && paths+=( storage/app )

mkdir -p "$BACKUP_DIR"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
final="$BACKUP_DIR/files-${stamp}.tar.gz.enc"
partial="${final}.partial"

log "Saving: ${paths[*]}"
rm -f "$partial"
# public/storage is a symlink to storage/app/public: tar stores the link, not a second copy.
tar -C "$APP_DIR" -cf - "${paths[@]}" \
  | gzip -9 \
  | openssl enc -aes-256-cbc -pbkdf2 -iter "$OPENSSL_ITER" -salt -pass "file:$BACKUP_PASSPHRASE_FILE" -out "$partial"

[ -s "$partial" ] || die "Backup produced an empty file; nothing was kept."
mv "$partial" "$final"
log "Wrote $(basename "$final") ($(du -h "$final" | cut -f1))"

shopt -s nullglob
all=( "$BACKUP_DIR"/files-*.tar.gz.enc )
count=${#all[@]}
if [ "$count" -gt "$BACKUP_KEEP" ]; then
    for ((i = 0; i < count - BACKUP_KEEP; i++)); do
        rm -f -- "${all[$i]}"
        log "Pruned $(basename "${all[$i]}")"
    done
fi
log "Done. ${BACKUP_KEEP} newest kept in $BACKUP_DIR."
