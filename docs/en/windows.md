# Windows and IIS

Exponential on Windows Server 2019, 2022 and 2025 (and Windows 10/11 for development), served by IIS with PHP over
FastCGI. In an elevated PowerShell (Run as Administrator):

    irm https://install.exponential.earth/expinstaller/script/ps1 | iex

With options, run the script as a script block:

    & ([scriptblock]::Create((irm https://install.exponential.earth/expinstaller/script/ps1))) --plan
    & ([scriptblock]::Create((irm https://install.exponential.earth/expinstaller/script/ps1))) --yes --quickstart --path=C:\sites\exponential
    & ([scriptblock]::Create((irm https://install.exponential.earth/expinstaller/script/ps1))) --uninstall --path=C:\sites\exponential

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

windows-2022 and windows-2025: install.ps1 `--plan`, a quickstart served by IIS (front page 200, a static file sent
by IIS itself, `settings/site.ini` not served), report, status, the scheduled task, then the uninstall with `--keep-data` (site,
pool and task gone, the install folder removed, the data zip next to it holding the SQLite database).

## Not yet

Velocity does not run on Windows (it needs pcntl and posix). Switching stacks (`exp-install server switch`) and
failover are Linux only. A shorter `/install.ps1` on install.exponential.earth waits for a vhost change; until then
the address is `/expinstaller/script/ps1` (sent with a five-minute cache, so a new release reaches everyone at
once). `/dl/` keeps only versioned copies (`dl/install-<version>.ps1`, for a pinned install), because everything
there is cached as immutable for a year.
