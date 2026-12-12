# Pilot WhatsApp gateway

Built on the WhatsApp Lite Connector v2 core (numbers stay connected), with Pilot's own routes and events.

- `src/session.js`: one linked number. It connects as a macOS desktop. It also changes Baileys' login-message platform from WEB to MACOS (`WA_PLATFORM`), because WhatsApp answers WEB with 405 "Connection Failure" since Feb 2026. uses a reconnect policy based on WhatsApp's disconnect code, keep-alive, cached signal keys, and Pilot's message, reaction, revoke and media handling.
- `src/manager.js`: restores the numbers that should run after a restart (`data/sessions.json`), a few seconds apart. It also runs a watchdog every minute, refreshes the WhatsApp Web version every 6 h, restarts itself before memory runs out, and cleans up media.
- `src/auth-state.js`: crash-safe login storage. It uses the same files as before, writes them atomically and keeps `creds.json.bak`.
- `src/outbox.js`: events go to disk first and are delivered to Pilot in order, retried until Pilot accepts them. 404 is retried too, because it means another program is answering on Pilot's port.
- `src/lock.js`: a second gateway on the same data folder refuses to start (two copies kick each other off with 440).
- `src/quiet.js`: keeps the Signal library's session dumps, which contain private keys, out of the log.

The log shows WhatsApp's reason every time a number disconnects (`connection closed`, with `code` and `reason`).
Codes: 401 logged out on the phone, 403 blocked, 405 refused, 408 no internet, 440 used by another program, 515 normal after scanning.
Health check: `curl http://127.0.0.1:3101/health`.
