<?php

declare(strict_types=1);

namespace Exponential\Installer\Run;

use Exponential\Installer\Support\ProcessRunner;

/**
 * Removes exactly what the installer added to an install, in reverse order, from its journals: the services are
 * stopped (the report's native stop commands), then every "created" event is undone newest first (systemd units,
 * crontab lines, databases, the install folder) and every "changed" file is restored from its backup. Nothing that the
 * journals do not say the installer created is ever removed; an adopted install (no "created" folder) is only
 * released: its services stopped, its folder left alone.
 *
 * plan() is pure (report + journal events + options -> items), so it is unit-tested and printed for --dry-run.
 */
final class Uninstaller
{
    public function __construct(private ProcessRunner $runner, private ?InstallProcesses $processes = null)
    {
    }

    private function processes(): InstallProcesses
    {
        return $this->processes ??= new InstallProcesses($this->runner);
    }

    /**
     * The created/changed events of one run and the path its plan installed into ('' when it names none).
     *
     * @return array{path:string,events:list<array>}
     */
    public static function runEvents(string $journalFile): array
    {
        $events = Journal::read($journalFile);
        $plan = null;
        foreach ($events as $e) {
            if (($e['event'] ?? '') === 'plan') {
                $plan = $e;
                break;
            }
        }
        $cwd = (string) ($plan['cwd'] ?? '');
        $p = (string) ($plan['parameters']['path'] ?? '');
        $path = $p !== '' && !self::isAbsolute($p) ? rtrim($cwd, '/\\') . '/' . $p : $p;
        $out = [];
        foreach ($events as $e) {
            if (in_array($e['event'] ?? '', ['created', 'changed'], true)) {
                foreach (['path', 'match'] as $k) {
                    if (isset($e[$k]) && $e[$k] !== '' && !self::isAbsolute((string) $e[$k])) {
                        $e[$k] = rtrim($cwd, '/\\') . '/' . $e[$k];
                    }
                }
                $out[] = $e;
            }
        }
        return ['path' => $path, 'events' => $out];
    }

    /** Journal events of every run that installed into $path (its plan's path resolves to it). @return list<array> */
    public static function events(string $path, string $runsDir): array
    {
        $real = self::canon($path);
        $out = [];
        $files = glob(rtrim($runsDir, '/') . '/*.jsonl') ?: [];
        sort($files);
        foreach ($files as $file) {
            $events = Journal::read($file);
            $plan = null;
            foreach ($events as $e) {
                if (($e['event'] ?? '') === 'plan') {
                    $plan = $e;
                    break;
                }
            }
            if ($plan === null || !empty($plan['dry_run'])) {
                continue;
            }
            $p = (string) ($plan['parameters']['path'] ?? '');
            $cwd = (string) ($plan['cwd'] ?? '');
            $abs = $p !== '' && !self::isAbsolute($p) ? rtrim($cwd, '/\\') . '/' . $p : $p;
            if ($abs === '' || self::canon($abs) !== $real) {
                continue;
            }
            foreach ($events as $e) {
                if (in_array($e['event'] ?? '', ['created', 'changed'], true)) {
                    if (isset($e['path']) && $e['path'] !== '' && !self::isAbsolute((string) $e['path'])) {
                        $e['path'] = rtrim($cwd, '/\\') . '/' . $e['path'];
                    }
                    if (isset($e['match']) && $e['match'] !== '' && !self::isAbsolute((string) $e['match'])) {
                        $e['match'] = rtrim($cwd, '/\\') . '/' . $e['match'];
                    }
                    $out[] = $e;
                }
            }
        }
        return $out;
    }

    /** Absolute on Linux (/x) and on Windows (C:\\x, C:/x, \\x): a drive path must never be joined to the run's cwd. */
    public static function isAbsolute(string $path): bool
    {
        return $path !== '' && ($path[0] === '/' || $path[0] === '\\' || preg_match('#^[A-Za-z]:[/\\\\]#', $path) === 1);
    }

    /** One spelling of a path for comparisons: realpath when it exists, forward slashes and an upper-case drive on Windows. */
    public static function canon(string $path): string
    {
        $r = realpath($path);
        if ($r === false) {
            return self::normalize($path);
        }
        return DIRECTORY_SEPARATOR === '\\' || preg_match('#^[A-Za-z]:#', $r) ? self::normalize($r) : $r;
    }

    private static function normalize(string $path): string
    {
        return \Exponential\Installer\Plan\Planner::absolute($path, '/');
    }

    /**
     * @param array<string,mixed> $report report.json
     * @param list<array<string,mixed>> $events created/changed events, oldest first
     * @param array{keep_data?:bool,keep_db?:bool,stamp?:string,windows?:bool,processes?:array<string,list<string>>} $options
     *        processes: by install folder, what runs inside it now (InstallProcesses::describe()), for the plan's text
     * @return list<array{kind:string,what:string,native:string,data:array<string,mixed>}>
     */
    public static function plan(string $path, array $report, array $events, array $options = []): array
    {
        $real = realpath($path) ?: self::normalize($path);
        $items = [];
        $reloads = [];
        // web servers the installer itself brought (their packages are journaled): they go with the install, so they
        // stop before their packages are removed (a container without systemd would keep the process running)
        $ours = [];
        foreach ($events as $e) {
            if (($e['kind'] ?? '') === 'packages') {
                $ours = array_merge($ours, array_values(array_intersect(['nginx', 'apache2', 'httpd', 'openlitespeed'], (array) ($e['packages'] ?? []))));
            }
        }
        $ours = array_values(array_unique($ours));
        $stopServer = ['nginx' => 'systemctl stop nginx 2>/dev/null || nginx -s quit', 'apache2' => 'systemctl stop apache2 2>/dev/null || apache2ctl stop', 'httpd' => 'systemctl stop httpd 2>/dev/null || httpd -k stop',
            'openlitespeed' => 'systemctl stop lshttpd 2>/dev/null || /usr/local/lsws/bin/lswsctrl stop'];
        foreach ($ours as $server) {
            $items[] = ['kind' => 'stop', 'what' => "stop $server (the installer installed it; its packages go)", 'native' => $stopServer[$server], 'data' => ['command' => $stopServer[$server]]];
        }
        foreach ($report['services'] ?? [] as $s) {
            $stop = (string) ($s['commands']['stop'] ?? '');
            $kindServers = ['nginx-fpm' => ['nginx'], 'apache-fpm' => ['apache2', 'httpd'], 'openlitespeed' => ['openlitespeed']][(string) ($s['kind'] ?? '')] ?? [];
            if (!empty($s['shared']) && array_intersect($kindServers, $ours) !== []) {
                continue;
            }
            if (!empty($s['shared'])) {
                // a web server other sites may use: never stopped; it reloads once the site's configuration is gone
                $reload = (string) ($s['commands']['reload'] ?? '');
                if ($reload !== '') {
                    $reloads[] = ['kind' => 'reload', 'what' => "reload {$s['name']} without this site", 'native' => $reload, 'data' => ['command' => $reload]];
                }
                continue;
            }
            if ($stop !== '') {
                $items[] = ['kind' => 'stop', 'what' => "stop {$s['name']}: " . ($s['what'] ?? $s['name']) , 'native' => $stop, 'data' => ['command' => $stop]];
            }
        }
        $db = $report['installed']['database'] ?? [];
        if (!empty($options['keep_data'])) {
            // Windows has no sh or tar to rely on: a zip written by PHP's ZipArchive, the dump by mysqldump.exe --result-file
            $windows = (bool) ($options['windows'] ?? PHP_OS_FAMILY === 'Windows');
            $archive = dirname($real) . '/' . basename($real) . '-data-' . ($options['stamp'] ?? gmdate('Ymd-His')) . ($windows ? '.zip' : '.tar.gz');
            $dump = ($db['engine'] ?? '') === 'mysql' ? (string) ($db['name'] ?? 'exponential') : '';
            $native = $windows
                ? ($dump !== '' ? "mysqldump.exe --single-transaction --result-file=$real/var/exp-install/database.sql $dump && " : '') . "Compress-Archive $real/var/storage" . ($dump !== '' ? ",$real/var/exp-install/database.sql" : '') . " $archive"
                : ($dump !== '' ? "mysqldump $dump > $real/var/exp-install/database.sql && " : '') . "tar -czf $archive -C $real var/storage" . ($dump !== '' ? ' var/exp-install/database.sql' : '');
            $items[] = ['kind' => 'archive', 'what' => 'keep the data: var/storage' . ($dump !== '' ? " and a dump of the database $dump" : ' (the SQLite database is inside)') . " in $archive",
                'native' => $native,
                'data' => ['archive' => $archive, 'path' => $real, 'dump' => $dump, 'db' => $db, 'zip' => $windows]];
        }
        $dirs = [];
        // an install made more than once into the same folder leaves one journal per run, each naming the same unit,
        // paths and folders: every target appears once in the plan (the newest run's item), the rest of a list stays
        $seen = [];
        $fresh = function (string $kind, array $targets) use (&$seen): array {
            $out = [];
            foreach ($targets as $t) {
                $k = is_string($t) ? $t : serialize($t);
                if (!isset($seen[$kind][$k])) {
                    $seen[$kind][$k] = true;
                    $out[] = $t;
                }
            }
            return $out;
        };
        foreach (array_reverse($events) as $e) {
            if (($e['event'] ?? '') === 'changed' && (!empty($e['link_target']) || !empty($e['line_added']) || !empty($e['backup'])) && !empty($e['path'])
                && $fresh('changed', [[$e['path'], $e['link_target'] ?? '', $e['line_added'] ?? '', $e['backup'] ?? '']]) === []) {
                continue;
            }
            if (($e['event'] ?? '') === 'changed' && !empty($e['link_target']) && !empty($e['path'])) {
                // a symbolic link the installer took out (a distribution's default site): put back as it was
                $items[] = ['kind' => 'relink', 'what' => "put back the link {$e['path']} -> {$e['link_target']}", 'native' => "ln -s {$e['link_target']} {$e['path']}", 'data' => $e];
                continue;
            }
            if (($e['event'] ?? '') === 'changed' && !empty($e['line_added']) && !empty($e['path'])) {
                // a line the installer added to a shared configuration (OpenLiteSpeed's include of its sites): it goes
                // when no other site of the installer is left in the folder it reads
                $items[] = ['kind' => 'unline', 'what' => "take the line \"{$e['line_added']}\" out of {$e['path']} (when no other site uses it)", 'native' => "sed -i '\\#^{$e['line_added']}\$#d' {$e['path']}", 'data' => $e];
                continue;
            }
            if (($e['event'] ?? '') === 'changed' && !empty($e['backup']) && !empty($e['path'])) {
                $items[] = ['kind' => 'restore', 'what' => "restore {$e['path']} from its backup", 'native' => "cp -p {$e['backup']} {$e['path']}", 'data' => $e];
                continue;
            }
            switch ($e['kind'] ?? '') {
                case 'systemd.unit':
                    $unit = (string) $e['unit'];
                    if ($fresh('systemd', [$unit]) === []) {
                        break;
                    }
                    $items[] = ['kind' => 'systemd', 'what' => "the systemd unit $unit", 'native' => "systemctl disable --now $unit; rm -f " . implode(' ', $e['files'] ?? []) . '; systemctl daemon-reload; systemctl reset-failed ' . implode(' ', self::unitNames($e)), 'data' => $e];
                    break;
                case 'crontab':
                    $m = (string) $e['match'];
                    if ($fresh('crontab', [$m]) === []) {
                        break;
                    }
                    $items[] = ['kind' => 'crontab', 'what' => "crontab lines that name $m", 'native' => "crontab -l | grep -vF '$m' | crontab -", 'data' => $e];
                    break;
                case 'paths':
                    $paths = array_values(array_filter((array) ($e['paths'] ?? []), fn ($x) => self::underAllowedRoot((string) $x, (array) ($e['roots'] ?? []))));
                    $paths = $fresh('paths', $paths);
                    if ($paths !== []) {
                        $items[] = ['kind' => 'paths', 'what' => count($paths) . ' paths ' . (string) ($e['by'] ?? 'a step') . ' created (' . implode(', ', array_slice(array_values(array_filter($paths, fn ($x) => in_array($x, (array) ($e['roots'] ?? []), true))), 0, 4)) . ')',
                            'native' => 'rm -f <files>; rmdir <empty folders, deepest first>', 'data' => ['paths' => $paths]];
                    }
                    break;
                case 'files':
                    $files = array_values(array_filter((array) ($e['files'] ?? []), fn ($f) => self::removableFile((string) $f)));
                    $files = $fresh('files', $files);
                    if ($files !== []) {
                        $unit = (string) ($e['unit'] ?? '');
                        $items[] = ['kind' => 'files', 'what' => implode(', ', $files), 'native' => ($unit !== '' ? "systemctl disable --now $unit; " : '') . 'rm -f ' . implode(' ', $files), 'data' => ['files' => $files, 'unit' => $unit]];
                    }
                    break;
                case 'packages':
                    $pkgs = array_values(array_filter((array) ($e['packages'] ?? []), fn ($p) => (bool) preg_match('/^[A-Za-z0-9.+_-]+$/', (string) $p)));
                    $pkgs = $fresh('packages:' . (string) ($e['pm'] ?? 'apt'), $pkgs);
                    if ($pkgs !== []) {
                        $pm = (string) ($e['pm'] ?? 'apt');
                        $items[] = ['kind' => 'packages', 'what' => count($pkgs) . ' packages the installer added (' . implode(', ', array_slice($pkgs, 0, 5)) . (count($pkgs) > 5 ? ' ...' : '') . ')',
                            'native' => implode(' ', self::removeCommand($pm, $pkgs)), 'data' => ['pm' => $pm, 'packages' => $pkgs]];
                    }
                    break;
                case 'dirs':
                    $folders = array_values(array_filter((array) ($e['dirs'] ?? []), fn ($x) => is_string($x) && preg_match('#^/(usr|etc|var/lib|root)/.+#', $x) === 1));
                    $folders = $fresh('dirs', $folders);
                    if ($folders !== []) {
                        $items[] = ['kind' => 'dirs', 'what' => count($folders) . ' folders ' . (string) ($e['by'] ?? 'a step') . ' made, when they are empty', 'native' => 'rmdir <empty folders, deepest first>', 'data' => ['dirs' => $folders]];
                    }
                    break;
                case 'commands':
                    // Windows: what a step did, with the commands that undo it (IIS site, pool, FastCGI, features, tasks)
                    $undo = array_values(array_filter((array) ($e['undo'] ?? []), fn ($argv) => is_array($argv) && $argv !== [] && array_filter($argv, 'is_string') === $argv));
                    if ($undo !== [] && $fresh('commands', [$undo]) !== []) {
                        $items[] = ['kind' => 'commands', 'what' => (string) ($e['what'] ?? 'what a step set up'), 'native' => implode('; ', array_map(fn ($a) => implode(' ', array_map(fn ($x) => str_contains($x, ' ') ? "\"$x\"" : $x, $a)), $undo)),
                            'data' => ['undo' => $undo, 'ok_exits' => array_map('intval', (array) ($e['ok_exits'] ?? [0])), 'unless_iis_sites' => (string) ($e['unless_iis_sites'] ?? '')]];
                    }
                    break;
                case 'nft.table':
                    $t = (string) ($e['table'] ?? '');
                    if (preg_match('/^exp_switch_[a-z0-9_]+$/', $t) && $fresh('nft', [$t]) !== []) {
                        $items[] = ['kind' => 'nft', 'what' => "the redirect table $t (when it is there)", 'native' => "nft delete table inet $t", 'data' => ['table' => $t]];
                    }
                    break;
                case 'mysql.database':
                    if (empty($options['keep_db']) && $fresh('drop-db', [(string) ($e['name'] ?? '')]) !== []) {
                        $items[] = ['kind' => 'drop-db', 'what' => "the database {$e['name']} the installer created", 'native' => "mysql -e 'DROP DATABASE `{$e['name']}`'", 'data' => $e];
                    }
                    break;
                case 'dir':
                    $dirs[] = $e;
                    break;
            }
        }
        // shared web servers reload once their configuration for this site is gone, before packages and folders
        $at = 0;
        foreach ($items as $n => $item) {
            if (in_array($item['kind'], ['files', 'paths'], true)) {
                $at = $n + 1;
            }
        }
        array_splice($items, $at ?: count($items), 0, $reloads);
        // folders last: everything else may still need them (a dump, a unit's working directory)
        foreach ($dirs as $e) {
            $p = realpath((string) $e['path']) ?: self::normalize((string) $e['path']);
            if (!is_dir($p) || $fresh('dir', [$p]) === []) {
                continue;
            }
            $items[] = ['kind' => 'dir', 'what' => "the folder $p and everything in it", 'native' => preg_match('#^[A-Za-z]:#', $p) ? 'rmdir /s /q "' . str_replace('/', '\\', $p) . '"' : "rm -rf $p", 'data' => ['path' => $p]];
        }
        // what still runs inside a folder that goes (a background job the install started) is stopped right after
        // the services, before the data is archived and long before the folder is removed; checked again then
        $after = 0;
        foreach ($items as $n => $item) {
            if ($item['kind'] === 'stop') {
                $after = $n + 1;
            }
        }
        $sweeps = [];
        foreach ($items as $item) {
            $p = (string) ($item['data']['path'] ?? '');
            if ($item['kind'] !== 'dir' || preg_match('#^[A-Za-z]:#', $p)) {
                continue;
            }
            $now = array_map('strval', (array) ($options['processes'][$p] ?? []));
            $pids = array_map(fn (string $d) => (string) preg_replace('/^pid (\d+):.*$/s', '$1', $d), $now);
            $sweeps[] = ['kind' => 'processes', 'what' => "stop what still runs inside $p (TERM, KILL after " . (int) InstallProcesses::GRACE . ' s): '
                . ($now === [] ? 'nothing now, checked again then' : implode('; ', $now)),
                'native' => 'kill -TERM ' . ($pids === [] ? '<pids>' : implode(' ', $pids)) . '; sleep ' . (int) InstallProcesses::GRACE . '; kill -KILL <pids still running>',
                'data' => ['path' => $p]];
        }
        array_splice($items, $after, 0, $sweeps);
        if (!array_filter($dirs, fn ($e) => self::canon((string) $e['path']) === self::canon($real))) {
            $items[] = ['kind' => 'release', 'what' => "$real was there before the installer: released, not removed", 'native' => '', 'data' => ['path' => $real]];
        }
        return $items;
    }

    /** Roots outside an install that a step may have created paths in (Velocity's tree, its certificate folder). */
    /**
     * The units of a journaled systemd.unit event: the unit and every unit file it wrote (a timer and its service).
     * @param array<string,mixed> $e
     * @return list<string>
     */
    public static function unitNames(array $e): array
    {
        $names = [(string) ($e['unit'] ?? '')];
        foreach ((array) ($e['files'] ?? []) as $f) {
            $names[] = basename((string) $f);
        }
        return array_values(array_unique(array_filter($names, fn (string $n) => preg_match('/^exp-[A-Za-z0-9@._-]+\.(service|timer|socket|path)$/', $n) === 1)));
    }

    public static function underAllowedRoot(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            $root = (string) $root;
            $allowed = in_array($root, ['/etc/vc', '/var/lib/vc', '/var/log/vc', '/var/cache/vc', '/run/vc'], true)
                || in_array($root, \Exponential\Installer\Step\Action\StackServe::PACKAGE_ROOTS, true)
                || $root === '/usr/local/lib/exp-install' || (bool) preg_match('#^/.+/\.exp-install$#', $root)
                || (bool) preg_match('#^/.+/config$#', $root);
            if ($allowed && ($path === $root || str_starts_with($path, $root . '/'))) {
                return true;
            }
        }
        return false;
    }

    private function installed(string $pm, string $package): bool
    {
        $argv = match ($pm) {
            'apt' => ['dpkg-query', '-W', '-f=${db:Status-Abbrev}', $package],
            'dnf', 'yum' => ['rpm', '-q', $package],
            'apk' => ['apk', 'info', '-e', $package],
            default => null,
        };
        if ($argv === null) {
            return true;
        }
        $r = $this->runner->run($argv, null, [], null, 30);
        // apt: installed, or removed with its configuration left (rc), which a purge still clears
        return $r->ok() && ($pm !== 'apt' || (trim($r->out) !== '' && !str_starts_with(trim($r->out), 'u')));
    }

    /** The text without the added line and the comment the installer put above it (pure, tested). */
    public static function withoutLine(string $text, string $line, string $comment = ''): string
    {
        $re = '/\n*' . ($comment !== '' ? '(?:' . preg_quote($comment, '/') . '\n)?' : '') . preg_quote($line, '/') . '[ \t]*(\n|$)/';
        return (string) preg_replace($re, "\n", $text);
    }

    /** Files outside an install that a step may have written: web server configuration, the installer's units. */
    public static function removableFile(string $f): bool
    {
        foreach (['#^/etc/apache2/(sites-available|sites-enabled|conf\.d|mods-enabled)/[^/]+$#', '#^/etc/httpd/conf\.d/exp[0-9a-f]{8}\.conf$#',
                  '#^/etc/nginx/(conf\.d|http\.d)/exp[0-9a-f]{8}\.conf$#', '#^/etc/systemd/system/exp[0-9a-f]{8}-fpm\.service$#',
                  '#/\.exp-install/php/[^/]+/php-fpm$#', '#^/etc/systemd/system/exp[0-9a-f]{8}-(caddy|failover)\.(service|timer)$#',
                  '#^/usr/local/lsws/conf/exp-install/exp[0-9a-f]{8}\.conf$#', '#^/usr/local/lsws/conf/vhosts/exp[0-9a-f]{8}/vhconf\.conf$#',
                  '#^/etc/apt/(keyrings|sources\.list\.d)/exp-install-litespeed\.(gpg|list)$#', '#^/etc/yum\.repos\.d/exp-install-litespeed\.repo$#',
                  '#^/etc/pki/rpm-gpg/RPM-GPG-KEY-exp-install-litespeed$#',
                  // Windows: the URL Rewrite MSI the installer kept, a site's web.config and its cron task script
                  '#^[A-Za-z]:\\\\.+\\\\Exponential\\\\installer\\\\downloads\\\\rewrite_amd64_[A-Za-z-]+\.msi$#', '#^[A-Za-z]:\\\\.+[\\\\/]web\.config$#',
                  '#^[A-Za-z]:\\\\.+[\\\\/]var[\\\\/]exp-install[\\\\/]cron\.cmd$#'] as $re) {
            if (preg_match($re, $f)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $packages @return list<string> */
    public static function removeCommand(string $pm, array $packages): array
    {
        return match ($pm) {
            'apt' => ['apt-get', 'purge', '-y', ...$packages],
            // packages the installer added may include ones dnf protects (systemd pulled into a bare container)
            'dnf' => ['dnf', 'remove', '-y', '--setopt=protected_packages=', ...$packages],
            'yum' => ['yum', 'remove', '-y', ...$packages],
            'apk' => ['apk', 'del', ...$packages],
            default => ['true'],
        };
    }

    /** Whether a folder may be removed: the installer's own install, never a system or home folder. */
    public static function removable(string $dir): bool
    {
        $real = realpath($dir);
        if ($real === false || !is_dir($real)) {
            return false;
        }
        $full = $real;
        // Windows: C:\\exp\\x is checked as /exp/x (the drive's root and the profile folders are never removable)
        if (preg_match('#^[A-Za-z]:#', $real)) {
            $winHome = self::canon((string) (getenv('USERPROFILE') ?: ''));
            $real = self::canon($real);
            if (strcasecmp($real, $winHome) === 0) {
                return false;
            }
            $real = (string) substr($real, 2);
            if (preg_match('#^/(windows|users|program files( \(x86\))?|programdata|inetpub)(/|$)#i', $real) && substr_count(trim($real, '/'), '/') < 2) {
                return false;
            }
        }
        if (substr_count(trim($real, '/'), '/') < 1) {
            return false;
        }
        $home = (string) (getenv('HOME') ?: '');
        if ($home !== '' && (realpath($home) ?: $home) === $real) {
            return false;
        }
        if (in_array($real, ['/', '/root', '/home', '/var', '/var/www', '/srv', '/opt', '/usr', '/etc', '/tmp'], true)) {
            return false;
        }
        return is_file("$full/" . Report::DIR . '/report.json') || is_file("$full/var/exp-install.done");
    }

    /**
     * Carries out one item. Returns '' on success or the reason it was not done.
     *
     * @param array{kind:string,what:string,native:string,data:array<string,mixed>} $item
     */
    public function apply(array $item, ?\Closure $onLine = null): string
    {
        $d = $item['data'];
        switch ($item['kind']) {
            case 'commands':
                if ($d['unless_iis_sites'] !== '' && ($argv = $d['undo'][0] ?? []) !== [] && is_file((string) $argv[0])) {
                    // a FastCGI application shared by the installer's sites stays while one of them is left
                    $sites = $this->runner->run([(string) $argv[0], 'list', 'site', '/text:name'], null, [], null, 60);
                    foreach (preg_split('/\R/', trim($sites->out)) ?: [] as $name) {
                        if (str_starts_with(trim($name), $d['unless_iis_sites'])) {
                            return 'kept: the IIS site ' . trim($name) . ' still uses it';
                        }
                    }
                }
                foreach ($d['undo'] as $argv) {
                    $r = $this->runner->run($argv, null, [], $onLine, 1800);
                    if (!in_array($r->exit, $d['ok_exits'], true)) {
                        return implode(' ', $argv) . ' ended with exit ' . $r->exit . ': ' . $r->tail(2);
                    }
                }
                return '';
            case 'stop':
                $r = $this->runner->run(\Exponential\Installer\Support\Shell::argv((string) $d['command']), null, [], $onLine, 120);
                // a service that already stopped is fine
                return '';
            case 'archive':
                if ($d['dump'] !== '') {
                    @mkdir($d['path'] . '/' . Report::DIR, 0700, true);
                    $argv = ['mysqldump', '--single-transaction', (string) $d['dump']];
                    if (!empty($d['db']['user'])) {
                        $argv[] = '--user=' . $d['db']['user'];
                    }
                    $r = !empty($d['zip'])
                        ? $this->runner->run([...$argv, '--result-file=' . $d['path'] . '/' . Report::DIR . '/database.sql'], null, [], $onLine, 1800)
                        : $this->runner->run(['sh', '-c', implode(' ', array_map('escapeshellarg', $argv)) . ' > ' . escapeshellarg($d['path'] . '/' . Report::DIR . '/database.sql')], null, [], $onLine, 1800);
                    if (!$r->ok()) {
                        return 'the database dump failed: ' . $r->tail(2);
                    }
                }
                $what = ['var/storage'];
                if ($d['dump'] !== '') {
                    $what[] = Report::DIR . '/database.sql';
                }
                if (!empty($d['zip'])) {
                    return self::zip((string) $d['path'], $what, (string) $d['archive']);
                }
                // a service that was just told to stop may still write for a moment (a SQLite journal): tried again
                for ($try = 0; $try < 5; $try++) {
                    $r = $this->runner->run(['tar', '-czf', (string) $d['archive'], '-C', (string) $d['path'], ...array_values(array_filter($what, fn ($w) => file_exists($d['path'] . '/' . $w)))], null, [], $onLine, 1800);
                    if ($r->ok()) {
                        return '';
                    }
                    \Exponential\Installer\Support\Heartbeat::sleep(1.0);
                }
                return 'the archive failed: ' . $r->tail(2);
            case 'systemd':
                $this->runner->run(['systemctl', 'disable', '--now', (string) $d['unit']], null, [], $onLine, 120);
                foreach ($d['files'] ?? [] as $f) {
                    if (is_file($f) && str_starts_with($f, '/etc/systemd/system/exp-')) {
                        unlink($f);
                    }
                }
                $this->runner->run(['systemctl', 'daemon-reload'], null, [], null, 60);
                // a service stopped while it ran (the cron job) stays listed as "not-found failed" until it is reset
                $this->runner->run(array_merge(['systemctl', 'reset-failed'], self::unitNames($d)), null, [], null, 60);
                return '';
            case 'crontab':
                $r = $this->runner->run(['crontab', '-l'], null, [], null, 30);
                if (!$r->ok()) {
                    return '';
                }
                $keep = array_filter(explode("\n", $r->out), fn ($l) => !str_contains($l, (string) $d['match']));
                $tmp = tempnam(sys_get_temp_dir(), 'expcron');
                file_put_contents($tmp, implode("\n", $keep) . "\n");
                $r = $this->runner->run(['crontab', $tmp], null, [], null, 30);
                unlink($tmp);
                return $r->ok() ? '' : 'crontab: ' . $r->tail(1);
            case 'drop-db':
                if (!class_exists(\mysqli::class)) {
                    return 'PHP has no mysqli to drop the database';
                }
                mysqli_report(MYSQLI_REPORT_OFF);
                $db = @new \mysqli((string) ($d['host'] ?? 'localhost'), (string) (getenv('EXP_INSTALL_DB_USER') ?: 'root'), (string) (getenv('EXP_INSTALL_DB_PASSWORD') ?: ''));
                if ($db->connect_errno) {
                    return 'cannot connect to drop the database: ' . $db->connect_error;
                }
                $name = (string) $d['name'];
                $ok = preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) && $db->query("DROP DATABASE IF EXISTS `$name`");
                $db->close();
                return $ok ? '' : "cannot drop $name";
            case 'dir':
                $p = (string) $d['path'];
                if (!is_dir($p)) {
                    return '';
                }
                if (!self::removable($p)) {
                    return "$p does not carry the installer's marker: left in place";
                }
                // nothing may write into the folder while it goes (a job started since the plan's own sweep)
                $this->processes()->stop($p, $onLine);
                self::removeTree($p);
                clearstatcache(true, $p);
                if (is_dir($p)) {
                    // a file appeared during the removal: stop what wrote it and remove what is left, once more
                    $onLine && $onLine("something was written into $p during the removal: removing the rest once more");
                    $why = $this->processes()->stop($p, $onLine);
                    \Exponential\Installer\Support\Heartbeat::sleep(1.0);
                    self::removeTree($p);
                    clearstatcache(true, $p);
                    if (is_dir($p)) {
                        return "$p could not be removed completely" . ($why !== '' ? " ($why)" : '');
                    }
                }
                return '';
            case 'processes':
                return $this->processes()->stop((string) $d['path'], $onLine);
            case 'paths':
                // files first, then the folders that are empty, deepest first; a folder with anything else in it stays
                $paths = (array) $d['paths'];
                usort($paths, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
                $kept = [];
                foreach ($paths as $x) {
                    if (is_link($x) || is_file($x)) {
                        @unlink($x);
                    }
                }
                foreach ($paths as $x) {
                    // a web server's own state folder the installer's packages created: what the server wrote there
                    // at run time (temporary request bodies) goes with it
                    if (is_dir($x) && !is_link($x) && in_array($x, ['/var/lib/nginx', '/var/lib/httpd', '/var/lib/apache2', '/usr/local/lsws'], true)) {
                        self::removeTree($x);
                    }
                }
                foreach ($paths as $x) {
                    if (is_dir($x) && !is_link($x) && !@rmdir($x)) {
                        $kept[] = $x;
                    }
                }
                return $kept === [] ? '' : 'kept (not empty): ' . implode(', ', array_slice($kept, 0, 3));
            case 'reload':
                $this->runner->run(\Exponential\Installer\Support\Shell::argv((string) $d['command']), null, [], $onLine, 120);
                return '';
            case 'files':
                if (($d['unit'] ?? '') !== '') {
                    $this->runner->run(['systemctl', 'disable', '--now', (string) $d['unit']], null, [], $onLine, 120);
                }
                $left = [];
                foreach ((array) $d['files'] as $f) {
                    if ((is_file($f) || is_link($f)) && !@unlink($f)) {
                        $left[] = $f;
                    }
                }
                if (($d['unit'] ?? '') !== '') {
                    $this->runner->run(['systemctl', 'daemon-reload'], null, [], null, 60);
                }
                return $left === [] ? '' : 'cannot remove ' . implode(', ', $left);
            case 'packages':
                // the folders these packages own: the package manager may leave them behind empty
                $list = match ((string) $d['pm']) {
                    'apt' => ['dpkg', '-L', ...(array) $d['packages']],
                    'dnf', 'yum' => ['rpm', '-ql', ...(array) $d['packages']],
                    default => null,
                };
                $owned = [];
                if ($list !== null) {
                    foreach (preg_split('/\R/', $this->runner->run($list, null, [], null, 120)->out) ?: [] as $f) {
                        $f = trim($f);
                        if ($f !== '' && $f[0] === '/' && is_dir($f) && !is_link($f)) {
                            $owned[] = $f;
                        }
                    }
                }
                // only what is still installed: an earlier run's list (journals stay) names packages that went already,
                // and apt does not even know a package whose repository went with it
                $still = array_values(array_filter((array) $d['packages'], fn ($p) => $this->installed((string) $d['pm'], (string) $p)));
                if ($still === []) {
                    return '';
                }
                $r = $this->runner->run(self::removeCommand((string) $d['pm'], $still), null, ['DEBIAN_FRONTEND' => 'noninteractive'], $onLine, 1200);
                usort($owned, fn ($a, $b) => strlen($b) <=> strlen($a));
                $owner = (string) $d['pm'] === 'apt' ? ['dpkg', '-S'] : ['rpm', '-qf'];
                foreach (array_unique($owned) as $dir) {
                    // only when empty and no package still installed owns it
                    if (is_dir($dir) && (scandir($dir) ?: []) === ['.', '..'] && !$this->runner->run([...$owner, $dir], null, [], null, 30)->ok()) {
                        @rmdir($dir);
                    }
                }
                return $r->ok() ? '' : 'the package manager: ' . $r->tail(2);
            case 'restore':
                return @copy((string) $d['backup'], (string) $d['path']) ? '' : "cannot restore {$d['path']}";
            case 'unline':
                $others = array_values(array_filter(glob(rtrim((string) ($d['unless_dir_has'] ?? ''), '/') . '/*.conf') ?: [], fn ($f) => $f !== ($d['own'] ?? '')));
                if ($others !== [] || !is_file((string) $d['path'])) {
                    return '';
                }
                file_put_contents((string) $d['path'], self::withoutLine((string) file_get_contents((string) $d['path']), (string) $d['line_added'], (string) ($d['comment'] ?? '')));
                return '';
            case 'dirs':
                $folders = (array) $d['dirs'];
                usort($folders, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
                foreach ($folders as $x) {
                    if (is_dir($x) && !is_link($x)) {
                        @rmdir($x); // a folder with anything in it stays
                    }
                }
                return '';
            case 'nft':
                // not there (the primary was serving): nothing to do
                $this->runner->run(['nft', 'delete', 'table', 'inet', (string) $d['table']], null, [], null, 30);
                return '';
            case 'relink':
                if (is_link((string) $d['path']) || file_exists((string) $d['path'])) {
                    return '';
                }
                return @symlink((string) $d['link_target'], (string) $d['path']) ? '' : "cannot put back {$d['path']}";
            case 'release':
                return '';
        }
        return 'unknown item ' . $item['kind'];
    }

    /**
     * The data as a zip (Windows): the given entries under $root, relative names with forward slashes, never following
     * a link out of the tree. Tried again for a moment: a FastCGI process that was just stopped may still hold a file.
     *
     * @param list<string> $what
     */
    public static function zip(string $root, array $what, string $archive): string
    {
        if (!class_exists(\ZipArchive::class)) {
            return 'the archive needs PHP\'s zip extension (extension=zip in php.ini)';
        }
        $error = '';
        for ($try = 0; $try < 5; $try++) {
            $zip = new \ZipArchive();
            if ($zip->open($archive, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                return "cannot write $archive";
            }
            $error = '';
            foreach ($what as $w) {
                $base = rtrim($root, '/\\') . '/' . $w;
                if (is_file($base)) {
                    if (!$zip->addFile($base, $w)) {
                        $error = "cannot add $w";
                    }
                    continue;
                }
                if (!is_dir($base)) {
                    continue;
                }
                $zip->addEmptyDir($w);
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
                foreach ($it as $f) {
                    /** @var \SplFileInfo $f */
                    if ($f->isLink()) {
                        continue;
                    }
                    $name = $w . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($base) + 1));
                    if ($f->isDir()) {
                        $zip->addEmptyDir($name);
                    } elseif (!$zip->addFile($f->getPathname(), $name)) {
                        $error = "cannot add $name";
                    }
                }
            }
            if ($zip->close() && $error === '') {
                return '';
            }
            $error = $error ?: 'the zip could not be written: ' . $zip->getStatusString();
            \Exponential\Installer\Support\Heartbeat::sleep(1.0);
        }
        return 'the archive failed: ' . $error;
    }

    /** Depth first, never following a symbolic link out of the tree. */
    private static function removeTree(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isLink() || !$f->isDir()) {
                // Windows refuses to delete a read-only file (a checkout's packed objects): clear the flag first
                if (DIRECTORY_SEPARATOR === '\\' && !$f->isLink()) {
                    @chmod($f->getPathname(), 0666);
                }
                @unlink($f->getPathname());
            } else {
                @rmdir($f->getPathname());
            }
        }
        @rmdir($dir);
    }
}
