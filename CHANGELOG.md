# Changelog

## Unreleased

## 0.0.0.18

Added: requests of your own automation stay out of the public statistics. Every request event of the server extension
has an internal flag, set when the request comes from an address or network listed in [Stats] InternalSources[] of
expinstaller.ini (keep the real list in the installation's private settings override) or carries X-Exp-Internal: 1.
Internal requests are stored and counted in the admin metric "internal" by route, but never in a public metric or the
install funnel. extension/expinstaller/bin/expinstaller_tables.php adds the column to existing tables.

Updated: with EXP_TELEMETRY_CHANNEL_INTERNAL=1 every request of installer.sh, install.ps1, installer.bat and the
launcher carries X-Exp-Internal: 1, so the downloads of our own test and demo runs are left out of the public figures
as their install reports already were.

## 0.0.0.17

Added: one Exponential bundle per PHP band. Exponential requires se7enxweb/exponential-php-floor, whose releases
differ by PHP (1.2 for PHP 8.1 to 8.3, 1.3 for 8.4 and later), so the one bundle resolved for PHP 8.1 gave a site on
PHP 8.4 or 8.5 the package set of 8.1 to 8.3. A release now builds a bundle for each band, and the signed manifests
list them under "bundles" with their PHP range; the installer downloads the one whose range holds the PHP that runs
the site (sha256 checked as before), and for a PHP outside every band says so and builds with Composer.
artifacts.exponential-<channel> still names the PHP 8.1 band in its old form, so older installers install as before.

Added: bin/release bundle --band=8.1|8.4 builds the bundle of one band (and stops when Composer runs on a PHP outside
it); bin/release bundle-check <file> --band=<min> holds a bundle to its band: its platform check must accept the
band's lowest PHP and, above 8.1, demand it. bin/publish-release build takes the further bands with
--bundles=8.4:<file> and runs that check on every bundle before anything is built.

Updated: PHP 8.6 is a proven PHP of dev-main (the 6.0.15 line): exp-install versions and the version check name 8.1
to 8.6, the about pages say PHP 8.6, and CI installs the quickstart on the runner's own PHP 8.5 and 8.6 (stock 128M
memory_limit) from the bundle of PHP 8.4 and later, which a new CI job builds.

Updated: the installer's own PHP steps (exp:install, console steps, the INI cache clear) run with
-d memory_limit=1024M when the site's PHP is configured lower, and the output says so; php.ini is not changed. Why: the
0.0.0.16 proof on a stock PHP 8.1 CLI (memory_limit 128M) passed only after the limit was raised by hand.

## 0.0.0.16

Updated: the Exponential bundle the manifests name is rebuilt from the current Exponential main (0.0.0.13 to
0.0.0.15 carried an older dev-main build). It is resolved for PHP 8.1, the lowest PHP the installer supports, and holds
the exponential-php-floor release for PHP 8.1 to 8.3, as before; Composer ran on PHP 8.1 to build it, as that floor
release refuses a newer PHP when the lock is refreshed and installed.

Updated: bin/release bundle stops when create-project left no project (a --composer that is a shell wrapper run by
php printed itself and exited 0, and the build went on to write an empty archive). The release steps
(server/expinstaller/doc/routes.md) say how to build the bundle.

Updated: bin/publish-release purges the node's own front cache (enterngx, on this node and every host given) of the
module's script routes before Cloudflare's, so Cloudflare refills from the new files; and it resolves --served and
--site to their real path, as rsync 3.4 and later refuses a destination through a symbolic link. Why: with 0.0.0.15
the front cache handed its old /expinstaller/script/ps1 to Cloudflare right after the purge and verify failed, and
publish stopped at a docroot that is a symbolic link.

Updated: bin/publish-release deploy-extension clears the caches as the owner of the site (runuser) when it runs as
root. Why: ezcache run as root rewrote var/site/cache/expiry.php as root on both nodes with 0.0.0.15, which the site
itself could then no longer update.

Updated: exp-install uninstall resets the systemd units it removed (systemctl reset-failed). Why: the cron job the
uninstall stopped while it ran stayed listed as "not-found failed" after its unit files were gone (seen on the
0.0.0.15 proof install).

## 0.0.0.15

Updated: bin/publish-release purges Cloudflare's edge copies of every unversioned address a release replaces
(/installer.sh, /install.ps1, /installer.bat, /minisign.pub, the manifests, the recipes and the script routes) after
publish and before verify, through xsh network:cloudflare:purge (xcf, IPv4, the token stays in xcf), so verify passes
without a manual purge. --purge=dry-run shows the request; --purge=none (or --no-purge, or EXP_RELEASE_PURGE=none)
skips it for an install without Cloudflare; a host that is not a configured Cloudflare site is left alone. /dl/ is
never purged. bin/publish-release purge runs it on its own.

Added: bin/publish-release deploy-extension <version> --site=<root> [host ...] copies the server extension
(server/expinstaller) into the install on each node behind its load gate, clears the ini, template-override,
template-block and content caches one id at a time and checks that ezinfo.php says the release, so the about page
shows the version that is live. The release steps (server/expinstaller/doc/routes.md) include it from now on.

Updated: the uninstall plan lists each target once when the folder was installed into more than once. Every run
leaves its own journal, and the plan repeated the systemd unit, the paths, the folders, the crontab line, the
packages, the database, the folder and its process sweep for each of them; identical items are now merged (the
newest run's item stays, a path or folder named by an older run only is kept).

Updated: bin/release manifest takes the changelog highlights of the ten versions up to the release it signs. It took
the newest ten of the whole changelog and then dropped the later ones, so a manifest for an older version could lose
its own entry.

## 0.0.0.14

Updated: exp-install uninstall stops what still runs inside the install folder before removing it. Every process
whose working directory, program or command line lies in the folder, such as the help manual job
(bin/php/expcontentjob.php) that Exponential starts in the background after an install, is asked to end (TERM) and
killed (KILL) only when it is still there after 5 seconds; the uninstall itself and the processes above it are never
touched. The plan names each process with its pid, right after the services, and the folder removal checks again.
When a file appears in the folder during the removal, whatever wrote it is stopped and the rest is removed once
more. Why: an uninstall run right after an install, while the help manual job was still writing, reported FAIL and
left the folder with files in it and the job running (2026-12-22).

Added: server/expinstaller/doc/nginx-static-routes.conf, the vhost directives that let nginx send installer.sh,
install.ps1, installer.bat, minisign.pub, the signed manifests, their signatures and the server recipes straight
from the published folder, with the same content types and cache times as the module. Each request is mirrored to
the module view that served it before, so every hit is still counted. Why: under heavy load on the primary node the
manifest waited on a busy PHP until the front answered 504, and the one-liner hung at "checking the signed manifest".

## 0.0.0.13

Updated: When the prebuilt Exponential bundle named by the signed manifest cannot be downloaded (a 404, a broken
connection), the "code" step gets Exponential with Composer instead of failing, and the journal records
bundle.fallback. A bundle whose sha256 does not match is still a failure, never worked around.
Added: bin/release check-served checks that every dl/ file the manifests name (the bundle, the phar, the PHP builds)
is in the published folder with the manifest's size and sha256. bin/publish-release publish switches the manifests
only after it passes, here and on every host, and verify checks that each of those files answers 200 on the live
site. bin/resign-published runs it on every re-sign, here and on the other nodes, and fails when a file is missing;
bin/resign-published --check runs only the check (for a frequent timer). Why: on 2026-12-22 every quickstart failed
at "code" with a 404, because a disk cleanup on the primary node had removed the bundle while the re-signed manifest
still named it.

Updated: The interface never slows a download or a wait down. Progress lines, heartbeats and full-screen frames
share one budget (Support/UiBudget): a few times a second, and never more than a tenth of the time (a fifth for
frames) however slow a frame is. Why: in a large terminal a full-screen frame took longer than the 0.2 s tick, so
every pass of the download loop drew again and read only 8 KB in between; the bundle came in at about 60 KB/s
while curl got 13-30 MB/s on the same line (2026-12-22). Measured with the full screen at 320x90: before 245 KB in
45 s, after the whole 536 MB bundle in about 20 s. A download from a local stream wrapper other than file:// no longer
needs an HTTP status.

Added: install.exponential.earth/api/v1/telemetry is the one call-in address of every Exponential install and
upgrade report: the setup wizard in a browser, the wizard with kickstart.ini, the kickstarter, the Exponential
Installer, the Basic installer, xne and the CJW multisite installer. schema/telemetry.schema.json has a schema 2
"run" (channel, install or upgrade with upgrade_from, internal for our own automation, the steps, the outcome) next to
the unchanged schema 1 reports, and is published at https://install.exponential.earth/schema/telemetry.schema.json.
A run reported twice (start and result, or server and browser) counts once; our own automation has its own line; an
upgrade is never an installation. The server keeps the runs 3 years ([Runs] KeepRunDays), then daily and monthly
totals, and serves the aggregates at /api/v1/stats/runs.
Updated: The installer sends its outcome to /api/v1/telemetry with a run_id made for each install, and runs the
kernel's installer with EXP_TELEMETRY_CHANNEL=installer and that run id, so an install counts once, as one of the
Installer's. When the installer does not report (not asked, asked No, unattended), the kernel does not either
(EXP_SETUP_TELEMETRY=0). /api/v1/report keeps working and also records the run.
Updated: Each install run is reported twice under its one run_id as a schema 2 run of channel installer: "start"
before the steps run and "result.success" or "result.failure" after them, so a run counts once even if one call is
lost; the schema 1 outcome follows as before and now carries the Exponential version (and upgrade_from for an
upgrade), so the receiver can count it. The reports have their own client with a budget of 5 seconds.
Updated: EXP_SETUP_TELEMETRY=0 and DO_NOT_TRACK=1 turn install results off whatever was chosen before, and the
installed Exponential is told too; EXP_TELEMETRY_CHANNEL_INTERNAL=1 marks our own test and demo runs (also handed to
the kernel's installer). A run with reports on says so in one line; exp-install telemetry show prints all three
reports.

## 0.0.0.12

Fixed: installer.sh 0.0.0.11 could hang for good at a progress step such as "checking the launcher" (the spinner
kept printing "still working" and nothing else happened). A spinner stopped right after it started could lose its
stop signal while it was still dropping the script's traps, and the script waited for it for ever. The stop no
longer depends on the signal alone: every spinner also ends within 0.2 s once its stop file in the installer's
private temporary folder exists, and that folder is set up before the first spinner starts.
Updated: The server switch test has its own time limit inside the container and, on a failure or a timeout, prints
what the container was doing (processes, the package, install and switch logs, the installer's journal, the web
server and PHP-FPM logs, the listening ports and the nftables rules).
Updated: PHPStan level 5 is clean again (the install plan's types, the rerun counters set before the step loop); no
change in behaviour.
Updated: The README describes the released installer: quick start, options, site packages, security and FAQ.

## 0.0.0.11

Fixed: installer.sh 0.0.0.10 could stop right after "ok starting exp-install" on some shells (bash as sh): a spinner
subshell killed at once ran the script's cleanup and took the temporary folder away, so the launcher download
failed and nothing more was shown. The spinner is now its own process, which never runs the script's cleanup.
Fixed: A signal sent by one of the installer's own children (a server stopping its process group, a pkill) was
taken for Ctrl-C and ended steps such as serve or cron with "user.abort". Only Ctrl-C at the terminal, a signal from
outside the installer's processes, or the full screen's own Ctrl-C key stop a run now.
Fixed: The administrator password was printed again on every rerun. It is shown on the first install only; a rerun
names the 0600 file that holds it. It is never in the journal, the report or the run record.
Fixed: Temporary folders were left in /tmp on hosts that guard rm and rmdir (7x nodes): the cleanup uses 7x-rm there.
Updated: A rerun says at which step it continues and how many steps before it are done (and the journal records it).
Added: Back everywhere in the full screen and the questions: Esc and Alt+Left go back one level; on menus, lists
and pagers Backspace and Left too (in text input they edit); q closes a page and asks before quitting from the main
menu; Ctrl+C quits cleanly. Going back from a question of the custom install returns to the one before it with the
earlier answer; from the first question, to the menu. Every screen shows its keys in the footer (an ASCII fallback
without UTF-8).
Added: After every run (OK, failed or stopped) the full screen is left and a plain-text record is printed to the
shell: installer version, date, host, Exponential version, site package, database, path, URLs, login name, the file
with the password (never the password), every step with its result and time, the error with the journal, and the next
steps. It is saved in the install's var/log and in the installer's history folder; exp-install history lists the
runs and prints any of them again (--last, a number or a run id, --json).
Updated: The About and Credits pages show the mark of the exponential.earth header: two squares, the orange one in
front and to the lower right of the light one, with dark outlines, in the proportions of its SVG (outlines only
without colour).
## 0.0.0.10

Added: About and Credits. exp-install about and exp-install credits, and About and Credits in the full-screen menu,
show two pages under the box mark (the stacked boxes of the old logo, drawn in text; colour, 16 colours or none):
what Exponential is and where it comes from, what the installer does, version, license, links and the site packages
of the wizard's index; and the credits: 7x and the Exponential Foundation, CJW Network, eZ Systems and the original
authors, the community, the contributors of the kernel and the installer from git (names only), and every library
of both with its license (src/Ui/credits.json, written by bin/credits). A pager on a terminal, --plain text in 80
columns, --json data. Docs: docs/en/about.md, docs/de/about.md.
## 0.0.0.9

Added: Every site package of the setup wizard can be installed. The list is read from the package index the wizard
uses for the chosen Exponential version (packages of type site, with summary and thumbnail), not from the installer:
for 6.0.15 the 7x packages including sevenx_multisite_react, cjw_multisite, ezwebin_site, ezflow_site, ezdemo_site
(and their _clean variants) and plain_site. New: exp-install packages [--for=<v>], install --package=<name> (checked
against the index, refused with the list), "Site package" in the menu (the quickstart with a chosen package), and the
custom install's package question lists the index (it offered three fixed names before).
Fixed: installer.sh shows a spinner with the elapsed time from its first line on, not only for the manifest check and
the launcher's start: checking this system, looking for PHP and checking the launcher (its sha256, the wrapper and
the key) had none, and on a loaded host each took seconds in silence. A step that took a second or more ends in
"ok <step> in Ns"; a faster one leaves no line. Lines printed while a spinner runs clear it first.
Updated: The launcher's planning (the versions lookup and the port probes) beats the interface's heartbeat: the full
screen keeps its spinner moving, plain output says "[..] plan still running, Ns" every 5 s.
Fixed: Without a terminal, installer.sh answers the launcher's hand-over within a fifth of a second (it checked once
a second, so the launcher could stop waiting first and the "ok starting exp-install" line came after its first lines).

## 0.0.0.8

Fixed: The line that ends a download on a terminal clears the rest of the line, so no old progress text
("2.6 MB/s  ETA 0s") stays behind the "ok" line (installer.sh, install.ps1).
Updated: Nothing waits silently after the launcher download. The signed manifest check, unpacking a static PHP and
the launcher's first seconds (PHP loads it, then it looks at this host: listening ports, databases, the terminal)
show a spinner with the elapsed time on a terminal and end in "ok <step> in Ns"; without a terminal (piped, --plain,
NO_COLOR) one "still working: <step> (Ns)" line every 10 s. The launcher tells installer.sh when its own interface
takes over (EXP_INSTALL_STARTED_FILE), so no spinner frame lands on it; an older launcher gets no spinner. The
launcher says "planning: looking up the Exponential versions" before it asks the server for them.
Updated: install.ps1 (and installer.bat, which runs it) shows downloads with a bar, bytes, rate and ETA, unpacks PHP
for Windows with a bar by files instead of a silent Expand-Archive, and covers the manifest check and the launcher's
start the same way.

## 0.0.0.7

Added: An update notice. At most once every 24 hours exp-install asks its channel's signed manifest for the newest
launcher and, when it is newer than the running one, prints one line on stderr after the command's output:
`exp-install X is available (this is Y): run exp-install self-update`. It never updates and never asks; the manifest
counts only when its signature verifies (as for self-update); the check has about 3 s in all and is silent offline or
on any error. The last check is kept in update-check.json in the exp-install config folder. Off with
--no-update-check or EXP_INSTALL_NO_UPDATE_CHECK=1, and never in CI (CI=true), with --json, self-update or
self-version. Docs in English and German (updating.md), and a section in the README.
Updated: self-update counts as the day's check and, after an update, lists the changelog highlights of each version
between the old and the new one, then the link to the release notes. bin/release manifest writes those highlights
from CHANGELOG.md into the signed manifest (the top-level key highlights, in the manifest schema).
Updated: installer.bat says when a newer installer.bat is out (the route answered another install.ps1, so it ran its
own versioned copy from dl/), with the one-liner that fetches it. installer.sh and install.ps1 are always fetched
fresh and need no such notice.
Added: Exponential across several web nodes of a cluster. The first web node installs Exponential into the cluster
database, switches on the kernel's DFS cluster (exp:cluster:enable) on the storage node's NFS export and writes its
installation as a join bundle onto the share; every further web node runs after it and unpacks that bundle into the
same path. Each web node serves the site with Apache or nginx and its own PHP-FPM pool, sends stored images and the
public cache to the kernel's cluster gateway (index_cluster.php), and keeps the sessions in Valkey on the cache node.
New recipe node-storage (an NFS export to the private network only, every client squashed to one owner); node-cache
runs the cluster's Valkey on the private address; node-web installs or joins. New actions systemd.unit, fs.mount (a
systemd mount unit, never /etc/fstab), nfs.export (a file in /etc/exports.d) and exponential.bundle. exp-install
cluster set <key>=<value> changes the exponential.* settings (version, url, path, port, stack, share, export, sessions,
install, storage_host for an NFS server of your own instead of a storage node). plan refuses two or more web nodes without a storage or a cache node. HAProxy passes X-Forwarded-For and
names the web node that answered in X-Exp-Backend. CI (job cluster-web): five containers; a forced failed web phase is
rolled back across nodes, then each web node serves, HAProxy uses both, a folder published on one is shown by the
other, a file stored through the kernel's cluster file handler on one is read on the other, the administrator signs
in through the load balancer, the sessions are in Valkey. Docs in English and German (cluster.md).
Updated: exp-install rollback <run> undoes a finished run, not only a failed one: without --yes it lists what it
would undo; with --yes it stops the run's services, replays the undo of each step that registered one (kept beside the
journal as <run>.undo.json, 0600, never in the journal) newest first, then removes what the run created as uninstall
does (only that run's journal events). A cluster's rollback of a failed phase uses it on the nodes that had finished.
Fixed: installer.sh reused a cached static PHP without marking it static, so a second bootstrap of a node asked the
package manager for an FPM of the static PHP's version.
Updated: The Galera and Patroni database topologies stay refused, now with the reason in plan's message and the docs:
Galera needs three or more db nodes, a bootstrap and a recovery path after a lost quorum that the installer cannot yet
undo or re-run safely; Patroni needs etcd, PgBouncer, a leader-following proxy and a fail-over drill. Use MariaDB
replication or one PostgreSQL db node.

## 0.0.0.6

Added: installer.bat, the launcher for the Windows command prompt:
`curl -fsSLo %TEMP%\exp-installer.bat https://install.exponential.earth/installer.bat && %TEMP%\exp-installer.bat`.
It checks for Windows 10 or Windows Server 2019 and later and an elevated prompt (or says how to get one), fetches
install.ps1 and runs it only when its sha256 is the one pinned at build time (else exit 3, nothing run; a stale cached
copy on the route falls back to the versioned dl/install-<version>.ps1), passes every argument through and hands the
exit code back to cmd. Built by bin/release installer-bat (CRLF, ASCII only); a release publishes installer.bat and
dl/installer-<version>.bat, and publish-release verify checks both. CI runs the exact one-liner from cmd.exe on
windows-2022 and windows-2025, install through uninstall. Docs in English and German.
Updated: The server answers expinstaller/script/bat with installer.bat (a download named exp-installer.bat, five-minute
cache), and any script name it does not know with 404. Before, every name (ps1 included, on 0.0.0.5) answered
installer.sh. /installer.bat and /install.ps1 at the site root map to those routes in the vhost (doc/routes.md);
the docs and the landing page give the short addresses, and publish-release verify checks them.

Added: Windows: install.ps1 (irm https://install.exponential.earth/install.ps1 | iex) brings PHP for Windows (NTS
x64, pinned by sha256), checks the signed manifest with PHP's sodium and the launcher's sha256, then hands over to the
same launcher as on Linux and macOS.
Added: The iis stack (Windows, as Administrator): IIS with CGI and URL Rewrite 2.1 (MSI pinned by sha256), PHP over
FastCGI, an application pool and a site per install, the kernel's web.config, icacls rights for the pool, a scheduled
task for the cronjobs; every step journaled with the command that undoes it, so uninstall takes it out again. Docs in
English and German (windows.md).
Updated: Host facts on Windows: elevation, build, server or client, IIS and URL Rewrite; commands found with PATHEXT;
native service commands run through cmd.exe there.
Added: exp-install uninstall --keep-data on Windows: PHP's ZipArchive writes var\storage to <install>-data-<time>.zip
(no sh or tar needed), a MySQL/MariaDB database dumped first with mysqldump.exe --result-file.
Updated: Uninstall finds a Windows install's journals (a drive path such as C:\exp was taken for a relative one, so
the IIS site, its pool and the scheduled task were left and the folder was "released"), removes read-only files
there, and the report controls the cron task with schtasks instead of crontab.
Added: install.ps1 is served by the module at expinstaller/script/ps1 with a five-minute cache, like installer.sh;
/dl/ (cached as immutable for a year) gets only the versioned dl/install-<version>.ps1.
Updated: When --keep-data cannot make its copy, uninstall now stops and removes nothing more (it went on before).
Correction to 0.0.0.5: its notes say exp-install server switch moves an install "without a refused request, in any
direction". That is not true for a switch to openlitespeed: about one request in a few hundred can time out while
OpenLiteSpeed takes the front port. The other directions are refusal-free as described.

Added: exp-install cluster: a cluster driven from one controller over SSH, agentless. A YAML cluster file
(schema/cluster.schema.json) edited with cluster node add/remove or the full-screen cluster edit; the cluster's own
ed25519 key; host keys pinned before first use (confirmed fingerprint or host_key, a mismatch refused) and used with
StrictHostKeyChecking; a first login by a password asked once and never stored; an encrypted secret bundle
(libsodium secretbox) of which each node gets only its roles' part; a WireGuard mesh or an existing private
network; roles as recipes node-<role> fed with the cluster's facts; MariaDB single or primary/replica replication;
apply in phases, parallel per phase, verified, the phase rolled back on failure; a controller journal mirrored to
every node and a state table in the cluster database; cluster adopt reads an existing machine's roles. Docs in
English and German (cluster.md). Galera, Patroni, Exponential across several web nodes and cluster TLS come next.
Added: installer.sh --bootstrap: PHP and the verified launcher only (how the cluster controller prepares a node).
Updated: HAProxy on Debian reads the installer's /etc/haproxy/conf.d (a systemd drop-in; Debian's unit loads only
haproxy.cfg, so the recipe cluster's backends were not used there), and the load balancer recipes restart HAProxy,
which may not run yet after its install.
Updated: The cache node starts valkey-server on Debian and Ubuntu (valkey is only an alias unit there); the web node
no longer asks apt for the virtual php-xsl (php-xml carries XSL).

## 0.0.0.5

Added: Web server stacks beside Velocity: Apache + PHP-FPM and nginx + PHP-FPM (vhosts with the kernel's own rules,
a PHP-FPM pool per site), Caddy + FrankenPHP (caddy-frankenphp: one pinned binary, every Exponential version, no
PHP-FPM) and OpenLiteSpeed + PHP-FPM (openlitespeed: LiteSpeed's repository with its key pinned by sha256, Debian and
Ubuntu). The installer chooses Velocity, Apache, nginx, then PHP's own server, and keeps an Apache or nginx that
already serves 80/443 as the front. Docs in English and German.
Added: exp-install server switch <stack> moves an install to another stack without a refused request, in any
direction among apache-fpm, nginx-fpm, openlitespeed, caddy-frankenphp and Velocity (qbix): the new stack is verified
on a side port, nftables hands the front port over, new connections wait out every reload, and any failure puts the
old stack back. Velocity moves to the front port behind a bridge (its php engine).
Added: exp-install server failover enable <stack>|check|status|disable: a fallback stack and a health watcher (systemd
timer, 3 failed checks to fail over, 5 good ones to come back).
Updated: Uninstall stops a web server the installer brought before its packages go, removes what the packages leave
behind (run-time folders, empty folders, distribution listeners it took out are put back), purges only packages that
are still installed, and Composer no longer leaves a folder in the home directory.
Updated: A Velocity port change clears the INI cache, so a site that ran before sees its new port.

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
