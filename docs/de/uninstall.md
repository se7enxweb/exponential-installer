# Deinstallieren

    curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --uninstall --path=/srv/exponential
    exp-install uninstall --path=/srv/exponential [--dry-run] [--keep-data] [--keep-db] [--yes]

Die Deinstallation entfernt genau das, was der Installer hinzugefügt hat, und nichts sonst. Sie liest die Journale
der Installation (jeder Lauf schreibt eines; bei einer Installation als root in `/var/log/exp-install/runs/`),
findet, was diese Läufe angelegt haben, und macht es rückwärts rückgängig, das Neueste zuerst:

1. die Dienste werden gestoppt (die nativen Stopp-Befehle aus dem Bericht);
2. der Cronjob-Timer: `systemctl disable --now`, seine Unit-Dateien entfernt, `systemctl daemon-reload`;
3. Crontab-Zeilen, die den Installationsordner nennen;
4. was Exponential Velocity bei seinem ersten Start angelegt hat (seinen Baum im Debian-Stil wie `/etc/vc` und
   `/var/lib/vc` und seinen Zertifikatsordner): genau die Pfade, die dabei entstanden, erst Dateien, Ordner nur wenn leer;
5. eine Datenbank, die der Installer angelegt hat (MySQL/MariaDB), außer mit `--keep-db`;
6. Dateien, die der Installer geändert hat, werden aus seinen Sicherungen wiederhergestellt;
7. der Installationsordner, zuletzt.

Sie entfernt nie etwas, von dem die Journale nicht sagen, dass der Installer es angelegt hat:

- Ein Installationsordner, der schon vor dem Installer da war, wird freigegeben, nicht entfernt: seine Dienste werden
  gestoppt, er bleibt.
- Ein Ordner wird nur entfernt, wenn er die Markierung des Installers trägt (`var/exp-install/report.json` oder
  `var/exp-install.done`), und nie ein System- oder Home-Ordner.
- Eine Datenbank, die es vorher gab, wird nie gelöscht.

## Optionen

| Option | Wirkung |
|---|---|
| `--dry-run` | zeigt den ganzen Plan, jeden Punkt mit seinem nativen Befehl, und ändert nichts |
| `--keep-data` | sichert `var/storage` (mit der SQLite-Datenbank) und einen Dump einer MySQL-Datenbank als `<ordner>-data-<zeit>.tar.gz` neben dem Installationsordner, bevor etwas entfernt wird |
| `--keep-db` | behält die vom Installer angelegte Datenbank |
| `--yes` | beantwortet die Rückfrage mit Ja (ohne fragt die Deinstallation einmal und entfernt bei „Nein“ nichts) |
| `--keep-launcher` | mit installer.sh: behält den Installer selbst |

Am Ende listet ein Bericht, was entfernt und was behalten wurde, und warum etwas geblieben ist.

## Der Installer selbst

`installer.sh --uninstall` entfernt nach der Installation auch den Installer: `~/.exp-install` (Launcher und
statisches PHP), seine Einstellungen (`~/.config/exp-install`) und seinen Download-Cache. Die Journale bleiben als Nachweis, in `/var/log/exp-install/runs/`
(root) oder `~/.local/state/exp-install/runs/`. `--keep-launcher` behält den Installer.

## Getestet

Die CI installiert in einen frischen Container, deinstalliert und vergleicht die installierten Pakete und jede
Datei mit dem Zustand vor der Installation: sie müssen gleich sein (nur die Journale bleiben). Eine zweite Runde
prüft `--keep-data`.
