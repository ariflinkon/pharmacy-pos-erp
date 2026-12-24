#!/bin/sh
# Installs or updates the live app. Run it from the app folder, which is called pharmacy-app and sits beside public_html:
#   sh deploy/install.sh
# It touches only this folder and public_html/pharmacy.
set -eu
PHP=${PHP:-/opt/alt/php83/usr/bin/php}
COMPOSER_BIN=${COMPOSER_BIN:-/usr/local/bin/composer}
APP=$(cd "$(dirname "$0")/.." && pwd)
WEB=$(dirname "$APP")/public_html/pharmacy
cd "$APP"

[ -f .env ] || { echo 'No .env yet. Run deploy/configure.php first.'; exit 1; }
if [ -e "$WEB" ] && [ ! -f "$WEB/.pharmacy-app" ]; then
    echo "$WEB belongs to something else. Stopping."; exit 1
fi

"$PHP" "$COMPOSER_BIN" install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-progress
# Counters go on selling meanwhile and send their bills afterwards.
"$PHP" artisan down --retry=30 || true
trap '"$PHP" artisan up' EXIT
"$PHP" artisan config:clear -q
"$PHP" artisan migrate --force
for part in config:cache route:cache view:cache; do "$PHP" artisan "$part" -q; done

mkdir -p "$WEB"
touch "$WEB/.pharmacy-app"
# Old build files stay for a while, for pages that are still open.
cp -R public/build "$WEB/"
cp public/icon.svg public/favicon.ico public/robots.txt "$WEB/"
cp deploy/public/index.php deploy/public/.htaccess "$WEB/"
find "$WEB/build" -type f -mtime +30 -delete
chmod 600 .env
echo "Installed $(git rev-parse --short HEAD)"
