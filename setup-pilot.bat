@echo off
REM One-time setup (safe to run again).
cd /d "%~dp0"
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0windows-dev\setup.ps1" %*
pause
