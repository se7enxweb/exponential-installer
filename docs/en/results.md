# The results of an install

Every run of the installer ends with a results report. It is written to teach: after reading it you know what is
on your machine, where it is, how to reach it, and how to control it yourself, without the installer.

## What the report shows

| Section | What it tells you |
|---|---|
| What was installed | the Exponential version and site package, the install folder and the user that owns it, the PHP binary and its version (and whether it is the installer's static build), the database (SQLite file, or engine, database, host and user), the web engine and port, TLS |
| How to reach it | the site URL, the admin login URL, the login name, and the file that holds the generated password |
| Services | every service the installer set up (the web server, the cronjob timer or crontab line), each with the exact native commands that start, stop, restart and show it |
| Logs | the run's journal, the site's error and warning logs, the web server's log, `journalctl` for systemd units |
| Next steps | change the generated password, go public with a domain, control the services, see the report again, uninstall |

The generated administrator password is shown once on the screen at the end of the install. The report never holds
the password itself; it names the file that does (`var/log/initial-admin-password`, mode 0600). Log in, change the
password, then delete that file.

## Where it is saved

The report is saved inside the install, readable by its owner only (0600):

    <install>/var/exp-install/report.json    the report as data (for scripts and for the service commands)
    <install>/var/exp-install/report.txt     the same as text

## Seeing it again

    exp-install report --path=/srv/exponential           # the report as text
    exp-install report --path=/srv/exponential --json    # the report as JSON
    exp-install status --path=/srv/exponential           # the live state of every service and the front page

Inside the install folder `--path` can be left out.

## Example

    What was installed
      Exponential      6.0.14, site package sevenx_multisite
      Folder           /srv/exponential (owner www-data)
      PHP              8.3.6 /usr/bin/php8.3
      Database         SQLite, /srv/exponential/var/storage/sqlite3/exponential.db
      Web              qbix, port 8087, no TLS

    How to reach it
      Site             http://localhost:8087/site/
      Admin            http://localhost:8087/admin/user/login
      Login            admin
      Password in      /srv/exponential/var/log/initial-admin-password (0600; delete it after the first login)

    Services and how to control them (exp-install start|stop|restart|status <name> runs these)
      web              Exponential Velocity (qbix engine) on port 8087
        start    cd '/srv/exponential' && '/usr/bin/php8.3' '/srv/exponential/bin/php/console' exp:velocity start --engine=qbix
        stop     cd '/srv/exponential' && '/usr/bin/php8.3' '/srv/exponential/bin/php/console' exp:velocity stop --engine=qbix
        ...
      cron             Exponential cronjobs (systemd timer exp-cron-1a2b3c4d.timer)
        start    systemctl start exp-cron-1a2b3c4d.timer
        status   systemctl list-timers exp-cron-1a2b3c4d.timer --no-pager; systemctl status exp-cron-1a2b3c4d.service --no-pager

    Next steps
      1. Log in to the admin, change the generated password, then delete the password file.
      ...

With `--json` the install command's own result carries the same report under `result.report`.
