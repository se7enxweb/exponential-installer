# Exponential Installer

One command to install [Exponential](https://github.com/se7enxweb/exponential): install, log in, go live.

```sh
curl -fsSL https://install.exponential.earth/installer.sh | sh
```

> Not launched yet: install.exponential.earth goes live after the release is approved. Until then, build and run
> it from this repository (see "Development").

## Quickstart is the default

Without any answers you get a working site in about two minutes on a normal VPS:

- SQLite (or a local MySQL/MariaDB or PostgreSQL if one runs and you agree),
- the 7x multisite package with demo content, Smarty templates on,
- served by Exponential Velocity (or PHP's own server where Velocity cannot run),
- cronjobs (systemd timers where systemd runs, else the kernel's crontab),
- a strong administrator password, shown once and saved owner-only,
- the site URL and the admin login URL ready to click, both checked before the installer says PASS.

On a terminal you get five seconds to choose something else: **Quickstart / Site package / Custom install / Pick a
recipe / Plan only**. Without a terminal, or with `--yes`, quickstart runs. **Site package** is the quickstart with
any site package of the setup wizard, picked from the list with each package's summary; the custom install asks for
the package the same way. The list is read from the package index the wizard uses for that Exponential version
(`exp-install packages`, thumbnails with `-v`), so a new package is offered as soon as the index has it. Without a
terminal: `--package=<name>` (or `--set package=<name>`), checked against the same index.

```sh
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --custom
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --recipe=multisite
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --plan
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --domain=example.com
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --version=6.0.14
EXP_INSTALL_MODE=quickstart|custom|recipe:<name>|plan
```

## Windows

In Command Prompt (Run as administrator), or in an elevated PowerShell, or in WSL with the Linux line above:

```bat
curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/installer.bat && %TEMP%\exp-installer.bat
```

```powershell
irm https://install.exponential.earth/install.ps1 | iex
```

IIS with PHP over FastCGI as Administrator. installer.bat runs only the install.ps1 whose sha256 it pins, and passes
every option and the exit code through. Details: [docs/en/windows.md](docs/en/windows.md).

## Choosing the Exponential version

`--version=<v>` installs that Exponential: every release from `6.0.0` to `6.0.14`, and `dev-main` (the 6.0.15
line). The list comes from the server at run time (`exp-install versions`), so a new tag is offered the day it is
made. `dev-main` installs with the kernel's unattended install (`exp:install`); 6.0.0 to 6.0.14 install through
their own setup wizard with a generated `kickstart.ini`, served by PHP's own server (Velocity arrived with 6.0.15).
Every version is proven in CI on PHP 8.1 and 8.5 (front page and an administrator login). 6.0.0 has no SQLite: use
`--db=mysql` or `--db=pgsql`. The full table, with what each version skips: [docs/en/versions.md](docs/en/versions.md).

## After the install

Every install ends with a results report: what is where, how to reach it, the native commands that control each
service, the logs and the next steps. It is saved in the install and shown again with `exp-install report`.

```
exp-install report  [--path=<install>]               the results again (--json for scripts)
exp-install status  [web|cron|all]                   the live state, and the front page
exp-install start|stop|restart|reload [web|cron|all] prints the native command, then runs it
exp-install server switch <apache-fpm|nginx-fpm> --path=<install>   another web stack, no refused request
exp-install server failover enable <stack>|status|disable          a fallback stack and a health watcher
exp-install uninstall [--dry-run] [--keep-data] [--keep-db] [--yes]
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --uninstall
```

The uninstall removes exactly what the installer created (from its journals), in reverse order, and nothing else.
Details: [results](docs/en/results.md), [services](docs/en/services.md), [stacks and switching](docs/en/stacks.md), [uninstall](docs/en/uninstall.md),
[troubleshooting](docs/en/troubleshooting.md), [Windows and IIS](docs/en/windows.md), [updating exp-install](docs/en/updating.md); German: [docs/de](docs/de).

## Updating exp-install

exp-install never updates itself and never asks. At most once a day, after a command, it checks the channel's signed
manifest (about 3 s at most, silent offline or on any error, used only when its signature verifies) and, when a newer
launcher is out, prints one line on stderr:

```
exp-install 0.0.0.7 is available (this is 0.0.0.6): run exp-install self-update
```

`exp-install self-update` then replaces the phar (sha256 checked against the signed manifest) and lists the changelog
highlights of the versions in between. Off for one run with `--no-update-check`, for good with
`EXP_INSTALL_NO_UPDATE_CHECK=1`; never in CI (`CI=true`), with `--json`, `self-update` or `self-version`.
installer.sh and install.ps1 are always fetched fresh; a kept installer.bat says when a newer one is out.
Details: [docs/en/updating.md](docs/en/updating.md) ([deutsch](docs/de/updating.md)).

## How it works

1. `installer.sh` (POSIX sh: dash, busybox, bash, macOS sh) detects the OS, CPU, a usable PHP and the terminal.
2. It uses your PHP when it qualifies (8.1+ with the extensions Exponential needs), otherwise it downloads a
   [static-php-cli](https://github.com/crazywhalecc/static-php-cli) build whose sha256 is pinned in the script.
3. It fetches the channel's manifest and verifies its [minisign](https://jedisct1.github.io/minisign/) signature
   (with `minisign` when installed, else with PHP's sodium), then downloads `exp-install.phar` and checks its sha256
   from the signed manifest. Any failure stops with exit 3, before anything is installed.
4. `exp-install` (PHP) does everything else: plan, apply, journal, rollback, and the interface.

Release public key (also at `https://install.exponential.earth/minisign.pub` after the launch):

```
untrusted comment: minisign public key C5D5045D427C815F
RWRfgXxCXQTVxZnU/l+RJ8JTt4dqwH+xMFeYt/3Z5KeFDynqOmwCLwhz
```

## Commands

```
exp-install                          quickstart (the countdown menu on a terminal)
exp-install plan [recipe]            the steps on this host; nothing changes
exp-install apply [recipe]           run a recipe; every step checked first, applied only when needed
exp-install doctor                   is this host ready (read only)
exp-install recipe list|show|apply|validate
exp-install site add <host>          another site on its own host name
exp-install node add web|db|cache    prepare this machine as a cluster node
exp-install cluster join             make an installation a DFS cluster node
exp-install channel [stable|beta|main]
exp-install versions                 the Exponential versions --version=<v> accepts (6.0.0 ... 6.0.14, dev-main)
exp-install packages [--for=<v>]     the site packages of the setup wizard --package=<name> accepts
exp-install about | credits          what Exponential and the installer are; the people and projects behind them
exp-install history [--last|<n>]     past runs and their plain-text records (printed after every run)
exp-install report|status            the results of an install again; the live state of its services
exp-install start|stop|restart|reload [service]   the services of an install, printing each native command
exp-install uninstall                remove exactly what the installer added (--dry-run, --keep-data, --keep-db)
exp-install self-version             the installer's own version (also -V)
exp-install upgrade [site folder]    through xne: plan, verified backup, upgrade, automatic rollback
exp-install rollback [run-id]        what a run can undo; --xne rolls back an upgrade with xne
exp-install self-update              the newest phar of the channel, sha256 checked, with what is new
exp-install telemetry on|off|status|show
```

Every command takes `--plain` (one line per event: CI, screen readers), `--json` (one JSON object on stdout),
`--yes`, `--channel`, `--set name=value`, `--prompts` (linear questions instead of the full screen), `--ascii`,
`--theme=dark|light` and `--reduced-motion`. `NO_COLOR` turns colour off. `--no-update-check` skips the daily check
for a newer exp-install.

## Recipes

Small declarative YAML files ([schema](schema/recipe.schema.json)); they compose with `include`, and each step names
an action. Shipped: `quickstart`, `single`, `multisite`, `velocity`, `headless`, `appstore`, `newsletter`, `cluster`,
`cluster-join`, `node-web`, `node-db`, `node-cache`, `site-add`, `dev`, `upgrade`.

Third parties add recipes and actions as plugins: a folder in `~/.config/exp-install/plugins/<name>/` with
`exp-install-plugin.json` (`{"recipes": "recipes", "actions": ["Acme\\Relay\\Action"]}`); actions implement
`Exponential\Installer\Step\Action` and use their own vendor prefix (`acme.mail-relay`). A plugin cannot replace a
shipped recipe.

## Privacy

- The server counts downloads per day, version, channel, recipe, OS, CPU, PHP version and country. IPs are never
  stored: a daily-salted hash is kept for unique counts and abuse detection, and the salt is deleted after 30 days.
- Install results are sent only if you say yes (asked once, default No; off with `--yes` and in CI unless
  `EXP_INSTALL_TELEMETRY=1`). `exp-install telemetry show` prints exactly what would be sent: a random id, the
  recipe, step durations, success or failure with an error class, versions, OS and CPU. Never paths, host names or
  environment values. [Schema](schema/telemetry.schema.json).
- A failed signature or checksum check is always reported: installer version, mirror host and the hashes.

## Development

```sh
composer install
vendor/bin/phpunit                                   # unit tests and TUI snapshots (UPDATE_SNAPSHOTS=1 to accept)
php bin/exp-install plan --plain                     # the quickstart plan on this machine
sh tests/e2e/build-fixtures.sh http://127.0.0.1:8099 # a signed test double of the server in build/www
EXP_E2E_WWW=$PWD/build/www php -S 127.0.0.1:8099 tests/e2e/router.php &
sh tests/e2e/container.sh docker.io/library/debian:12 http://127.0.0.1:8099
```

## License

GPL-2.0-or-later. Dependencies: Symfony Console, Process and Yaml (MIT), Laravel Prompts (MIT), php-tui (MIT).
