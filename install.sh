#!/usr/bin/env bash
# Sabihub backend — one-time install on a machine with PHP 8.2+, Composer and the SQLite PHP extension.
#   bash install.sh            → creates ./sabihub
#   bash install.sh /var/www/sabihub
set -euo pipefail
OVERLAY="$(cd "$(dirname "$0")" && pwd)"
TARGET="${1:-sabihub}"
if [ -e "$TARGET/artisan" ]; then echo "Sabihub is already installed in $TARGET. Use update.sh to update it. Nothing was changed."; exit 1; fi

composer create-project laravel/laravel "$TARGET" "^12.0"
cd "$TARGET"
php artisan install:api --without-migration-prompt     # adds Laravel Sanctum (secure session sign-in for the API)

# Sabihub's own files on top of the fresh Laravel app
chmod -R u+rwX "$OVERLAY"
cp -R "$OVERLAY"/app "$OVERLAY"/bootstrap "$OVERLAY"/config "$OVERLAY"/database "$OVERLAY"/resources "$OVERLAY"/routes "$OVERLAY"/VERSION .

setenv() { if grep -q "^$1=" .env; then sed -i.bak "s|^$1=.*|$1=$2|" .env; else echo "$1=$2" >> .env; fi; }
setenv APP_NAME Sabihub
setenv APP_TIMEZONE Africa/Lagos
setenv DB_CONNECTION sqlite
setenv SESSION_DRIVER database
setenv QUEUE_CONNECTION database
setenv SESSION_LIFETIME 480
setenv SABIHUB_EMAIL_DOMAIN lebara.ng
rm -f .env.bak
sed -i.bak "s|'timezone' => .*|'timezone' => env('APP_TIMEZONE', 'Africa/Lagos'),|" config/app.php && rm -f config/app.php.bak

touch database/database.sqlite
# Laravel's installer already ran its own default migrations; rebuild so Sabihub's users table replaces Laravel's
php artisan migrate:fresh --force
php artisan db:seed --force

echo
echo "Sabihub is installed in $(pwd)"
echo "1) Create the first Admin:   php artisan sabihub:admin first.last@lebara.ng \"Full Name\""
echo "2) Start it (testing):       php artisan serve   → open http://localhost:8000"
echo "3) Open the set-up link the first command printed, create the password, then add staff in Users & access."
