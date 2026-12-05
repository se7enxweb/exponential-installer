@echo off
rem Windows end to end from cmd.exe (CI on windows-2022 and windows-2025, as Administrator):
rem   tests\e2e\windows-cmd.cmd http://127.0.0.1:8099
rem The exact cmd one-liner of the docs against the fixture server (build\www, made by tests/e2e/build-fixtures.sh
rem with that base): a quickstart served by IIS, front page 200, exit codes handed back to cmd, then the uninstall
rem through the same launcher. Then the launcher's own checks: a stale install.ps1 on the route falls back to the
rem versioned dl/ copy (and says a newer installer.bat is out, with the one-liner to get it), and an install.ps1
rem that is not the pinned one is refused with exit 3 before it runs.
setlocal EnableExtensions DisableDelayedExpansion
set "BASE=%~1"
if "%BASE%"=="" set "BASE=http://127.0.0.1:8099"
set "SITE=C:\exp\exponential"
set "PORT=8087"
set "EXP_INSTALL_TELEMETRY=0"
set "FAILS=0"
set "ROOT=%~dp0..\.."

rem the fixture servers live in this step (a process started in an earlier step does not outlive it)
set "EXP_E2E_WWW=%ROOT%\build\www"
powershell -NoProfile -Command "Start-Process -FilePath php -ArgumentList '-S','127.0.0.1:8099','tests/e2e/router.php' -WorkingDirectory '%ROOT%' -WindowStyle Hidden -RedirectStandardOutput '%ROOT%\build\server.log' -RedirectStandardError '%ROOT%\build\server.err'"
curl -fsS --retry 20 --retry-connrefused --retry-delay 1 -o nul %BASE%/minisign.pub || (echo FAIL: the fixture server does not answer & exit /b 1)

echo --- the one-liner, as typed at a prompt: install
cmd /d /c "curl -fsSLo %TEMP%\exp-installer.bat %BASE%/installer.bat && %TEMP%\exp-installer.bat --yes --quickstart --plain --path=%SITE% --port=%PORT%"
set "RC=%ERRORLEVEL%"
if "%RC%"=="0" (call :ok "the one-liner installs, exit 0 (got %RC%)") else (call :bad "the one-liner installs, exit 0 (got %RC%)")

echo --- answers
set "CODE="
for /f %%c in ('curl -s -o nul -w "%%{http_code}" http://localhost:%PORT%/') do set "CODE=%%c"
if "%CODE%"=="200" (call :ok "front page 200 (got %CODE%)") else (call :bad "front page 200 (got %CODE%)")
set "CODE="
for /f %%c in ('curl -s -o nul -w "%%{http_code}" http://localhost:%PORT%/design/standard/stylesheets/core.css') do set "CODE=%%c"
if "%CODE%"=="200" (call :ok "a static file is sent by IIS (got %CODE%)") else (call :bad "a static file is sent by IIS (got %CODE%)")
%SystemRoot%\System32\inetsrv\appcmd.exe list site | findstr /r /c:"SITE .exp[0-9a-f][0-9a-f]*" >nul
if "%ERRORLEVEL%"=="0" (call :ok "the IIS site exists") else (call :bad "the IIS site exists")

echo --- the launcher's own version, without a download
cmd /d /c "%TEMP%\exp-installer.bat --self-version" | findstr /b /c:"installer.bat " >nul
if "%ERRORLEVEL%"=="0" (call :ok "--self-version names installer.bat") else (call :bad "--self-version names installer.bat")

echo --- exit codes reach cmd: the same unknown option through the launcher and through exp-install itself
call "%ProgramData%\Exponential\installer\bin\exp-install.cmd" install --no-such-option --plain >nul 2>&1
set "DIRECT=%ERRORLEVEL%"
cmd /d /c "%TEMP%\exp-installer.bat --no-such-option --plain" > "%ROOT%\build\bat-via.log" 2>&1
set "VIA=%ERRORLEVEL%"
findstr /l /c:"a newer installer.bat is out" "%ROOT%\build\bat-via.log" >nul
if errorlevel 1 (call :ok "no newer-installer.bat notice while the route serves the pinned install.ps1") else (call :bad "no newer-installer.bat notice while the route serves the pinned install.ps1")
if "%VIA%"=="%DIRECT%" (call :ok "the launcher hands back exp-install's exit code (%VIA% and %DIRECT%)") else (call :bad "the launcher hands back exp-install's exit code (%VIA% and %DIRECT%)")
if "%DIRECT%"=="0" (call :bad "an unknown option is an error") else (call :ok "an unknown option is an error")

echo --- uninstall through the one-liner
cmd /d /c "curl -fsSLo %TEMP%\exp-installer.bat %BASE%/installer.bat && %TEMP%\exp-installer.bat --uninstall --yes --plain --path=%SITE%"
set "RC=%ERRORLEVEL%"
if "%RC%"=="0" (call :ok "the uninstall ends with exit 0 (got %RC%)") else (call :bad "the uninstall ends with exit 0 (got %RC%)")
if exist "%SITE%\" (set "GONE=no") else (set "GONE=yes")
if "%GONE%"=="yes" (call :ok "the install folder is gone") else (call :bad "the install folder is gone")
%SystemRoot%\System32\inetsrv\appcmd.exe list site | findstr /r /c:"SITE .exp[0-9a-f][0-9a-f]*" >nul
if errorlevel 1 (set "GONE=yes") else (set "GONE=no")
if "%GONE%"=="yes" (call :ok "the IIS site is gone") else (call :bad "the IIS site is gone")
schtasks.exe /query /fo csv /nh | findstr /c:"exp-cron-" >nul
if errorlevel 1 (set "GONE=yes") else (set "GONE=no")
if "%GONE%"=="yes" (call :ok "the scheduled task is gone") else (call :bad "the scheduled task is gone")

echo --- a stale install.ps1 on the route: the versioned dl/ copy is taken
set "ALT=%ROOT%\build\www-alt"
xcopy /e /i /q /y "%ROOT%\build\www" "%ALT%" >nul
echo # an older release>>"%ALT%\install.ps1"
set "EXP_E2E_WWW=%ALT%"
powershell -NoProfile -Command "Start-Process -FilePath php -ArgumentList '-S','127.0.0.1:8098','tests/e2e/router.php' -WorkingDirectory '%ROOT%' -WindowStyle Hidden -RedirectStandardOutput '%ROOT%\build\server-alt.log' -RedirectStandardError '%ROOT%\build\server-alt.err'"
curl -fsS --retry 20 --retry-connrefused --retry-delay 1 -o nul http://127.0.0.1:8098/minisign.pub
set "EXP_INSTALL_BASE=http://127.0.0.1:8098"
cmd /d /c "%TEMP%\exp-installer.bat -V" > "%ROOT%\build\bat-v.log" 2>&1
set "RC=%ERRORLEVEL%"
type "%ROOT%\build\bat-v.log"
if "%RC%"=="0" (call :ok "the dl/ copy matches and runs (exit %RC%)") else (call :bad "the dl/ copy matches and runs (exit %RC%)")
findstr /b /c:"install.ps1 " "%ROOT%\build\bat-v.log" >nul
if "%ERRORLEVEL%"=="0" (call :ok "install.ps1 ran") else (call :bad "install.ps1 ran")
findstr /l /c:"a newer installer.bat is out" "%ROOT%\build\bat-v.log" >nul
if "%ERRORLEVEL%"=="0" (call :ok "the fallback says a newer installer.bat is out") else (call :bad "the fallback says a newer installer.bat is out")
findstr /l /c:"exp-installer.bat http://127.0.0.1:8098/installer.bat && " "%ROOT%\build\bat-v.log" >nul
if "%ERRORLEVEL%"=="0" (call :ok "the notice gives the one-liner to fetch it") else (call :bad "the notice gives the one-liner to fetch it")

echo --- an install.ps1 that is not the pinned one: refused, exit 3, nothing run
for %%f in ("%ALT%\dl\install-*.ps1") do echo # changed>>"%%f"
cmd /d /c "%TEMP%\exp-installer.bat -V" > "%ROOT%\build\bat-bad.log" 2>&1
set "RC=%ERRORLEVEL%"
type "%ROOT%\build\bat-bad.log"
if "%RC%"=="3" (call :ok "a changed install.ps1 is refused with exit 3 (got %RC%)") else (call :bad "a changed install.ps1 is refused with exit 3 (got %RC%)")
findstr /b /c:"install.ps1 " "%ROOT%\build\bat-bad.log" >nul
if errorlevel 1 (set "RAN=no") else (set "RAN=yes")
if "%RAN%"=="no" (call :ok "the changed install.ps1 did not run") else (call :bad "the changed install.ps1 did not run")
set "EXP_INSTALL_BASE="

if not "%FAILS%"=="0" (echo FAIL: %FAILS% check^(s^) failed & exit /b 1)
echo PASS: Windows cmd: the one-liner, IIS front page, exit codes, uninstall, a stale route with its notice, a refused install.ps1
exit /b 0

:ok
echo ok: %~1
exit /b 0

:bad
echo FAIL: %~1
set /a FAILS+=1 >nul
exit /b 0
