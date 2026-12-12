# Pilot Business Suite - start everything on Windows 10 (developer copy). Ctrl+C stops all parts.
#
#   http://127.0.0.1:8030   Pilot (dev proxy -> 4 PHP workers on 8040-8043)
#   http://127.0.0.1:8031   webhook-only PHP worker (the gateway posts incoming WhatsApp messages here)
#   http://127.0.0.1:3101   WhatsApp gateway (Node, wa-gateway)
#   php artisan pilot:run   office engine (AI employees, follow-ups, outreach) - one copy only!
#
# Logs: storage\logs\  (web-N.log, webhook.log, engine.log, wa-gateway.log, laravel.log)
param(
    [int]$Port = 8030,
    [int]$Workers = 4,
    [int]$GatewayPort = 3101,
    [switch]$NoGateway,
    [switch]$NoEngine,
    [switch]$NoBrowser
)
$ErrorActionPreference = 'Continue'   # PowerShell 5.1 turns harmless stderr output of php/node into errors under 'Stop'
$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
Set-Location $Root
$Logs = Join-Path $Root 'storage\logs'
New-Item -ItemType Directory -Force -Path $Logs | Out-Null
$PidFile = Join-Path $Root 'storage\pilot-dev-pids.json'

$php  = (Get-Command php -ErrorAction SilentlyContinue).Source
# XAMPP-style installs put a php.bat wrapper on PATH. Use the real php.exe so the PIDs we track (and stop.ps1 kills) are php, not cmd.
if ($php -match '\.(bat|cmd)$') { $real = (& $php -r 'echo PHP_BINARY;'); if ($real -and (Test-Path $real)) { $php = $real } }
$node = (Get-Command node -ErrorAction SilentlyContinue).Source
if (-not $php -or -not $node) { Write-Host 'PHP or Node.js is not on PATH. Run setup-pilot.bat first (see the guide).' -ForegroundColor Red; exit 1 }
$router = Join-Path $Root 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php'
$WebhookPort = $Port + 1
$WorkerPorts = @(); for ($i = 0; $i -lt $Workers; $i++) { $WorkerPorts += (8040 + $i) }

# Same PHP limits as start.sh on the Mac (Knowledge uploads, long AI calls).
$phpOpts = @('-d', 'upload_max_filesize=30M', '-d', 'post_max_size=120M', '-d', 'memory_limit=512M', '-d', 'max_execution_time=180')

# Every child process inherits these. PILOT_WEBHOOK_URL makes Pilot point the gateway at the webhook worker,
# so a page waiting on the gateway can never block the gateway's own message back to Pilot.
$env:PILOT_WEBHOOK_URL = "http://127.0.0.1:$WebhookPort"

# --- leftovers from a crashed run -----------------------------------------------------------------
if (Test-Path $PidFile) {
    foreach ($old in (Get-Content $PidFile | ConvertFrom-Json)) {
        $p = Get-Process -Id $old -ErrorAction SilentlyContinue
        if ($p -and ($p.ProcessName -in @('php', 'node'))) { cmd /c "taskkill /PID $old /T /F >nul 2>&1" }
    }
    Remove-Item $PidFile -Force
}
$ports = @($Port, $WebhookPort) + $WorkerPorts
if (-not $NoGateway) { $ports += $GatewayPort }
foreach ($p in $ports) {
    $c = Get-NetTCPConnection -LocalPort $p -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($c) {
        $owner = Get-Process -Id $c.OwningProcess -ErrorAction SilentlyContinue
        Write-Host "Port $p is already used by $($owner.ProcessName) (PID $($c.OwningProcess)). Close it (or the installed Pilot app) and start again." -ForegroundColor Red
        exit 1
    }
}

# --- prepare (same as start.sh) -------------------------------------------------------------------
& $php artisan view:clear | Out-Null
& $php artisan migrate --force
& $php artisan db:seed --force | Out-Null
if (-not $NoGateway) {
    $gwEnv = & $php artisan pilot:gateway-env "--port=$GatewayPort"
    Set-Content -Path 'wa-gateway\.env' -Value $gwEnv -Encoding ascii
}

# --- start the parts ------------------------------------------------------------------------------
$procs = @{}
function Start-Part([string]$name) {
    switch -Wildcard ($name) {
        'web-*' {
            $wp = [int]($name.Substring(4))
            $a = $phpOpts + @('-S', "127.0.0.1:$wp", "`"$router`"")
            return Start-Process -FilePath $php -ArgumentList $a -WorkingDirectory (Join-Path $Root 'public') -WindowStyle Hidden -PassThru `
                -RedirectStandardOutput (Join-Path $Logs "web-$wp.log") -RedirectStandardError (Join-Path $Logs "web-$wp.err.log")
        }
        'webhook' {
            $a = $phpOpts + @('-S', "127.0.0.1:$WebhookPort", "`"$router`"")
            return Start-Process -FilePath $php -ArgumentList $a -WorkingDirectory (Join-Path $Root 'public') -WindowStyle Hidden -PassThru `
                -RedirectStandardOutput (Join-Path $Logs 'webhook.log') -RedirectStandardError (Join-Path $Logs 'webhook.err.log')
        }
        'proxy' {
            $a = @("`"$Root\windows-dev\dev-proxy.mjs`"", '--port', "$Port", '--workers', ($WorkerPorts -join ','))
            return Start-Process -FilePath $node -ArgumentList $a -WorkingDirectory $Root -WindowStyle Hidden -PassThru `
                -RedirectStandardOutput (Join-Path $Logs 'proxy.log') -RedirectStandardError (Join-Path $Logs 'proxy.err.log')
        }
        'engine' {
            $a = $phpOpts + @('artisan', 'pilot:run')
            return Start-Process -FilePath $php -ArgumentList $a -WorkingDirectory $Root -WindowStyle Hidden -PassThru `
                -RedirectStandardOutput (Join-Path $Logs 'engine.log') -RedirectStandardError (Join-Path $Logs 'engine.err.log')
        }
        'gateway' {
            $env:PORT = "$GatewayPort"
            $p = Start-Process -FilePath $node -ArgumentList @('src\index.js') -WorkingDirectory (Join-Path $Root 'wa-gateway') -WindowStyle Hidden -PassThru `
                -RedirectStandardOutput (Join-Path $Logs 'wa-gateway.log') -RedirectStandardError (Join-Path $Logs 'wa-gateway.err.log')
            Remove-Item Env:\PORT
            return $p
        }
    }
}

$names = @()
foreach ($wp in $WorkerPorts) { $names += "web-$wp" }
$names += 'webhook', 'proxy'
if (-not $NoEngine)  { $names += 'engine' }
if (-not $NoGateway) { $names += 'gateway' }
foreach ($n in $names) { $procs[$n] = Start-Part $n }
($procs.Values | ForEach-Object { $_.Id }) | ConvertTo-Json | Set-Content $PidFile

Write-Host ''
Write-Host "Pilot Business Suite is running on http://127.0.0.1:$Port" -ForegroundColor Cyan
Write-Host "  PHP workers: $($WorkerPorts -join ', ')   webhook: $WebhookPort   gateway: $(if ($NoGateway) {'off'} else {$GatewayPort})   engine: $(if ($NoEngine) {'off'} else {'on'})"
Write-Host "  Logs: storage\logs\    Press Ctrl+C to stop everything."
Write-Host ''
if (-not $NoBrowser) { Start-Sleep -Seconds 2; Start-Process "http://127.0.0.1:$Port" }

# --- keep everything alive; restart a part that stops ---------------------------------------------
try {
    while ($true) {
        Start-Sleep -Seconds 3
        foreach ($n in @($procs.Keys)) {
            if ($procs[$n].HasExited) {
                Write-Host ("{0}  {1} stopped (exit {2}) - starting it again. See storage\logs\." -f (Get-Date -Format 'HH:mm:ss'), $n, $procs[$n].ExitCode) -ForegroundColor Yellow
                Start-Sleep -Seconds 2
                $procs[$n] = Start-Part $n
                ($procs.Values | ForEach-Object { $_.Id }) | ConvertTo-Json | Set-Content $PidFile
            }
        }
    }
} finally {
    Write-Host "`nStopping Pilot..."
    foreach ($p in $procs.Values) { if (-not $p.HasExited) { cmd /c "taskkill /PID $($p.Id) /T /F >nul 2>&1" } }
    Remove-Item $PidFile -Force -ErrorAction SilentlyContinue
    Write-Host 'Stopped.'
}
