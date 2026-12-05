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
 * Serves a site with Apache + PHP-FPM or nginx + PHP-FPM (stack apache-fpm or nginx-fpm).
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
    public function name(): string
    {
        return 'stack.serve';
    }

    public function schema(): array
    {
        $s = ['type' => 'string'];
        return self::object(['path' => $s, 'url' => $s, 'stack' => ['enum' => ['apache-fpm', 'nginx-fpm']], 'server_name' => $s], ['path', 'url', 'stack']);
    }

    public function describe(array $with): string
    {
        return ($with['stack'] === 'apache-fpm' ? 'Apache' : 'nginx') . " with PHP-FPM serves {$with['url']}";
    }

    public static function id(string $path): string
    {
        return 'exp' . substr(sha1(rtrim($path, '/')), 0, 8);
    }

    /**
     * Where things go on this distribution family. The commands call the server binary itself where the distribution's
     * control script would go through systemctl (apachectl on RHEL does), so they also work without systemd.
     *
     * @return array{packages:list<string>,vhost:string,enable_link:?string,service:string,web_user:string,test:list<string>,reload:list<string>,start:list<string>,stop:list<string>}
     */
    public static function layout(string $stack, string $pm, string $id): array
    {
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
        if (is_file($l['vhost']) && $this->answers($context, rtrim($with['url'], '/') . '/')) {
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
        $binaries = $with['stack'] === 'apache-fpm' ? ['apache2', 'httpd'] : ['nginx'];
        if (array_intersect($binaries, $installedServers) === []) {
            foreach ([80, 443] as $p) {
                $holder = (string) (((array) ($context->facts->get('listeners') ?? []))[$p] ?? '');
                if ($holder !== '' && !in_array($holder, $binaries, true)) {
                    throw new StepFailed("Port $p is held by $holder: a newly installed " . ($with['stack'] === 'apache-fpm' ? 'Apache' : 'nginx') . ' would not start beside it',
                        ErrorClass::SERVE, "Use the server that holds it (--set=serve=" . (in_array($holder, ['apache2', 'httpd'], true) ? 'apache-fpm' : 'nginx-fpm') . '), or Velocity (Exponential 6.0.15+, --set=serve=qbix).');
                }
            }
        }
        $fpm = $this->fpmBinary($context, $pm);
        $want = $l['packages'];
        if ($fpm['package'] !== '') {
            $want[] = $fpm['package'];
        }
        $this->ensurePackages($context, $pm, $want);
        if (!is_file($fpm['binary'])) {
            throw new StepFailed("No PHP-FPM at {$fpm['binary']}", ErrorClass::PACKAGE_MANAGER);
        }

        // 2. the site's FPM pool and its master
        $port = (int) (parse_url($with['url'], PHP_URL_PORT) ?: 80);
        $owner = function_exists('posix_getpwuid') ? (string) (posix_getpwuid((int) fileowner($path))['name'] ?? 'root') : 'root';
        $site = [
            'id' => $id, 'root' => $path, 'server_name' => (string) (($with['server_name'] ?? '') ?: (parse_url($with['url'], PHP_URL_HOST) ?: 'localhost')),
            'port' => $port, 'socket' => "/run/$id-fpm.sock", 'php_user' => $owner, 'web_user' => $l['web_user'],
            'htaccess' => (string) @file_get_contents("$path/.htaccess_root"), 'front_controllers' => Vhost::frontControllers($path),
        ];
        @mkdir("$path/var/exp-install", 0700, true);
        @mkdir("$path/var/log", 0775, true);
        $fpmConf = "$path/var/exp-install/php-fpm.conf";
        file_put_contents($fpmConf, Vhost::fpm($site, "/run/$id-fpm.pid", "$path/var/log/php-fpm.log"));
        $created = [];
        if ($systemd) {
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
        $conf = $with['stack'] === 'apache-fpm' ? Vhost::apache($site) : Vhost::nginx($site);
        @mkdir(dirname($l['vhost']), 0755, true);
        file_put_contents($l['vhost'], $conf);
        $files = [$l['vhost']];
        if ($l['enable_link'] !== null && !file_exists($l['enable_link'])) {
            @symlink($l['vhost'], $l['enable_link']);
            $files[] = $l['enable_link'];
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
        if (!$test->ok()) {
            @unlink($l['vhost']);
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
                return new Outcome(($with['stack'] === 'apache-fpm' ? 'Apache' : 'nginx') . " with PHP-FPM serves {$with['url']}", ['vhost' => $l['vhost']],
                    ['engine' => $with['stack'], 'services' => $this->services($with, $context)]);
            }
            Heartbeat::sleep(0.5);
        }
        throw new StepFailed("The site does not answer at {$with['url']} through {$l['service']}", ErrorClass::SERVE);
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
        $this->exec($context, PkgEnsure::command($pm, $missing), ErrorClass::PACKAGE_MANAGER, null, ['DEBIAN_FRONTEND' => 'noninteractive'], 1200);
        $arrived = array_values(array_diff(self::installedPackages($context, $pm), $list));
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

    /** The services of this stack with their native commands (report, start/stop, uninstall). @return list<array<string,mixed>> */
    private function services(array $with, Context $context): array
    {
        $path = (string) (realpath($with['path']) ?: $with['path']);
        $id = self::id($path);
        $l = self::layout($with['stack'], (string) $context->facts->get('package_manager'), $id);
        $systemd = (bool) $context->facts->get('systemd');
        $name = $with['stack'] === 'apache-fpm' ? 'Apache' : 'nginx';
        $port = (int) (parse_url($with['url'], PHP_URL_PORT) ?: 80);
        $web = $systemd
            ? ['start' => "systemctl start {$l['service']}", 'stop' => "systemctl stop {$l['service']}", 'restart' => "systemctl restart {$l['service']}",
               'reload' => "systemctl reload {$l['service']}", 'status' => "systemctl status {$l['service']} --no-pager"]
            : ['start' => implode(' ', $l['start']), 'stop' => implode(' ', $l['stop']), 'restart' => implode(' ', $l['stop']) . '; ' . implode(' ', $l['start']),
               'reload' => implode(' ', $l['reload']), 'status' => 'pgrep -a ' . ($with['stack'] === 'apache-fpm' ? "'apache2|httpd'" : 'nginx')];
        $fpmCmd = $systemd
            ? ['start' => "systemctl start $id-fpm", 'stop' => "systemctl stop $id-fpm", 'restart' => "systemctl restart $id-fpm",
               'reload' => "systemctl reload $id-fpm", 'status' => "systemctl status $id-fpm --no-pager"]
            : ['start' => sprintf('nohup php-fpm --nodaemonize --fpm-config %s/var/exp-install/php-fpm.conf &', $path), 'stop' => "kill \$(cat /run/$id-fpm.pid)",
               'restart' => "kill -USR2 \$(cat /run/$id-fpm.pid)", 'reload' => "kill -USR2 \$(cat /run/$id-fpm.pid)", 'status' => "ls -l /run/$id-fpm.sock"];
        return [
            ['name' => 'web', 'what' => "$name on port $port (configuration {$l['vhost']}; test it with " . implode(' ', $l['test']) . ')', 'kind' => $with['stack'], 'shared' => true,
             'commands' => $web, 'logs' => ["$path/var/log/" . ($with['stack'] === 'apache-fpm' ? 'apache' : 'nginx') . '-error.log']],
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
