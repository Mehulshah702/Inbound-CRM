# Pilot Business Suite - one-time setup on Windows 10 (developer copy).
# Run from the project folder:  powershell -ExecutionPolicy Bypass -File windows-dev\setup.ps1
# Safe to run again: it only creates what is missing and updates the database.
param(
    [int]$Port = 8030,
    [switch]$ReinstallGateway   # delete wa-gateway\node_modules and install it fresh (use after copying from the Mac)
)
$ErrorActionPreference = 'Continue'   # PowerShell 5.1 turns harmless stderr output of php/npm into errors under 'Stop'
$Root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
Set-Location $Root

function Ok($m)   { Write-Host "  OK   $m" -ForegroundColor Green }
function Warn($m) { Write-Host "  WARN $m" -ForegroundColor Yellow }
function Fail($m) { Write-Host "  FAIL $m" -ForegroundColor Red; exit 1 }

Write-Host "`nPilot Business Suite - Windows setup in $Root`n"

# 1. PHP --------------------------------------------------------------------------------------------
$php = Get-Command php -ErrorAction SilentlyContinue
if (-not $php) { Fail 'PHP is not on PATH. Install PHP 8.3 (see the guide, step 2) and open a NEW terminal.' }
$phpVer = (& php -r 'echo PHP_VERSION;')
$phpMajMin = [version](($phpVer -split '\.')[0..1] -join '.')
if ($phpMajMin -lt [version]'8.1') { Fail "PHP $phpVer is too old. Pilot needs 8.1 or newer (8.3 recommended)." }
if ($phpMajMin -gt [version]'8.3') { Warn "PHP ${phpVer}: Laravel 10 is made for PHP 8.1-8.3. It runs, but you may see deprecation notices. 8.3 is recommended." }
else { Ok "PHP $phpVer" }

$need = @('curl', 'fileinfo', 'mbstring', 'openssl', 'pdo_sqlite', 'zip', 'dom', 'xml', 'iconv', 'tokenizer', 'ctype', 'filter')
$have = (& php -r 'echo strtolower(implode(chr(44), get_loaded_extensions()));') -split ','
$missing = $need | Where-Object { $have -notcontains $_ }
if ($missing) {
    $ini = (& php -r 'echo php_ini_loaded_file() ?: chr(63);')
    Fail ("PHP extensions missing: " + ($missing -join ', ') + "`n       Edit $ini and enable them (extension=curl etc.), set extension_dir to the full ext folder, then run this again.")
}
Ok ('PHP extensions: ' + ($need -join ', '))

# 2. Node.js ----------------------------------------------------------------------------------------
$node = Get-Command node -ErrorAction SilentlyContinue
if (-not $node) { Fail 'Node.js is not on PATH. Install Node.js 24 LTS (see the guide) and open a NEW terminal.' }
$nodeMajor = [int]((& node -p 'parseInt(process.versions.node)'))
if ($nodeMajor -lt 20) { Fail "Node.js $nodeMajor is too old. The WhatsApp gateway needs 20 or newer." }
Ok ("Node.js " + (& node -v))

# 3. PHP packages (vendor is shipped with the code; packagist is switched off in composer.json) -----------
if (-not (Test-Path 'vendor\autoload.php')) {
    Fail "vendor\ is missing. Copy the vendor folder from the Mac (it is part of the code), or run 'composer install' with Git installed."
}
Ok 'vendor\ present'

# 4. Folders Laravel needs (they are not in git / the zip) ---
foreach ($d in @('storage\framework\sessions', 'storage\framework\views', 'storage\framework\cache\data', 'storage\logs', 'storage\app', 'bootstrap\cache', 'database\companies')) {
    New-Item -ItemType Directory -Force -Path $d | Out-Null
}

# .env -------------------------------------------------------------------------------------------
if (-not (Test-Path '.env')) {
    Copy-Item '.env.example' '.env'
    (Get-Content '.env') -replace '^APP_URL=.*', "APP_URL=http://127.0.0.1:$Port" | Set-Content '.env' -Encoding ascii
    & php artisan key:generate --force | Out-Null
    Ok ".env created (APP_URL=http://127.0.0.1:$Port, new APP_KEY)"
} else {
    $url = (Select-String -Path '.env' -Pattern '^APP_URL=(.*)$').Matches.Groups[1].Value
    if ($url -ne "http://127.0.0.1:$Port") { Warn "APP_URL in .env is '$url'. For this setup it should be http://127.0.0.1:$Port" } else { Ok '.env present' }
}

# 5. Folders and database ---------------------------------------------------------------------------
$dbConn = (Select-String -Path '.env' -Pattern '^DB_CONNECTION=(.*)$').Matches.Groups[1].Value
if ($dbConn -eq 'sqlite' -and -not (Test-Path 'database\database.sqlite')) {
    New-Item -ItemType File 'database\database.sqlite' | Out-Null
    Ok 'Empty database\database.sqlite created (a blank business: /setup asks for the Director login)'
}
& php artisan optimize:clear | Out-Null
& php artisan migrate --force
if ($LASTEXITCODE -ne 0) { Fail 'Database update (migrate) failed. Read the message above.' }
& php artisan db:seed --force
if ($LASTEXITCODE -ne 0) { Fail 'db:seed failed. Read the message above.' }
Ok 'Database up to date'

# 6. WhatsApp gateway (Node modules must be installed ON Windows, never copied from the Mac) --------------
if ($ReinstallGateway -and (Test-Path 'wa-gateway\node_modules')) {
    Remove-Item -Recurse -Force 'wa-gateway\node_modules'
}
if (-not (Test-Path 'wa-gateway\node_modules\baileys')) {
    Write-Host '  ...  installing the WhatsApp gateway (needs internet, about a minute)'
    Push-Location 'wa-gateway'
    & npm ci --omit=dev --no-audit --no-fund
    $code = $LASTEXITCODE
    Pop-Location
    if ($code -ne 0) { Fail 'npm ci failed in wa-gateway. Check the internet connection and run setup again.' }
}
Ok 'WhatsApp gateway installed'

Write-Host "`nSetup finished. Start Pilot with:  start-pilot.bat   (or: powershell -ExecutionPolicy Bypass -File windows-dev\start.ps1)`n" -ForegroundColor Cyan
