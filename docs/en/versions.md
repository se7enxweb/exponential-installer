# Exponential versions and what each one gets

    exp-install --version=6.0.7        # any release from 6.0.0 to 6.0.14, or dev-main (the 6.0.15 line)
    exp-install versions               # the list on offer, with how each installs and its PHP range

Every version below is installed in CI on every change of the installer, twice: with the installer's static PHP 8.5
(Debian 12, no PHP of its own) and with Ubuntu 22.04's own PHP 8.1. Each run must end with the front page answering
200 and an administrator login that works.

## Compatibility table

| Version | How it installs | PHP (proven) | Database | Web server | Recipes | Skipped steps |
|---|---|---|---|---|---|---|
| dev-main (6.0.15) | `exp:install` (the kernel's unattended install) | 8.1 - 8.6 | SQLite, MySQL/MariaDB, PostgreSQL | Exponential Velocity, else PHP's own server | all | none |
| 6.0.10 - 6.0.14 | the setup wizard, driven by a generated kickstart.ini | 8.1 - 8.6 | SQLite (tested), MySQL/MariaDB | PHP's own server | quickstart, single (custom) | Smarty (built in from 6.0.15) |
| 6.0.4 - 6.0.9 | the setup wizard | 8.1 - 8.6 | SQLite (tested), MySQL/MariaDB | PHP's own server | quickstart, single (custom) | Smarty |
| 6.0.1 - 6.0.3 | the setup wizard | 8.1 - 8.6 | SQLite (tested), MySQL/MariaDB | PHP's own server | quickstart, single (custom) | Smarty |
| 6.0.0 | the setup wizard | 8.1 - 8.6 | MySQL/MariaDB (no SQLite) | PHP's own server | quickstart, single (custom) with `--db=mysql`; the plain site (6.0.0 cannot import today's demo site classes) | Smarty, demo content |

The cronjobs are set up for every version: a systemd timer when the installer runs as root on a systemd host, the
kernel's crontab line with `exp:install` (dev-main), else the line to add yourself is printed
(`*/5 * * * * cd <install> && php runcronjobs.php -q`).

## What the installer does for older versions

The 6.0 releases carry no `composer.lock`, so each resolves today's libraries. To make every one of them install
cleanly, the installer brings its `composer.json` up to date before anything resolves, and says what it changed:

- **Composer runs under the PHP of the site** (never through a wrapper that brings another PHP), so the libraries
  fit the PHP that runs the site.
- **Retired package names** (6.0.0): `se7enxweb/ezgmaplocation-ls-extension`, `ezmultiupload-ls` and
  `ezprestapiprovider-ls` are required under their current names, with the same version constraint.
- **Composer plugins**: Composer 2.2 and later run no plugin that the project does not allow; the legacy extension
  installer plugins of the kernel are allowed.
- **No development tools**: `require-dev` is left out (its exact test-tool pins, such as phpunit 10.0.0, are refused
  by Composer's security advisories even with `--no-dev`).
- **The root version**: Composer is told which version it installs (a branch through its branch alias), so packages
  that require the kernel itself resolve.
- **Site packages**: 6.0.0 to 6.0.9 name package servers that have retired. The installer points them at the current
  package server (`exponential.packages.exponential.earth`); 6.0.0 to 6.0.3 use its 6.0.4 folder, because their own
  folders lack `ezwt_extension`.
- **Newer PHP's notices** (such as `E_STRICT` being deprecated since PHP 8.4, which older index.php files name) go to
  the server's log, never into the pages.
- **MySQL**: the setup wizard installs into an existing database; the installer creates it first (and records that it
  did, so an uninstall drops only what it created). The local server's socket is found where the distribution puts it.

## Speed

`dev-main` installs from a prebuilt bundle when the channel's manifest lists one (the result of
`composer create-project`). Since 0.0.0.17 there is one bundle per PHP band, because Exponential requires
`se7enxweb/exponential-php-floor`, whose releases differ by PHP: one resolved for PHP 8.1 (for PHP 8.1 to 8.3) and one
resolved for PHP 8.4 (for PHP 8.4 and later). The installer downloads the bundle whose band holds the PHP that runs
the site (sha256 checked as always); for a PHP outside every band it says so and builds with Composer. Other versions
resolve with Composer; the CI matrix measures 13 to 40 seconds per version on a CI runner.

The installer's own PHP steps (exp:install, console steps, cache clears) need more memory than a stock PHP CLI's
128M. When the site's PHP is configured lower than 1024M, they run with `-d memory_limit=1024M`, and the output says
so; php.ini is not changed.

## Upgrading an older install

Upgrades are not the installer's own: `exp-install upgrade` runs `xne plan` and `xne upgrade` (and `xne rollback`),
which upgrade every 6.0.x install, and also older eZ Publish 3.10, 4.x and 5.x installs, to Exponential 6.0.15.

## Site packages

Every site package of the setup wizard can be installed: `exp-install packages --for=<version>` lists them with
their summary (`-v`: the thumbnail address), read from the package index the wizard itself uses
(`<package server>/6.0/<version>/index.xml`, packages of type `site`; a version without its own folder uses the
newest). For 6.0.15 these are the 7x packages (sevenx_multisite, sevenx_multisite_clean, sevenx_multisite_react,
sevenx_site, sevenx_site_clean), cjw_multisite, and the kernel's own ezwebin_site, ezflow_site, ezdemo_site (each also
`_clean`, without demo content) and plain_site. Choose one with `--package=<name>`, with **Site package** in the
menu, or in the custom install's package question. A name the index does not list is refused with the list;
offline (`EXP_INSTALL_OFFLINE=1`, or no index answers) the name goes to the wizard as given.
EXP_INSTALL_PACKAGE_SERVER points at a mirror of the package server.
