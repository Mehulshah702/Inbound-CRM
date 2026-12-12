#!/usr/bin/env bash
# Run ONCE on a Mac. After this, Pilot starts by itself every time you log in and stays running in the background:
# no Terminal needed, just open http://127.0.0.1:8010 (a shortcut is placed on the Desktop).
# Undo with ./uninstall-service.sh
set -e
cd "$(dirname "$0")"
HERE="$(pwd)"
PORT="${PORT:-8010}"
LABEL="com.pilot.businesssuite"
PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"

[ "$(uname)" = "Darwin" ] || { echo "This installer is for macOS. On a Linux server use supervisor or systemd (see README, Going live)."; exit 1; }
command -v php >/dev/null || { echo "PHP is not installed. Run: brew install php"; exit 1; }
command -v node >/dev/null || echo "Note: Node.js is not installed, so WhatsApp linking will not work until you run: brew install node"

# macOS does not let background services read the Downloads, Desktop or Documents folders.
# If Pilot sits in one of them, it is copied (with your data) to a folder in your home directory and run from there.
APP="$HERE"
TARGET="${PILOT_TARGET:-}"
case "$HERE" in "$HOME/Downloads"*|"$HOME/Desktop"*|"$HOME/Documents"*) TARGET="${TARGET:-$HOME/PilotBusinessSuite}";; esac
case "$TARGET" in
  ?*)
    APP="$TARGET"
    echo "Installing Pilot into $APP (background services cannot run from $(basename "$(dirname "$HERE")")). Existing data there is kept…"
    mkdir -p "$APP"
    # Code is copied over; your own data in $APP (settings, database, WhatsApp logins, data room) is never removed.
    rsync -a --exclude '.git' --exclude '.env' --exclude 'database/database.sqlite' --exclude 'wa-gateway/data' --exclude 'wa-gateway/.env' --exclude 'wa-gateway/node_modules' --exclude 'storage/app' --exclude 'storage/logs' "$HERE/" "$APP/"
    # A first install brings an existing database and settings along from the old place, if there are any.
    for f in .env database/database.sqlite; do [ -f "$HERE/$f" ] && [ ! -f "$APP/$f" ] && cp "$HERE/$f" "$APP/$f"; done
    [ -d "$HERE/wa-gateway/data" ] && [ ! -d "$APP/wa-gateway/data" ] && cp -R "$HERE/wa-gateway/data" "$APP/wa-gateway/data"
    ;;
esac

# Stop anything already running, so the service can take the port.
launchctl bootout "gui/$(id -u)/$LABEL" 2>/dev/null || launchctl unload "$PLIST" 2>/dev/null || true
pkill -f "artisan serve --host=127.0.0.1 --port=$PORT" 2>/dev/null || true
pkill -f "artisan pilot:run" 2>/dev/null || true
pkill -f "node src/index.js" 2>/dev/null || true
sleep 1

mkdir -p "$HOME/Library/LaunchAgents" "$APP/storage/logs"
chmod +x "$APP/start.sh"
BIN_PATH="$(dirname "$(command -v php)"):/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin"

cat > "$PLIST" <<PLISTEND
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key><string>$LABEL</string>
    <key>ProgramArguments</key>
    <array><string>/bin/bash</string><string>$APP/start.sh</string></array>
    <key>WorkingDirectory</key><string>$APP</string>
    <key>EnvironmentVariables</key>
    <dict><key>PATH</key><string>$BIN_PATH</string><key>PORT</key><string>$PORT</string><key>HOME</key><string>$HOME</string></dict>
    <key>RunAtLoad</key><true/>
    <key>KeepAlive</key><true/>
    <key>ThrottleInterval</key><integer>10</integer>
    <key>StandardOutPath</key><string>$APP/storage/logs/service.log</string>
    <key>StandardErrorPath</key><string>$APP/storage/logs/service.log</string>
</dict>
</plist>
PLISTEND

launchctl bootstrap "gui/$(id -u)" "$PLIST" 2>/dev/null || launchctl load "$PLIST"

# A shortcut you can double-click.
cat > "$HOME/Desktop/Pilot Business Suite.webloc" <<LINKEND
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict><key>URL</key><string>http://127.0.0.1:$PORT</string></dict></plist>
LINKEND

echo "Starting Pilot in the background…"
for i in $(seq 1 40); do
  if curl -s -o /dev/null "http://127.0.0.1:$PORT/login"; then
    echo
    echo "Done. Pilot now runs in the background and starts by itself when you log in."
    echo "Open:  http://127.0.0.1:$PORT   (or double-click \"Pilot Business Suite\" on the Desktop)"
    echo "It runs from: $APP"
    [ "$APP" != "$HERE" ] && [ -z "${PILOT_TARGET:-}" ] && echo "You can delete the old folder: $HERE"
    open "http://127.0.0.1:$PORT" 2>/dev/null || true
    exit 0
  fi
  sleep 1.5
done
echo
echo "Pilot did not answer within a minute. Look at the last lines of: $APP/storage/logs/service.log"
tail -n 15 "$APP/storage/logs/service.log" 2>/dev/null || true
exit 1
