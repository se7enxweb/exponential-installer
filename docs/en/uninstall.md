# Uninstalling

    curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --uninstall --path=/srv/exponential
    exp-install uninstall --path=/srv/exponential [--dry-run] [--keep-data] [--keep-db] [--yes]

The uninstall removes exactly what the installer added, and nothing else. It reads the install's journals (every
run writes one; on a root install they are in `/var/log/exp-install/runs/`), finds what those runs created, and
undoes it newest first:

1. the services are stopped (the report's native stop commands);
2. the cronjob timer: `systemctl disable --now`, its unit files removed, `systemctl daemon-reload`;
3. crontab lines that name the install folder;
4. what Exponential Velocity created on its first start (its Debian-style tree such as `/etc/vc` and `/var/lib/vc`,
   and its certificate folder): exactly the paths that appeared then, files first, folders only when empty;
5. a database the installer created (MySQL/MariaDB), unless `--keep-db`;
6. files the installer changed are restored from the backups it made;
7. the install folder, last.

It never removes anything the journals do not say the installer created:

- An install folder that existed before the installer is released, not removed: its services are stopped and it stays.
- A folder is only removed when it carries the installer's marker (`var/exp-install/report.json` or
  `var/exp-install.done`), and never a system or home folder.
- A database that existed before is never dropped.

## Options

| Option | Does |
|---|---|
| `--dry-run` | prints the full plan, each item with its native command, and changes nothing |
| `--keep-data` | keeps `var/storage` (with the SQLite database) and a dump of a MySQL database as `<folder>-data-<time>.tar.gz` next to the install folder, before anything is removed |
| `--keep-db` | keeps the database the installer created |
| `--yes` | answers the confirmation with yes (without it, the uninstall asks once and removes nothing on "no") |
| `--keep-launcher` | with installer.sh: keeps the installer itself |

After the plan has run, a final report lists what was removed and what was kept, and why anything was left.

## The installer itself

`installer.sh --uninstall` also removes the installer once the install is gone: `~/.exp-install` (the launcher and
the static PHP), its settings (`~/.config/exp-install`) and its download cache. The journals stay as the record of what was done, in
`/var/log/exp-install/runs/` (root) or `~/.local/state/exp-install/runs/`. `--keep-launcher` keeps the installer.

## Example

    $ exp-install uninstall --path=/srv/exponential --dry-run
    Uninstall plan for /srv/exponential (only what the installer created):
       1. stop web: Exponential Velocity (qbix engine) on port 8087
          $ cd '/srv/exponential' && '/usr/bin/php8.3' '/srv/exponential/bin/php/console' exp:velocity stop --engine=qbix
       2. the systemd unit exp-cron-1a2b3c4d.timer
          $ systemctl disable --now exp-cron-1a2b3c4d.timer; rm -f /etc/systemd/system/exp-cron-1a2b3c4d.timer ...; systemctl daemon-reload
       3. the folder /srv/exponential and everything in it
          $ rm -rf /srv/exponential

## Tested

CI installs into a fresh container, uninstalls, and compares the installed packages and every file with the state
before the install: they must be equal (only the journals stay). A second round checks `--keep-data`.
