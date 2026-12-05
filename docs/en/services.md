# Controlling the services of an install

    exp-install start   [web|cron|all] [--path=<install>] [--dry-run] [--json]
    exp-install stop    [web|cron|all] ...
    exp-install restart [web|cron|all] ...
    exp-install reload  [web|cron|all] ...
    exp-install status  [web|cron|all] ...

These commands control what the installer set up for an install, nothing else. They read the install's report
(`var/exp-install/report.json`), so they know exactly which services exist and how each one is controlled on your
platform. They never guess.

Every command prints the native command it runs before it runs it. That is on purpose: you learn how your platform
does it, and you can run the same command yourself later, without the installer.

    $ exp-install restart web --path=/srv/exponential
    web $ cd '/srv/exponential' && '/usr/bin/php8.3' '/srv/exponential/bin/php/console' exp:velocity restart --engine=qbix

## Services

| Name | What | Native commands |
|---|---|---|
| web | Exponential Velocity | `console exp:velocity start|stop|restart|status --engine=<engine>` |
| web | PHP's own server (development, and Exponential before 6.0.15) | `nohup php -S 127.0.0.1:<port> index.php &`, `pkill -f`, `pgrep -af` |
| cron | the cronjob timer (systemd hosts, as root) | `systemctl start|stop|restart <unit>.timer`, `systemctl list-timers`, `journalctl -u <unit>.service` |
| cron | a crontab line (no systemd, or not root) | `crontab -l` (start and stop: edit the crontab) |

Further stacks (Apache, nginx, OpenLiteSpeed, Caddy/FrankenPHP, IIS, PHP-FPM, databases, caches, queue workers)
appear here as the installer learns to set them up; each prints its own native command (`systemctl ...`,
`apachectl ...`, `nginx -s reload`, `lswsctrl ...`, `caddy reload`, `appcmd ...`).

## Notes

- `reload` uses the service's own reload where it has one, else its restart.
- `status` also fetches the front page and prints its HTTP status and time. A stopped service is an answer, not an
  error: `status` exits 0 unless the report cannot be read.
- `--dry-run` prints the native commands and runs nothing.
- `--json` prints one JSON object with every command and its exit code.
- Without `--path` the current folder is used when it is an install, else `./exponential`.
