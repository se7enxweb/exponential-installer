# Webserver-Stacks

Welcher Webserver eine Site ausliefert, und wie Sie einen anderen wählen.

    exp-install --set=serve=auto          # Standard: der Installer wählt (unten)
    exp-install --set=serve=qbix          # Exponential Velocity (ab 6.0.15)
    exp-install --set=serve=apache-fpm    # Apache httpd mit einem PHP-FPM-Pool der Site
    exp-install --set=serve=nginx-fpm     # nginx mit einem PHP-FPM-Pool der Site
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

## Als Nächstes

OpenLiteSpeed (mit nginx davor), Caddy mit FrankenPHP, Apache hinter nginx, IIS unter Windows, Velocity hinter Apache
oder nginx mit Domain und TLS, und `exp-install server switch <stack>` ohne Ausfallzeit mit automatischem Failover
(siehe den Entwurf).
