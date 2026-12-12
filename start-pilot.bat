@echo off
REM Double-click to start Pilot Business Suite (developer copy) on Windows. Close this window or press Ctrl+C to stop.
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0windows-dev\start.ps1" %*
pause
