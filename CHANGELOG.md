# Changelog

## 0.0.0.4

Updated: A custom install never freezes silently. It stopped after its questions with no sign of life: the full
screen asked "Run these N steps?" but drew the question only on its done screen. Every pending question is now on
the screen (a Confirm pane with the planned steps).
Updated: Nothing waits silently. Child processes are read without blocking on both pipes; downloads, the setup
wizard's pages (a non-blocking HTTP client with connect and overall timeouts) and port waits beat a heartbeat. Plain
output prints the step, its elapsed time and its last line every 5 s; the full screen redraws and reads keys.
Added: A per-step timeout (EXP_INSTALL_STEP_TIMEOUT, default 1800 s) naming the step and the journal (error class
step.timeout).
Added: Ctrl-C stops at the next clean point, also in the full screen's raw mode: exit 130, the journal kept, a rerun
continues.
Updated: --version installs every Exponential release from 6.0.0 to 6.0.14 and dev-main, proven in CI on static PHP
8.5 and on Ubuntu's own PHP 8.1 (front page and administrator login). Composer runs under the site's own PHP, gets the
root package's version, and older composer.json files are brought up to date before they resolve (retired package
names of 6.0.0, allow-plugins for the legacy installer plugins, no require-dev pins). Older versions take their site
packages from the current package server; PHP's own server keeps newer PHP's notices out of the pages. 6.0.0 has no
SQLite (it needs MySQL/MariaDB) and installs the plain site: it cannot import today's demo site classes.
Updated: The Exponential bundle (the fast path of quickstart) resolves for PHP 8.1, so it runs on every supported
PHP; it needed PHP 8.4.1 before.
Added: The results report at the end of every install (what is where, access, the native commands per service, logs,
next steps), saved in the install; exp-install report shows it again.
Added: exp-install start, stop, restart, reload and status [web|cron|all]: run and print the native commands.
Added: exp-install uninstall and installer.sh --uninstall: remove exactly what the installer created, from its
journals, in reverse order (--dry-run, --keep-data, --keep-db, --yes); installer.sh then removes the installer
itself (--keep-launcher keeps it).
Updated: installer.sh removes its temporary folder without an interactive rm (hosts that wrap or refuse rm); when
something stays, one line names the folder.
Updated: The done screen closes by itself: not at all without a person at the keyboard (--yes, CI, no terminal),
else after 20 s (EXP_INSTALL_DONE_WAIT).
Updated: As root, the kernel's console waited 10 s before every command (RootDelay); the install run sets it to 0 in
an override it removes when the run ends.
Updated: install.exponential.earth offers every version from 6.0.0, each with how it installs and its PHP range.
Added: Docs in English and German: versions, results, services, uninstall, troubleshooting.
Updated: The launcher accepts manifest keys of later releases (the manifest is signed), so self-update keeps
working when a release adds one.

## 0.0.0.3

Updated: On PHP 8.4 and later the full-screen interface printed four deprecation notices of php-tui; they never
reach the screen now.

## 0.0.0.2

Updated: Live download progress in installer.sh and in the interface; install.exponential.earth sends large files
through nginx.

## 0.0.0.1

Added: The Exponential Installer: installer.sh, the exp-install launcher, recipes, signing, the server extension and
CI.
