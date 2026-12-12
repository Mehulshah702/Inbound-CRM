#!/usr/bin/env bash
# Starts Pilot Business Suite on this computer: website on http://127.0.0.1:8010 plus the office engine.
set -e
cd "$(dirname "$0")"
PORT="${PORT:-8030}"

command -v php >/dev/null || { echo "PHP is not installed. Install PHP 8.1 or newer first."; exit 1; }

if [ ! -d vendor ]; then
  echo "Installing PHP packages (first run only)…"
  composer install --no-interaction
fi

if [ ! -f .env ]; then
  cp .env.example .env
  php artisan key:generate --force
fi

if grep -q '^DB_CONNECTION=sqlite' .env && [ ! -f database/database.sqlite ]; then
  touch database/database.sqlite
fi

mkdir -p storage/framework/sessions storage/framework/views storage/framework/cache/data storage/logs bootstrap/cache

php artisan view:clear >/dev/null 2>&1 || true
php artisan migrate --force
php artisan db:seed --force

echo
echo "Pilot Business Suite is starting on http://127.0.0.1:${PORT}"
echo "First time? The page asks you to create your own login and company."
echo "Press Ctrl+C to stop."
echo

# WhatsApp gateway (needs Node.js 20+). Without it everything else still works, but real numbers cannot be linked.
GATEWAY=""
if command -v node >/dev/null && [ "$(node -p 'process.versions.node.split(".")[0]')" -ge 20 ]; then
  if [ ! -d wa-gateway/node_modules ]; then
    echo "Installing the WhatsApp gateway (first run only, needs internet)…"
    (cd wa-gateway && npm install --omit=dev --no-audit --no-fund) || echo "Could not install the WhatsApp gateway. Check the internet connection and run ./start.sh again."
  fi
  if [ -d wa-gateway/node_modules ]; then
    APP_URL="http://127.0.0.1:${PORT}" php artisan pilot:gateway-env --port="${GATEWAY_PORT:-3101}" > wa-gateway/.env
    mkdir -p storage/logs
    # Keeps the gateway alive: if it ever stops, it is started again after two seconds.
    (cd wa-gateway && while true; do PORT="${GATEWAY_PORT:-3101}" node src/index.js >> ../storage/logs/wa-gateway.log 2>&1; sleep 2; done) &
    GATEWAY=$!
    echo "WhatsApp gateway started (log: storage/logs/wa-gateway.log)."
  fi
else
  echo "Node.js 20 or newer is not installed, so the WhatsApp gateway is not running."
  echo "To link a real WhatsApp number: run  brew install node  and then ./start.sh again."
fi
echo

# Several workers, so a page that waits on the WhatsApp gateway never blocks the gateway's own messages back to Pilot.
export PHP_CLI_SERVER_WORKERS="${PHP_CLI_SERVER_WORKERS:-6}"

# Bigger uploads for Knowledge files (PHP's default is 2 MB). Added on top of PHP's own settings.
mkdir -p storage/php
printf "upload_max_filesize = 30M\npost_max_size = 120M\nmemory_limit = 512M\nmax_execution_time = 180\n" > storage/php/pilot.ini
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;')}:$(pwd)/storage/php"

php artisan pilot:run &
ENGINE=$!
# Stop only this Pilot's own gateway: a plain "pkill node src/index.js" also killed other apps' WhatsApp gateways (PilotCRM).
trap 'GW_NODE=$(pgrep -P $GATEWAY 2>/dev/null); kill $ENGINE $GATEWAY 2>/dev/null; [ -n "$GW_NODE" ] && kill $GW_NODE 2>/dev/null' EXIT INT TERM
php artisan serve --host=127.0.0.1 --port="${PORT}"
