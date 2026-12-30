#!/usr/bin/env bash
# Update an installed Sabihub to the version in this folder. Backs up first, keeps all data.
#   Laptop:  bash ~/sabihub-backend/update.sh ~/sabihub
#   Server:  sudo bash ~/sabihub-backend/update.sh /var/www/sabihub
set -euo pipefail
NEW="$(cd "$(dirname "$0")" && pwd)"
APP="${1:-}"
if [ -z "$APP" ] || [ ! -f "$APP/artisan" ] || [ ! -f "$APP/database/database.sqlite" ]; then
  echo "Give the folder where Sabihub is installed, for example: bash update.sh ~/sabihub"; exit 1; fi
APP="$(cd "$APP" && pwd)"
[ "$APP" != "$NEW" ] || { echo "That is the new version's folder, not the installed one."; exit 1; }
OWNER="$(stat -c '%U:%G' "$APP/artisan")"
BACKUP="$(dirname "$APP")/sabihub-backups/$(date +%Y-%m-%d_%H%M%S)"
echo "Updating $APP: $(cat "$APP/VERSION" 2>/dev/null || echo 'older version') → $(cat "$NEW/VERSION")"

chmod -R u+rwX "$NEW"                                 # some zips unpack with read-only folders
chmod -R u+rwX "$APP"/{app,bootstrap,config,database,resources,routes}

cd "$APP"
php artisan down
failed() { echo; echo "The update stopped. Your data is safe. Put the old version back with:"; echo "  bash $NEW/restore.sh $BACKUP $APP   (on the server, start with sudo)"; }
trap failed ERR

mkdir -p "$BACKUP/storage-app"
chmod 700 "$(dirname "$BACKUP")" "$BACKUP"            # backups hold payee bank details
cp -R app bootstrap config database resources routes .env "$BACKUP"/
[ ! -f VERSION ] || cp VERSION "$BACKUP"/
[ ! -d storage/app/private ] || cp -R storage/app/private "$BACKUP/storage-app"/
echo "Backup saved in $BACKUP"

rm -f "$NEW/database/database.sqlite"                 # never replace the live data
cp -R "$NEW"/{app,bootstrap,config,database,resources,routes,VERSION} "$APP"/
php artisan optimize:clear
php artisan migrate --force
if grep -q '^APP_ENV=production' .env; then php artisan config:cache; fi
if [ "$(id -u)" = 0 ]; then chown -R "$OWNER" "$APP"; chmod -R ug+rwX storage bootstrap/cache database; fi
php artisan up
trap - ERR
echo; echo "Done. Sabihub is now version $(cat VERSION). Refresh the page with Ctrl+F5."
