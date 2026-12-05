# Windows und IIS

Exponential unter Windows Server 2019, 2022 und 2025 (und Windows 10/11 zum Entwickeln), ausgeliefert von IIS mit
PHP über FastCGI. Drei Wege, alle enden im selben signierten Launcher.

**Eingabeaufforderung** (cmd.exe, Als Administrator ausführen):

    curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/installer.bat && %TEMP%\exp-installer.bat

Optionen stehen hinter dem zweiten Teil, genau wie bei install.ps1:

    %TEMP%\exp-installer.bat --plan
    %TEMP%\exp-installer.bat --yes --quickstart --path=C:\sites\exponential
    %TEMP%\exp-installer.bat --custom
    %TEMP%\exp-installer.bat --version=6.0.14
    %TEMP%\exp-installer.bat --uninstall --path=C:\sites\exponential

(`curl.exe` gehört ab Windows 10 1803 und Windows Server 2019 zu Windows. Bei einem Benutzernamen mit Leerzeichen
schreibt Windows `%TEMP%` ohne Leerzeichen; wo nicht, beide `%TEMP%\exp-installer.bat` in doppelte Anführungszeichen
setzen.)

**PowerShell** (Als Administrator ausführen):

    irm https://install.exponential.earth/expinstaller/script/ps1 | iex

Mit Optionen läuft das Skript als Skriptblock:

    & ([scriptblock]::Create((irm https://install.exponential.earth/expinstaller/script/ps1))) --plan
    & ([scriptblock]::Create((irm https://install.exponential.earth/expinstaller/script/ps1))) --yes --quickstart --path=C:\sites\exponential
    & ([scriptblock]::Create((irm https://install.exponential.earth/expinstaller/script/ps1))) --uninstall --path=C:\sites\exponential

**WSL** (Windows-Subsystem für Linux): in der Linux-Distribution ist es eine Linux-Installation wie jede andere, mit
demselben Einzeiler wie auf einem Linux-Server:

    curl -fsSL https://install.exponential.earth/installer.sh | sh

## Was installer.bat tut

Ein schlanker Starter ohne eigene Sicherheitslogik außer einer festgelegten Prüfsumme:

1. Prüft auf Windows 10 oder 11 oder Windows Server 2019 (Build 17763) und neuer (sonst Exit 2) und auf eine
   Eingabeaufforderung mit erhöhten Rechten. Fehlen sie, erklärt er, wie man die Eingabeaufforderung als
   Administrator öffnet, und endet mit Exit 5; mit vorangestelltem `set EXP_INSTALL_USER=1` läuft er ohne erhöhte
   Rechte für eine Entwicklungsinstallation, die PHPs eigener Server ausliefert.
2. Lädt install.ps1 von `/expinstaller/script/ps1` und vergleicht seine sha256 mit der, die **beim Bau des Release in
   installer.bat festgelegt** wurde. Direkt nach einem Release kann ein Cache noch das ältere install.ps1 liefern;
   dann nimmt er die versionierte Kopie des Release, `/dl/install-<Version>.ps1`. Passt keine, endet er mit Exit 3
   und führt nichts aus. installer.bat ist damit ein Glied der signierten Kette: installer.bat legt install.ps1 fest,
   install.ps1 prüft das signierte Manifest, das Manifest legt den Launcher fest.
3. Führt install.ps1 mit `powershell -NoProfile -ExecutionPolicy Bypass -File` aus, reicht jedes Argument durch
   (`--quickstart`, `--custom`, `--plan`, `--uninstall`, `--version=...`, `--path=...`) und gibt dessen Exit-Code an
   cmd zurück (`echo %ERRORLEVEL%`). Exit 6 heißt, install.ps1 ließ sich nicht laden.

`%TEMP%\exp-installer.bat --self-version` zeigt Version und festgelegte sha256, ohne etwas zu laden.
`EXP_INSTALL_BASE` zeigt auf einen Spiegel; install.ps1 muss dort trotzdem zur festgelegten Prüfsumme passen.
installer.bat ist ASCII mit CRLF-Zeilenenden und nimmt `powershell.exe` und `curl.exe` nur aus
`%SystemRoot%\System32`, nie eines, das zuerst im aktuellen Ordner oder im `PATH` liegt.

## Was install.ps1 tut

1. Prüft auf 64-Bit-Windows auf x64 (PHP für Windows gibt es nicht für ARM64) und auf die Microsoft Visual C++
   2015-2022 Laufzeit, die PHP für Windows braucht (fehlt sie, nennt das Skript den Download).
2. Lädt **PHP für Windows** (den NTS-x64-Build, den IIS über FastCGI ausführt) und prüft ihn gegen die sha256, die in
   install.ps1 selbst festgelegt ist; kein ungeprüftes Programm läuft je. Ziel ist
   `%ProgramData%\Exponential\installer\php\<Version>` (als Administrator; sonst `%LOCALAPPDATA%`) mit einer
   `php.ini` für Exponential: intl, xsl, sqlite3, pdo_sqlite, pdo_mysql, gd, mbstring, openssl, curl, zip, sodium.
   PHP für Windows bringt keine CA-Liste mit: `cacert.pem` daneben entsteht aus den vertrauenswürdigen Stammzertifikaten
   der Maschine (`Cert:\LocalMachine\Root`) und gilt als `curl.cainfo` und `openssl.cafile`.
3. Holt das signierte Manifest und prüft seine **minisign-Signatur mit PHPs sodium**, lädt dann `exp-install.phar` und
   prüft dessen sha256 aus dem signierten Manifest. Jeder Fehler beendet den Lauf mit Exit 3, bevor etwas installiert
   ist.
4. Übergibt an den Launcher, denselben wie unter Linux und macOS. `exp-install.cmd` in
   `%ProgramData%\Exponential\installer\bin` ruft ihn später wieder auf (`report`, `status`, `start`, `stop`,
   `uninstall`).

## Der Stack iis

Als Administrator wählt der Installer IIS (`--set=serve=iis`); ohne erhöhte Rechte liefert PHPs eigener Server eine
Entwicklungsinstallation aus. Was der Stack iis einrichtet, jeder Schritt im Journal mit dem Befehl, der ihn
zurücknimmt:

| Was | Wie | Zurückgenommen bei der Deinstallation |
|---|---|---|
| IIS mit CGI, statischen Inhalten, Standarddokument, Anforderungsfilterung, Protokollierung | `dism /online /enable-feature` für die Features, die aus waren | `dism /disable-feature` für genau diese |
| IIS URL Rewrite 2.1 | Microsofts MSI, per sha256 festgelegt (`windows.url_rewrite` im signierten Manifest), aufbewahrt in `%ProgramData%\Exponential\installer\downloads` | `msiexec /x`, danach geht das MSI |
| FastCGI | `php-cgi.exe` neben dem PHP des Installers als FastCGI-Anwendung (`PHP_FCGI_MAX_REQUESTS=10000`) | entfernt, wenn keine andere `exp...`-Site übrig ist |
| Anwendungspool | `exp<8 Hex>`, integrierte Pipeline, eigene Identität `IIS AppPool\exp<8 Hex>` | `appcmd delete apppool` |
| Site | `exp<8 Hex>`, an den Port der Site gebunden, physischer Pfad = die Installation | `appcmd delete site` |
| PHP-Handler | `*.php` über FastCgiModule, als erster Handler der Site, gesetzt in `applicationHost.config` (die web.config einer Site darf Handler standardmäßig nicht überschreiben) | geht mit der Site |
| web.config | die Regeln des Kernels (`doc/eng-us/examples/web-servers/web.config`, oder die Kopie des Installers für Versionen ohne sie) ohne den Handler-Block: URL Rewrite auf die Front-Controller, Anforderungsfilterung, Sicherheits-Header | mit der Installation entfernt |
| Rechte | `icacls`: die Pool-Identität liest die Site und ändert `var\`; IIS_IUSRS liest PHP | die Freigabe des PHP-Ordners wird entfernt |
| Cron | eine geplante Aufgabe `\Exponential\exp-cron-<8 Hex>` als SYSTEM alle 5 Minuten, sie startet `var\exp-install\cron.cmd` (`runcronjobs.php -q`, Ausgabe nach `var\log\cron.log`) | `schtasks /delete` |

PHP läuft als Identität des Pools (`fastcgi.impersonate = 0`, anonyme Anfragen nutzen die Pool-Identität); die Site
schreibt also nur, wo ihr Pool darf: in `var\`.

Native Befehle (auch in `exp-install report`):

    %windir%\System32\inetsrv\appcmd.exe list site exp<8 Hex>
    %windir%\System32\inetsrv\appcmd.exe stop site exp<8 Hex>
    %windir%\System32\inetsrv\appcmd.exe start site exp<8 Hex>
    %windir%\System32\inetsrv\appcmd.exe recycle apppool exp<8 Hex>
    schtasks /query /tn \Exponential\exp-cron-<8 Hex>

Logs: `%SystemDrive%\inetpub\logs\LogFiles\W3SVC<Site-ID>` (IIS), `<Installation>\var\log` (Exponential, Cron).

## Datenbank

SQLite braucht nichts. Für MySQL/MariaDB einen eigenen Server mitbringen und `--db=mysql` mit Host und
Benutzer übergeben; einen Datenbankserver installiert der Installer unter Windows noch nicht.

## Daten behalten

`exp-install uninstall --keep-data` funktioniert unter Windows ohne sh und tar: PHPs ZipArchive schreibt
`var\storage` (darin die SQLite-Datenbank) nach `<Installation>-data-<UTC-Zeit>.zip` neben die Installation, eine
MySQL/MariaDB-Datenbank wird vorher mit `mysqldump.exe --single-transaction --result-file=...` gesichert (der
MySQL-Client muss im `PATH` liegen). Gelingt die Sicherung nicht, entfernt die Deinstallation nichts weiter; die
Dienste sind dann nur angehalten. Der Plan zeigt die entsprechenden nativen Befehle.

## In CI belegt

windows-2022 und windows-2025, aus cmd.exe: genau der Einzeiler oben gegen eine Testkopie des Servers, ein
Quickstart über IIS (Startseite 200, eine statische Datei), der Exit-Code des Starters gleich dem von exp-install
selbst, dann `--uninstall` über denselben Einzeiler (Ordner, Site und Aufgabe weg); ein veraltetes install.ps1 auf
der Route (die versionierte Kopie wird genommen) und ein verändertes (mit Exit 3 abgelehnt, nichts ausgeführt).

windows-2022 und windows-2025, aus PowerShell: install.ps1 `--plan`, ein Quickstart über IIS (Startseite 200, eine statische Datei
direkt von IIS, `settings/site.ini` wird nicht ausgeliefert), Bericht, Status, die geplante Aufgabe, dann die
Deinstallation mit `--keep-data` (Site, Pool und Aufgabe weg, der Installationsordner entfernt, daneben das
Daten-Zip mit der SQLite-Datenbank).

## Noch nicht

Velocity läuft nicht unter Windows (es braucht pcntl und posix). Der Stack-Wechsel (`exp-install server switch`) und
das Failover gibt es nur unter Linux. Die kurzen Pfade `/installer.bat` und `/install.ps1` auf
install.exponential.earth warten auf eine Änderung am vhost; bis dahin sind die Adressen `/expinstaller/script/bat`
und `/expinstaller/script/ps1` (beide mit fünf Minuten Cache, damit ein neues Release alle sofort erreicht):

    curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/expinstaller/script/bat && %TEMP%\exp-installer.bat

Unter `/dl/` liegen nur versionierte Kopien (`dl/install-<Version>.ps1`, `dl/installer-<Version>.bat`), weil dort
alles ein Jahr lang als unveränderlich gecacht wird.
