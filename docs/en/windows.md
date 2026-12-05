# Windows and IIS

Exponential on Windows Server 2019, 2022 and 2025 (and Windows 10/11 for development), served by IIS with PHP over
FastCGI. Three ways in, all ending in the same signed launcher.

**Command Prompt** (cmd.exe, Run as administrator):

    curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/installer.bat && %TEMP%\exp-installer.bat

Options go after the second part, exactly as for install.ps1:

    %TEMP%\exp-installer.bat --plan
    %TEMP%\exp-installer.bat --yes --quickstart --path=C:\sites\exponential
    %TEMP%\exp-installer.bat --custom
    %TEMP%\exp-installer.bat --version=6.0.14
    %TEMP%\exp-installer.bat --uninstall --path=C:\sites\exponential

(`curl.exe` ships with Windows 10 1803 and Windows Server 2019 and later. Windows writes `%TEMP%` without spaces for
a user name with a space in it; where it does not, put both `%TEMP%\exp-installer.bat` in double quotes.)

**PowerShell** (Run as Administrator):

    irm https://install.exponential.earth/expinstaller/script/ps1 | iex

With options, run the script as a script block:

    & ([scriptblock]::Create((irm https://install.exponential.earth/expinstaller/script/ps1))) --plan
    & ([scriptblock]::Create((irm https://install.exponential.earth/expinstaller/script/ps1))) --yes --quickstart --path=C:\sites\exponential
    & ([scriptblock]::Create((irm https://install.exponential.earth/expinstaller/script/ps1))) --uninstall --path=C:\sites\exponential

**WSL** (Windows Subsystem for Linux): inside the Linux distribution it is a Linux install like any other, with
the same one-liner as on a Linux server:

    curl -fsSL https://install.exponential.earth/installer.sh | sh

## What installer.bat does

A thin launcher with no security logic of its own beyond one pin:

1. Checks for Windows 10 or 11, or Windows Server 2019 (build 17763) and later (exit 2 otherwise), and for an
   elevated prompt. Without one it explains how to open Command Prompt as administrator and stops with exit 5;
   `set EXP_INSTALL_USER=1` first runs it without elevation for a development install served by PHP's own server.
2. Downloads install.ps1 from `/expinstaller/script/ps1` and compares its sha256 with the one **pinned inside
   installer.bat when the release was built**. Right after a release a cache may still answer the older install.ps1;
   then it takes the release's own versioned copy `/dl/install-<version>.ps1`. When neither matches it stops with
   exit 3 and runs nothing. installer.bat is thereby a link in the signed chain: installer.bat pins install.ps1,
   install.ps1 checks the signed manifest, the manifest pins the launcher.
3. Runs install.ps1 with `powershell -NoProfile -ExecutionPolicy Bypass -File`, passing every argument through
   (`--quickstart`, `--custom`, `--plan`, `--uninstall`, `--version=...`, `--path=...`), and hands its exit code back
   to cmd (`echo %ERRORLEVEL%`). Exit 6 means install.ps1 could not be downloaded.

`%TEMP%\exp-installer.bat --self-version` prints its version and the pinned sha256 without downloading anything.
`EXP_INSTALL_BASE` points it at a mirror; install.ps1 there must still match the pin. installer.bat is ASCII with
CRLF line endings, and uses `powershell.exe` and `curl.exe` from `%SystemRoot%\System32` only, never one found first
in the current folder or on `PATH`.

## What install.ps1 does

1. Checks for 64-bit Windows on x64 (PHP for Windows has no ARM64 build) and for the Microsoft Visual C++
   2015-2022 runtime that PHP for Windows needs (it names the download when the runtime is missing).
2. Downloads **PHP for Windows** (the NTS x64 build, which IIS runs over FastCGI) and checks it against the sha256
   pinned in install.ps1 itself, so no unverified binary ever runs. It goes to
   `%ProgramData%\Exponential\installer\php\<version>` (as Administrator; `%LOCALAPPDATA%` otherwise) with a
   `php.ini` for Exponential: intl, xsl, sqlite3, pdo_sqlite, pdo_mysql, gd, mbstring, openssl, curl, zip, sodium.
   PHP for Windows has no CA bundle: `cacert.pem` beside it is written from the machine's own trusted roots
   (`Cert:\LocalMachine\Root`) and set as `curl.cainfo` and `openssl.cafile`.
3. Fetches the signed manifest and checks its **minisign signature with PHP's sodium**, then downloads
   `exp-install.phar` and checks its sha256 from the signed manifest. Any failure stops with exit 3 before anything
   is installed.
4. Hands over to the launcher, the same one as on Linux and macOS. `exp-install.cmd` in
   `%ProgramData%\Exponential\installer\bin` runs it again later (`report`, `status`, `start`, `stop`, `uninstall`).

## The iis stack

As Administrator the installer chooses IIS (`--set=serve=iis`); without elevation, PHP's own server serves a
development install. What the iis stack sets up, each step journaled with the command that undoes it:

| What | How | Undone by uninstall |
|---|---|---|
| IIS with CGI, static content, default document, request filtering, logging | `dism /online /enable-feature` for the features that were off | `dism /disable-feature` for exactly those |
| IIS URL Rewrite 2.1 | Microsoft's MSI, pinned by sha256 (`windows.url_rewrite` in the signed manifest), kept in `%ProgramData%\Exponential\installer\downloads` | `msiexec /x`, then the MSI goes |
| FastCGI | `php-cgi.exe` beside the installer's PHP, as a FastCGI application (`PHP_FCGI_MAX_REQUESTS=10000`) | removed when no other `exp...` site is left |
| Application pool | `exp<8 hex>`, integrated pipeline, its own identity `IIS AppPool\exp<8 hex>` | `appcmd delete apppool` |
| Site | `exp<8 hex>`, bound to the site's port, physical path = the installation | `appcmd delete site` |
| PHP handler | `*.php` through FastCgiModule, first in the site's handler list, set in `applicationHost.config` (a site's web.config may not override handlers by default) | goes with the site |
| web.config | the kernel's own rules (`doc/eng-us/examples/web-servers/web.config`, or the installer's copy for versions without it) without its handlers block: URL Rewrite to the front controllers, request filtering, security headers | removed with the installation |
| Rights | `icacls`: the pool's identity reads the site and modifies `var\`; IIS_IUSRS reads PHP | the PHP folder's grant is removed |
| Cron | a scheduled task `\Exponential\exp-cron-<8 hex>` as SYSTEM every 5 minutes, running `var\exp-install\cron.cmd` (`runcronjobs.php -q`, output to `var\log\cron.log`) | `schtasks /delete` |

PHP runs as the pool's identity (`fastcgi.impersonate = 0`, anonymous requests use the pool identity), so the site
writes only where its pool may: `var\`.

Native commands (also in `exp-install report`):

    %windir%\System32\inetsrv\appcmd.exe list site exp<8 hex>
    %windir%\System32\inetsrv\appcmd.exe stop site exp<8 hex>
    %windir%\System32\inetsrv\appcmd.exe start site exp<8 hex>
    %windir%\System32\inetsrv\appcmd.exe recycle apppool exp<8 hex>
    schtasks /query /tn \Exponential\exp-cron-<8 hex>

Logs: `%SystemDrive%\inetpub\logs\LogFiles\W3SVC<site id>` (IIS), `<install>\var\log` (Exponential, cron).

## Database

SQLite needs nothing. For MySQL/MariaDB bring your own server and pass `--db=mysql` with its host and
user; the installer does not install a database server on Windows yet.

## Keeping the data

`exp-install uninstall --keep-data` works on Windows without sh or tar: PHP's ZipArchive writes `var\storage`
(the SQLite database is inside it) to `<install>-data-<UTC time>.zip` next to the installation, and a MySQL/MariaDB
database is first dumped with `mysqldump.exe --single-transaction --result-file=...` (the MySQL client must be on
`PATH`). When the copy cannot be made, the uninstall removes nothing more; the services are only stopped. The plan
prints the equivalent native commands.

## Proven in CI

windows-2022 and windows-2025, from cmd.exe: the exact one-liner above against a test copy of the server, a
quickstart served by IIS (front page 200, a static file), the launcher's exit code equal to exp-install's own, then
`--uninstall` through the same one-liner (folder, site and task gone); a stale install.ps1 on the route (the
versioned copy is taken) and a changed one (refused with exit 3, nothing run).

windows-2022 and windows-2025, from PowerShell: install.ps1 `--plan`, a quickstart served by IIS (front page 200, a static file sent
by IIS itself, `settings/site.ini` not served), report, status, the scheduled task, then the uninstall with `--keep-data` (site,
pool and task gone, the install folder removed, the data zip next to it holding the SQLite database).

## Not yet

Velocity does not run on Windows (it needs pcntl and posix). Switching stacks (`exp-install server switch`) and
failover are Linux only. The short paths `/installer.bat` and `/install.ps1` on install.exponential.earth wait for a
vhost change; until then the addresses are `/expinstaller/script/bat` and `/expinstaller/script/ps1` (both sent with a
five-minute cache, so a new release reaches everyone at once):

    curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/expinstaller/script/bat && %TEMP%\exp-installer.bat

`/dl/` keeps only versioned copies (`dl/install-<version>.ps1`, `dl/installer-<version>.bat`, for a pinned install),
because everything there is cached as immutable for a year.
