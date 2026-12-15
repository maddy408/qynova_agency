@echo off
setlocal enabledelayedexpansion

echo ============================================================
echo  Real Estate and Finance Management - Uninstall
echo ============================================================
echo.

rem APP_ROOT\app holds the backend+frontend payload; start.bat, stop.bat,
rem and the helper scripts live directly in APP_ROOT (see install.bat's
rem xcopy layout) - APP_ROOT\app is NOT where stop.bat lives.
set "APP_ROOT=%LOCALAPPDATA%\RealEstateFinance"

echo Stopping the application if it is running...
if exist "%APP_ROOT%\stop.bat" call "%APP_ROOT%\stop.bat" /quiet

echo Removing shortcuts...
del "%USERPROFILE%\Desktop\Real Estate and Finance Management.lnk" >nul 2>nul
del "%APPDATA%\Microsoft\Windows\Start Menu\Programs\Startup\Real Estate and Finance Management.lnk" >nul 2>nul

echo Removing application files...
if exist "%APP_ROOT%\app" rmdir /S /Q "%APP_ROOT%\app"
if exist "%APP_ROOT%\runtime" rmdir /S /Q "%APP_ROOT%\runtime"
del "%APP_ROOT%\start.bat" >nul 2>nul
del "%APP_ROOT%\stop.bat" >nul 2>nul
del "%APP_ROOT%\uninstall.bat" >nul 2>nul
del "%APP_ROOT%\install.bat" >nul 2>nul
del "%APP_ROOT%\check_prerequisites.php" >nul 2>nul
del "%APP_ROOT%\create_shortcut.ps1" >nul 2>nul
del "%APP_ROOT%\start_server.ps1" >nul 2>nul
del "%APP_ROOT%\find_free_port.php" >nul 2>nul
del "%APP_ROOT%\php_path.txt" >nul 2>nul
del "%APP_ROOT%\README.txt" >nul 2>nul

echo.
echo Your business data (customers, finance records, backups, settings)
echo is stored separately from the application files, at:
echo   %APP_ROOT%\data
echo   %APP_ROOT%\backups
echo.
set "KEEPDATA="
set /p KEEPDATA="Keep this data in case you reinstall later? (Y/N): "

if /i not "%KEEPDATA%"=="N" echo Data was kept at %APP_ROOT%.
if /i not "%KEEPDATA%"=="N" goto :uninstalldone

echo.
set "CONFIRM="
set /p CONFIRM="Are you sure? This permanently deletes all business data. (Y/N): "

if /i not "%CONFIRM%"=="Y" echo Data was kept.
if /i not "%CONFIRM%"=="Y" goto :uninstalldone

if exist "%APP_ROOT%\data" rmdir /S /Q "%APP_ROOT%\data"
if exist "%APP_ROOT%\backups" rmdir /S /Q "%APP_ROOT%\backups"
if exist "%APP_ROOT%" rmdir /S /Q "%APP_ROOT%"
echo All application data has been removed.

:uninstalldone
echo.
echo Uninstall complete.
pause
endlocal
