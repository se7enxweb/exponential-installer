# Das Ergebnis einer Installation

Jeder Lauf des Installers endet mit einem Ergebnisbericht. Er soll lehren: Danach wissen Sie, was auf Ihrem
Rechner liegt, wo es liegt, wie Sie es erreichen und wie Sie es selbst steuern, auch ohne den Installer.

## Was der Bericht zeigt

| Abschnitt | Inhalt |
|---|---|
| Was installiert wurde | Exponential-Version und Site-Paket, Installationsordner und sein Eigentümer, PHP-Programm und Version (und ob es der statische Build des Installers ist), die Datenbank (SQLite-Datei, oder Engine, Datenbank, Host und Benutzer), Web-Engine und Port, TLS |
| Wie Sie es erreichen | die URL der Site, die URL der Admin-Anmeldung, der Anmeldename und die Datei mit dem erzeugten Passwort |
| Dienste | jeder Dienst, den der Installer eingerichtet hat (Webserver, Cronjob-Timer oder Crontab-Zeile), jeweils mit den genauen nativen Befehlen zum Starten, Stoppen, Neustarten und Anzeigen |
| Logs | das Journal des Laufs, die Fehler- und Warnungslogs der Site, das Log des Webservers, `journalctl` für systemd-Units |
| Nächste Schritte | erzeugtes Passwort ändern, mit einer Domain öffentlich gehen, Dienste steuern, Bericht erneut ansehen, deinstallieren |

Das erzeugte Administrator-Passwort wird am Ende der Installation einmal auf dem Bildschirm gezeigt. Der Bericht
enthält das Passwort nie selbst, sondern nennt die Datei, die es enthält (`var/log/initial-admin-password`,
Modus 0600). Melden Sie sich an, ändern Sie das Passwort und löschen Sie dann diese Datei.

## Wo er gespeichert wird

Der Bericht liegt in der Installation, nur für den Eigentümer lesbar (0600):

    <installation>/var/exp-install/report.json    der Bericht als Daten (für Skripte und die Dienst-Befehle)
    <installation>/var/exp-install/report.txt     derselbe als Text

## Erneut ansehen

    exp-install report --path=/srv/exponential           # der Bericht als Text
    exp-install report --path=/srv/exponential --json    # der Bericht als JSON
    exp-install status --path=/srv/exponential           # der aktuelle Zustand jedes Dienstes und der Startseite

Im Installationsordner kann `--path` entfallen. Mit `--json` enthält das Ergebnis der Installation denselben
Bericht unter `result.report`.
