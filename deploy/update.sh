#!/usr/bin/env bash
# Brings the server's copy of Ghala up to date with the main line. Run it on
# the server as a user who may write in APP_DIR and use sudo:
#
#   cd /var/www/ghala && deploy/update.sh
#
# It takes a backup first, shows the maintenance page while the database
# parts are installed, and ends with the server check.
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/ghala}"
BRANCH="${BRANCH:-master}"
PHP_FPM="${PHP_FPM:-php8.4-fpm}"
cd "$APP_DIR"

echo "== backup"
sudo "$APP_DIR/deploy/backup.sh"

echo "== code"
git fetch origin "$BRANCH"
git checkout "$BRANCH"
git merge --ff-only "origin/$BRANCH"

echo "== packages and screens"
composer install --no-dev --optimize-autoloader --no-interaction
npm ci
npm run build

echo "== database"
sudo -u www-data php artisan down --retry=30 || true
# a new numbered SQL part is installed here; nothing already installed is run again
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan optimize
sudo -u www-data php artisan up

echo "== restart"
sudo systemctl reload "$PHP_FPM"
sudo supervisorctl restart ghala-messages

echo "== check"
sudo -u www-data php artisan go-live:check || true
