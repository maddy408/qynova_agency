@echo off
setlocal enabledelayedexpansion
set "APP_DIR=%~dp0"
if "%APP_DIR:~-1%"=="\" set "APP_DIR=%APP_DIR:~0,-1%"

set "DATA_DIR=%LOCALAPPDATA%\RealEstateFinance\data"
set "LOCK_FILE=%DATA_DIR%\server.lock"
set "PORT_FILE=%DATA_DIR%\server.port"
set "LOG_FILE=%DATA_DIR%\server.log"

if not exist "%DATA_DIR%" mkdir "%DATA_DIR%"

rem --- resolve Edge for app-mode (a borderless window with no address
rem     bar/tabs, so this looks like a real desktop app instead of a
rem     browser tab) - falls back to the default browser if Edge isn't
rem     found anywhere on this machine. ---
set "EDGE_EXE="
if exist "%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe" set "EDGE_EXE=%ProgramFiles(x86)%\Microsoft\Edge\Application\msedge.exe"
if not defined EDGE_EXE if exist "%ProgramFiles%\Microsoft\Edge\Application\msedge.exe" set "EDGE_EXE=%ProgramFiles%\Microsoft\Edge\Application\msedge.exe"
if not defined EDGE_EXE if exist "%LocalAppData%\Microsoft\Edge\Application\msedge.exe" set "EDGE_EXE=%LocalAppData%\Microsoft\Edge\Application\msedge.exe"

rem --- resolve PHP executable ---
set "PHP_EXE="
if exist "%APP_DIR%\php_path.txt" set /p PHP_EXE=<"%APP_DIR%\php_path.txt"
if not defined PHP_EXE (
    for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHP_EXE set "PHP_EXE=%%P"
)
if not defined PHP_EXE (
    echo ERROR: PHP runtime not found. Re-run install.bat.
    pause
    exit /b 1
)

rem --- single-instance guard: prevent two servers from opening the same
rem     SQLite database at once (Part 10's explicit requirement) ---
if exist "%LOCK_FILE%" (
    set "OLD_PID="
    set /p OLD_PID=<"%LOCK_FILE%"
    if defined OLD_PID (
        tasklist /FI "PID eq !OLD_PID!" 2>nul | find "!OLD_PID!" >nul
        if not errorlevel 1 (
            set "OLD_PORT="
            if exist "%PORT_FILE%" set /p OLD_PORT=<"%PORT_FILE%"
            echo The application is already running.
            if defined OLD_PORT (
                echo Opening http://127.0.0.1:!OLD_PORT!/ ...
                call :OpenApp "http://127.0.0.1:!OLD_PORT!/"
            )
            exit /b 0
        ) else (
            del "%LOCK_FILE%" >nul 2>nul
        )
    )
)

rem --- free port detection: reuse the last port if it's still free,
rem     otherwise scan upward from it ---
set "LAST_PORT=8100"
if exist "%PORT_FILE%" set /p LAST_PORT=<"%PORT_FILE%"

rem NOTE: deliberately NOT "for /f ... in ('"%PHP_EXE%" "...path..." ...')".
rem cmd.exe's FOR /F re-parses its in('...') command through its own
rem hidden `cmd /c`, and when that string contains TWO SEPARATE quoted
rem segments (the php.exe path AND the script path, both potentially
rem containing spaces) that re-parse misfires with "The filename,
rem directory name, or volume label syntax is incorrect" - a real,
rem reproduced cmd.exe quirk, not a delayed-expansion issue. Redirecting
rem output to a temp file and reading it back with `set /p` sidesteps
rem FOR /F's re-parsing entirely and works regardless of spaces in either
rem path.
set "PORT_TMP=%TEMP%\rfms_port_%RANDOM%.tmp"
"%PHP_EXE%" "%APP_DIR%\find_free_port.php" %LAST_PORT% > "%PORT_TMP%"
set "PORT="
set /p PORT=<"%PORT_TMP%"
del "%PORT_TMP%" >nul 2>nul
if not defined PORT (
    echo ERROR: Could not find a free local port.
    pause
    exit /b 1
)
echo %PORT%> "%PORT_FILE%"

rem --- LAN access: read the Settings page's toggle (system_settings key
rem     network.lan_access_enabled) and bind 0.0.0.0 instead of
rem     127.0.0.1 when it's on. Same temp-file-redirect pattern as the
rem     free-port detection above, for the same cmd.exe FOR /F reason. ---
set "HOST_TMP=%TEMP%\rfms_host_%RANDOM%.tmp"
"%PHP_EXE%" "%APP_DIR%\app\backend\bin\network_setting.php" > "%HOST_TMP%"
set "BIND_HOST="
set /p BIND_HOST=<"%HOST_TMP%"
del "%HOST_TMP%" >nul 2>nul
rem Allowlist, not just "is it set": network_setting.php only ever prints
rem exactly "0.0.0.0" or "127.0.0.1" on success, but a PHP CLI error (e.g.
rem a missing file) also prints its message to STDOUT, not STDERR - so an
rem unexpected failure here must still fall back safely instead of being
rem handed straight to `php -S` as a bind address.
if not "%BIND_HOST%"=="0.0.0.0" set "BIND_HOST=127.0.0.1"

echo Starting the application on http://127.0.0.1:%PORT%/ ...
set "PID_TMP=%TEMP%\rfms_pid_%RANDOM%.tmp"
powershell -NoProfile -ExecutionPolicy Bypass -File "%APP_DIR%\start_server.ps1" ^
    -PhpExe "%PHP_EXE%" -Port %PORT% ^
    -FrontendDist "%APP_DIR%\app\frontend-dist" ^
    -RouterScript "%APP_DIR%\app\backend\public\production_router.php" ^
    -LockFile "%LOCK_FILE%" -LogFile "%LOG_FILE%" -BindHost "%BIND_HOST%" > "%PID_TMP%"
set "SERVER_PID="
set /p SERVER_PID=<"%PID_TMP%"
del "%PID_TMP%" >nul 2>nul

if not defined SERVER_PID (
    echo ERROR: The application failed to start. See %LOG_FILE% for details.
    pause
    exit /b 1
)

echo Running (process %SERVER_PID%). Opening your browser...
if "%BIND_HOST%"=="0.0.0.0" (
    echo.
    echo LAN access is ON. Other computers on this network can connect at:
    echo     http://THIS-COMPUTER-IP:%PORT%/
    echo Run "ipconfig" and look for this computer's IPv4 Address to find it.
    echo.
)
timeout /t 1 /nobreak >nul
call :OpenApp "http://127.0.0.1:%PORT%/"

endlocal
exit /b 0

:OpenApp
rem %1 = URL (already quoted by the caller). Launches Edge in app mode
rem     (no address bar, no tabs - a real app-like window) when Edge is
rem     present, otherwise falls back to the system default browser.
if defined EDGE_EXE (
    start "" "%EDGE_EXE%" --app=%1
) else (
    start "" %1
)
exit /b 0
