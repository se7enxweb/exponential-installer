# Webserver-Stacks

Welcher Webserver eine Site ausliefert, und wie Sie einen anderen wählen.

    exp-install --set=serve=auto          # Standard: der Installer wählt (unten)
    exp-install --set=serve=qbix          # Exponential Velocity (ab 6.0.15)
    exp-install --set=serve=apache-fpm    # Apache httpd mit einem PHP-FPM-Pool der Site
    exp-install --set=serve=nginx-fpm     # nginx mit einem PHP-FPM-Pool der Site
    exp-install --set=serve=openlitespeed # OpenLiteSpeed mit einem PHP-FPM-Pool der Site
    exp-install --set=serve=caddy-frankenphp   # Caddy mit FrankenPHP: ein Programm, PHP eingebaut, kein PHP-FPM
    exp-install --set=serve=iis           # IIS mit PHP über FastCGI (Windows, docs/de/windows.md)
    exp-install --set=serve=php           # PHPs eigener Server: nur für die Entwicklung

## Wie der Installer wählt

1. **Ein vorhandener Webserver wird respektiert.** Antwortet Apache oder nginx bereits auf Port 80 oder 443, bleibt er
   vorne. Ab Exponential 6.0.15 läuft Velocity dahinter; ältere Versionen liefert dieser Server über PHP-FPM aus.
2. **Sonst in dieser Reihenfolge:** Exponential Velocity, dann Apache mit PHP-FPM, dann nginx mit PHP-FPM, dann PHPs
   eigener Server.
3. **PHPs eigener Server ist für die Entwicklung.** Er wird von selbst nur für einen Benutzer ohne root-Rechte oder auf
   einem Rechner ohne systemd (Container, Laptop) gewählt. Auf einem Produktionsrechner (root, systemd) läuft er nur,
   wenn er verlangt wird, und dann mit einer deutlichen Warnung: er bedient eine Anfrage nach der anderen und startet
   nicht neu.

Der Lauf sagt, was er gewählt hat und warum (`web stack: ...`), und der Ergebnisbericht nennt den Stack mit seinen
nativen Befehlen.

## Apache und nginx mit PHP-FPM

Was der Installer einrichtet und eine Deinstallation wieder entfernt:

| Teil | Wo | Hinweise |
|---|---|---|
| Der Webserver | das Paket der Distribution (apache2 / httpd / nginx) | nur wenn er fehlt; die dabei installierten Pakete werden vermerkt und bei der Deinstallation wieder entfernt. Ein neuer Webserver wird nicht installiert, wenn ein anderes Programm Port 80 oder 443 belegt. |
| PHP-FPM | `phpX.Y-fpm` der Distribution zum System-PHP, oder der PHP-FPM-Build zum statischen PHP des Installers (sha256 aus dem signierten Manifest) | ein Pool pro Site, läuft als Eigentümer des Installationsordners, auf eigenem Socket `/run/exp<id>-fpm.sock` |
| Der Master des Pools | eine systemd-Unit `exp<id>-fpm.service` (ohne systemd: ein einfacher Prozess) | `systemctl status exp<id>-fpm` |
| Der virtuelle Host | Debian/Ubuntu `/etc/apache2/sites-available/exp<id>.conf` (aktiviert), RHEL-Familie `/etc/httpd/conf.d/exp<id>.conf`, nginx `/etc/nginx/conf.d/exp<id>.conf`, Alpine `/etc/apache2/conf.d/` und `/etc/nginx/http.d/` | geprüft (`apache2ctl configtest`, `httpd -t`, `nginx -t`), bevor der Server neu lädt; bei einem Fehler wieder entfernt |

Die Regeln sind die des Kernels:

- **Apache** erhält die `.htaccess_root` der Installation im `<Directory>`-Abschnitt des virtuellen Hosts, mit
  `AllowOverride None`. Regeln in `<Directory>` wirken genau wie in `.htaccess`; so bekommt jede Exponential-Version
  ihre eigenen Regeln, ohne dass `.htaccess` bei jeder Anfrage gelesen wird.
- **nginx** erhält die Regel-für-Regel-Übersetzung von `.htaccess_root` aus dem Kernel; Front-Controller, die eine
  ältere Version nicht hat (`index_image.php`, `index_rest.php`), entfallen.

Eine Deinstallation stoppt nie einen Webserver, den andere Sites nutzen könnten: sie entfernt den virtuellen Host der
Site und lädt den Server neu. Nur wenn der Installer den Webserver selbst installiert hat, entfernt sie die Pakete
wieder.

## Caddy mit FrankenPHP

`--set=serve=caddy-frankenphp` liefert die Site mit FrankenPHP aus, Caddy mit eingebautem PHP, für jede
Exponential-Version (ab 6.0.0, auch die vor Velocity). Er wird nur gewählt, wenn er verlangt wird.

| Was | Wo |
|---|---|
| Das Programm | FrankenPHPs statischer Linux-Build, per sha256 im signierten Manifest festgelegt (`frankenphp`, derzeit 1.13.6), in `/usr/local/lib/exp-install/frankenphp/<version>/` als root, sonst `~/.exp-install/frankenphp/<version>/` |
| Die Konfiguration | `var/exp-install/Caddyfile`: die eigenen FrankenPHP-Regeln des Kernels (`doc/eng-us/examples/web-servers/frankenphp.Caddyfile.example`), nie `php_server` (er würde Einstellungen und die SQLite-Datenbank ausliefern); vor der Verwendung mit `frankenphp validate` geprüft |
| Caddys Zustand | `var/exp-install/caddy` (XDG-Daten und -Konfiguration), sein Admin-Endpunkt der Unix-Socket `var/exp-install/caddy-admin.sock`, damit sich Sites nie auf localhost:2019 treffen |
| Der Dienst | die systemd-Unit `exp<id>-caddy.service`, als Eigentümer des Ordners, darf einen niedrigen Port binden; ohne systemd ein einfacher Prozess |
| Logs | `var/log/caddy.log`, `var/log/caddy-access.log` (JSON) |

Die Deinstallation stoppt ihn und entfernt die Unit, das Programm und die Konfiguration.

## OpenLiteSpeed mit PHP-FPM

`--set=serve=openlitespeed` liefert die Site mit OpenLiteSpeed aus, für jede Exponential-Version, unter Debian und
Ubuntu. Es wird nur gewählt, wenn danach gefragt wird. In der RHEL-Familie brauchen LiteSpeeds Pakete zusätzlich die
Repositories Remi und EPEL (libgd.so.103), die der Installer nicht hinzufügt: ein dort von Hand installiertes
OpenLiteSpeed wird so verwendet, wie es ist. PHP läuft im eigenen PHP-FPM-Pool der Site, wie bei Apache und nginx (eine
FastCGI-Anwendung von OpenLiteSpeed auf dem Socket des Pools statt LSAPI), so läuft jeder Stack mit demselben PHP und
ein Wechsel zwischen ihnen teilt sich den Pool.

| Was | Wo |
|---|---|
| Die Pakete | `openlitespeed` aus LiteSpeeds eigenem Repository (`rpms.litespeedtech.com`), hinzugefügt mit seinem Signaturschlüssel, geprüft gegen eine im Installer festgelegte sha256: `/etc/apt/keyrings/exp-install-litespeed.gpg` mit `/etc/apt/sources.list.d/exp-install-litespeed.list` (signed-by). Seine Abhängigkeiten (LiteSpeeds `lsphp83`-Pakete) kommen mit; alles wird im Journal vermerkt und von der Deinstallation entfernt. |
| Die Serverkonfiguration | eine Zeile am Ende von `/usr/local/lsws/conf/httpd_config.conf`: `include /usr/local/lsws/conf/exp-install`. Die Deinstallation nimmt sie wieder heraus, wenn dort keine andere Site des Installers mehr liegt. |
| Die Site | `/usr/local/lsws/conf/exp-install/exp<id>.conf` (der virtuelle Host und ein Listener je Port) und `/usr/local/lsws/conf/vhosts/exp<id>/vhconf.conf`: die Übersetzung von `.htaccess_root` aus dem Kernel (`doc/eng-us/examples/web-servers/openlitespeed-vhost.conf`), ohne Frontcontroller, die eine ältere Version nicht hat |
| PHP-FPM | der Pool der Site auf `/run/exp<id>-fpm.sock`, sein Socket in der Gruppe von OpenLiteSpeed (`nobody`/`nogroup`) |
| Prüfen und Neuladen | `openlitespeed -t` vor jedem Neuladen; `systemctl reload lshttpd` (`lswsctrl restart`, ein sanfter Neustart) |
| Protokolle | `var/log/ols-error.log`, `var/log/ols-access.log` |

Die eigenen Voreinstellungen von OpenLiteSpeed bleiben, wie das Paket sie liefert: seine Beispielsite auf Port 8088 und
WebAdmin auf 7080. Das Paket legt einen Benutzer `lsadm` an, der nach der Deinstallation bleibt. Port 8088 ist auch der Standard von Velocity; ein Host mit beiden gibt einem davon einen anderen
Port. Speichern der Serverkonfiguration in WebAdmin kann `httpd_config.conf` neu schreiben: prüfen Sie danach, ob die
include-Zeile noch da ist.

## Die Plugin-Schnittstelle für Server-Stacks

Ein Stack ist eine Schritt-Aktion (siehe den Plugin-Abschnitt der README) mit dem Namen `stack.serve` oder einem
eigenen Namen mit Herstellerpräfix, und er folgt demselben Vertrag wie die eingebauten Stacks:

| Pflicht | Wie |
|---|---|
| check() | erledigt, wenn seine Konfiguration vorhanden ist und die Site antwortet |
| apply() | installiert, was fehlt, und vermerkt, was dazukam (`created`-Ereignisse: `packages`, `files`, `paths`), schreibt und prüft seine Konfiguration, startet oder lädt neu, wartet, bis die Site antwortet |
| Dienste | exportiert `services`: eine Liste von `{name, what, kind, shared, commands: {start, stop, restart, reload, status}, logs}`; der Bericht zeigt sie, `exp-install start|stop|...` führt sie aus, die Deinstallation stoppt, was nicht `shared` ist |
| niemals | eine Datei schreiben, die er nicht vermerkt, einen geteilten Server stoppen oder eine abgelehnte Konfiguration liegen lassen |

Die Journal-Ereignisse machen die Deinstallation genau: was ein Stack als angelegt vermerkt, wird rückwärts wieder
entfernt, und sonst nichts.

## Den Webserver wechseln

    exp-install server switch nginx-fpm --set=path=/srv/exponential
    exp-install server switch caddy-frankenphp --set=path=/srv/exponential
    exp-install server switch velocity --set=path=/srv/exponential                          # qbix, Exponential 6.0.15+
    exp-install server switch apache-fpm --set=path=/srv/exponential --set=allow_gap=1   # ohne nftables

`server switch` bringt eine Installation auf einen anderen Stack, ohne dass eine Anfrage abgewiesen wird, in jeder
Richtung zwischen Apache + PHP-FPM (`apache-fpm`), nginx + PHP-FPM (`nginx-fpm`), OpenLiteSpeed + PHP-FPM (`openlitespeed`), Caddy + FrankenPHP
(`caddy-frankenphp`) und Exponential Velocity (`velocity` oder `qbix`); von PHPs eigenem Server und den anderen
Engines von Velocity kann weggewechselt werden. Die Kurznamen `apache`, `nginx`, `ols` und `caddy` gehen ebenso. Eine Ausnahme: beim Wechsel *zu*
`openlitespeed` kann etwa eine Anfrage von einigen hundert in eine Zeitüberschreitung laufen, während OpenLiteSpeed
den Front-Port übernimmt. Er liest den
Bericht der Installation (welcher Stack sie ausliefert, auf welchem Port), dann:

1. **Nebenport.** Der neue Stack startet auf einem freien Port neben dem Frontport (Front + 10000): seine Pakete, wenn
   sie fehlen, der PHP-FPM-Pool der Site (zwischen Apache und nginx wird der laufende Pool geteilt; sein Socket gehört
   dem Benutzer des neuen Servers und bleibt bis zum Ende des Wechsels in der Gruppe des alten), sein virtueller Host.
   Dort wird er geprüft: die Startseite, die Anmeldeseite der Administration und
   `design/standard/stylesheets/core.css`, vom Webserver selbst ausgeliefert, jeweils mit 200. Caddy startet mit seiner
   festgelegten FrankenPHP-Binärdatei und einer Caddyfile auf dem Nebenport; Velocity startet mit dem Nebenport in
   `settings/override/velocity.ini.append.php` (der eigene Block des Installers, ersetzt, nie gestapelt). Am alten
   Stack ist noch nichts verändert; ein Fehler hier nimmt nur den neuen Stack wieder heraus.
2. **Übergabe.** Eine eigene nftables-Tabelle (`inet exp_switch_<id>`) leitet neue Verbindungen zum Frontport auf den
   Nebenport, nur für die eigenen Adressen des Hosts (`fib daddr type local`, nie ausgehende Verbindungen zu anderen
   Hosts). Der alte Stack gibt die Site frei: ein Apache oder nginx verliert den vhost der Site und lädt sanft neu (er
   wird nie gestoppt, solange er andere Sites ausliefern könnte; einen, den der Installer nur für diese Site gebracht
   hat, stoppt und deaktiviert er, wenn er den Port noch hält); Caddy stoppt und seine Unit wird deaktiviert; Velocity
   oder PHPs eigener Server stoppt. Apache, nginx und Caddy übernehmen dann zusätzlich den Frontport (kurz beide
   Ports, ein sanftes Neuladen), die Umleitungstabelle verschwindet, dann der Nebenport (der Nebenport-Listener von
   OpenLiteSpeed beim nächsten sanften Neustart: ein Neustart nur dafür setzte unter Last eine Anfrage zurück). Offene Verbindungen laufen zu
   Ende, wo sie sind.
   Velocity lauscht auf einem Port und zieht daher mit einem Neustart um: eine Brücke, die php-Engine von Velocity (PHPs eigener
   Server mit dem Router des Kernels) auf einem weiteren Nebenport, übernimmt die Umleitung, während Velocity auf dem Nebenport stoppt und auf
   dem Frontport startet; Velocity wird auf dem Frontport an der Umleitung vorbei gefragt, dann verschwindet die
   Umleitung und die Brücke stoppt. Nach einem Wechsel von Apache oder nginx zu Caddy oder Velocity wird der
   PHP-FPM-Pool der Site, den nichts mehr nutzt, gestoppt und deaktiviert (seine Unit bleibt bis zur Deinstallation).
3. **Zurück.** Ein Fehler nach Beginn der Übergabe stellt den alten Stack wieder her: seinen vhost und ein Neuladen,
   Caddy neu gestartet, oder seinen Startbefehl aus dem Bericht, und erst dann verschwindet die Umleitung; der neue
   Stack und eine Brücke stoppen.

Lauscht die Distributionskonfiguration des neuen Servers auf 80 oder 443 und hält der alte Server diesen Port (die
Standardsite von nginx unter Debian, `Listen 80` von Apache), wird dieser Listener herausgenommen, damit der neue
Server neben dem alten starten kann, mit Sicherung (oder dem Ziel des Links) im Journal vermerkt und von der
Deinstallation zurückgestellt.

Ohne nftables, oder nicht als root, lehnt der Wechsel ab, außer mit `--set=allow_gap=1`: dann stoppt der alte Stack
und der neue übernimmt den Port gleich danach, und die Lücke wird gemessen und angezeigt. Der Bericht wird
fortgeschrieben, nicht ersetzt (die Web-Dienste, die Engine und ein `history`-Eintrag für den Lauf); die
Deinstallation entfernt die vermerkten Teile beider Stacks.

Die CI beweist es bei jeder Änderung: Debian 12 von Apache zu nginx, von Apache zu Velocity, von Velocity zu Caddy
und von PHPs eigenem Server (Exponential 6.0.14) zu Apache; Rocky Linux 9 von nginx zu Apache, von nginx zu Velocity
und von Caddy (Exponential 6.0.14) zu nginx. Jeder Lauf steht unter einer Probe, die während des Wechsels alle 50 ms
die Startseite abfragt, ohne eine einzige fehlgeschlagene Anfrage, prüft danach die statische Datei und den Bericht
und wird dann deinstalliert bis zum Zustand davor; dazu Ubuntu 24.04 von OpenLiteSpeed (Exponential 6.0.14) zu
Apache. Ein Wechsel *zu* OpenLiteSpeed funktioniert, aber sein sanfter Neustart (etwa 3 s) kann unter der 50-ms-Probe
eine von einigen hundert Anfragen in eine Zeitüberschreitung laufen lassen; er ist daher noch nicht in der CI-Reihe
ohne Fehlschlag.

## Automatisches Failover

    exp-install server failover enable nginx-fpm --path=/srv/exponential
    exp-install server failover status --path=/srv/exponential
    exp-install server failover disable --path=/srv/exponential

Ein zweiter Stack liefert die Site als Ausweich auf einem Nebenport (Front + 20000) aus, so wie ein Wechsel seinen
neuen Stack startet. Ein Gesundheitswächter, ein systemd-Timer alle 10 s (`exp<id>-failover.timer`, er führt
`exp-install server failover check` aus), fragt den primären Stack auf dem Frontport und den Ausweich auf seinem Port:

| Wenn | Dann |
|---|---|
| der primäre Stack 3 Prüfungen nacheinander nicht besteht und der Ausweich antwortet | der Frontport wird auf den Ausweich umgeleitet (die nftables-Tabelle des Wechsels) |
| der primäre Stack 5 Prüfungen nacheinander besteht, während der Ausweich ausliefert | die Umleitung verschwindet, der primäre Stack hat den Frontport wieder |
| dazwischen schlägt eine Prüfung fehl | die Zählung beginnt neu (Hysterese: ein flatternder Stack schaltet die Site nicht hin und her) |
| die Umleitung ist verschwunden, während der primäre Stack ausfällt (ein Neustart, ein neu geladener Firewall) | sie wird wieder gesetzt |

Der Wächter fragt den primären Stack an der Umleitung vorbei: seine Probe geht von einem Quellport zwischen 61000 und
61099 aus, den die Tabelle durchlässt, so wird ein zurückgekehrter primärer Stack erkannt, während der Ausweich noch
ausliefert. Jeder Wechsel steht in `/var/log/exp-install/failover/<id>.jsonl`; `status` zeigt beide Stacks, welcher
ausliefert, und die letzten Wechsel. Ohne systemd (ein Container) wird der Wächter nicht geplant: führen Sie
`exp-install server failover check` aus Ihrem eigenen Planer aus. Die Deinstallation entfernt den Wächter, den vhost
des Ausweichs und die Umleitungstabelle.

Die CI beweist es unter Debian 12 und Rocky Linux 9: Apache wird gestoppt, drei Prüfungen bringen den Frontport zu
nginx, Apache startet wieder, fünf Prüfungen bringen ihn zurück, danach hinterlässt die Deinstallation den Host wie
zuvor.

## Als Nächstes

nginx vor OpenLiteSpeed, Apache hinter nginx, Velocity hinter Apache
oder nginx mit Domain und TLS, der Wechsel mit TLS, Caddy und Velocity als Failover-Stacks (siehe den Entwurf).
