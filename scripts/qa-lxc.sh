#!/usr/bin/env bash
set -Eeuo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

for command_name in php composer node npm; do
    if ! command -v "$command_name" >/dev/null 2>&1; then
        printf 'Missing required command: %s\\n' "$command_name" >&2
        exit 1
    fi
done

composer validate --no-check-publish
composer install --no-interaction --prefer-dist --no-progress
npm ci --no-audit --no-fund
npm run typecheck
npm run build

if [[ "${1:-}" == "--migrate" ]]; then
    : "${QA_DB_DATABASE:?Set QA_DB_DATABASE to a fresh isolated PostgreSQL database}"
    : "${QA_DB_USERNAME:?Set QA_DB_USERNAME to its PostgreSQL owner}"

    APP_ENV=testing \\
    APP_DEBUG=false \\
    DB_CONNECTION=pgsql \\
    DB_HOST="${QA_DB_HOST:-/var/run/postgresql}" \\
    DB_PORT="${QA_DB_PORT:-5432}" \\
    DB_DATABASE="$QA_DB_DATABASE" \\
    DB_USERNAME="$QA_DB_USERNAME" \\
    DB_PASSWORD="${QA_DB_PASSWORD:-}" \\
        php artisan migrate --force
fi
