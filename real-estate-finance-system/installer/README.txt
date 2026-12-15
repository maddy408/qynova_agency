REAL ESTATE & FINANCE MANAGEMENT SYSTEM
Pendrive / USB Installation Guide
========================================

WHAT'S ON THIS PENDRIVE
------------------------
  app\backend\          The PHP API (source, config, database migrations)
  app\frontend-dist\    The built React application
  app\router.php        (inside app\backend\public\) combines both into
                         one local web server for normal use
  install.bat           Installs the application onto this computer
  start.bat             Starts the application (also installed locally)
  stop.bat              Stops the application
  uninstall.bat         Removes the application
  check_prerequisites.php, create_shortcut.ps1, start_server.ps1,
  find_free_port.php    Helper scripts used by the .bat files above
  runtime\php\          (optional) a portable PHP runtime, see below

BEFORE YOU INSTALL
-------------------
This application needs PHP 8.2 or newer, with these extensions enabled:
pdo, pdo_sqlite, pdo_mysql, zip, mbstring, sodium, json, openssl.

install.bat looks for PHP in two places, in this order:
  1. A portable PHP build at  runtime\php\php.exe  next to this README
     (not included on this pendrive by default - see "Packaging a
     portable PHP runtime" below).
  2. PHP already installed on this computer and available on PATH.

If you already have PHP 8.2+ installed (for example via XAMPP), you do
not need to do anything extra - install.bat will find and use it.

INSTALLING
-----------
  1. Copy this entire folder from the pendrive onto the computer (or run
     it directly from the pendrive - either works).
  2. Open the folder.
  3. Double-click install.bat.
  4. The installer detects your system, checks prerequisites, copies the
     application to this computer (so it keeps working after the
     pendrive is removed), creates the local database, and creates a
     desktop shortcut.
  5. You'll be asked whether to start the application automatically when
     Windows starts - answer Y or N.
  6. The application opens automatically in your browser. The first
     screen lets you activate your license key; after that, you'll be
     asked to create the first Admin login for this installation.

Where things are installed:
  Application files:  %LOCALAPPDATA%\RealEstateFinance\app
  Business data:       %LOCALAPPDATA%\RealEstateFinance\data
  Backups:              %LOCALAPPDATA%\RealEstateFinance\backups

Business data is deliberately kept OUTSIDE the application folder, so
reinstalling or updating the application never touches it.

STARTING AND STOPPING
-----------------------
Use the desktop shortcut, or run start.bat / stop.bat directly from
  %LOCALAPPDATA%\RealEstateFinance\app
The application opens at a local address like http://127.0.0.1:8100/ -
the exact port is chosen automatically and may differ if 8100 is already
in use on this computer. Running start.bat again while the application
is already open simply re-opens your browser to it, rather than starting
a second copy - only one copy ever runs at a time, so the database is
never opened unsafely by two processes at once.

This local server is not reachable from other computers on your network
by default - it only listens on this computer (127.0.0.1).

UNINSTALLING
-------------
Run uninstall.bat from the installed application folder. It stops the
application, removes shortcuts and the application files, and then asks
whether to also delete your business data - answer N to keep your data
for a future reinstall, or Y to remove everything.

IMPORTANT: BACK UP YOUR DATA
------------------------------
A backup kept only on this same computer is not sufficient protection.
Use the application's own Backup & Restore screen regularly, and copy
the resulting .zip files to a USB drive or other external/offsite
storage - see that screen's own guidance for details.

PACKAGING A PORTABLE PHP RUNTIME (for whoever builds this installer)
------------------------------------------------------------------------
To make installation work on a computer with no PHP already installed,
download the official PHP 8.2+ "Non Thread Safe" Windows zip for the
target architecture from https://windows.php.net/download/, extract it,
and place its contents at:
    <this installer>\runtime\php\
so that <this installer>\runtime\php\php.exe exists. install.bat will
then use it automatically and no system PHP install is required on the
target machine. This step is intentionally not automated by
build_installer.ps1 - it is a one-time packaging decision (which PHP
build, which architecture) for whoever is preparing pendrives for
distribution, not something to fetch unattended during a build.

TROUBLESHOOTING
-----------------
"No PHP runtime was found" - install PHP 8.2+ and ensure it's on PATH,
   or add a portable PHP build as described above.
"Missing required PHP extensions" - the PHP build being used needs the
   extensions listed above enabled; a different PHP build or a change to
   php.ini may be needed.
The application doesn't open - check
   %LOCALAPPDATA%\RealEstateFinance\data\server.log for errors, and
   confirm no other program is already using the port shown in that
   folder's server.port file.
