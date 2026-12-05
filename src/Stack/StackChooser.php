<?php

declare(strict_types=1);

namespace Exponential\Installer\Stack;

use Exponential\Installer\Host\Facts;

/**
 * Which web server stack serves a new site (the owner's rules of 2026-12-04):
 *
 * 1. Respect an existing server: when Apache or nginx already listens on 80/443, it stays the front and Exponential
 *    Velocity runs behind it (a reverse-proxy vhost). Without Velocity (Exponential before 6.0.15, or no pcntl/posix)
 *    that server serves PHP through PHP-FPM.
 * 2. Otherwise the order is Velocity -> Apache + PHP-FPM -> nginx + PHP-FPM -> PHP's own server.
 * 3. Windows: IIS with PHP over FastCGI as Administrator, else PHP's own server (development).
 * 4. PHP's own server (php -S) only for an unprivileged user or a host without systemd (development); never silently
 *    on a production host: there it is chosen only when asked for (--serve=php), with a loud warning.
 *
 * Pure: facts and the request in, a decision out. The stacks themselves (install, vhost, TLS, switch) are plugins of
 * the server-stack API (docs/en/stacks.md).
 */
final class StackChooser
{
    public const ORDER = ['velocity', 'apache-fpm', 'nginx-fpm', 'php-server'];

    /**
     * @param array{velocity_in_kernel:bool,asked?:string} $site whether the kernel has exp:velocity (6.0.15+), and an
     *        explicit choice (velocity, apache-fpm, nginx-fpm, php-server; '' or auto: choose)
     * @return array{stack:string,front:?string,why:string,warning:string}
     */
    public static function choose(Facts $facts, array $site): array
    {
        $asked = (string) ($site['asked'] ?? '');
        $velocity = $site['velocity_in_kernel'] && (bool) $facts->get('velocity_supported') && $facts->hasExtension('sockets');
        $root = (bool) $facts->get('root');
        $systemd = (bool) $facts->get('systemd');
        $production = $root && $systemd;
        $front = self::frontServer((array) ($facts->get('listeners') ?? []));
        $installed = (array) ($facts->get('web_servers') ?? []);
        $canInstall = $root && (string) $facts->get('package_manager') !== '';
        $phpWarning = 'PHP\'s own server is for development only: it serves one request at a time and does not restart. '
            . 'Use Velocity or a web server in production.';

        if ($asked !== '' && $asked !== 'auto') {
            return ['stack' => $asked, 'front' => $front, 'why' => 'asked for', 'warning' => $asked === 'php-server' && $production ? 'WARNING: ' . $phpWarning : ''];
        }
        if ($facts->get('os') === 'windows') {
            // Windows: IIS with PHP over FastCGI as Administrator (IIS is a Windows feature the installer turns on);
            // otherwise PHP's own server for a development install
            return $root
                ? ['stack' => 'iis', 'front' => null, 'why' => 'IIS with PHP over FastCGI (Windows)', 'warning' => '']
                : ['stack' => 'php-server', 'front' => null, 'why' => 'not Administrator: a development install (run PowerShell as Administrator for IIS)', 'warning' => ''];
        }
        if ($front !== null) {
            return $velocity
                ? ['stack' => 'velocity', 'front' => $front, 'why' => "$front already serves 80/443: it stays the front, Velocity runs behind it", 'warning' => '']
                : ['stack' => $front . '-fpm', 'front' => $front, 'why' => "$front already serves 80/443: it serves the site through PHP-FPM", 'warning' => ''];
        }
        if ($velocity) {
            return ['stack' => 'velocity', 'front' => null, 'why' => 'Velocity: Exponential\'s own application server', 'warning' => ''];
        }
        if ($production) {
            if (array_intersect(['apache2', 'httpd'], $installed) !== []) {
                return ['stack' => 'apache-fpm', 'front' => null, 'why' => 'Apache (installed) with PHP-FPM: no Velocity for this version or host', 'warning' => ''];
            }
            if (in_array('nginx', $installed, true)) {
                return ['stack' => 'nginx-fpm', 'front' => null, 'why' => 'nginx (installed) with PHP-FPM: no Velocity for this version or host', 'warning' => ''];
            }
            if ($canInstall) {
                return ['stack' => 'apache-fpm', 'front' => null, 'why' => 'Apache with PHP-FPM, installed from the distribution: no Velocity for this version or host', 'warning' => ''];
            }
            return ['stack' => 'php-server', 'front' => null, 'why' => 'no web server can be installed here',
                'warning' => 'WARNING: no web server could be set up on this production host; PHP\'s own server runs the site for now. ' . $phpWarning];
        }
        return ['stack' => 'php-server', 'front' => null, 'why' => $root ? 'no systemd here (a container or development machine)' : 'not root: a development install', 'warning' => ''];
    }

    /**
     * The web server that already serves 80 or 443, from the listeners fact (port => process name).
     *
     * @param array<int|string,string> $listeners
     */
    public static function frontServer(array $listeners): ?string
    {
        foreach ([443, 80] as $port) {
            $name = strtolower((string) ($listeners[$port] ?? ''));
            if ($name === '') {
                continue;
            }
            if (in_array($name, ['apache2', 'httpd'], true)) {
                return 'apache';
            }
            if ($name === 'nginx') {
                return 'nginx';
            }
        }
        return null;
    }

    /**
     * Listening TCP ports and the process behind each, from `ss -H -ltnp` (the process is known to root only).
     *
     * @return array<int,string> port => process name
     */
    public static function parseSs(string $out): array
    {
        $ports = [];
        foreach (preg_split('/\R/', $out) ?: [] as $line) {
            if (!preg_match('/^\S+\s+\d+\s+\d+\s+(\S+):(\d+)\s+\S+(?:\s+users:\(\("([^"]+)")?/', trim($line), $m)) {
                continue;
            }
            $port = (int) $m[2];
            $ports[$port] ??= (string) ($m[3] ?? '');
            if ($ports[$port] === '' && ($m[3] ?? '') !== '') {
                $ports[$port] = $m[3];
            }
        }
        ksort($ports);
        return $ports;
    }

    /**
     * Listening TCP ports and their process names from /proc (where ss is missing): the sockets in LISTEN state from
     * /proc/net/tcp and tcp6, matched to processes through their open file descriptors. A process this user cannot
     * see gives ''.
     *
     * @return array<int,string>
     */
    public static function procListeners(string $proc = '/proc'): array
    {
        $inodes = [];
        foreach (['net/tcp', 'net/tcp6'] as $f) {
            foreach (@file("$proc/$f") ?: [] as $line) {
                $c = preg_split('/\s+/', trim($line)) ?: [];
                if (isset($c[1], $c[3], $c[9]) && $c[3] === '0A' && preg_match('/:([0-9A-F]{4})$/', $c[1], $m)) {
                    $inodes[$c[9]] = (int) hexdec($m[1]);
                }
            }
        }
        $out = [];
        foreach ($inodes as $port) {
            $out[$port] = '';
        }
        foreach (glob("$proc/[0-9]*/fd/*") ?: [] as $fd) {
            $link = (string) @readlink($fd);
            if (preg_match('/^socket:\[(\d+)\]$/', $link, $m) && isset($inodes[$m[1]]) && ($out[$inodes[$m[1]]] ?? '') === '') {
                $comm = trim((string) @file_get_contents(dirname($fd, 2) . '/comm'));
                $out[$inodes[$m[1]]] = $comm;
            }
        }
        ksort($out);
        return $out;
    }
}
