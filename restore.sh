#!/usr/bin/env bash
# Put back the version and data saved by update.sh. Anything entered since that backup is lost.
#   bash restore.sh <backup folder> <installed folder>     (on the server, start with sudo)
set -euo pipefail
BK="${1:-}"; APP="${2:-}"
if [ ! -f "$BK/database/database.sqlite" ] || [ ! -f "$APP/artisan" ]; then echo "Use: bash restore.sh <backup folder> <installed folder>"; exit 1; fi
BK="$(cd "$BK" && pwd)"; cd "$APP"
OWNER="$(stat -c '%U:%G' artisan)"
php artisan down || true
rm -rf app bootstrap config database resources routes VERSION
cp -R "$BK"/{app,bootstrap,config,database,resources,routes,.env} ./
[ ! -f "$BK/VERSION" ] || cp "$BK/VERSION" ./
if [ -d "$BK/storage-app/private" ]; then rm -rf storage/app/private; cp -R "$BK/storage-app/private" storage/app/; fi
php artisan optimize:clear
if grep -q '^APP_ENV=production' .env; then php artisan config:cache; fi
if [ "$(id -u)" = 0 ]; then chown -R "$OWNER" .; chmod -R ug+rwX storage bootstrap/cache database; fi
php artisan up
echo "Restored from $BK"
