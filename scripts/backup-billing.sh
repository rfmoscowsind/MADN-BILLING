#!/usr/bin/env bash
set -euo pipefail
umask 077
: "${PGDATABASE:?Set PGDATABASE for the billing database}"
: "${BACKUP_DIR:?Set an absolute private backup directory}"
[[ "$BACKUP_DIR" == /* && "$PGDATABASE" =~ ^[A-Za-z0-9_]+$ ]] || exit 2
mkdir -p "$BACKUP_DIR"
cd "$BACKUP_DIR"
exec 9>.billing-backup.lock
flock -n 9 || exit 1
name="$PGDATABASE-$(date -u +%Y%m%dT%H%M%SZ).dump"
test ! -e "$name"
tmp=$(mktemp .partial.XXXXXXXX)
trap 'rm -f -- "$tmp"' EXIT
nice -n 15 pg_dump --lock-wait-timeout=5s --no-owner --no-acl --format=custom --file="$tmp" "$PGDATABASE"
pg_restore --list "$tmp" >/dev/null
mv "$tmp" "$name"
sha256sum "$name" > "$name.sha256"
sha256sum -c "$name.sha256"
if [[ "${KEEP_DAYS:-}" =~ ^[1-9][0-9]*$ ]]; then
    find . -maxdepth 1 -type f -name "$PGDATABASE-????????T??????Z.dump" -mtime "+$KEEP_DAYS" -print0 |
    while IFS= read -r -d '' expired; do
        [[ "$expired" != "./$name" ]] && rm -f -- "$expired" "$expired.sha256"
    done
fi
