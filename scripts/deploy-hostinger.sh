#!/usr/bin/env bash
# deploy-hostinger.sh - deploy the Laravel app on Hostinger shared hosting, over SSH.
#
# Run it ON the host, from anywhere, for example:
#   APP_DIR="$HOME/hms" MODE=artifact ARTIFACT_PATH="$HOME/releases/hms-<sha>.tar.gz" \
#     bash "$HOME/hms/scripts/deploy-hostinger.sh"
#
# Steps (in order):
#   1. Read .env for APP_ENV, APP_DEBUG and APP_URL. The file is parsed, never sourced.
#   2. Refuse to run unless APP_ENV matches DEPLOY_ENV (production, or staging for the
#      staging rehearsal) and APP_DEBUG=false.
#   3. Maintenance mode on.
#   4. Update code: MODE=git (fetch + fast-forward) or MODE=artifact (unpack a tarball).
#   5. Check that the built frontend exists (public/build/manifest.json).
#   6. composer install --no-dev --optimize-autoloader
#   7. php artisan migrate --force
#   8. config:cache, route:cache, view:cache
#   9. Maintenance mode off.
#  10. Check that APP_URL/.env is NOT served (anything but HTTP 200 passes).
#
# Idempotent: re-running with the same code is safe. If a step fails, the app is left
# in maintenance mode on purpose. Read the message, fix the cause, then re-run or run
# "php artisan up" by hand. See docs/RUNBOOK.md.
#
# Configuration (environment variables, all optional unless marked required):
#   APP_DIR          Required. Absolute path of the Laravel app root (contains artisan).
#   DEPLOY_ENV       production (default) | staging. Must equal APP_ENV in .env. Staging is a
#                    separate install with its own database and APP_KEY (docs/STAGING_CHECKLIST.md).
#   MODE             git | artifact. Default: git.
#   GIT_REMOTE       Remote to fetch from in git mode. Default: origin.
#   GIT_REF          Branch or tag to deploy in git mode. Default: main.
#   ARTIFACT_PATH    Required in artifact mode. Path to a .tar.gz built by CI.
#   PHP_BIN          PHP binary. Default: php. Hostinger may need a versioned path.
#   COMPOSER_BIN     Composer command or path to composer.phar.
#                    Default: "$PHP_BIN $HOME/composer.phar" if that file exists, else composer.
#   SKIP_ENV_CHECK   Set to 1 to skip the web-reachability check of /.env. Not recommended.
#
# Hosts, paths and secrets are not hard-coded here. APP_URL comes from the app's .env.

set -euo pipefail

# The release file is unpacked over scripts/, which includes this very file. Running from a
# temporary copy keeps bash from reading a half-replaced script (this matters most when an
# older release is restored during a rollback).
if [ -z "${HMS_DEPLOY_COPY:-}" ]; then
    self_copy=$(mktemp "${TMPDIR:-/tmp}/hms-deploy.XXXXXX")
    cp "$0" "$self_copy"
    HMS_DEPLOY_COPY=1 exec bash "$self_copy" "$@"
fi
trap 'rm -f "$0"' EXIT   # remove the temporary copy

log()  { printf '\n==> %s\n' "$*"; }
info() { printf '    %s\n' "$*"; }
die()  { printf '\nERROR: %s\n' "$*" >&2; exit 1; }

on_error() {
    printf '\nDEPLOY FAILED at line %s.\n' "$1" >&2
    printf 'If the failure came before the "Maintenance mode off" step, the app is still in MAINTENANCE MODE.\n' >&2
    printf 'Read the output above, fix the cause, then re-run this script, or run\n' >&2
    printf '  php artisan up\n' >&2
    printf 'once you have decided the site should be live. See docs/RUNBOOK.md (rollback).\n' >&2
}
trap 'on_error $LINENO' ERR

# ---------------------------------------------------------------- configuration
: "${APP_DIR:?APP_DIR must be set to the absolute path of the Laravel app root}"
DEPLOY_ENV="${DEPLOY_ENV:-production}"
MODE="${MODE:-git}"
GIT_REMOTE="${GIT_REMOTE:-origin}"
GIT_REF="${GIT_REF:-main}"
PHP_BIN="${PHP_BIN:-php}"
SKIP_ENV_CHECK="${SKIP_ENV_CHECK:-0}"

[ -f "$APP_DIR/artisan" ] || die "No artisan file in APP_DIR ($APP_DIR)."
[ -f "$APP_DIR/.env" ] || die "No .env in APP_DIR. Create it on the host first (never commit it)."
cd "$APP_DIR"

if [ -z "${COMPOSER_BIN:-}" ]; then
    if [ -f "$HOME/composer.phar" ]; then
        COMPOSER_BIN="$PHP_BIN $HOME/composer.phar"
    else
        COMPOSER_BIN="composer"
    fi
fi

# ----------------------------------------------------------- .env without sourcing
# Reads KEY=value from .env. Strips surrounding quotes and trailing CR. Never executes it.
env_get() {
    local key="$1" line value
    line=$(grep -E "^${key}=" .env | tail -n 1 || true)
    value="${line#*=}"
    value="${value%$'\r'}"
    value="${value#\"}"; value="${value%\"}"
    value="${value#\'}"; value="${value%\'}"
    printf '%s' "$value"
}

APP_ENV_VALUE="$(env_get APP_ENV)"
APP_DEBUG_VALUE="$(env_get APP_DEBUG)"
APP_URL_VALUE="$(env_get APP_URL)"

# ------------------------------------------------------------------ safety gates
log "Safety checks"
info "APP_DIR=$APP_DIR MODE=$MODE"
case "$DEPLOY_ENV" in
    production|staging) ;;
    *) die "DEPLOY_ENV must be 'production' or 'staging', not '$DEPLOY_ENV'." ;;
esac
if [ "$APP_ENV_VALUE" != "$DEPLOY_ENV" ]; then
    die "Refusing to deploy: APP_ENV is '$APP_ENV_VALUE' in .env, must be '$DEPLOY_ENV' (DEPLOY_ENV=$DEPLOY_ENV)."
fi
case "$(printf '%s' "$APP_DEBUG_VALUE" | tr '[:upper:]' '[:lower:]')" in
    false|0|off|no|'') ;;
    *) die "Refusing to deploy: APP_DEBUG is '$APP_DEBUG_VALUE' in .env, must be false." ;;
esac
info "APP_ENV=$DEPLOY_ENV, APP_DEBUG=false. OK."

# --------------------------------------------------------------- maintenance on
log "Maintenance mode on"
$PHP_BIN artisan down --retry=60 || true

# ------------------------------------------------------------------ update code
log "Updating code ($MODE)"
case "$MODE" in
    git)
        [ -d .git ] || die "MODE=git but $APP_DIR is not a git checkout."
        git fetch --quiet "$GIT_REMOTE" "$GIT_REF"
        # Fast-forward only: refuses to continue if the host has diverged local edits.
        git merge --ff-only FETCH_HEAD
        info "Now at $(git rev-parse --short HEAD)"
        ;;
    artifact)
        : "${ARTIFACT_PATH:?ARTIFACT_PATH must point to a release .tar.gz in artifact mode}"
        [ -f "$ARTIFACT_PATH" ] || die "Artifact not found: $ARTIFACT_PATH"
        # The artifact must never contain .env or storage/. Those are host-owned.
        # --overwrite keeps re-runs idempotent.
        tar -xzf "$ARTIFACT_PATH" -C "$APP_DIR" --overwrite \
            --exclude='./.env' --exclude='./storage' --exclude='.env' --exclude='storage'
        info "Unpacked $(basename "$ARTIFACT_PATH")"
        ;;
    *)
        die "Unknown MODE '$MODE'. Use git or artifact."
        ;;
esac

# ------------------------------------------------------ built frontend present?
log "Checking the prebuilt frontend"
# Frontend is built in CI, never on the host. public/build is gitignored, so MODE=git
# alone cannot ship it. Fail fast rather than serve a broken page.
[ -f public/build/manifest.json ] || die "public/build/manifest.json is missing. Ship the CI-built assets (artifact mode) before deploying."
info "public/build/manifest.json present."

# ------------------------------------------------------------------- dependencies
log "Installing PHP dependencies (no dev, optimized autoloader)"
$COMPOSER_BIN install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress

# -------------------------------------------------------------------- migrations
log "Running migrations"
$PHP_BIN artisan migrate --force

# ------------------------------------------------------------------ caches
log "Rebuilding caches"
# route:cache fails if a route uses a closure. Fix the route, do not remove this step.
$PHP_BIN artisan config:cache
$PHP_BIN artisan route:cache
$PHP_BIN artisan view:cache

# storage link (idempotent). Uploads are served through public/storage.
if [ ! -L public/storage ]; then
    $PHP_BIN artisan storage:link
fi

# ------------------------------------------------------------ maintenance off
log "Maintenance mode off"
$PHP_BIN artisan up

# ------------------------------------------------- .env must not be web-reachable
log "Checking that .env is not served over HTTP"
if [ "$SKIP_ENV_CHECK" = "1" ]; then
    info "SKIP_ENV_CHECK=1, skipping."
elif [ -z "$APP_URL_VALUE" ]; then
    die "APP_URL is empty in .env, cannot run the .env exposure check."
elif ! command -v curl >/dev/null 2>&1; then
    die "curl is not installed, cannot run the .env exposure check."
else
    url="${APP_URL_VALUE%/}/.env"
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 "$url" || true)
    if [ "$code" = "200" ]; then
        die "SECURITY: $url returned HTTP 200. The .env file is publicly readable. Fix the document root (it must point at public/) and rotate every secret in .env now."
    fi
    info "GET /.env returned HTTP $code (not 200). OK."
fi

log "Deploy complete"
info "Verify the site in a browser and check storage/logs/ for new errors."
