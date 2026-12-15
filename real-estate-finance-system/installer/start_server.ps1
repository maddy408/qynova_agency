<#
.SYNOPSIS
  Launches `php -S` fully detached and writes its PID to a lock file.
  Used by start.bat - pure batch has no reliable built-in way to start a
  background process AND capture the PID it was actually given, which
  stop.bat later needs to shut down the right process (and only that
  process, per Part 10's "prevent multiple instances" requirement).
#>
param(
    [Parameter(Mandatory = $true)][string]$PhpExe,
    [Parameter(Mandatory = $true)][int]$Port,
    [Parameter(Mandatory = $true)][string]$FrontendDist,
    [Parameter(Mandatory = $true)][string]$RouterScript,
    [Parameter(Mandatory = $true)][string]$LockFile,
    [Parameter(Mandatory = $true)][string]$LogFile,
    # "127.0.0.1" (default, local-only) or "0.0.0.0" (LAN access toggle,
    # Settings page) - which address `php -S` listens on.
    [string]$BindHost = '127.0.0.1'
)

$arguments = @('-S', "${BindHost}:$Port", '-t', $FrontendDist, $RouterScript)

$process = Start-Process -FilePath $PhpExe -ArgumentList $arguments -WindowStyle Hidden `
    -RedirectStandardOutput $LogFile -RedirectStandardError "$LogFile.err" -PassThru

Set-Content -Path $LockFile -Value $process.Id -NoNewline -Encoding ascii

Start-Sleep -Milliseconds 800
if ($process.HasExited) {
    Remove-Item -Path $LockFile -ErrorAction SilentlyContinue
    Write-Error "PHP failed to start - check $LogFile and $LogFile.err for details."
    exit 1
}

Write-Output $process.Id
exit 0
