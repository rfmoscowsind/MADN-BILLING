#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
test -z "$(git status --porcelain --untracked-files=no)" || { echo 'Tracked files differ from HEAD' >&2; exit 1; }
composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
npm ci --no-audit --no-fund
npm run typecheck
npm run build
git rev-parse HEAD > REVISION
