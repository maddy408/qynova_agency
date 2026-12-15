@echo off
setlocal enabledelayedexpansion
set "DATA_DIR=%LOCALAPPDATA%\RealEstateFinance\data"
set "LOCK_FILE=%DATA_DIR%\server.lock"
set "QUIET=%~1"

if not exist "%LOCK_FILE%" echo The application does not appear to be running.
if not exist "%LOCK_FILE%" goto :afterstop

set "PID="
set /p PID=<"%LOCK_FILE%"

if not defined PID echo No process recorded - removing stale lock file.
if not defined PID goto :removelock

tasklist /FI "PID eq %PID%" 2>nul | find "%PID%" >nul
set "RUNNING=%ERRORLEVEL%"

if not "%RUNNING%"=="0" echo The application was not actually running (stale lock file removed).
if "%RUNNING%"=="0" taskkill /PID %PID% /F >nul 2>nul
if "%RUNNING%"=="0" echo Application stopped.

:removelock
del "%LOCK_FILE%" >nul 2>nul

:afterstop
if /i not "%QUIET%"=="/quiet" pause
endlocal
