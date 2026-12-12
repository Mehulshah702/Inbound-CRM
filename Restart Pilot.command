#!/bin/bash
# Restarts Pilot Business Suite (website, office engine and WhatsApp gateway) so updates take effect.
echo "Restarting Pilot Business Suite…"
launchctl kickstart -k "gui/$(id -u)/com.pilot.businesssuite" && echo "Done. Pilot is restarting; open http://127.0.0.1:8010 in a few seconds." || echo "Could not restart the Pilot service. Restart the Mac instead."
sleep 4
osascript -e 'tell application "Terminal" to close (every window whose name contains "Restart Pilot")' >/dev/null 2>&1 &
exit 0
