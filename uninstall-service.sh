#!/usr/bin/env bash
# Stops the background service set up by install-service.sh. Your data and files are kept.
LABEL="com.pilot.businesssuite"
PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"
launchctl bootout "gui/$(id -u)/$LABEL" 2>/dev/null || launchctl unload "$PLIST" 2>/dev/null || true
rm -f "$PLIST" "$HOME/Desktop/Pilot Business Suite.webloc"
pkill -f "artisan serve --host=127.0.0.1" 2>/dev/null || true
pkill -f "artisan pilot:run" 2>/dev/null || true
pkill -f "node src/index.js" 2>/dev/null || true
echo "Pilot no longer starts by itself. To run it by hand: ./start.sh"
