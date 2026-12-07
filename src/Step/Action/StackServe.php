<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Stack\Vhost;
use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Support\Heartbeat;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * Serves a site with Apache + PHP-FPM, nginx + PHP-FPM or OpenLiteSpeed + PHP-FPM (stack apache-fpm, nginx-fpm or
 * openlitespeed). OpenLiteSpeed comes from LiteSpeed's own package repository (its signing key pinned by sha256 here);
 * it reaches PHP through the site's PHP-FPM pool like the other two, so every stack runs the same PHP.
 *
 * - The web server comes from the distribution when it is missing; the exact packages that arrive are journaled, so
 *   an uninstall removes those and no other.
 * - PHP-FPM: the distribution's FPM of the system PHP, or the static FPM build of the installer's static PHP
 *   (sha256 from the signed manifest). One pool per site, run as the install's owner, on its own socket, by its own
 *   master: a systemd unit, or a plain process where there is no systemd (containers, development).
 * - The virtual host carries the kernel's own rules (Vhost); the configuration is tested (apache2ctl configtest,
 *   httpd -t, nginx -t) before the server reloads, and taken out again when the test fails.
 * - It exports its services with their native commands, for the report, the service commands and uninstall.
 */
final class StackServe extends BaseAction
{
    /** Where a package manager may create folders of its own while installing. */
    public const DIR_ROOTS = ['/usr', '/etc', '/var/lib', '/root'];

    /**
     * Every folder under the roots (no files, never following a link), at most 200000.
     *
     * @param list<string> $roots
     * @return list<string>
     */
    public static function directories(array $roots): array
    {
        $out = [];
        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($it as $f) {
                /** @var \SplFileInfo $f */
                if ($f->isDir() && !$f->isLink()) {
                    $out[] = $f->getPathname();
                    if (count($out) > 200000) {
                        break 2;
                    }
                }
            }
        }
        return $out;
    }

    /** Where the web server packages put files of their own outside the package database. */
    public const PACKAGE_ROOTS = ['/var/www', '/var/lib/apache2', '/var/lib/nginx', '/var/lib/httpd', '/usr/share/nginx', '/usr/share/httpd', '/etc/apache2', '/etc/nginx', '/etc/httpd', '/etc/systemd', self::OLS_ROOT,
        // what OpenLiteSpeed's package scripts leave outside its tree: SysV links, the backups of the user files its
        // lsadm user changed, and the WebAdmin certificate request written where the script ran
        '/etc/init.d', '/etc/rc0.d', '/etc/rc1.d', '/etc/rc2.d', '/etc/rc3.d', '/etc/rc4.d', '/etc/rc5.d', '/etc/rc6.d',
        '/etc/passwd-', '/etc/group-', '/etc/shadow-', '/etc/gshadow-', '/webadmin.csr'];

    /** Where OpenLiteSpeed lives (its packages install there, whatever the distribution). */
    public const OLS_ROOT = '/usr/local/lsws';

    /**
     * LiteSpeed's package repository: the signing key's URL and sha256 (checked before the key is trusted), the
     * repository line. Debian's and Ubuntu's Release files are signed with the RSA key
     * 3E892522DB44E1B063D366C5011AA62DEDA1F085.
     */
    public const LITESPEED_REPO = [
        'apt' => ['key' => 'https://rpms.litespeedtech.com/debian/lst_repo.gpg', 'sha256' => '186cd78298b9349134c38130f48b015e87fc228b9a9ca9aeb0c65e47630ed2d5',
                  'keyring' => '/etc/apt/keyrings/exp-install-litespeed.gpg', 'list' => '/etc/apt/sources.list.d/exp-install-litespeed.list'],
    ];

    public static function label(string $stack): string
    {
        return ['apache-fpm' => 'Apache', 'nginx-fpm' => 'nginx', 'openlitespeed' => 'OpenLiteSpeed'][$stack] ?? $stack;
    }

    public function name(): string
    {
        return 'stack.serve';
    }

    public function schema(): array
    {
        $s = ['type' => 'string'];
        return self::object(['path' => $s, 'url' => $s, 'stack' => ['enum' => ['apache-fpm', 'nginx-fpm', 'openlitespeed']], 'server_name' => $s,
            'beside' => ['type' => 'boolean'], 'extra_ports' => ['type' => 'array', 'items' => ['type' => 'integer']],
            // a DFS cluster node: the kernel's cluster gateway in the vhost; php_admin: values of the site's PHP-FPM pool
            'cluster' => ['type' => 'boolean'], 'php_admin' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]], ['path', 'url', 'stack']);
    }

    public function describe(array $with): string
    {
        return self::label((string) $with['stack']) . " with PHP-FPM serves {$with['url']}";
    }

    public static function id(string $path): string
    {
        return 'exp' . substr(sha1(rtrim($path, '/')), 0, 8);
    }

    /**
     * Where things go on this distribution family. The commands call the server binary itself where the distribution's
     * control script would go through systemctl (apachectl on RHEL does), so they also work without systemd.
     *
     * @return array{packages:list<string>,vhost:string,enable_link:?string,service:string,web_user:string,web_group?:string,test:list<string>,reload:list<string>,start:list<string>,stop:list<string>}
     */
    public static function layout(string $stack, string $pm, string $id): array
    {
        if ($stack === 'openlitespeed') {
            // the server configuration includes conf/exp-install; the site's vhconf.conf sits where OpenLiteSpeed keeps
            // its virtual hosts. It runs as nobody (nogroup on Debian), and its control script reloads gracefully.
            $ctl = self::OLS_ROOT . '/bin/lswsctrl';
            return ['packages' => ['openlitespeed'], 'vhost' => self::OLS_ROOT . "/conf/exp-install/$id.conf", 'enable_link' => null, 'service' => 'lshttpd',
                'web_user' => 'nobody', 'web_group' => $pm === 'apt' ? 'nogroup' : 'nobody',
                'test' => [self::OLS_ROOT . '/bin/openlitespeed', '-t'], 'reload' => [$ctl, 'restart'], 'start' => [$ctl, 'start'], 'stop' => [$ctl, 'stop']];
        }
        $apache = $stack === 'apache-fpm';
        return match ($pm) {
            'apt' => $apache
                ? ['packages' => ['apache2'], 'vhost' => "/etc/apache2/sites-available/$id.conf", 'enable_link' => "/etc/apache2/sites-enabled/$id.conf", 'service' => 'apache2', 'web_user' => 'www-data',
                   'test' => ['apache2ctl', 'configtest'], 'reload' => ['apache2ctl', 'graceful'], 'start' => ['apache2ctl', 'start'], 'stop' => ['apache2ctl', 'stop']]
                : ['packages' => ['nginx'], 'vhost' => "/etc/nginx/conf.d/$id.conf", 'enable_link' => null, 'service' => 'nginx', 'web_user' => 'www-data',
                   'test' => ['nginx', '-t'], 'reload' => ['nginx', '-s', 'reload'], 'start' => ['nginx'], 'stop' => ['nginx', '-s', 'quit']],
            'apk' => $apache
                ? ['packages' => ['apache2', 'apache2-proxy'], 'vhost' => "/etc/apache2/conf.d/$id.conf", 'enable_link' => null, 'service' => 'apache2', 'web_user' => 'apache',
                   'test' => ['httpd', '-t'], 'reload' => ['httpd', '-k', 'graceful'], 'start' => ['httpd', '-k', 'start'], 'stop' => ['httpd', '-k', 'stop']]
                : ['packages' => ['nginx'], 'vhost' => "/etc/nginx/http.d/$id.conf", 'enable_link' => null, 'service' => 'nginx', 'web_user' => 'nginx',
                   'test' => ['nginx', '-t'], 'reload' => ['nginx', '-s', 'reload'], 'start' => ['nginx'], 'stop' => ['nginx', '-s', 'quit']],
            default => $apache
                ? ['packages' => ['httpd'], 'vhost' => "/etc/httpd/conf.d/$id.conf", 'enable_link' => null, 'service' => 'httpd', 'web_user' => 'apache',
                   'test' => ['httpd', '-t'], 'reload' => ['httpd', '-k', 'graceful'], 'start' => ['httpd', '-k', 'start'], 'stop' => ['httpd', '-k', 'stop']]
                : ['packages' => ['nginx'], 'vhost' => "/etc/nginx/conf.d/$id.conf", 'enable_link' => null, 'service' => 'nginx', 'web_user' => 'nginx',
                   'test' => ['nginx', '-t'], 'reload' => ['nginx', '-s', 'reload'], 'start' => ['nginx'], 'stop' => ['nginx', '-s', 'quit']],
        };
    }

    /** The distribution's FPM of a system PHP: its package and binary. @return array{package:string,binary:string} */
    public static function systemFpm(string $pm, string $phpVersion): array
    {
        $xy = implode('.', array_slice(explode('.', $phpVersion), 0, 2));
        return match ($pm) {
            'apt' => ['package' => "php$xy-fpm", 'binary' => "/usr/sbin/php-fpm$xy"],
            'apk' => ['package' => 'php' . str_replace('.', '', $xy) . '-fpm', 'binary' => '/usr/sbin/php-fpm' . str_replace('.', '', $xy)],
            default => ['package' => 'php-fpm', 'binary' => '/usr/sbin/php-fpm'],
        };
    }

    public function check(array $with, Context $context): Check
    {
        $id = self::id((string) (realpath($with['path']) ?: $with['path']));
        $l = self::layout($with['stack'], (string) $context->facts->get('package_manager'), $id);
        // a few tries: a node that has just joined a cluster can answer one request with an error while the shared
        // caches are being made, and that is no reason to serve the site anew
        for ($i = 0; is_file($l['vhost']) && $i < 5; $i++) {
            if (!$this->answers($context, rtrim($with['url'], '/') . '/')) {
                Heartbeat::sleep(1.0);
                continue;
            }
            return Check::done($l['service'] . ' serves the site', ['engine' => $with['stack'], 'services' => $this->services($with, $context)]);
        }
        return Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        if (!$context->facts->get('root')) {
            throw new StepFailed('Setting up ' . $this->describe($with) . ' needs root', ErrorClass::PERMISSION, 'Run the installer as root, or use --serve=php for a development install.');
        }
        $path = (string) (realpath($with['path']) ?: $with['path']);
        $id = self::id($path);
        $pm = (string) $context->facts->get('package_manager');
        $l = self::layout($with['stack'], $pm, $id);
        $systemd = (bool) $context->facts->get('systemd');

        // 1. the web server and the system PHP's FPM, from the distribution when missing; a new web server would
        //    listen on 80 with the distribution's default site, so a port already held by another server stops here
        $installedServers = (array) ($context->facts->get('web_servers') ?? []);
        $binaries = self::binaries((string) $with['stack']);
        $beside = !empty($with['beside']);
        // OpenLiteSpeed's own defaults listen on 8088 and 7080 (WebAdmin), never on 80/443
        if (!$beside && $with['stack'] !== 'openlitespeed' && array_intersect($binaries, $installedServers) === []) {
            foreach ([80, 443] as $p) {
                $holder = (string) (((array) ($context->facts->get('listeners') ?? []))[$p] ?? '');
                if ($holder !== '' && !in_array($holder, $binaries, true)) {
                    throw new StepFailed("Port $p is held by $holder: a newly installed " . ($with['stack'] === 'apache-fpm' ? 'Apache' : 'nginx') . ' would not start beside it',
                        ErrorClass::SERVE, "Use the server that holds it (--set=serve=" . (in_array($holder, ['apache2', 'httpd'], true) ? 'apache-fpm' : 'nginx-fpm') . '), or Velocity (Exponential 6.0.15+, --set=serve=qbix).');
                }
            }
        }
        $fpm = $this->fpmBinary($context, $pm);
        if ($with['stack'] === 'openlitespeed' && !is_file(self::OLS_ROOT . '/bin/openlitespeed')) {
            $this->litespeedRepository($context, $pm);
        }
        $want = $l['packages'];
        if ($fpm['package'] !== '') {
            $want[] = $fpm['package'];
        }
        $this->ensurePackages($context, $pm, $want);
        if (!is_file($fpm['binary'])) {
            throw new StepFailed("No PHP-FPM at {$fpm['binary']}", ErrorClass::PACKAGE_MANAGER);
        }
        // beside another web server (a server switch): the distribution's own listeners on 80/443 that the other one
        // holds are taken out, journaled with a backup, so this server starts; uninstall puts them back
        $listenDefault = $beside && $with['stack'] !== 'openlitespeed' && self::freeDefaultPorts($with['stack'], $pm, $binaries, (array) ($context->facts->get('listeners') ?? []), $context) !== [];

        // 2. the site's FPM pool and its master
        $site = self::site($with, $path, $l['web_user'], $listenDefault, $l['web_group'] ?? '');
        $owner = $site['php_user'];
        @mkdir("$path/var/exp-install", 0700, true);
        @mkdir("$path/var/log", 0775, true);
        $fpmConf = "$path/var/exp-install/php-fpm.conf";
        $sharedPool = $beside && @filetype($site['socket']) === 'socket';
        if ($sharedPool) {
            // the site's pool already runs for the other web server (a switch between the Apache and nginx stacks):
            // it keeps running; its socket belongs to this server's user and stays in the other one's group until
            // the switch is over, and the configuration names this server's user for the next start
            self::socketFor($site['socket'], $l['web_user'], self::socketOwner($site['socket']));
        }
        file_put_contents($fpmConf, Vhost::fpm($site, "/run/$id-fpm.pid", "$path/var/log/php-fpm.log"));
        $created = [];
        if ($sharedPool) {
            // nothing to start: the pool runs
        } elseif ($systemd) {
            $unit = "/etc/systemd/system/$id-fpm.service";
            file_put_contents($unit, Vhost::fpmUnit($id, $fpm['binary'], $fpmConf, $path, $owner === 'root'));
            $created[] = $unit;
            $context->journal->log('created', ['kind' => 'files', 'files' => [$unit], 'unit' => "$id-fpm.service"]);
            $this->exec($context, ['systemctl', 'daemon-reload'], ErrorClass::SYSTEMD);
            $this->exec($context, ['systemctl', 'enable', '--now', "$id-fpm.service"], ErrorClass::SYSTEMD);
        } else {
            $pid = $context->runner->spawn([$fpm['binary'], '--nodaemonize', ...($owner === 'root' ? ['--allow-to-run-as-root'] : []), '--fpm-config', $fpmConf], $path, [], "$path/var/log/php-fpm.log");
            $context->journal->log('spawn', ['what' => 'php-fpm', 'pid' => $pid]);
        }
        for ($i = 0; $i < 40 && @filetype($site['socket']) !== 'socket'; $i++) {
            Heartbeat::sleep(0.25);
        }
        if (@filetype($site['socket']) !== 'socket') {
            throw new StepFailed("PHP-FPM did not open {$site['socket']} (see $path/var/log/php-fpm.log)", ErrorClass::SERVE);
        }

        // 3. the virtual host, tested before the server reloads
        $dirsBefore = array_values(array_filter(array_map('dirname', array_keys(self::configFiles($with['stack'], $l, $site))), 'is_dir'));
        $files = self::writeConfig($with['stack'], $l, $site);
        $newDirs = array_values(array_diff(array_unique(array_map('dirname', $files)), $dirsBefore));
        if ($newDirs !== []) {
            $context->journal->log('created', ['kind' => 'dirs', 'dirs' => $newDirs, 'by' => 'the site\'s web server configuration']);
        }
        if ($with['stack'] === 'openlitespeed') {
            self::olsInclude($context, $l['vhost']);
        }
        $context->journal->log('created', ['kind' => 'files', 'files' => $files]);
        if ($pm === 'apt' && $with['stack'] === 'apache-fpm') {
            $before = \Exponential\Installer\Step\Action\ExponentialServe::snapshot(['/etc/apache2/mods-enabled']);
            $this->exec($context, ['a2enmod', '-q', 'proxy_fcgi', 'rewrite'], ErrorClass::SERVE);
            $new = array_values(array_diff(\Exponential\Installer\Step\Action\ExponentialServe::snapshot(['/etc/apache2/mods-enabled']), $before));
            if ($new !== []) {
                $context->journal->log('created', ['kind' => 'files', 'files' => $new]);
            }
        }
        $test = $context->runner->run($l['test'], null, [], null, 60);
        if (!self::configOk((string) $with['stack'], $test)) {
            foreach ($files as $f) {
                @unlink($f);
            }
            if ($l['enable_link'] !== null && is_link($l['enable_link'])) {
                @unlink($l['enable_link']);
            }
            throw new StepFailed('The web server refuses the configuration: ' . $test->tail(4), ErrorClass::SERVE);
        }
        if ($systemd) {
            $this->exec($context, ['systemctl', 'enable', '--now', $l['service']], ErrorClass::SYSTEMD);
            $this->exec($context, ['systemctl', 'reload', $l['service']], ErrorClass::SYSTEMD);
        } else {
            $running = $context->runner->run($l['reload'], null, [], null, 60);
            if (!$running->ok()) {
                $this->exec($context, $l['start'], ErrorClass::SERVE);
            }
        }

        // 4. it answers
        for ($i = 0; $i < 60; $i++) {
            if ($this->answers($context, rtrim($with['url'], '/') . '/')) {
                return new Outcome(self::label((string) $with['stack']) . " with PHP-FPM serves {$with['url']}", ['vhost' => $l['vhost']],
                    ['engine' => $with['stack'], 'services' => $this->services($with, $context), 'vhost' => $l['vhost'], 'listen_default' => $listenDefault]);
            }
            Heartbeat::sleep(0.5);
        }
        throw new StepFailed("The site does not answer at {$with['url']} through {$l['service']}", ErrorClass::SERVE);
    }

    /**
     * The site as the configuration builders take it (Vhost).
     *
     * @return array{id:string,root:string,server_name:string,port:int,socket:string,php_user:string,web_user:string,web_group?:string,htaccess:string,front_controllers:list<string>,extra_ports:list<int>,listen_default:bool,cluster:bool,php_admin:array<string,string>}
     */
    public static function site(array $with, string $path, string $webUser, bool $listenDefault, string $webGroup = ''): array
    {
        $id = self::id($path);
        return ($webGroup !== '' ? ['web_group' => $webGroup] : []) + [
            'id' => $id, 'root' => $path, 'server_name' => (string) (($with['server_name'] ?? '') ?: (parse_url((string) $with['url'], PHP_URL_HOST) ?: 'localhost')),
            'port' => (int) (parse_url((string) $with['url'], PHP_URL_PORT) ?: 80), 'socket' => "/run/$id-fpm.sock",
            'php_user' => function_exists('posix_getpwuid') ? (string) (posix_getpwuid((int) @fileowner($path))['name'] ?? 'root') : 'root',
            'web_user' => $webUser,
            'htaccess' => (string) @file_get_contents("$path/.htaccess_root"), 'front_controllers' => Vhost::frontControllers($path),
            'extra_ports' => array_values(array_map('intval', (array) ($with['extra_ports'] ?? []))), 'listen_default' => $listenDefault,
            'cluster' => !empty($with['cluster']), 'php_admin' => array_map('strval', array_filter((array) ($with['php_admin'] ?? []), fn ($v) => $v !== '' && $v !== null)),
        ];
    }

    /** The user that owns a socket now (the web server that uses it). */
    public static function socketOwner(string $socket): string
    {
        $uid = @fileowner($socket);
        if ($uid === false || !function_exists('posix_getpwuid')) {
            return '';
        }
        return (string) (posix_getpwuid($uid)['name'] ?? '');
    }

    /**
     * Gives the pool's socket to $user, in $groupOf's group (the other web server during a switch; $user's own group
     * otherwise), mode 0660: both servers reach PHP-FPM, nobody else does.
     */
    public static function socketFor(string $socket, string $user, string $groupOf = ''): void
    {
        if (@filetype($socket) !== 'socket' || !function_exists('posix_getpwnam')) {
            return;
        }
        $pw = posix_getpwnam($groupOf !== '' ? $groupOf : $user);
        @chown($socket, $user);
        if (is_array($pw)) {
            @chgrp($socket, (int) $pw['gid']);
        }
        @chmod($socket, 0660);
    }

    /**
     * Where a distribution's own configuration listens on 80 or 443, which another web server holds: those listeners
     * are taken out so this server can start beside it. Each change is journaled (a backup, or the link's target) and
     * put back by uninstall. Returns the files changed.
     *
     * @param list<string> $binaries
     * @param array<int,string> $listeners
     * @return list<string>
     */
    public static function freeDefaultPorts(string $stack, string $pm, array $binaries, array $listeners, Context $context): array
    {
        // beside another server, 80 and 443 are taken out unless this server itself holds them: a listener the host
        // facts could not name (no ss, a process of another user) must not stop the start
        $held = array_values(array_filter([80, 443], fn ($p) => !in_array((string) ($listeners[$p] ?? ''), $binaries, true)));
        if ($held === []) {
            return [];
        }
        $changed = [];
        foreach (self::defaultListenFiles($stack, $pm) as $file => $how) {
            if ($how === 'link') {
                if (is_link($file)) {
                    $target = (string) readlink($file);
                    $context->journal->log('changed', ['path' => $file, 'link_target' => $target, 'why' => 'the default site listens on a port another web server holds']);
                    @unlink($file);
                    $changed[] = $file;
                }
                continue;
            }
            if (!is_file($file)) {
                continue;
            }
            $text = (string) file_get_contents($file);
            $new = self::withoutListen($text, $held, $how);
            if ($new === $text) {
                continue;
            }
            $backup = self::backup($file, $context->journal->runId);
            $context->journal->log('changed', ['path' => $file, 'backup' => $backup, 'why' => 'listens on ' . implode(', ', $held) . ', which another web server holds']);
            file_put_contents($file, $new);
            $changed[] = $file;
        }
        return $changed;
    }

    /** The distribution files whose default listeners can collide: 'link' (an enabled default site), 'apache' or 'nginx' (Listen lines). @return array<string,string> */
    public static function defaultListenFiles(string $stack, string $pm): array
    {
        if ($stack === 'apache-fpm') {
            return match ($pm) {
                'apt' => ['/etc/apache2/ports.conf' => 'apache'],
                'apk' => ['/etc/apache2/httpd.conf' => 'apache'],
                default => ['/etc/httpd/conf/httpd.conf' => 'apache', '/etc/httpd/conf.d/ssl.conf' => 'apache'],
            };
        }
        return match ($pm) {
            'apt' => ['/etc/nginx/sites-enabled/default' => 'link'],
            'apk' => ['/etc/nginx/http.d/default.conf' => 'nginx'],
            default => ['/etc/nginx/nginx.conf' => 'nginx'],
        };
    }

    /** The text with every Listen / listen line on one of the ports commented out (pure, tested). @param list<int> $ports */
    public static function withoutListen(string $text, array $ports, string $how): string
    {
        $alt = implode('|', array_map('intval', $ports));
        $re = $how === 'apache'
            ? '/^(\s*)(Listen\s+(?:\S+:)?(?:' . $alt . ')(?:\s+\S+)?\s*)$/m'
            : '/^(\s*)(listen\s+(?:\[::\]:|[0-9.]+:)?(?:' . $alt . ')\b[^;]*;\s*)$/m';
        $out = (string) preg_replace($re, '$1# exp-install (another web server holds this port): $2', $text, -1, $count);
        if ($how === 'nginx' && $count > 0) {
            // an nginx server block without any listen listens on port 80 after all: it gets one that takes no port
            $out = (string) preg_replace('/^(\s*)(# exp-install \(another web server holds this port\): listen[^\n]*\n)/m',
                "$1$2$1listen unix:/run/exp-install-nginx-default.sock; # put in by exp-install: this default server takes no port\n", $out, 1);
        }
        return $out;
    }

    /** A copy of $file under the installer's state folder, for uninstall to restore. */
    public static function backup(string $file, string $runId): string
    {
        $dir = \Exponential\Installer\Run\Journal::stateDir() . '/backups/' . $runId;
        @mkdir($dir, 0700, true);
        $to = $dir . '/' . str_replace('/', '%', ltrim($file, '/'));
        copy($file, $to);
        return $to;
    }

    /** @return array{package:string,binary:string} */
    private function fpmBinary(Context $context, string $pm): array
    {
        if (!$context->facts->get('php_static')) {
            return self::systemFpm($pm, (string) $context->facts->get('php_version'));
        }
        // the static FPM next to the static PHP, from the signed manifest
        $dir = dirname($context->php());
        $binary = "$dir/php-fpm";
        if (!is_file($binary)) {
            $platform = $context->facts->get('os') . '-' . $context->facts->get('arch');
            $pin = $context->vars['manifest']['php_fpm'][$platform] ?? null;
            if (!is_array($pin)) {
                throw new StepFailed("The manifest names no PHP-FPM build for $platform", ErrorClass::PACKAGE_MANAGER, 'Install the distribution\'s PHP and PHP-FPM, or use Velocity.');
            }
            $tar = ($context->vars['cache_dir'] ?? sys_get_temp_dir()) . '/php-fpm-' . substr($pin['sha256'], 0, 12) . '.tar.gz';
            @mkdir(dirname($tar), 0700, true);
            try {
                $context->http->download($pin['url'], $tar, $pin['sha256'], $context->progress('PHP-FPM'));
            } catch (\Exponential\Installer\Support\ChecksumMismatch $e) {
                throw new StepFailed($e->getMessage(), ErrorClass::CHECKSUM);
            }
            $this->exec($context, ['tar', '-xzf', $tar, '-C', $dir, 'php-fpm'], ErrorClass::PACKAGE_MANAGER);
            chmod($binary, 0755);
            $context->journal->log('created', ['kind' => 'files', 'files' => [$binary]]);
        }
        return ['package' => '', 'binary' => $binary];
    }

    /** Installs what is missing and journals exactly the packages that arrived (dependencies included). @param list<string> $packages */
    private function ensurePackages(Context $context, string $pm, array $packages): void
    {
        $list = self::installedPackages($context, $pm);
        $missing = array_values(array_filter($packages, fn ($p) => !in_array($p, $list, true)));
        if ($missing === []) {
            return;
        }
        if ($pm === '') {
            throw new StepFailed('No package manager to install ' . implode(', ', $missing), ErrorClass::PACKAGE_MANAGER);
        }
        if ($pm === 'apt') {
            $this->exec($context, ['apt-get', 'update', '-q'], ErrorClass::PACKAGE_MANAGER, null, ['DEBIAN_FRONTEND' => 'noninteractive'], 600);
        }
        $roots = self::PACKAGE_ROOTS;
        $before = ExponentialServe::snapshot($roots);
        $dirsBefore = self::directories(self::DIR_ROOTS);
        $this->exec($context, PkgEnsure::command($pm, $missing), ErrorClass::PACKAGE_MANAGER, null, ['DEBIAN_FRONTEND' => 'noninteractive'], 1200);
        $arrived = array_values(array_diff(self::installedPackages($context, $pm), $list));
        // what the packages' own scripts create and their removal leaves behind (a default page, a state folder):
        // journaled before the packages, so uninstall removes the packages first and then whatever of it is left
        $paths = array_values(array_diff(ExponentialServe::snapshot($roots), $before));
        if ($paths !== []) {
            $context->journal->log('created', ['kind' => 'paths', 'roots' => $roots, 'paths' => $paths, 'by' => 'the web server packages']);
        }
        // folders the package manager made without any package owning them (an RPM makes the parents of its files):
        // removed by uninstall only when they are empty again after the packages are gone
        $dirs = array_values(array_filter(array_diff(self::directories(self::DIR_ROOTS), $dirsBefore), fn ($d) => !in_array($d, $paths, true)));
        if ($dirs !== []) {
            $context->journal->log('created', ['kind' => 'dirs', 'dirs' => $dirs, 'by' => 'the web server packages']);
        }
        if ($arrived !== []) {
            $context->journal->log('created', ['kind' => 'packages', 'pm' => $pm, 'packages' => $arrived]);
        }
    }

    /** @return list<string> */
    public static function installedPackages(Context $context, string $pm): array
    {
        $argv = match ($pm) {
            'apt' => ['dpkg-query', '-W', '-f=${db:Status-Abbrev} ${Package}\n'],
            'dnf', 'yum' => ['rpm', '-qa', '--qf', 'ii %{NAME}\n'],
            'apk' => ['apk', 'info'],
            default => null,
        };
        if ($argv === null) {
            return [];
        }
        $r = $context->runner->run($argv, null, [], null, 120);
        $out = [];
        foreach (preg_split('/\R/', $r->out) ?: [] as $line) {
            $line = trim($line);
            if ($pm === 'apk') {
                if ($line !== '') {
                    $out[] = $line;
                }
            } elseif (preg_match('/^ii\s+(\S+)/', $line, $m)) {
                $out[] = $m[1];
            }
        }
        return $out;
    }

    /**
     * Whether a configuration test passed. openlitespeed -t ends with a non-zero status on warnings as well (a folder
     * owned by root, for one): only an [ERROR] line counts there.
     */
    public static function configOk(string $stack, \Exponential\Installer\Support\ProcessResult $r): bool
    {
        if ($stack === 'openlitespeed') {
            return !preg_match('/\[ERROR\]/', $r->out . "\n" . $r->err);
        }
        return $r->ok();
    }

    /** The process names a stack's web server listens under. @return list<string> */
    public static function binaries(string $stack): array
    {
        return match ($stack) {
            'apache-fpm' => ['apache2', 'httpd'],
            'openlitespeed' => ['openlitespeed', 'lshttpd', 'litespeed'],
            default => ['nginx'],
        };
    }

    /**
     * The configuration files of a stack for a site, path => text (pure): the vhost of Apache or nginx; OpenLiteSpeed's
     * server-level file (virtual host and listeners) and its vhconf.conf.
     *
     * @param array<string,mixed> $l
     * @param array<string,mixed> $site
     * @return array<string,string>
     */
    public static function configFiles(string $stack, array $l, array $site): array
    {
        if ($stack === 'openlitespeed') {
            $vhconf = self::OLS_ROOT . "/conf/vhosts/{$site['id']}/vhconf.conf";
            return [$vhconf => Vhost::olsVhost($site), (string) $l['vhost'] => Vhost::olsServer($site, $vhconf)];
        }
        return [(string) $l['vhost'] => $stack === 'apache-fpm' ? Vhost::apache($site) : Vhost::nginx($site)];
    }

    /**
     * Writes the configuration (the enable link of Debian's Apache included) and returns the files written.
     *
     * @param array<string,mixed> $l
     * @param array<string,mixed> $site
     * @return list<string>
     */
    public static function writeConfig(string $stack, array $l, array $site): array
    {
        $files = [];
        foreach (self::configFiles($stack, $l, $site) as $file => $text) {
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, $text);
            $files[] = $file;
        }
        if ($l['enable_link'] !== null && !file_exists((string) $l['enable_link'])) {
            @symlink((string) $l['vhost'], (string) $l['enable_link']);
            $files[] = (string) $l['enable_link'];
        }
        return $files;
    }

    /** The line OpenLiteSpeed's server configuration gets, so it reads the sites of the installer. */
    public const OLS_INCLUDE = 'include ' . self::OLS_ROOT . '/conf/exp-install';

    /**
     * OpenLiteSpeed reads conf/exp-install through one include line at the end of its server configuration; journaled
     * as a line, so uninstall takes it out again once no other site of the installer is left in that folder.
     */
    public static function olsInclude(Context $context, string $own): void
    {
        $main = self::OLS_ROOT . '/conf/httpd_config.conf';
        $text = (string) @file_get_contents($main);
        if ($text === '' || preg_match('/^' . preg_quote(self::OLS_INCLUDE, '/') . '\s*$/m', $text)) {
            return;
        }
        file_put_contents($main, rtrim($text, "\n") . "\n\n# exp-install: the Exponential sites it set up\n" . self::OLS_INCLUDE . "\n");
        $context->journal->log('changed', ['path' => $main, 'line_added' => self::OLS_INCLUDE, 'comment' => '# exp-install: the Exponential sites it set up',
            'unless_dir_has' => dirname($own), 'own' => $own, 'why' => 'OpenLiteSpeed reads the installer\'s sites from ' . dirname($own)]);
    }

    /** LiteSpeed's package repository, its key checked against the pinned sha256 first; every file journaled. */
    private function litespeedRepository(Context $context, string $pm): void
    {
        if ($pm !== 'apt') {
            // LiteSpeed's EL packages need libgd.so.103, which only the Remi repository has (with EPEL and CRB): the
            // installer does not add third-party repositories beyond LiteSpeed's own
            throw new StepFailed('OpenLiteSpeed is installed on Debian and Ubuntu (apt); on ' . ($pm ?: 'this host') . ' LiteSpeed\'s packages need the Remi and EPEL repositories as well',
                ErrorClass::PACKAGE_MANAGER, 'Install OpenLiteSpeed yourself (it is then used as it is), or use apache-fpm, nginx-fpm or caddy-frankenphp.');
        }
        $r = self::LITESPEED_REPO['apt'];
        $codename = (string) ($context->facts->get('os_codename') ?: self::osRelease('VERSION_CODENAME'));
        @mkdir(dirname($r['keyring']), 0755, true);
        try {
            $context->http->download($r['key'], $r['keyring'], $r['sha256'], $context->progress('LiteSpeed key'));
        } catch (\Exponential\Installer\Support\ChecksumMismatch $e) {
            @unlink($r['keyring']);
            throw new StepFailed($e->getMessage(), ErrorClass::CHECKSUM);
        }
        chmod($r['keyring'], 0644);
        $line = "# LiteSpeed's repository for OpenLiteSpeed, written by exp-install (removed by exp-install uninstall)\ndeb [signed-by={$r['keyring']}] http://rpms.litespeedtech.com/debian/ $codename main\n";
        file_put_contents($r['list'], $line);
        $context->journal->log('created', ['kind' => 'files', 'files' => [$r['keyring'], $r['list']], 'by' => 'LiteSpeed\'s repository']);
        $context->line("LiteSpeed's repository added ({$r['list']}, key sha256 " . substr($r['sha256'], 0, 12) . '...)');
    }

    private static function osRelease(string $key): string
    {
        foreach (@file('/etc/os-release') ?: [] as $l) {
            if (preg_match('/^' . $key . '="?([^"\n]*)"?/', $l, $m)) {
                return $m[1];
            }
        }
        return '';
    }

    /** The services of this stack with their native commands (report, start/stop, uninstall). @return list<array<string,mixed>> */
    public function services(array $with, Context $context): array
    {
        $path = (string) (realpath($with['path']) ?: $with['path']);
        $id = self::id($path);
        $l = self::layout($with['stack'], (string) $context->facts->get('package_manager'), $id);
        $systemd = (bool) $context->facts->get('systemd');
        $name = self::label((string) $with['stack']);
        $port = (int) (parse_url($with['url'], PHP_URL_PORT) ?: 80);
        $web = $systemd
            ? ['start' => "systemctl start {$l['service']}", 'stop' => "systemctl stop {$l['service']}", 'restart' => "systemctl restart {$l['service']}",
               'reload' => "systemctl reload {$l['service']}", 'status' => "systemctl status {$l['service']} --no-pager"]
            : ['start' => implode(' ', $l['start']), 'stop' => implode(' ', $l['stop']), 'restart' => implode(' ', $l['stop']) . '; ' . implode(' ', $l['start']),
               'reload' => implode(' ', $l['reload']), 'status' => 'pgrep -a ' . ['apache-fpm' => "'apache2|httpd'", 'nginx-fpm' => 'nginx', 'openlitespeed' => 'litespeed'][$with['stack']]];
        $fpmCmd = $systemd
            ? ['start' => "systemctl start $id-fpm", 'stop' => "systemctl stop $id-fpm", 'restart' => "systemctl restart $id-fpm",
               'reload' => "systemctl reload $id-fpm", 'status' => "systemctl status $id-fpm --no-pager"]
            : ['start' => sprintf('nohup php-fpm --nodaemonize --fpm-config %s/var/exp-install/php-fpm.conf &', $path), 'stop' => "kill \$(cat /run/$id-fpm.pid)",
               'restart' => "kill -USR2 \$(cat /run/$id-fpm.pid)", 'reload' => "kill -USR2 \$(cat /run/$id-fpm.pid)", 'status' => "ls -l /run/$id-fpm.sock"];
        return [
            ['name' => 'web', 'what' => "$name on port $port (configuration {$l['vhost']}; test it with " . implode(' ', $l['test']) . ')', 'kind' => $with['stack'], 'shared' => true,
             'commands' => $web, 'logs' => ["$path/var/log/" . ['apache-fpm' => 'apache', 'nginx-fpm' => 'nginx', 'openlitespeed' => 'ols'][$with['stack']] . '-error.log']],
            ['name' => 'php', 'what' => "PHP-FPM pool $id (socket /run/$id-fpm.sock, runs as the folder's owner)", 'kind' => 'php-fpm',
             'commands' => $fpmCmd, 'logs' => ["$path/var/log/php-fpm.log"]],
        ];
    }

    private function answers(Context $context, string $url): bool
    {
        try {
            $r = $context->http->request('GET', $url, null, [], ['follow' => true]);
            return in_array((int) $r['status'], [200, 301, 302], true);
        } catch (\Throwable) {
            return false;
        }
    }
}
