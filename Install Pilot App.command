#!/bin/bash
# Installs the Pilot Mac app into Applications. Pilot itself keeps running as the background service; the app is its window.
set -e
DIR="$(cd "$(dirname "$0")" && pwd)"
ZIP="$DIR/storage/macapp/Pilot-mac.zip"
echo "Installing Pilot.app into Applications…"
rm -rf "/Applications/Pilot.app"
ditto -x -k "$ZIP" /Applications
# The app was assembled on another computer, so macOS needs a local signature to open it (ad-hoc, for this Mac only).
codesign --force --deep --sign - "/Applications/Pilot.app"
echo "Done. Opening Pilot…"
open "/Applications/Pilot.app"
sleep 2
osascript -e 'tell application "Terminal" to close (every window whose name contains "Install Pilot App")' >/dev/null 2>&1 &
exit 0
