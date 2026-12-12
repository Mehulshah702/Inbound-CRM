@echo off
REM SAFE start: website only. No WhatsApp gateway, no AI engine, so nothing is sent to customers from this PC.
REM Run "php windows-dev\safe-mode.php on" once before the first sign-in (see the guide). Close this window or press Ctrl+C to stop.
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0windows-dev\start.ps1" -NoGateway -NoEngine %*
pause
