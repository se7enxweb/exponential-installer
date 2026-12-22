# Exponential Installer

[![Latest release](https://img.shields.io/github/v/release/se7enxweb/exponential-installer)](https://github.com/se7enxweb/exponential-installer/releases/latest)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

**One line to a running Exponential site.** The Exponential Installer downloads, verifies, installs, configures and
serves [Exponential](https://github.com/se7enxweb/exponential), the open source PHP content management system, then
checks that the front page answers and that the administrator can log in before it reports success.

```sh
curl -fsSL https://install.exponential.earth/installer.sh | sh
```

> **Status: released and live.** The current version is **0.0.0.17**
> ([release notes](https://github.com/se7enxweb/exponential-installer/releases/latest),
> [changelog](CHANGELOG.md)). It is served from [install.exponential.earth](https://install.exponential.earth/), and
> every download it makes is checked against a [minisign](https://jedisct1.github.io/minisign/)-signed manifest.
> Linux (x86_64 and aarch64), macOS (Intel and Apple Silicon) and Windows (10/11, Server 2019 and later) are supported;
> PHP 8.1 to 8.6; SQLite, MySQL/MariaDB and PostgreSQL; Exponential 6.0.0 to 6.0.14 and dev-main (the 6.0.15 line).

## Contents

- [What it is](#what-it-is)
- [Quick start](#quick-start)
- [Verify the download yourself](#verify-the-download-yourself)
- [What the quickstart gives you](#what-the-quickstart-gives-you)
- [The start menu](#the-start-menu)
- [What it installs](#what-it-installs)
- [Examples](#examples)
- [Options](#options)
- [Commands](#commands)
- [Interrupted? Run it again](#interrupted-run-it-again)
- [After the install](#after-the-install)
- [Keeping exp-install current](#keeping-exp-install-current)
- [Security model](#security-model)
- [Privacy](#privacy)
- [Clusters](#clusters)
- [Recipes and plugins](#recipes-and-plugins)
- [How it is tested](#how-it-is-tested)
- [FAQ and troubleshooting](#faq-and-troubleshooting)
- [Exit codes](#exit-codes)
- [Development](#development)
- [Documentation and community](#documentation-and-community)
- [License](#license)

## What it is

The installer has two parts:

1. **A small bootstrap script**: `installer.sh` for Linux and macOS (plain POSIX sh: dash, busybox ash, bash and
   the macOS sh), `install.ps1` for PowerShell and `installer.bat` for the Windows command prompt. It finds a usable
   PHP (8.1 or later with the extensions Exponential needs) or downloads a pinned static PHP 8.5 build, verifies the
   signed manifest and hands over.
2. **`exp-install`**, a PHP command line tool (a phar) that does the real work: it plans the steps for your host,
   applies them one by one, records every change in a journal, can undo a run, and shows it all in a full-screen
   terminal interface, as linear questions, as plain lines for CI and screen readers, or as JSON.

Every step is checked before it runs and applied only when needed, so running the same command twice is safe, and a
run that stopped halfway continues where it left off.

## Quick start

### Linux and macOS

```sh
curl -fsSL https://install.exponential.earth/installer.sh | sh
```

Pass options after `sh -s --`:

```sh
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --custom
```

Run it as root on a server to get systemd services and timers; as a normal user it installs into your own folder and
serves the site on a local port. After the first run, `exp-install` lives in `~/.exp-install/bin/exp-install`; add
`~/.exp-install/bin` to your `PATH` to call it directly.

### Windows

From an elevated Command Prompt ("Run as administrator"):

```bat
curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/installer.bat && %TEMP%\exp-installer.bat
```

From an elevated PowerShell:

```powershell
irm https://install.exponential.earth/install.ps1 | iex
```

On Windows the site is served by IIS with PHP over FastCGI, with a scheduled task for the cronjobs. `installer.bat`
runs only the `install.ps1` whose sha256 it carries, passes every option through and returns its exit code.
In WSL, use the Linux line. Details: [docs/en/windows.md](docs/en/windows.md).

## Verify the download yourself

The bootstrap verifies everything it downloads after it starts (see [Security model](#security-model)). To check the
bootstrap script itself before you run it, take it from the
[latest GitHub release](https://github.com/se7enxweb/exponential-installer/releases/latest), where each release carries
`installer.sh`, `install.ps1`, `installer.bat`, the signed manifest and a signed `SHA256SUMS`:

```sh
base=https://github.com/se7enxweb/exponential-installer/releases/latest/download
curl -fsSLO "$base/installer.sh" -O "$base/SHA256SUMS" -O "$base/SHA256SUMS.minisig"
minisign -Vm SHA256SUMS -P RWRfgXxCXQTVxZnU/l+RJ8JTt4dqwH+xMFeYt/3Z5KeFDynqOmwCLwhz
sha256sum -c --ignore-missing SHA256SUMS      # macOS: shasum -a 256 -c --ignore-missing SHA256SUMS
sh installer.sh
```

The release `installer.sh` is byte for byte the one served at `https://install.exponential.earth/installer.sh`. The
release public key (also at [install.exponential.earth/minisign.pub](https://install.exponential.earth/minisign.pub)
and in [keys/minisign.pub](keys/minisign.pub)):

```
untrusted comment: minisign public key C5D5045D427C815F
RWRfgXxCXQTVxZnU/l+RJ8JTt4dqwH+xMFeYt/3Z5KeFDynqOmwCLwhz
```

## What the quickstart gives you

Without any answers, the quickstart installs a complete site and proves it works:

- **Exponential dev-main** (the 6.0.15 line), from a prebuilt bundle when the manifest lists one for the PHP that
  runs the site (one bundle for PHP 8.1 to 8.3, one for PHP 8.4 and later), else with Composer;
- **SQLite**, or a local MySQL/MariaDB or PostgreSQL if one runs and you choose it;
- the **7x multisite site package** (`sevenx_multisite`) with demo content, and Smarty templates switched on;
- served by **Exponential Velocity**, or Apache or nginx with PHP-FPM, or PHP's own server where nothing else can run
  (an Apache or nginx that already serves ports 80/443 stays in front);
- **cronjobs** as a systemd timer where systemd runs, otherwise the kernel's crontab line;
- a **strong administrator password**, shown once and kept in the owner-only file
  `var/log/initial-admin-password` (log in as `admin`, change it, then delete the file);
- the **site URL and the admin login URL**, both checked (front page 200, administrator login) before the run says
  PASS. Without `--domain` the site answers on `http://localhost:8087`, installed in `./exponential`.

CI holds every quickstart to 120 seconds in a fresh container.

## The start menu

On a terminal you get five seconds to choose something other than the quickstart:

| Choice | What it does |
|---|---|
| **Quickstart** | the default above |
| **Site package** | the quickstart with any site package of the setup wizard, picked from a list with each package's summary |
| **Custom install** | questions for the version, folder, title, database, site package and web server |
| **Pick a recipe** | any shipped or plugin recipe (multisite, Velocity, headless, newsletter, cluster nodes and more) |
| **Plan only** | shows the exact steps for this host and changes nothing |

Without a terminal, or with `--yes`, the quickstart runs. The menu also holds **About** and **Credits**. Every
screen shows its keys in the footer: Esc and Alt+Left go back one level (on menus also Backspace and Left), `q`
closes a page, Ctrl+C quits cleanly. Going back from a question of the custom install returns to the previous
question with your earlier answer.

## What it installs

### Exponential versions

`--version=<v>` installs any Exponential release from `6.0.0` to `6.0.14`, or `dev-main` (the 6.0.15 line, the
default). The list comes from the server at run time (`exp-install versions`), so a new tag is offered the day it is
published.

| Version | How it installs | PHP | Databases | Web server |
|---|---|---|---|---|
| dev-main (6.0.15) | the kernel's unattended install (`exp:install`) | 8.1 - 8.6 | SQLite, MySQL/MariaDB, PostgreSQL | Velocity, Apache, nginx, OpenLiteSpeed, Caddy + FrankenPHP, IIS |
| 6.0.1 - 6.0.14 | its own setup wizard, driven by a generated `kickstart.ini` | 8.1 - 8.6 | SQLite, MySQL/MariaDB | PHP's own server by default; Apache, nginx, OpenLiteSpeed, Caddy + FrankenPHP with `--set serve=` |
| 6.0.0 | its own setup wizard | 8.1 - 8.6 | MySQL/MariaDB (`--db=mysql`) | as above |

For the older releases the installer brings each `composer.json` up to date before it resolves (retired package
names, Composer plugin permissions, the current package server) and says what it changed. The full table:
[docs/en/versions.md](docs/en/versions.md).

### Site packages

Every site package of the setup wizard can be installed. The list is read from the package index the wizard itself
uses for the chosen version, so a new package is offered as soon as the index has it:

```sh
exp-install packages               # name and summary of each (-v adds the thumbnail address)
exp-install packages --for=6.0.14  # for another version
exp-install --package=sevenx_multisite_react
```

For 6.0.15 the index offers the 7x packages `sevenx_multisite` (the default), `sevenx_multisite_clean`,
`sevenx_multisite_react` (the multisite with a React front end), `sevenx_site` and `sevenx_site_clean`, plus
`cjw_multisite`, `ezwebin_site`, `ezflow_site`, `ezdemo_site` (each also as `_clean`, without demo content) and
`plain_site`. A name the index does not list is refused with the list.

### Web servers

Choose with `--set serve=<stack>`, or let the installer choose (`auto`): Velocity, then Apache, then nginx, then
PHP's own server.

| `serve=` | Stack |
|---|---|
| `qbix` | Exponential Velocity, the application server of Exponential 6.0.15 and later |
| `apache-fpm` | Apache httpd with a PHP-FPM pool per site |
| `nginx-fpm` | nginx with a PHP-FPM pool per site |
| `openlitespeed` | OpenLiteSpeed with PHP-FPM (Debian and Ubuntu) |
| `caddy-frankenphp` | Caddy with FrankenPHP: one pinned binary, no PHP-FPM |
| `iis` | IIS with PHP over FastCGI (Windows) |
| `php` | PHP's own server, for development |
| `none` | install only, serve nothing |

Virtual hosts use the kernel's own rewrite rules and are tested (`apache2ctl configtest`, `httpd -t`, `nginx -t`)
before a reload. A running install moves to another stack with `exp-install server switch`, without a refused
request. Details: [docs/en/stacks.md](docs/en/stacks.md).

### Databases

`--db=sqlite` (no server needed), `--db=mysql` (MySQL or MariaDB) or `--db=pgsql` (PostgreSQL). Credentials go in
with `--set db_user=...` and `--set db_password=...` or `EXP_INSTALL_DB_PASSWORD`. A database the installer creates
is recorded, so an uninstall drops that one and nothing else.

## Examples

```sh
# the plan for this host, nothing changes
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --plan

# a specific Exponential release on MySQL/MariaDB
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --version=6.0.14 --db=mysql --set db_user=root

# the React multisite, on its own folder and port
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --package=sevenx_multisite_react --path=/srv/site --port=8090

# a public domain, served by nginx with PHP-FPM
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --domain=example.com --set serve=nginx-fpm

# a recipe
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --recipe=multisite

# CI: no questions, one line per event, a JSON result
curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --yes --plain
exp-install --yes --json > result.json
```

## Options

### Install options

| Option | Meaning |
|---|---|
| `--quickstart` | quickstart, no menu (the default) |
| `--custom` | custom install: answer the questions |
| `--recipe=<name>` | run this recipe (`exp-install recipe list`) |
| `--plan` | show the steps, change nothing |
| `--version=<v>` | the Exponential version: `6.0.0` ... `6.0.14`, `dev-main` (`exp-install versions`) |
| `--package=<name>` | a site package of the setup wizard (`exp-install packages`) |
| `--path=<folder>` | install folder (quickstart: `./exponential`) |
| `--db=<engine>` | `sqlite`, `mysql` or `pgsql` |
| `--domain=<host>` | the public domain; the site URL becomes `https://<host>` |
| `--port=<n>` | port of the site (quickstart: `8087`) |
| `--title=<text>` | site title |

### Options of every command

| Option | Meaning |
|---|---|
| `--yes`, `-y` | answer every question with its default |
| `--plain` | one line per event, no colour or animation (CI, screen readers) |
| `--json` | one JSON object on stdout, progress on stderr |
| `--set name=value`, `-s` | a recipe parameter, repeatable (`serve`, `db_host`, `db_user`, `db_password`, `package` ...) |
| `--channel=<c>` | `stable`, `beta` or `main` |
| `--prompts` | linear questions instead of the full screen |
| `--ascii` | ASCII borders and glyphs |
| `--theme=dark\|light` | colour theme |
| `--reduced-motion` | no animation |
| `--no-update-check` | skip the daily check for a newer exp-install |

### Options of the bootstrap script

| Option | Meaning |
|---|---|
| `--uninstall` | remove an install (with `--keep-data`, `--keep-db`, `--dry-run`), then exp-install itself (`--keep-launcher` keeps it) |
| `--bootstrap` | install PHP and the verified exp-install only |
| `-V` | the script's own version |

### Environment variables

| Variable | Meaning |
|---|---|
| `EXP_INSTALL_MODE` | `quickstart`, `custom`, `recipe:<name>` or `plan` |
| `EXP_INSTALL_CHANNEL` | `stable` (default), `beta` or `main` |
| `EXP_INSTALL_PHP` | `auto` (default), `system` or `static` |
| `EXP_INSTALL_HOME` | where exp-install keeps itself (default `~/.exp-install`) |
| `EXP_INSTALL_PATH`, `EXP_INSTALL_DB`, `EXP_INSTALL_DOMAIN`, `EXP_INSTALL_PORT` | the quickstart's folder, database, domain and port |
| `EXP_INSTALL_DB_PASSWORD` | database password, kept out of the command line |
| `EXP_INSTALL_STEP_TIMEOUT` | seconds a step may run (default 1800) |
| `EXP_INSTALL_PACKAGE_SERVER` | a mirror of the package server |
| `EXP_INSTALL_OFFLINE=1` | no package index lookup; names go to the wizard as given |
| `EXP_INSTALL_NO_UPDATE_CHECK=1` | never check for a newer exp-install |
| `EXP_INSTALL_TELEMETRY` | `0` or `1`: anonymous install results off or on |
| `EXP_SETUP_TELEMETRY=0`, `DO_NOT_TRACK=1` | never send install results (win over everything else; the installed Exponential is told too) |
| `EXP_TELEMETRY_CHANNEL_INTERNAL=1` | our own test and demo runs: counted on a line of their own, never in the public figures; every request (installer.sh, install.ps1, installer.bat and the launcher) carries `X-Exp-Internal: 1`, so the downloads are left out too |
| `NO_COLOR` | no colour |

## Commands

```
exp-install                          quickstart (the countdown menu on a terminal)
exp-install plan [recipe]            the steps on this host; nothing changes
exp-install apply [recipe]           run a recipe (--dry-run checks every step, changes nothing)
exp-install doctor                   is this host ready: PHP, extensions, database, server, disk, memory (read only)
exp-install versions                 the Exponential versions --version accepts
exp-install packages [--for=<v>]     the site packages --package accepts
exp-install recipe list|show|apply|validate
exp-install report [--path=<dir>]    the results of an install again (--json)
exp-install status [web|cron|all]    the live state of its services and the front page
exp-install start|stop|restart|reload [web|cron|all]   prints the native command, then runs it
exp-install server switch <stack>    another web stack without a refused request
exp-install server failover enable <stack>|check|status|disable
exp-install site add <host>          another site on its own host name
exp-install node add web|db|cache    prepare this machine as a cluster node
exp-install cluster ...              a cluster driven from this machine over SSH
exp-install history [--last|<n>]     past runs and their plain-text records
exp-install rollback [run-id]        what a run can undo; --yes undoes it
exp-install upgrade [site folder]    upgrade a site through xne: plan, verified backup, upgrade, automatic rollback
exp-install uninstall                remove exactly what the installer added
exp-install channel [stable|beta|main]
exp-install self-update              the newest exp-install of the channel, sha256 checked
exp-install self-version             the installer's own version (also -V)
exp-install telemetry on|off|status|show
exp-install about | credits          what Exponential and the installer are; the people and projects behind them
```

## Interrupted? Run it again

A run is a journal of steps, and every step checks whether its work is already done:

- **Ctrl-C** stops at the next clean point (also in the full screen). The run ends with exit 130, nothing is undone,
  and the journal is kept.
- **Run the same command again** to continue. Finished steps are checked and skipped, and the run says at which step
  it continues and how many were done before it.
- **`exp-install rollback <run-id>`** lists what a run can undo; with `--yes` it undoes it, newest step first.
- A step that runs past `EXP_INSTALL_STEP_TIMEOUT` (1800 s by default) fails with its name and the journal path.

The installer never waits silently: the full screen shows the running step, its elapsed time and its latest output,
and plain output prints a progress line every 5 seconds.

## After the install

Every run, successful or not, ends with a plain-text record you can copy: installer version, host, Exponential
version, site package, database, folder, URLs, login name, the file with the password (never the password itself),
every step with its result and time, and the next steps. It is saved in the install's `var/log` and in the
installer's history (`exp-install history`).

A successful install also writes a **results report** that teaches the setup: what is where, how to reach it, the
native commands that control each service, the logs and the next steps. See it again with `exp-install report`.

```sh
exp-install status --path=/srv/site                  # services and the front page
exp-install restart web --path=/srv/site             # prints the native command, then runs it
exp-install server switch nginx-fpm --path=/srv/site
exp-install server failover enable nginx-fpm         # a fallback stack and a health watcher
exp-install uninstall --dry-run                      # what an uninstall would remove
exp-install uninstall --keep-data --yes              # remove, keeping var/storage and a database dump
```

The uninstall removes exactly what the installer created, from its journals, in reverse order, and nothing else.
To upgrade an existing site, `exp-install upgrade` runs xne (plan, verified backup, upgrade, automatic rollback),
which takes 6.0.x installs and older 3.10, 4.x and 5.x installs to Exponential 6.0.15.

Details: [results](docs/en/results.md), [services](docs/en/services.md), [stacks](docs/en/stacks.md),
[uninstall](docs/en/uninstall.md).

## Keeping exp-install current

exp-install never updates itself and never asks. At most once a day, after a command, it reads its channel's signed
manifest (about 3 seconds at most, silent offline or on any error, used only when the signature verifies). When a
newer version is out it prints one line on stderr:

```
exp-install <newer version> is available (this is <your version>): run exp-install self-update
```

`exp-install self-update` replaces the phar (sha256 checked against the signed manifest) and lists the changelog
highlights of every version in between.

- Off for one run: `--no-update-check`. Off for good: `EXP_INSTALL_NO_UPDATE_CHECK=1`.
- Never in CI (`CI=true`), with `--json`, `self-update` or `self-version`.
- `installer.sh` and `install.ps1` are always fetched fresh; a kept `installer.bat` says when a newer one is out.

Details: [docs/en/updating.md](docs/en/updating.md).

## Security model

- **Signed manifest.** Each channel has a manifest signed with the release key (minisign, Ed25519). The bootstrap
  verifies it with `minisign` when installed, else with PHP's sodium extension. The manifest expires after a week, so
  an old copy cannot be replayed forever.
- **Checksums for everything else.** The exp-install phar, the static PHP builds and the Exponential bundles are
  checked against the sha256 values in the signed manifest. The static PHP builds and PHP for Windows are also pinned
  by sha256 in the scripts themselves.
- **Fail closed.** Any signature or checksum mismatch stops with exit 3 before anything is installed.
- **Pinned chain on Windows.** `installer.bat` runs only the `install.ps1` whose sha256 is built into it.
- **Secrets stay out of logs.** The administrator password is shown once and kept in an owner-only (0600) file. It
  is never written to the journal, the report or the run record; database passwords can come from the environment.
- **No hidden changes.** Every change is journaled with the command that undoes it, which is what makes rollback and
  uninstall exact.
- **Clusters** pin SSH host keys before first use, use the cluster's own ed25519 key, and give each node only the
  secrets of its roles.

## Privacy

- install.exponential.earth counts downloads per day, version, channel, recipe, OS, CPU, PHP version and country.
  IP addresses are never stored: a daily-salted hash is kept for unique counts and abuse detection, and the salt is
  deleted after 30 days.
- Install results are sent only if you say yes (asked once, default No; off with `--yes` and in CI unless
  `EXP_INSTALL_TELEMETRY=1`; never with `EXP_SETUP_TELEMETRY=0` or `DO_NOT_TRACK=1`), to
  `https://install.exponential.earth/api/v1/telemetry`, the address every Exponential install path reports to; when
  the installer does not report, the Exponential it installs does not either. A run says so in one line when it
  starts. Each run is reported twice under one random `run_id` (new for every run), so it counts once even if one
  call is lost; each call has a few seconds and can never fail or hold up the install:
  - before the steps run: `{"kind":"run","schema":2,"run_id":"<random>","type":"install","channel":"installer","internal":false,"exponential":"6.0.15","via":"server","events":["start"],"php":"8.4","db":"sqlite"}`
    (`type` is `upgrade` with `upgrade_from` for the upgrade recipe);
  - after them, the same with `"events":["auto.Final","result.success"]` or `["result.failure"]`;
  - and the outcome as before: a random installer id, the recipe, step durations, success or failure with an error
    class, versions, OS and CPU.

  That is all: never paths, host names, user names, IP addresses or environment values. `exp-install telemetry show`
  prints exactly what would be sent. [Schema](schema/telemetry.schema.json).
- A failed signature or checksum check is always reported: installer version, mirror host and the hashes.

## Clusters

`exp-install cluster` drives a multi-server Exponential from one controller over SSH, with no agent on the nodes.
Roles are recipes (`web`, `db`, `cache`, `lb`, `storage` ...); the nodes talk over a WireGuard mesh or an existing
private network. It sets up MariaDB (single or primary/replica), Valkey for cache and sessions, an NFS share with the
kernel's DFS cluster for stored files, HAProxy in front, and Exponential across several web nodes. Each phase runs in
parallel, is verified, and is rolled back on failure.

```sh
exp-install cluster init prod
exp-install cluster node add web1 --host=203.0.113.11 --roles=web
exp-install cluster trust --all && exp-install cluster plan && exp-install cluster apply
```

Details: [docs/en/cluster.md](docs/en/cluster.md).

## Recipes and plugins

Recipes are small declarative YAML files ([schema](schema/recipe.schema.json)) that compose with `include`; each step
names an action. Shipped: `quickstart`, `single`, `multisite`, `velocity`, `headless`, `appstore`, `newsletter`,
`dev`, `site-add`, `upgrade`, `server-switch`, `server-failover`, `cluster`, `cluster-join`, `cluster-network`,
`node-web`, `node-db`, `node-db-mariadb`, `node-cache`, `node-lb` and `node-storage`.

Third parties add recipes and actions as plugins: a folder in `~/.config/exp-install/plugins/<name>/` with
`exp-install-plugin.json` (`{"recipes": "recipes", "actions": ["Acme\\Relay\\Action"]}`). Actions implement
`Exponential\Installer\Step\Action` and use their own vendor prefix (`acme.mail-relay`). A plugin cannot replace a
shipped recipe.

## How it is tested

Every push runs the [CI workflow](https://github.com/se7enxweb/exponential-installer/actions/workflows/ci.yml). An
install passes only when the front page answers 200 and the administrator login works.

| Area | What CI proves |
|---|---|
| Code | lint and unit tests (with TUI snapshots) on PHP 8.1, 8.2, 8.3, 8.4, 8.5 and 8.6; PHPStan level 5; coverage |
| Bootstrap | `installer.sh` under shellcheck, dash, busybox ash and `bash --posix`; minisign interoperability both ways |
| Quickstart | fresh Debian 12, Ubuntu 24.04, Rocky Linux 9, AlmaLinux 9 and Alpine 3.20 containers with the static PHP; a host with its own PHP; the bundle of PHP 8.1 to 8.3 on Ubuntu 22.04's PHP 8.1; the bundle of PHP 8.4 and later on the runner's own PHP 8.5 and 8.6 with a stock 128M memory_limit; macOS |
| Exponential versions | every release from 6.0.0 to 6.0.14 and dev-main, each on static PHP 8.5 and on system PHP 8.1 |
| Site packages | every site package of the wizard's index, by quickstart and by custom install |
| Web stacks | Apache, nginx, Caddy + FrankenPHP and OpenLiteSpeed on Debian, Ubuntu and Rocky Linux with 6.0.14 and dev-main |
| Server switch | eight switches (including to and from Velocity) under a probe every 50 ms, with no failed request |
| Failover | Apache to nginx and back on Debian and Rocky Linux |
| Windows | `install.ps1` and the `installer.bat` one-liner on Windows Server 2022 and 2025, IIS, install to uninstall |
| Lifecycle | report, status, uninstall back to the state before, `--keep-data`; the update notice; an interactive custom install at a pseudo-terminal |
| Clusters | four containers over SSH (WireGuard, MariaDB replication, Valkey, HAProxy); two web nodes with NFS + DFS and a forced failed phase rolled back |

## FAQ and troubleshooting

**Is the installer ready for real use?**
Yes. It is released, live at install.exponential.earth, and every release is tested by the CI matrix above. The
current version is on the [releases page](https://github.com/se7enxweb/exponential-installer/releases/latest).

**Do I need PHP installed first?**
No. If your PHP is 8.1 or later with the needed extensions, it is used. Otherwise the installer downloads a static
PHP 8.5 build (Linux x86_64/aarch64, macOS Intel/Apple Silicon), checked by sha256. Force either with
`EXP_INSTALL_PHP=system` or `EXP_INSTALL_PHP=static`.

**Do I need root?**
No. As a normal user it installs into your folder and serves on a local port. As root it adds systemd services,
timers, web server virtual hosts and PHP-FPM pools. On Windows, an elevated prompt is needed for IIS.

**Where is the administrator password?**
Shown once at the end of the first install, and kept in `<install>/var/log/initial-admin-password` (mode 0600). The
login name is `admin`. Change the password after the first login and delete the file.

**Where did it install, and how do I reach it?**
`exp-install report` shows the folder, the URLs, the database, the web server and the commands that control it.
`exp-install history --last` prints the last run's record again.

**It seems to hang.**
It does not wait silently: the full screen shows the running step and its output, and `--plain` prints a line every
5 seconds. Composer downloads and the setup wizard's package import of older versions can take a few minutes on a
slow machine. A step past its limit (1800 s) fails with its name.

**The run stopped or failed. Do I start over?**
No. Fix the cause the message names and run the same command again; finished steps are skipped. The journal is in
`/var/log/exp-install/runs/<run>.jsonl` (root) or `~/.local/state/exp-install/runs/<run>.jsonl`.

**What do the error classes mean?**
`composer.failed`: Composer could not resolve or download (check the network). `exponential.install`: the kernel's
install or the setup wizard stopped (the message names the step). `db.connect`: the database refused the connection
(`--set db_user=... --set db_password=...`). `serve.failed`: the web server did not start (`exp-install status`).
`step.timeout`: raise `EXP_INSTALL_STEP_TIMEOUT`. `user.abort`: Ctrl-C, run again to continue.

**Can I install Exponential 6.0.0?**
Yes, with MySQL or MariaDB: `--version=6.0.0 --db=mysql`. It installs the plain site.

**How do I install the React front end?**
`--package=sevenx_multisite_react`, or choose **Site package** in the menu.

**Will it take over my existing Apache or nginx?**
No. A web server that already answers on 80/443 stays in front; with 6.0.15 Velocity runs behind it. A new web
server is not installed while another program holds those ports.

**How do I use it in CI or provisioning scripts?**
`--yes --plain` for logs, `--json` for one machine-readable result, options or `EXP_INSTALL_*` variables for every
answer. The update check and telemetry are off when `CI=true`.

**How do I remove everything again?**
`exp-install uninstall` (try `--dry-run` first), or
`curl -fsSL https://install.exponential.earth/installer.sh | sh -s -- --uninstall`, which also removes exp-install
itself. `--keep-data` keeps `var/storage` and a database dump as an archive; `--keep-db` keeps the database.

**How do I update an existing Exponential site?**
`exp-install upgrade <site folder>` (with `--dry-run` to see the plan first). Upgrades run through xne with a
verified backup and an automatic rollback.

**The temporary folder was left behind.**
The bootstrap removes its temporary folder without an interactive `rm`; if something stays, it prints one line
naming the folder, which is safe to remove.

More: [docs/en/troubleshooting.md](docs/en/troubleshooting.md).

## Exit codes

| Code | Meaning |
|---|---|
| 0 | success |
| 1 | a step or a download failed (the message names it, and the journal for a step) |
| 2 | usage error, or this host cannot run it (unsupported OS or CPU, no curl or wget, no qualifying PHP when `EXP_INSTALL_PHP=system`) |
| 3 | refused: a signature or checksum did not verify, or the plan refused the request; nothing was installed |
| 130 | stopped with Ctrl-C; run again to continue |

## Development

```sh
composer install
vendor/bin/phpunit                                   # unit tests and TUI snapshots (UPDATE_SNAPSHOTS=1 to accept)
php bin/exp-install plan --plain                     # the quickstart plan on this machine
sh tests/e2e/build-fixtures.sh http://127.0.0.1:8099 # a signed test double of the server in build/www
EXP_E2E_WWW=$PWD/build/www php -S 127.0.0.1:8099 tests/e2e/router.php &
sh tests/e2e/container.sh docker.io/library/debian:12 http://127.0.0.1:8099
```

Issues and pull requests are welcome at
[github.com/se7enxweb/exponential-installer](https://github.com/se7enxweb/exponential-installer/issues).

## Documentation and community

- Installer docs in this repository: [English](docs/en) and [German](docs/de): [about](docs/en/about.md),
  [versions](docs/en/versions.md), [stacks](docs/en/stacks.md), [services](docs/en/services.md),
  [results](docs/en/results.md), [uninstall](docs/en/uninstall.md), [updating](docs/en/updating.md),
  [Windows](docs/en/windows.md), [clusters](docs/en/cluster.md), [troubleshooting](docs/en/troubleshooting.md).
- Exponential documentation: [doc.exponential.earth](https://doc.exponential.earth/)
- Exponential itself: [github.com/se7enxweb/exponential](https://github.com/se7enxweb/exponential) and
  [Packagist](https://packagist.org/packages/se7enxweb/exponential)
- Project site: [exponential.earth](https://exponential.earth/)
- Community and support: the Exponential Telegram group, [t.me/exponentialcms](https://t.me/exponentialcms), is the
  main place to ask questions and meet the team.

## License

GPL-2.0-or-later ([LICENSE](LICENSE)). Dependencies: Symfony Console, Process and Yaml (MIT), Laravel Prompts (MIT),
php-tui (MIT). Static PHP builds come from [static-php-cli](https://github.com/crazywhalecc/static-php-cli).
