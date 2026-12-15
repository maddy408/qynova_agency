<#
.SYNOPSIS
  Creates a Windows .lnk shortcut. Used by install.bat for the desktop
  shortcut and the optional Startup-folder autostart entry - a real .lnk
  needs the WScript.Shell COM object (or equivalent); there is no plain
  batch command for it.
#>
param(
    [Parameter(Mandatory = $true)][string]$Target,
    [Parameter(Mandatory = $true)][string]$ShortcutPath,
    [string]$WorkingDirectory = (Split-Path -Path $Target -Parent)
)

try {
    $shortcutDir = Split-Path -Path $ShortcutPath -Parent
    if (-not (Test-Path $shortcutDir)) {
        throw "Shortcut folder does not exist: $shortcutDir"
    }

    $shell = New-Object -ComObject WScript.Shell
    $shortcut = $shell.CreateShortcut($ShortcutPath)
    $shortcut.TargetPath = $Target
    $shortcut.WorkingDirectory = $WorkingDirectory
    $shortcut.Description = 'Real Estate & Finance Management'
    $shortcut.Save()

    Write-Output "Created shortcut: $ShortcutPath"
    exit 0
} catch {
    Write-Warning "Could not create shortcut at $ShortcutPath : $($_.Exception.Message)"
    exit 1
}
