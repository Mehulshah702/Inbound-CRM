# Stops a Pilot dev run that was left behind (for example when the start window was closed with X).
$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$PidFile = Join-Path $Root 'storage\pilot-dev-pids.json'
if (-not (Test-Path $PidFile)) { Write-Host 'Nothing to stop (no storage\pilot-dev-pids.json).'; exit 0 }
foreach ($id in (Get-Content $PidFile | ConvertFrom-Json)) {
    $p = Get-Process -Id $id -ErrorAction SilentlyContinue
    if ($p -and ($p.ProcessName -in @('php', 'node'))) { cmd /c "taskkill /PID $id /T /F >nul 2>&1"; Write-Host "Stopped $($p.ProcessName) (PID $id)" }
}
Remove-Item $PidFile -Force
