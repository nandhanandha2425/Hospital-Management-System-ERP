#!/usr/bin/env bash
# restore-files-test.sh - prove the newest file backup (backup-files.sh) can be decrypted
# and unpacked, without touching the live app.
#
# It restores into a fresh temporary directory, checks that .env (with an APP_KEY) and
# storage/app came back, prints file counts and names of the audit export files (names
# are dates, not patient data), then deletes the temporary directory.
# It never prints the contents of .env.
#
# Usage:
#   BACKUP_PASSPHRASE_FILE="$HOME/.config/hms/backup-passphrase" bash scripts/restore-files-test.sh
#
# Environment:
#   BACKUP_PASSPHRASE_FILE   Required.
#   BACKUP_DIR               Default: $HOME/backups/hms
#   LIVE_APP_DIR             Optional. If set, also checks that the restored APP_KEY equals the
#                            live .env's APP_KEY (compared by hash, never printed).

set -euo pipefail
umask 077

log() { printf '[restore-files-test] %s\n' "$*"; }
die() { printf '[restore-files-test] ERROR: %s\n' "$*" >&2; exit 1; }

for bin in tar gzip openssl sha256sum; do command -v "$bin" >/dev/null || die "$bin not found on PATH."; done
: "${BACKUP_PASSPHRASE_FILE:?BACKUP_PASSPHRASE_FILE must point to the passphrase file}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/backups/hms}"
OPENSSL_ITER=200000   # must match backup-files.sh
[ -s "$BACKUP_PASSPHRASE_FILE" ] || die "Passphrase file is missing or empty."

shopt -s nullglob
backups=( "$BACKUP_DIR"/files-*.tar.gz.enc )
shopt -u nullglob
[ "${#backups[@]}" -gt 0 ] || die "No files-*.tar.gz.enc in $BACKUP_DIR."
latest="${backups[-1]}"
log "Latest file backup: $(basename "$latest")"

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"; log "Temporary directory removed."' EXIT

openssl enc -d -aes-256-cbc -pbkdf2 -iter "$OPENSSL_ITER" -pass "file:$BACKUP_PASSPHRASE_FILE" -in "$latest" \
  | gzip -dc | tar -C "$tmp" -xf -

[ -s "$tmp/.env" ] || die ".env is missing from the backup."
key_line=$(grep -E '^APP_KEY=.+' "$tmp/.env" | tail -n 1 || true)
[ -n "$key_line" ] || die "The restored .env has no APP_KEY."
log ".env restored, APP_KEY present."

if [ -n "${LIVE_APP_DIR:-}" ]; then
    live_line=$(grep -E '^APP_KEY=.+' "$LIVE_APP_DIR/.env" | tail -n 1 || true)
    [ "$(printf '%s' "$key_line" | sha256sum)" = "$(printf '%s' "$live_line" | sha256sum)" ] \
        || die "The restored APP_KEY differs from the live one."
    log "APP_KEY matches the live .env."
fi

if [ -d "$tmp/storage/app" ]; then
    files=$(find "$tmp/storage/app" -type f | wc -l)
    log "storage/app restored: $files file(s)."
    find "$tmp/storage/app/audit-exports" -type f -name 'audit-*.jsonl.gz' 2>/dev/null | sed 's#.*/##' | sort | sed 's/^/    /'
else
    log "storage/app is not in the backup (nothing was stored there)."
fi
log "File restore test PASSED."
