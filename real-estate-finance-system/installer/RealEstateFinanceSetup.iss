; Real Estate & Finance Management System - Windows installer (.exe)
;
; This is the same install as install.bat/start.bat/stop.bat (payload\),
; just driven by a real Inno Setup wizard instead of a batch script:
;   - Inno's own [Files]/[Icons]/uninstaller replace install.bat's xcopy,
;     create_shortcut.ps1, and uninstall.bat's file-removal half.
;   - start.bat/stop.bat/start_server.ps1/find_free_port.php are kept
;     AS-IS and reused unchanged - all their already-tested logic (PHP
;     path caching, single-instance guard, free-port detection, the LAN
;     access bind-host toggle) has nothing to do with how files got onto
;     this computer, so there was nothing to port there.
;   - migrate.php is reused unchanged too, just invoked from Pascal
;     Script instead of batch. check_prerequisites.php is NOT used here
;     anymore - this installer now bundles its own pre-tested portable
;     PHP runtime (payload\runtime\php\), so there is no system PHP to
;     validate. install.bat still uses check_prerequisites.php for its
;     own, separate manual-install path.
;
; Per-user install (no admin rights / UAC prompt needed), fixed to
; {localappdata}\RealEstateFinance - config.php's own defaults hardcode
; that exact path for the SQLite database/backups/attachments
; independent of where the app code lives, so the install directory is
; deliberately NOT user-choosable: picking a different one would only
; create a confusing mismatch between "where the app is" and "where its
; data actually ends up", for no real benefit.

#define MyAppName "Real Estate & Finance Management"
#define MyAppVersion "1.0.0"
#define MyAppPublisher "Real Estate & Finance Management"
#define MyAppExeName "start.bat"

[Setup]
AppId={{C9E6B8B2-6B9A-4C6E-9F0A-9B1A2C3D4E5F}
AppName={#MyAppName}
AppVersion={#MyAppVersion}
AppPublisher={#MyAppPublisher}
DefaultDirName={localappdata}\RealEstateFinance
DisableDirPage=yes
DefaultGroupName={#MyAppName}
DisableProgramGroupPage=yes
PrivilegesRequired=lowest
OutputDir=dist
OutputBaseFilename=RealEstateFinance-Setup
Compression=lzma2/max
SolidCompression=yes
WizardStyle=modern
UninstallDisplayName={#MyAppName}
ArchitecturesInstallIn64BitMode=x64compatible
InfoBeforeFile=payload\README.txt

[Languages]
Name: "english"; MessagesFile: "compiler:Default.isl"

[Tasks]
Name: "desktopicon"; Description: "Create a &desktop shortcut"; GroupDescription: "Additional icons:"
Name: "autostart"; Description: "Start the application automatically when Windows starts"; GroupDescription: "Startup:"; Flags: unchecked

[Files]
; A known-good, pre-tested portable PHP 8.2 runtime (with sodium,
; pdo_sqlite, pdo_mysql, zip, mbstring, openssl, json already enabled)
; ships INSIDE this installer now, so the target machine never needs its
; own PHP install - this is what actually fixes "Missing required PHP
; extensions" on a fresh computer, instead of just hoping a compatible
; system PHP happens to be on PATH.
Source: "payload\runtime\php\*"; DestDir: "{app}\runtime\php"; Flags: ignoreversion recursesubdirs createallsubdirs

Source: "payload\app\backend\*"; DestDir: "{app}\app\backend"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "payload\app\frontend-dist\*"; DestDir: "{app}\app\frontend-dist"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "payload\start.bat"; DestDir: "{app}"; Flags: ignoreversion
Source: "payload\stop.bat"; DestDir: "{app}"; Flags: ignoreversion
Source: "payload\start_server.ps1"; DestDir: "{app}"; Flags: ignoreversion
Source: "payload\find_free_port.php"; DestDir: "{app}"; Flags: ignoreversion
Source: "payload\README.txt"; DestDir: "{app}"; Flags: ignoreversion

[Icons]
Name: "{group}\{#MyAppName}"; Filename: "{app}\start.bat"; WorkingDir: "{app}"
Name: "{group}\Stop {#MyAppName}"; Filename: "{app}\stop.bat"; WorkingDir: "{app}"
Name: "{group}\Uninstall {#MyAppName}"; Filename: "{uninstallexe}"
Name: "{autodesktop}\{#MyAppName}"; Filename: "{app}\start.bat"; WorkingDir: "{app}"; Tasks: desktopicon
Name: "{userstartup}\{#MyAppName}"; Filename: "{app}\start.bat"; WorkingDir: "{app}"; Tasks: autostart

[Run]
Filename: "{app}\start.bat"; WorkingDir: "{app}"; Description: "Launch {#MyAppName} now"; Flags: postinstall skipifsilent nowait shellexec

[Code]
var
  PHPPath: String;

{ Runs Exe with Params through cmd.exe, capturing combined stdout+stderr
  into Output and returning the real exit code. The doubled outer quote
  pair around the whole "/C ..." argument is a deliberate, necessary
  cmd.exe quirk: when the command line contains two or more separately-
  quoted segments (a quoted exe path AND a quoted script path here),
  cmd's own argument re-parsing for `/C "..."` only behaves correctly if
  the ENTIRE thing is wrapped in one more redundant-looking pair of
  quotes - the same class of cmd.exe quoting gotcha already hit (and
  fixed the same way) in start.bat/install.bat elsewhere in this
  project. }
function RunCaptured(const Exe, Params: String; out Output: String): Integer;
var
  TempFile: String;
  Lines: TArrayOfString;
  ResultCode: Integer;
  i: Integer;
  FullCmd: String;
begin
  { A fixed name is fine - RunCaptured is only ever called synchronously,
    one call at a time, never concurrently with itself. }
  TempFile := ExpandConstant('{tmp}\cmd_out.log');
  FullCmd := '/C ""' + Exe + '" ' + Params + ' > "' + TempFile + '" 2>&1"';
  Exec(ExpandConstant('{cmd}'), FullCmd, '', SW_HIDE, ewWaitUntilTerminated, ResultCode);

  Output := '';
  if FileExists(TempFile) then
  begin
    if LoadStringsFromFile(TempFile, Lines) then
      for i := 0 to GetArrayLength(Lines) - 1 do
        Output := Output + Lines[i] + #13#10;
    DeleteFile(TempFile);
  end;

  Result := ResultCode;
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  AppDir, Output: String;
  ResultCode: Integer;
begin
  if CurStep = ssPostInstall then
  begin
    AppDir := ExpandConstant('{app}');

    { A pre-tested portable PHP 8.2 runtime ships inside [Files] now (see
      the [Files] comment above) - no system PHP search, no extension
      check, no failure path for either, since this exact copy was
      already verified to have every required extension before this
      installer was even compiled. }
    PHPPath := AppDir + '\runtime\php\php.exe';

    { Business data lives outside the files Inno tracks, exactly like
      install.bat's own layout - so neither an upgrade nor an uninstall
      touches it by accident. }
    ForceDirectories(AppDir + '\data\attachments');
    ForceDirectories(AppDir + '\backups');

    { start.bat/stop.bat read this to skip re-detecting PHP on every
      run - same file, same purpose as install.bat's version. }
    SaveStringToFile(AppDir + '\php_path.txt', PHPPath, False);

    ResultCode := RunCaptured(PHPPath, '"' + AppDir + '\app\backend\bin\migrate.php"', Output);
    if (ResultCode <> 0) and (not WizardSilent) then
      MsgBox('Database setup reported a problem:' + #13#10 + #13#10 + Output, mbCriticalError, MB_OK);
  end;
end;

procedure CurUninstallStepChanged(CurUninstallStep: TUninstallStep);
var
  AppDir: String;
  ResultCode: Integer;
begin
  AppDir := ExpandConstant('{app}');

  if CurUninstallStep = usUninstall then
  begin
    { Stop any running server before Inno removes the files it's using. }
    if FileExists(AppDir + '\stop.bat') then
      Exec(ExpandConstant('{cmd}'), '/C "' + AppDir + '\stop.bat" /quiet', AppDir, SW_HIDE, ewWaitUntilTerminated, ResultCode);
  end;

  if CurUninstallStep = usPostUninstall then
  begin
    { Inno only removes the files it installed - data\ and backups\ were
      never part of [Files], so they're still here regardless of
      timing. Ask before touching them, exactly like uninstall.bat's
      own two-step confirmation.
      A silent/scripted uninstall skips this prompt entirely rather
      than hanging on it (same WizardSilent-style gap as
      InitializeSetup, just the uninstall-context equivalent,
      UninstallSilent) - and the safe default when nobody's there to
      answer is to always KEEP the data, never silently delete it. }
    if (not UninstallSilent) and (DirExists(AppDir + '\data') or DirExists(AppDir + '\backups')) then
    begin
      if MsgBox('Keep your business data (customers, finance records, backups, settings)?' + #13#10 + #13#10 +
        'It is stored at:' + #13#10 + AppDir, mbConfirmation, MB_YESNO) = IDNO then
      begin
        if MsgBox('This permanently deletes all business data. Are you sure?', mbError, MB_YESNO) = IDYES then
        begin
          DelTree(AppDir + '\data', True, True, True);
          DelTree(AppDir + '\backups', True, True, True);
          RemoveDir(AppDir);
        end;
      end;
    end;
  end;
end;
