<#
.SYNOPSIS
  Assembles the Part 10 USB installer payload from the live source tree:
  builds the React production bundle, installs PHP production (--no-dev)
  dependencies into a FRESH copy of the backend (never touching the dev
  vendor/ this repo uses for its own test suites), and copies everything
  plus the install/start/stop/uninstall scripts into installer\payload\ -
  the folder you copy onto an actual pendrive.

.PARAMETER OutputDir
  Where to write the payload. Defaults to installer\payload next to this
  script.

.PARAMETER LicenseServerUrl
  Baked into the shipped app's backend\.env as LICENSE_SERVER_URL, so an
  installed copy on another computer knows where to reach the license
  server without any manual config - needed because config.php's own
  default (http://127.0.0.1:8099/api) only ever means "this same
  computer". Pass this machine's LAN IP (e.g.
  http://192.168.1.111:8099/api) when the license server runs here and
  other computers on the same network need to activate against it.
  Leave blank (default) to ship with no override, i.e. every installed
  copy only ever looks for a license server on its OWN machine.
#>
param(
    [string]$OutputDir = (Join-Path $PSScriptRoot 'payload'),
    [string]$LicenseServerUrl = ''
)

$ErrorActionPreference = 'Stop'
$repoRoot = Split-Path -Path $PSScriptRoot -Parent
$backendSrc = Join-Path $repoRoot 'backend'
$frontendSrc = Join-Path $repoRoot 'frontend'

function Step($message) {
    Write-Host "`n==> $message" -ForegroundColor Cyan
}

Step "Building the React production bundle"
Push-Location $frontendSrc
try {
    npm run build
    if ($LASTEXITCODE -ne 0) { throw "npm run build failed with exit code $LASTEXITCODE" }
} finally {
    Pop-Location
}

if (Test-Path $OutputDir) {
    Step "Removing previous payload at $OutputDir"
    Remove-Item -Path $OutputDir -Recurse -Force
}
New-Item -ItemType Directory -Path $OutputDir | Out-Null
$appDir = Join-Path $OutputDir 'app'
New-Item -ItemType Directory -Path $appDir | Out-Null

Step "Copying backend source (excluding vendor/, data/, .env, tests/)"
$backendDest = Join-Path $appDir 'backend'
New-Item -ItemType Directory -Path $backendDest | Out-Null
$backendExclude = @('vendor', 'data', 'tests', '.env', 'composer.lock.bak')
Get-ChildItem -Path $backendSrc -Force | Where-Object { $backendExclude -notcontains $_.Name } | ForEach-Object {
    Copy-Item -Path $_.FullName -Destination (Join-Path $backendDest $_.Name) -Recurse -Force
}

if ($LicenseServerUrl -ne '') {
    Step "Baking LICENSE_SERVER_URL=$LicenseServerUrl into the shipped app"
    Set-Content -Path (Join-Path $backendDest '.env') -Value "LICENSE_SERVER_URL=$LicenseServerUrl" -NoNewline
}

Step "Installing PHP production dependencies (composer install --no-dev) into the payload copy"
Push-Location $backendDest
try {
    composer install --no-dev --optimize-autoloader --no-interaction
    if ($LASTEXITCODE -ne 0) { throw "composer install failed with exit code $LASTEXITCODE" }
} finally {
    Pop-Location
}

Step "Copying the built frontend"
$frontendDistSrc = Join-Path $frontendSrc 'dist'
if (-not (Test-Path $frontendDistSrc)) {
    throw "Frontend build output not found at $frontendDistSrc - the build step above should have created it."
}
Copy-Item -Path $frontendDistSrc -Destination (Join-Path $appDir 'frontend-dist') -Recurse -Force

Step "Copying install/start/stop/uninstall scripts and helpers"
$payloadFiles = @(
    'install.bat', 'start.bat', 'stop.bat', 'uninstall.bat', 'README.txt',
    'check_prerequisites.php', 'create_shortcut.ps1', 'start_server.ps1', 'find_free_port.php'
)
foreach ($file in $payloadFiles) {
    Copy-Item -Path (Join-Path $PSScriptRoot $file) -Destination (Join-Path $OutputDir $file) -Force
}

Step "Bundling a self-contained portable PHP runtime (no PHP required on the target machine)"
$phpSourceDir = Split-Path -Path (Get-Command php.exe).Source -Parent
$runtimeDir = Join-Path $OutputDir 'runtime\php'
$runtimeExtDir = Join-Path $runtimeDir 'ext'
New-Item -ItemType Directory -Path $runtimeExtDir -Force | Out-Null

Copy-Item -Path (Join-Path $phpSourceDir 'php.exe') -Destination $runtimeDir -Force
Get-ChildItem -Path $phpSourceDir -Filter '*.dll' | Copy-Item -Destination $runtimeDir -Force

# Keep this list in sync with check_prerequisites.php's $requiredExtensions
# (pdo/json are built in, not separate DLLs) plus a few extras this app's
# backend already relies on at runtime (curl for LicenseClientService,
# gd/intl/exif/fileinfo/gettext/bz2/mysqli/ftp for optional features).
$neededExtensions = @('bz2', 'curl', 'fileinfo', 'gd', 'gettext', 'intl', 'mbstring', 'exif', 'mysqli', 'pdo_mysql', 'pdo_sqlite', 'sodium', 'zip', 'openssl', 'ftp')
foreach ($ext in $neededExtensions) {
    $dllPath = Join-Path $phpSourceDir "ext\php_$ext.dll"
    if (-not (Test-Path $dllPath)) { throw "Required extension DLL not found: $dllPath" }
    Copy-Item -Path $dllPath -Destination $runtimeExtDir -Force
}

# A CA bundle for curl/openssl - without it, any future HTTPS call (e.g.
# to a real hosted license server) would fail to verify the certificate.
$caBundleCandidates = @(
    (Join-Path (Split-Path $phpSourceDir -Parent) 'apache\bin\curl-ca-bundle.crt'),
    (Join-Path $phpSourceDir 'extras\ssl\cacert.pem')
)
$caBundleSource = $caBundleCandidates | Where-Object { Test-Path $_ } | Select-Object -First 1
if ($caBundleSource) { Copy-Item -Path $caBundleSource -Destination (Join-Path $runtimeDir 'curl-ca-bundle.crt') -Force }

# php.ini copied as-is, then every absolute path belonging to the SOURCE
# machine's own PHP install is stripped/relativized so the bundle works
# unmodified on any target machine - extension_dir is special-cased by
# PHP itself to resolve relative to the directory containing php.exe, so
# "ext" alone is enough; the others just get disabled (none of them are
# required for this app - see the per-key comments in php.ini itself).
$iniDest = Join-Path $runtimeDir 'php.ini'
Copy-Item -Path (Join-Path $phpSourceDir 'php.ini') -Destination $iniDest -Force
$phpSourceDirEscaped = [regex]::Escape($phpSourceDir)
$iniContent = Get-Content -Path $iniDest -Raw
$iniContent = $iniContent -replace "extension_dir\s*=\s*`"?$phpSourceDirEscaped\\ext`"?", 'extension_dir="ext"'
$iniContent = $iniContent -replace "(?m)^(include_path|upload_tmp_dir|error_log|browscap|session\.save_path|curl\.cainfo|openssl\.cafile)\s*=.*$", ';$1='
# opcache's shared-memory opcode cache intermittently crashes php -S outright
# with "Opcode handlers are unusable due to ASLR" - reproduced directly: the
# SAME exe, same machine, sometimes serves requests fine and sometimes dies
# before binding the port, depending on where ASLR happens to relocate this
# particular process's code at launch. This is exactly the silent
# "connection refused" a customer sees with no error dialog at all. A
# php -S backend for a single local desktop app gains essentially nothing
# from opcode caching across requests, so disabling it outright removes the
# crash path rather than chasing a non-deterministic one.
$iniContent += "`r`nopcache.enable=0`r`nopcache.enable_cli=0`r`n"
Set-Content -Path $iniDest -Value $iniContent -NoNewline

$phpCheck = & (Join-Path $runtimeDir 'php.exe') (Join-Path $PSScriptRoot 'check_prerequisites.php') 2>&1
if ($LASTEXITCODE -ne 0) { throw "Bundled portable PHP runtime failed its own prerequisite check:`n$phpCheck" }
Write-Host "  Bundled runtime verified: $phpCheck" -ForegroundColor DarkGray

Step "Smoke-testing the actual bundled backend (catches startup crashes the extension check alone would miss)"
$smokeAppData = Join-Path $env:TEMP "rfms_build_smoke_$([guid]::NewGuid().ToString('N'))"
New-Item -ItemType Directory -Path $smokeAppData -Force | Out-Null
try {
    $smokePort = 18973
    $env:LOCALAPPDATA = $smokeAppData
    # production_router.php (not public/router.php, which only exists in
    # dev where Vite and the API run as separate origins) is the ACTUAL
    # script start.bat/start_server.ps1 hand to `php -S` for the packaged
    # install - exercising anything else risks "passing" a smoke test
    # that never touched the real request path at all.
    $smokeProc = Start-Process -FilePath (Join-Path $runtimeDir 'php.exe') `
        -ArgumentList "-S", "127.0.0.1:$smokePort", "-t", "public", "public/production_router.php" `
        -WorkingDirectory (Join-Path $OutputDir 'app\backend') -PassThru -WindowStyle Hidden
    $smokeOk = $false
    for ($i = 0; $i -lt 20; $i++) {
        Start-Sleep -Milliseconds 250
        if ($smokeProc.HasExited) { break }
        try {
            # The root path is what actually proves the server booted and
            # is serving real content - it needs no auth token and no
            # assumption about which API routes exist, unlike hitting a
            # specific /api/... endpoint.
            $resp = Invoke-WebRequest -Uri "http://127.0.0.1:$smokePort/" -UseBasicParsing -TimeoutSec 1
            if ($resp.StatusCode -eq 200 -and $resp.Content -like '*<div id="root">*') { $smokeOk = $true; break }
        } catch { }
    }
    if ($smokeProc.HasExited -or -not $smokeOk) {
        throw "Bundled backend failed to respond on a real -S boot (exited early or never answered) - the runtime/php.ini combination is broken, not just missing an extension."
    }
    Write-Host "  Backend boot smoke test passed (responded on 127.0.0.1:$smokePort)" -ForegroundColor DarkGray
} finally {
    if ($smokeProc -and -not $smokeProc.HasExited) { Stop-Process -Id $smokeProc.Id -Force -ErrorAction SilentlyContinue }
    Remove-Item -Recurse -Force $smokeAppData -ErrorAction SilentlyContinue
    Remove-Item Env:\LOCALAPPDATA -ErrorAction SilentlyContinue
}

$payloadSizeMb = [math]::Round(((Get-ChildItem -Path $OutputDir -Recurse -File | Measure-Object -Property Length -Sum).Sum / 1MB), 1)
Step "Done. Payload at $OutputDir ($payloadSizeMb MB)"
Write-Host "Copy the contents of this folder onto a pendrive to distribute it." -ForegroundColor Green
