@echo off
setlocal enabledelayedexpansion
set "SRC_DIR=%~dp0"

echo ============================================================
echo  Real Estate and Finance Management - Installer
echo ============================================================
echo.

rem --- Step 4: Detect Windows architecture ---
if defined PROCESSOR_ARCHITEW6432 (
    set "ARCH=%PROCESSOR_ARCHITEW6432%"
) else (
    set "ARCH=%PROCESSOR_ARCHITECTURE%"
)
echo Detected architecture: %ARCH%

rem --- Step 5/6: locate a usable PHP runtime ---
set "PHP_EXE="
if exist "%SRC_DIR%runtime\php\php.exe" (
    set "PHP_EXE=%SRC_DIR%runtime\php\php.exe"
    echo Using the PHP runtime bundled with this installer.
) else (
    for /f "delims=" %%P in ('where php 2^>nul') do (
        if not defined PHP_EXE set "PHP_EXE=%%P"
    )
    if defined PHP_EXE echo Using system PHP found on PATH: !PHP_EXE!
)

if not defined PHP_EXE (
    echo.
    echo ERROR: No PHP runtime was found.
    echo   Either install PHP 8.2+ and add it to your PATH, or place a
    echo   portable PHP build at "%SRC_DIR%runtime\php\php.exe" next to
    echo   this installer and run it again. See README.txt for details.
    echo.
    pause
    exit /b 1
)

echo Checking prerequisites...
"%PHP_EXE%" "%SRC_DIR%check_prerequisites.php"
if errorlevel 1 (
    pause
    exit /b 1
)
echo.

rem --- Step 7: create the application installation directory ---
rem APP_ROOT is the single install root; the payload's own "app" subfolder
rem (backend + frontend-dist) becomes %APP_ROOT%\app, and start.bat/
rem stop.bat/uninstall.bat/helpers land directly in %APP_ROOT% alongside
rem it - the xcopy below preserves that layout exactly, since it copies
rem SRC_DIR's contents (including SRC_DIR's own "app" folder) straight
rem into APP_ROOT rather than into a second "app" folder.
set "APP_ROOT=%LOCALAPPDATA%\RealEstateFinance"
set "APP_DIR=%APP_ROOT%"
echo Installing application files to:
echo   %APP_DIR%
if not exist "%APP_DIR%" mkdir "%APP_DIR%"

rem Copies the whole installer payload (app\, start.bat, stop.bat,
rem uninstall.bat, the PowerShell helpers) so the installed copy is fully
rem self-contained once the pendrive is unplugged - nothing at runtime
rem depends on the USB drive still being present.
xcopy /E /I /Y /Q "%SRC_DIR%*" "%APP_DIR%\" >nul
if errorlevel 1 (
    echo ERROR: Could not copy application files to %APP_DIR%.
    pause
    exit /b 1
)

rem Remember which PHP to use for start.bat/stop.bat, so a later run
rem doesn't need to repeat the runtime/PATH detection above.
echo %PHP_EXE%> "%APP_DIR%\php_path.txt"

rem --- Step 8: create the local data directory (outside APP_DIR, see
rem     README - "store SQLite database outside the installation dir") ---
echo.
echo Preparing local data directory...
if not exist "%APP_ROOT%\data" mkdir "%APP_ROOT%\data"
if not exist "%APP_ROOT%\data\attachments" mkdir "%APP_ROOT%\data\attachments"
if not exist "%APP_ROOT%\backups" mkdir "%APP_ROOT%\backups"

rem --- Step 9/10: initialize SQLite + run migrations ---
echo Initializing the database...
"%PHP_EXE%" "%APP_DIR%\app\backend\bin\migrate.php"
if errorlevel 1 (
    echo ERROR: Database setup failed. See the message above.
    pause
    exit /b 1
)
echo.

rem --- Desktop shortcut ---
echo Creating a desktop shortcut...
powershell -NoProfile -ExecutionPolicy Bypass -File "%APP_DIR%\create_shortcut.ps1" ^
    -Target "%APP_DIR%\start.bat" ^
    -ShortcutPath "%USERPROFILE%\Desktop\Real Estate and Finance Management.lnk" ^
    -WorkingDirectory "%APP_DIR%"

rem --- Optional Windows startup configuration ---
echo.
set "AUTOSTART="
set /p AUTOSTART="Start the application automatically when Windows starts? (Y/N): "
if /i "%AUTOSTART%"=="Y" (
    powershell -NoProfile -ExecutionPolicy Bypass -File "%APP_DIR%\create_shortcut.ps1" ^
        -Target "%APP_DIR%\start.bat" ^
        -ShortcutPath "%APPDATA%\Microsoft\Windows\Start Menu\Programs\Startup\Real Estate and Finance Management.lnk" ^
        -WorkingDirectory "%APP_DIR%"
    echo Autostart enabled.
)

echo.
echo ============================================================
echo  Installation complete.
echo ============================================================
echo.
echo Next: activate your license and create the first Admin login
echo inside the application, which is about to open.
echo.

call "%APP_DIR%\start.bat"

endlocal
