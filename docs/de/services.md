# Die Dienste einer Installation steuern

    exp-install start   [web|cron|all] [--path=<installation>] [--dry-run] [--json]
    exp-install stop    [web|cron|all] ...
    exp-install restart [web|cron|all] ...
    exp-install reload  [web|cron|all] ...
    exp-install status  [web|cron|all] ...

Diese Befehle steuern, was der Installer für eine Installation eingerichtet hat, und sonst nichts. Sie lesen den
Bericht der Installation (`var/exp-install/report.json`) und wissen daher genau, welche Dienste es gibt und wie
jeder auf Ihrer Plattform gesteuert wird. Sie raten nie.

Jeder Befehl zeigt den nativen Befehl, bevor er ihn ausführt. Das ist Absicht: Sie lernen, wie Ihre Plattform es
macht, und können denselben Befehl später selbst ausführen, ohne den Installer.

    $ exp-install restart web --path=/srv/exponential
    web $ cd '/srv/exponential' && '/usr/bin/php8.3' '/srv/exponential/bin/php/console' exp:velocity restart --engine=qbix

## Dienste

| Name | Was | Native Befehle |
|---|---|---|
| web | Exponential Velocity | `console exp:velocity start|stop|restart|status --engine=<engine>` |
| web | PHPs eigener Server (Entwicklung, und Exponential vor 6.0.15) | `nohup php -S 127.0.0.1:<port> index.php &`, `pkill -f`, `pgrep -af` |
| cron | der Cronjob-Timer (systemd, als root) | `systemctl start|stop|restart <unit>.timer`, `systemctl list-timers`, `journalctl -u <unit>.service` |
| cron | eine Crontab-Zeile (ohne systemd oder nicht als root) | `crontab -l` (Starten und Stoppen: Crontab bearbeiten) |

Weitere Stacks (Apache, nginx, OpenLiteSpeed, Caddy/FrankenPHP, IIS, PHP-FPM, Datenbanken, Caches, Queue-Worker)
erscheinen hier, sobald der Installer sie einrichtet; jeder zeigt seinen eigenen nativen Befehl.

## Hinweise

- `reload` nutzt das Neuladen des Dienstes, wo es eines gibt, sonst den Neustart.
- `status` ruft zusätzlich die Startseite ab und zeigt HTTP-Status und Zeit. Ein gestoppter Dienst ist eine
  Antwort, kein Fehler.
- `--dry-run` zeigt die nativen Befehle und führt nichts aus; `--json` gibt ein JSON-Objekt mit jedem Befehl und
  seinem Exit-Code aus.
- Ohne `--path` gilt der aktuelle Ordner, wenn er eine Installation ist, sonst `./exponential`.
