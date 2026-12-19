#!/usr/bin/env bash
# build-release.sh - build the release file that deploy-hostinger.sh (MODE=artifact) unpacks.
#
# Run it on a developer machine or in CI, never on the host, from a clean checkout of the
# commit you want to ship:
#   bash scripts/build-release.sh            # writes ./release/hms-<short sha>.tar.gz
#
# The file holds every file git tracks at HEAD plus the built frontend (public/build/).
# It does NOT hold .env, storage/, vendor/ or node_modules/: the host owns the first two and
# deploy-hostinger.sh runs "composer install" for vendor/. Frontend is built here because
# Hostinger has no Node.
#
# Environment:
#   OUT_DIR   Where to write the file. Default: ./release
#   SKIP_BUILD=1  Reuse the existing public/build instead of running "npm ci && npm run build".

set -euo pipefail

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

command -v git >/dev/null || die "git not found."
cd "$(git rev-parse --show-toplevel)"
[ -z "$(git status --porcelain --untracked-files=no)" ] || die "Tracked files have uncommitted changes. Commit or stash them: a release must match a commit."

sha=$(git rev-parse --short HEAD)
OUT_DIR="${OUT_DIR:-release}"
mkdir -p "$OUT_DIR"

if [ "${SKIP_BUILD:-0}" != "1" ]; then
    command -v npm >/dev/null || die "npm not found."
    npm ci --silent
    npm run build
fi
[ -f public/build/manifest.json ] || die "public/build/manifest.json is missing: the frontend is not built."

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
git archive --format=tar HEAD | tar -x -C "$tmp"
mkdir -p "$tmp/public"
cp -r public/build "$tmp/public/build"
rm -rf "$tmp/.github" "$tmp/tests"   # not needed to run the app

out="$OUT_DIR/hms-${sha}.tar.gz"
tar -C "$tmp" -czf "$out" .
printf 'Wrote %s (%s)\n' "$out" "$(du -h "$out" | cut -f1)"
printf 'Contains .env? %s   Contains storage/ files? %s\n' \
    "$(tar -tzf "$out" | grep -cE '^\./\.env$' || true)" "$(tar -tzf "$out" | grep -cE '^\./storage/.*[^/]$' || true)"
