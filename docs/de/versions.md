# Exponential-Versionen und was jede bekommt

    exp-install --version=6.0.7        # jede Version von 6.0.0 bis 6.0.14, oder dev-main (die 6.0.15-Linie)
    exp-install versions               # die angebotenen Versionen, mit Installationsweg und PHP-Bereich

Jede Version unten wird bei jeder Änderung des Installers in der CI installiert, zweimal: mit dem statischen PHP 8.5
des Installers (Debian 12 ohne eigenes PHP) und mit dem eigenen PHP 8.1 von Ubuntu 22.04. Jeder Lauf muss mit einer
Startseite enden, die 200 antwortet, und mit einer funktionierenden Administrator-Anmeldung.

## Kompatibilitätstabelle

| Version | Installationsweg | PHP (geprüft) | Datenbank | Webserver | Rezepte | Übersprungene Schritte |
|---|---|---|---|---|---|---|
| dev-main (6.0.15) | `exp:install` (die unbeaufsichtigte Installation des Kernels) | 8.1 - 8.6 | SQLite, MySQL/MariaDB, PostgreSQL | Exponential Velocity, sonst PHPs eigener Server | alle | keine |
| 6.0.10 - 6.0.14 | der Setup-Assistent, gesteuert durch eine erzeugte kickstart.ini | 8.1 - 8.6 | SQLite (geprüft), MySQL/MariaDB | PHPs eigener Server | quickstart, single (benutzerdefiniert) | Smarty (eingebaut ab 6.0.15) |
| 6.0.4 - 6.0.9 | der Setup-Assistent | 8.1 - 8.6 | SQLite (geprüft), MySQL/MariaDB | PHPs eigener Server | quickstart, single | Smarty |
| 6.0.1 - 6.0.3 | der Setup-Assistent | 8.1 - 8.6 | SQLite (geprüft), MySQL/MariaDB | PHPs eigener Server | quickstart, single | Smarty |
| 6.0.0 | der Setup-Assistent | 8.1 - 8.6 | MySQL/MariaDB (kein SQLite) | PHPs eigener Server | quickstart, single mit `--db=mysql`; die schlichte Site (6.0.0 kann die heutigen Demo-Klassen nicht importieren) | Smarty, Demo-Inhalte |

Die Cronjobs werden für jede Version eingerichtet: ein systemd-Timer, wenn der Installer als root auf einem Rechner
mit systemd läuft, die Crontab-Zeile des Kernels mit `exp:install` (dev-main), sonst wird die Zeile zum Selbsteintragen
ausgegeben (`*/5 * * * * cd <installation> && php runcronjobs.php -q`).

## Was der Installer für ältere Versionen tut

Die 6.0-Versionen haben kein `composer.lock`; jede löst die heutigen Bibliotheken auf. Damit jede sauber
installiert, bringt der Installer ihre `composer.json` vor dem Auflösen auf den aktuellen Stand und sagt, was er
geändert hat:

- **Composer läuft unter dem PHP der Site** (nie über einen Wrapper mit einem anderen PHP), damit die Bibliotheken
  zum PHP passen, das die Site ausführt.
- **Stillgelegte Paketnamen** (6.0.0): `se7enxweb/ezgmaplocation-ls-extension`, `ezmultiupload-ls` und
  `ezprestapiprovider-ls` werden unter ihren heutigen Namen mit derselben Versionsangabe verlangt.
- **Composer-Plugins**: Composer ab 2.2 führt kein Plugin aus, das das Projekt nicht erlaubt; die Plugins des
  Kernels, die Legacy-Erweiterungen installieren, werden erlaubt.
- **Keine Entwicklungswerkzeuge**: `require-dev` entfällt (seine festen Testwerkzeug-Versionen wie phpunit 10.0.0
  verweigert Composer wegen Sicherheitshinweisen, auch mit `--no-dev`).
- **Die Root-Version**: Composer erfährt, welche Version es installiert (ein Branch über seinen Branch-Alias), damit
  Pakete auflösen, die den Kernel selbst verlangen.
- **Site-Pakete**: 6.0.0 bis 6.0.9 nennen stillgelegte Paketserver. Der Installer verweist sie auf den heutigen
  Paketserver (`exponential.packages.exponential.earth`); 6.0.0 bis 6.0.3 nutzen dort den Ordner von 6.0.4, weil ihren
  eigenen Ordnern `ezwt_extension` fehlt.
- **Hinweise neuerer PHP-Versionen** (etwa dass `E_STRICT` seit PHP 8.4 veraltet ist, das ältere index.php-Dateien
  nennen) gehen in das Log des Servers, nie in die Seiten.
- **MySQL**: Der Setup-Assistent installiert in eine vorhandene Datenbank; der Installer legt sie vorher an (und
  vermerkt das, damit eine Deinstallation nur löscht, was er angelegt hat). Der Socket des lokalen Servers wird dort
  gefunden, wo die Distribution ihn ablegt.

## Geschwindigkeit

`dev-main` installiert aus einem vorgefertigten Bündel, wenn das Manifest des Kanals eines nennt (das Ergebnis von
`composer create-project`). Seit 0.0.0.17 gibt es ein Bündel je PHP-Band, denn Exponential verlangt
`se7enxweb/exponential-php-floor`, dessen Releases sich je PHP unterscheiden: eines aufgelöst für PHP 8.1 (für PHP 8.1
bis 8.3) und eines aufgelöst für PHP 8.4 (für PHP 8.4 und neuer). Der Installer lädt das Bündel, dessen Band das PHP
der Site enthält (sha256 geprüft wie immer); für ein PHP außerhalb aller Bänder sagt er das und baut mit Composer.
Andere Versionen lösen mit Composer auf; die CI misst 13 bis 40 Sekunden je Version auf einem CI-Runner.

Die eigenen PHP-Schritte des Installers (exp:install, Konsolenschritte, Cache-Leerungen) brauchen mehr Speicher als
die 128M eines PHP-CLI im Auslieferungszustand. Ist das PHP der Site niedriger als 1024M eingestellt, laufen sie mit
`-d memory_limit=1024M`, und die Ausgabe sagt das; die php.ini bleibt unverändert.

## Ältere Installationen aktualisieren

Aktualisierungen macht nicht der Installer selbst: `exp-install upgrade` ruft `xne plan` und `xne upgrade` (und
`xne rollback`) auf; xne aktualisiert jede 6.0.x-Installation und auch ältere eZ Publish 3.10, 4.x und 5.x auf
Exponential 6.0.15.

## Site-Pakete

Jedes Site-Paket des Setup-Assistenten lässt sich installieren: `exp-install packages --for=<Version>` listet sie mit
ihrer Zusammenfassung (`-v`: die Adresse des Vorschaubilds), gelesen aus dem Paketindex, den der Assistent selbst
nutzt (`<Paketserver>/6.0/<Version>/index.xml`, Pakete vom Typ `site`; eine Version ohne eigenen Ordner nimmt den
neuesten). Für 6.0.15 sind das die 7x-Pakete (sevenx_multisite, sevenx_multisite_clean, sevenx_multisite_react,
sevenx_site, sevenx_site_clean), cjw_multisite und die kernel-eigenen ezwebin_site, ezflow_site, ezdemo_site (jeweils
auch `_clean`, ohne Demo-Inhalte) und plain_site. Gewählt wird mit `--package=<Name>`, mit **Site package** im Menü
oder in der Paketfrage der benutzerdefinierten Installation. Ein Name, den der Index nicht kennt, wird mit der Liste
abgelehnt; offline (`EXP_INSTALL_OFFLINE=1` oder kein Index antwortet) geht der Name unverändert an den Assistenten.
EXP_INSTALL_PACKAGE_SERVER zeigt auf einen Spiegel des Paketservers.
