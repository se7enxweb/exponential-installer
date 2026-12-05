<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Run\Journal;
use Exponential\Installer\Run\Report;
use Exponential\Installer\Stack\PortHandover;
use Exponential\Installer\Stack\Vhost;
use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Support\Heartbeat;
use Exponential\Installer\Telemetry\ErrorClass;

/**
 * exp-install server switch <stack>: moves a site to another web stack with no refused request. The stacks: Apache,
 * nginx or OpenLiteSpeed with PHP-FPM, Caddy with FrankenPHP, and Exponential Velocity (qbix, Exponential 6.0.15+), in
 * any direction.
 *
 * 1. The new stack starts on a free side port (packages, the site's PHP-FPM pool, its vhost or OpenLiteSpeed's virtual
 *    host and listener; Caddy's binary and
 *    Caddyfile; Velocity's port setting) and is verified there: the front page, the admin login page and a static file.
 * 2. Handover: nftables sends new connections for the front port to the side port, the old stack lets go of the
 *    site (its vhost out and a graceful reload, or Velocity / PHP's server stopped), the new stack takes the front
 *    port as well, the redirect goes, the side port goes. Open connections finish where they are.
 * 3. Any failure puts the old stack back: before the handover nothing of it was touched; after, it is started again
 *    and takes the front port back before the redirect goes.
 *
 * Without nftables (or not as root) the switch refuses, unless --set=allow_gap=1: then the old stack stops and the
 * new one takes the port right after, and the gap is measured and reported.
 */
final class StackSwitch extends BaseAction
{
    public const TARGETS = ['apache-fpm', 'nginx-fpm', 'openlitespeed', 'caddy-frankenphp', 'qbix'];

    /** The stacks a site can be switched away from (Velocity's other engines and PHP's own server included). */
    public const SOURCES = ['qbix', 'frankenphp', 'php', 'apache-fpm', 'nginx-fpm', 'openlitespeed', 'caddy-frankenphp'];

    /** Velocity cannot listen on two ports: while it moves from the side port to the front port, a bridge serves. */
    public const BRIDGE_ENGINE = 'php';

    /** How long new connections are held before a reload, so the ones in flight finish first. */
    public const DRAIN_SECONDS = 0.5;

    /**
     * How much longer the hold stays after a server's graceful restart answers, per stack. Kept short: a held client
     * sends its connection again after 1 s and 3 s, so a hold must end within 3 s.
     */
    public const SETTLE_SECONDS = ['openlitespeed' => 1.0];

    /** The install whose bridge runs (for stopping it). */
    private ?string $bridgePath = null;

    public static function label(string $stack): string
    {
        return ['apache-fpm' => 'Apache with PHP-FPM', 'nginx-fpm' => 'nginx with PHP-FPM', 'openlitespeed' => 'OpenLiteSpeed with PHP-FPM', 'caddy-frankenphp' => 'Caddy with FrankenPHP',
            'qbix' => 'Exponential Velocity', 'frankenphp' => 'Exponential Velocity (FrankenPHP engine)', 'php' => "PHP's own server"][$stack] ?? $stack;
    }

    /** How a stack takes a second port: 'vhost' (a web server's site), 'caddy' (its Caddyfile) or 'velocity' (it cannot). */
    public static function kind(string $stack): string
    {
        return match ($stack) {
            'apache-fpm', 'nginx-fpm', 'openlitespeed' => 'vhost',
            'caddy-frankenphp' => 'caddy',
            default => 'velocity',
        };
    }

    public function name(): string
    {
        return 'stack.switch';
    }

    public function schema(): array
    {
        return self::object([
            'path' => ['type' => 'string'],
            'to' => ['enum' => self::TARGETS],
            'allow_gap' => ['type' => 'boolean'],
            'side_port' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 65000],
        ], ['path', 'to']);
    }

    public function describe(array $with): string
    {
        return 'switch the site to ' . self::label((string) $with['to']) . ', without downtime';
    }

    public function check(array $with, Context $context): Check
    {
        $report = Report::load(self::path($with));
        if ($report !== null && (string) ($report->data['installed']['web']['engine'] ?? '') === $with['to']) {
            return Check::done("the site is served by {$with['to']} already");
        }
        return Check::needed();
    }

    private static function path(array $with): string
    {
        $p = rtrim((string) $with['path'], '/');
        return (string) (realpath($p) ?: $p);
    }

    public function apply(array $with, Context $context): Outcome
    {
        // what Velocity sets up outside the install while it starts or stops (its configuration tree, its certificate
        // folder beside the install) is journaled, so uninstall removes exactly that
        $roots = ExponentialServe::velocityRoots(self::path($with));
        $before = ExponentialServe::snapshot($roots);
        try {
            return $this->switchTo($with, $context);
        } finally {
            $created = array_values(array_diff(ExponentialServe::snapshot($roots), $before));
            if ($created !== []) {
                $context->journal->log('created', ['kind' => 'paths', 'roots' => $roots, 'paths' => $created, 'by' => 'Exponential Velocity during the switch']);
            }
        }
    }

    private function switchTo(array $with, Context $context): Outcome
    {
        if (!$context->facts->get('root')) {
            throw new StepFailed('A server switch needs root', ErrorClass::PERMISSION, 'Run it as root (sudo exp-install server switch ...).');
        }
        $path = self::path($with);
        $report = Report::load($path);
        if ($report === null) {
            throw new StepFailed("No installer report in $path (an install made by exp-install has one)", ErrorClass::SERVE, 'Use --set=path=<install folder>.');
        }
        $from = (string) ($report->data['installed']['web']['engine'] ?? '');
        $url = (string) ($report->data['installed']['web']['url'] ?? '');
        $front = (int) (parse_url($url, PHP_URL_PORT) ?: (str_starts_with($url, 'https://') ? 443 : 80));
        $to = (string) $with['to'];
        if (!in_array($from, self::SOURCES, true)) {
            throw new StepFailed("The report names no web stack this switch knows (\"$from\")", ErrorClass::SERVE);
        }
        if ($to === 'qbix' && !is_file("$path/bin/php/velocity.php")) {
            throw new StepFailed('Exponential Velocity comes with Exponential 6.0.15; this install is older', ErrorClass::SERVE,
                'Switch to caddy-frankenphp, apache-fpm or nginx-fpm, or upgrade Exponential first (xne upgrade).');
        }
        if (str_starts_with($url, 'https://')) {
            throw new StepFailed('Switching a site served over TLS comes with the TLS work (14.11); this site is https', ErrorClass::SERVE);
        }
        $pm = (string) $context->facts->get('package_manager');
        $systemd = (bool) $context->facts->get('systemd');
        $id = StackServe::id($path);
        $handover = new PortHandover($context->runner, Journal::stateDir() . '/switch');
        $nft = $handover->available();
        if (!$nft && empty($with['allow_gap'])) {
            throw new StepFailed('No nftables here, so the port cannot be handed over without a gap', ErrorClass::SERVE,
                'Install nftables (apt-get install nftables / dnf install nftables), or accept a short gap with --set=allow_gap=1.');
        }
        $side = (int) ($with['side_port'] ?? 0) ?: PortHandover::freePort($front + 10000 > 64000 ? 20000 : $front + 10000);
        $sideUrl = self::withPort($url, $side);
        $context->line("switch $from -> $to: the new stack starts on side port $side, then takes port $front" . ($nft ? ' (nftables handover)' : ' (with a short gap: no nftables)'));
        $context->journal->log('switch', ['from' => $from, 'to' => $to, 'front' => $front, 'side' => $side, 'handover' => $nft ? 'nft' : 'gap']);

        // 1. the new stack on the side port, verified there; nothing of the old stack is touched yet
        $kind = self::kind($to);
        $serve = new StackServe();
        $l = StackServe::layout($kind === 'vhost' ? $to : 'nginx-fpm', $pm, $id);
        $new = ['kind' => $kind, 'stack' => $to, 'layout' => $l, 'path' => $path, 'bridge' => 0, 'on_front' => false];
        try {
            $started = match ($kind) {
                'vhost' => $serve->apply(['path' => $path, 'url' => $sideUrl, 'stack' => $to, 'beside' => true], $context),
                'caddy' => (new CaddyServe())->apply(['path' => $path, 'url' => $sideUrl], $context),
                default => (new ExponentialServe())->apply(['path' => $path, 'url' => $sideUrl, 'engine' => 'qbix', 'wait' => 180], $context),
            };
            $this->verify($context, $report, $sideUrl, $path);
        } catch (\Throwable $e) {
            $this->dropNew($context, $new, $systemd);
            throw $e instanceof StepFailed ? $e : new StepFailed($e->getMessage(), ErrorClass::SERVE);
        }
        $listenDefault = (bool) ($started->exports['listen_default'] ?? false);
        $site = StackServe::site(['url' => $url], $path, $l['web_user'], $listenDefault, $l['web_group'] ?? '');

        // 2. the handover
        $old = $this->oldStack($from, $pm, $id, $report, $front) + ['path' => $path];
        $old['ours'] = $old['kind'] === 'vhost' && self::installedByInstaller($path, StackServe::layout($from, $pm, $id)['packages'][0]);
        $gap = 0.0;
        try {
            if ($nft) {
                // the switch's own checks leave from the probe ports, past the redirect
                $err = $handover->redirect($id, $front, $side, \Exponential\Installer\Stack\Failover::PROBE_PORTS);
                if ($err !== null) {
                    throw new StepFailed("nftables refused the redirect: $err", ErrorClass::SERVE);
                }
                $context->journal->log('switch.redirect', ['front' => $front, 'side' => $side, 'table' => PortHandover::table($id), 'at' => self::at()]);
                $this->verify($context, $report, $url, $path);
            }
            $gapStart = microtime(true);
            $this->stopOld($context, $old, $systemd);
            $context->journal->log('switch.old-let-go', ['at' => self::at()]);
            if (!$this->waitFree($front)) {
                if (empty($old['ours'])) {
                    throw new StepFailed("Port $front is still held by the old web server after this site's vhost went: it serves other sites there", ErrorClass::SERVE,
                        'Move those sites first, or switch this site to another port.');
                }
                // the installer brought that server for this site: it stops altogether
                $this->stopServer($context, $old, $systemd);
                $old['stopped'] = true;
                if (!$this->waitFree($front)) {
                    throw new StepFailed("Port $front is still held after the old web server stopped", ErrorClass::SERVE);
                }
            }
            if ($kind === 'velocity') {
                $this->velocityToFront($context, $new, $handover, $id, $front, $side, $nft, $url, $report);
            } else {
                // the new stack answers on both ports, then the redirect goes, then the side port goes; while it
                // reloads, new connections to the side port wait (held) instead of meeting the reload
                if ($nft) {
                    $handover->hold($id, $side);
                    // requests already in flight finish before the reload (OpenLiteSpeed's graceful restart resets
                    // connections still waiting in its queue)
                    Heartbeat::sleep(self::DRAIN_SECONDS);
                }
                $new['on_front'] = true;
                $this->onPorts($context, $new, $site, $url, [$side], $systemd);
                for ($i = 0; $i < 60 && !PortHandover::listening($front); $i++) {
                    Heartbeat::sleep(0.25);
                }
                if (!PortHandover::listening($front)) {
                    throw new StepFailed(self::label($to) . " did not take port $front", ErrorClass::SERVE);
                }
                // the new stack answers on the front port itself (asked past the redirect) before the redirect goes
                $this->waitHealthy($front, $nft, $to);
                if ($nft) {
                    $handover->unhold($id);
                }
                $context->journal->log('switch.new-on-front', ['at' => self::at()]);
                if ($nft) {
                    $handover->release($id);
                    $context->journal->log('switch.released', ['table' => PortHandover::table($id), 'at' => self::at()]);
                }
                $this->verify($context, $report, $url, $path);
                $gap = $nft ? 0.0 : microtime(true) - $gapStart;
                if ($nft) {
                    $handover->hold($id, $front);
                    // requests already in flight finish before the reload (OpenLiteSpeed's graceful restart resets
                    // connections still waiting in its queue)
                    Heartbeat::sleep(self::DRAIN_SECONDS);
                }
                $this->onPorts($context, $new, $site, $url, [], $systemd);
                $this->waitHealthy($front, $nft, $to);
                if ($nft) {
                    $handover->unhold($id);
                }
                $context->journal->log('switch.side-port-gone', ['at' => self::at()]);
            }
            if ($kind === 'velocity') {
                $gap = $nft ? 0.0 : microtime(true) - $gapStart;
            }
            $this->verify($context, $report, $url, $path);
        } catch (\Throwable $e) {
            $context->line('the switch failed: ' . $e->getMessage() . '; putting the old stack back');
            if ($old['kind'] === 'vhost') {
                StackServe::socketFor($site['socket'], (string) $old['web_user']);
            }
            // a new stack that took the front port already lets go of it first, so the old one can have it back
            if ($new['on_front']) {
                $this->dropNew($context, $new, $systemd);
            }
            $this->restoreOld($context, $old, $systemd, $report, $url, $path);
            if ($nft) {
                $handover->unhold($id);
                $handover->release($id);
            }
            if (!$new['on_front']) {
                $this->dropNew($context, $new, $systemd);
            }
            throw $e instanceof StepFailed ? $e : new StepFailed($e->getMessage(), ErrorClass::SERVE);
        }
        if ($kind === 'vhost') {
            // the pool's socket is the new server's alone again
            StackServe::socketFor($site['socket'], $l['web_user']);
        } elseif ($old['kind'] === 'vhost') {
            // nothing uses the site's PHP-FPM pool any more: it stops (its unit stays for uninstall)
            $this->stopPool($context, $id, $systemd);
        }
        $context->journal->log('switch.done', ['from' => $from, 'to' => $to, 'gap_seconds' => round($gap, 3)]);
        $what = self::label($to) . " serves $url now (was $from)" . ($nft ? ', no request refused' : sprintf(', a gap of %.1f s', $gap));
        $services = match ($kind) {
            'vhost' => $serve->services(['path' => $path, 'url' => $url, 'stack' => $to], $context),
            'caddy' => (new CaddyServe())->services($path, $url, $context),
            default => [Report::velocityService($path, $context->php(), 'qbix', $front, (bool) $context->facts->get('root'))],
        };
        return new Outcome($what, null, [
            'engine' => $to, 'url' => $url, 'switched_from' => $from, 'gap_seconds' => round($gap, 3),
            'services' => $services,
            'drop_services' => ['web', 'php'],
        ]);
    }

    /** A time with milliseconds for the journal (the handover steps are a fraction of a second apart). */
    private static function at(): string
    {
        $t = microtime(true);
        return gmdate('H:i:s', (int) $t) . sprintf('.%03d', (int) (($t - floor($t)) * 1000));
    }

    public static function withPort(string $url, int $port): string
    {
        $p = parse_url($url);
        return ($p['scheme'] ?? 'http') . '://' . ($p['host'] ?? 'localhost') . ':' . $port . ($p['path'] ?? '/');
    }

    /** Front page, admin login page and (when the install has one) a static file, all 200, through $base. */
    private function verify(Context $context, Report $report, string $base, string $path): void
    {
        $port = (int) (parse_url($base, PHP_URL_PORT) ?: 80);
        $urls = [self::withPort($base, $port)];
        foreach (['site', 'admin'] as $k) {
            $u = (string) ($report->data['access'][$k] ?? '');
            if ($u !== '') {
                $urls[] = self::withPort($u, $port);
            }
        }
        if (is_file("$path/design/standard/stylesheets/core.css")) {
            $urls[] = self::withPort($base, $port) . (str_ends_with(self::withPort($base, $port), '/') ? '' : '/') . 'design/standard/stylesheets/core.css';
        }
        foreach (array_values(array_unique($urls)) as $u) {
            $status = 0;
            for ($i = 0; $i < 20; $i++) {
                try {
                    $status = (int) $context->http->request('GET', $u, null, [], ['follow' => true])['status'];
                } catch (\Throwable) {
                    $status = 0;
                }
                if ($status === 200) {
                    break;
                }
                Heartbeat::sleep(0.5);
            }
            if ($status !== 200) {
                throw new StepFailed("$u answers $status, not 200", ErrorClass::SERVE);
            }
        }
    }

    /**
     * How the old stack lets go of the site and how it comes back.
     *
     * @return array<string,mixed>
     */
    private function oldStack(string $from, string $pm, string $id, Report $report, int $front): array
    {
        $web = [];
        foreach ($report->data['services'] ?? [] as $s) {
            if (($s['name'] ?? '') === 'web') {
                $web = (array) ($s['commands'] ?? []);
            }
        }
        if (in_array($from, ['apache-fpm', 'nginx-fpm'], true)) {
            $l = StackServe::layout($from, $pm, $id);
            return ['kind' => 'vhost', 'stop' => '', 'start' => '', 'vhost' => $l['vhost'], 'link' => $l['enable_link'], 'text' => (string) @file_get_contents($l['vhost']),
                'reload' => $l['reload'], 'server_start' => $l['start'], 'server_stop' => $l['stop'], 'service' => $l['service'], 'web_user' => $l['web_user']];
        }
        if ($from === 'caddy-frankenphp') {
            return ['kind' => 'caddy', 'stop' => '', 'start' => ''];
        }
        $stop = (string) ($web['stop'] ?? '');
        if ($from === 'php') {
            // never the report's own line of an older release: its pattern also matched the shell that ran it
            $stop = "pkill -f -- '-S 127.0.0.1:$front index[.]php'";
        }
        return ['kind' => 'process', 'stop' => $stop, 'start' => (string) ($web['start'] ?? '')];
    }

    private function stopOld(Context $context, array $old, bool $systemd): void
    {
        if ($old['kind'] === 'vhost') {
            // a web server may serve other sites: never stopped, only this site's vhost goes
            @unlink($old['vhost']);
            if (!empty($old['link']) && is_link($old['link'])) {
                @unlink($old['link']);
            }
            $this->reloadServer($context, $old['reload'], (string) $old['service'], $systemd);
            return;
        }
        if ($old['kind'] === 'caddy') {
            (new CaddyServe())->stop($context, (string) $old['path']);
            return;
        }
        if ($old['stop'] !== '') {
            $context->line('$ ' . $old['stop']);
            $context->runner->run(['sh', '-c', $old['stop']], null, [], null, 120);
        }
    }

    private function restoreOld(Context $context, array $old, bool $systemd, Report $report, string $url, string $path): void
    {
        try {
            if ($old['kind'] === 'vhost') {
                if (!is_file($old['vhost']) && ($old['text'] ?? '') !== '') {
                    file_put_contents($old['vhost'], $old['text']);
                }
                if (!empty($old['link']) && !file_exists($old['link'])) {
                    @symlink($old['vhost'], $old['link']);
                }
                if (!empty($old['stopped'])) {
                    $argv = $systemd ? ['systemctl', 'enable', '--now', (string) $old['service']] : $old['server_start'];
                    $context->line('$ ' . implode(' ', $argv));
                    $context->runner->run($argv, null, [], null, 60);
                } else {
                    $this->reloadServer($context, $old['reload'], (string) $old['service'], $systemd);
                }
            } elseif ($old['kind'] === 'caddy') {
                (new CaddyServe())->apply(['path' => $path, 'url' => $url], $context);
            } elseif ($old['start'] !== '' && !$this->answersPastRedirect($url)) {
                $context->runner->run(['sh', '-c', $old['start']], null, [], null, 120);
            }
            for ($i = 0; $i < 40 && !$this->answersPastRedirect($url); $i++) {
                Heartbeat::sleep(0.25);
            }
        } catch (\Throwable $e) {
            $context->line('the old stack did not come back by itself: ' . $e->getMessage());
        }
    }

    /**
     * Takes the new stack out again (packages, units and files stay journaled for uninstall): the vhost and a reload,
     * Caddy stopped, or Velocity stopped with its port setting taken out, and a bridge stopped.
     *
     * @param array{kind:string,stack:string,layout:array<string,mixed>,path:string,bridge:int,on_front:bool} $new
     */
    private function dropNew(Context $context, array $new, bool $systemd): void
    {
        try {
            if ($new['bridge'] > 0) {
                $this->stopBridge($context, $new['bridge']);
            }
            if ($new['kind'] === 'caddy') {
                (new CaddyServe())->stop($context, $new['path']);
                return;
            }
            if ($new['kind'] === 'velocity') {
                $this->velocity($context, $new['path'], 'stop');
                if (ExponentialServe::portSetting($new['path'], 'qbix', 8088)) {
                    ExponentialServe::clearIniCache($context, $new['path']);
                }
                return;
            }
            $l = $new['layout'];
            @unlink((string) $l['vhost']);
            if ($l['enable_link'] !== null && is_link((string) $l['enable_link'])) {
                @unlink((string) $l['enable_link']);
            }
            $this->reloadServer($context, (array) $l['reload'], (string) $l['service'], $systemd);
        } catch (\Throwable $e) {
            $context->line('the new stack did not go away by itself: ' . $e->getMessage());
        }
    }

    /** exp:velocity <verb> --engine=qbix for the install, as the kernel's console wants it. */
    private function velocity(Context $context, string $path, string $verb, string $engine = 'qbix'): \Exponential\Installer\Support\ProcessResult
    {
        $argv = [$context->php(), self::console($path), 'exp:velocity', $verb, '--engine=' . $engine, ...($context->facts->get('root') ? ['--allow-root-user'] : [])];
        $context->line('$ exp:velocity ' . $verb . ' --engine=' . $engine);
        return $context->runner->run($argv, $path, [], null, 180);
    }

    /**
     * Velocity listens on one port: it moves from the side port to the front port by a restart. Meanwhile a bridge,
     * PHP's own server with a few workers on another side port, takes the redirect, so no request meets the restart;
     * Velocity is asked on the front port past the redirect before the redirect goes.
     *
     * @param array{kind:string,stack:string,layout:array<string,mixed>,path:string,bridge:int,on_front:bool} $new
     */
    private function velocityToFront(Context $context, array &$new, PortHandover $handover, string $id, int $front, int $side, bool $nft, string $url, Report $report): void
    {
        $path = $new['path'];
        if ($nft) {
            $bridgePort = PortHandover::freePort($side + 1);
            $new['bridge'] = $bridgePort;
            $this->bridgePath = $path;
            $context->line("a bridge (Velocity's php engine, PHP's own server with the kernel's router) on port $bridgePort serves while Velocity moves to port $front");
            if (ExponentialServe::portSetting($path, 'php', $bridgePort)) {
                ExponentialServe::clearIniCache($context, $path);
            }
            $this->velocity($context, $path, 'start', 'php');
            $context->journal->log('spawn', ['what' => 'switch bridge', 'port' => $bridgePort]);
            $this->verify($context, $report, self::withPort($url, $bridgePort), $path);
            $err = $handover->redirect($id, $front, $bridgePort, \Exponential\Installer\Stack\Failover::PROBE_PORTS);
            if ($err !== null) {
                throw new StepFailed("nftables refused the redirect to the bridge: $err", ErrorClass::SERVE);
            }
            $context->journal->log('switch.bridge', ['front' => $front, 'bridge' => $bridgePort, 'at' => self::at()]);
        }
        $this->velocity($context, $path, 'stop');
        for ($i = 0; $i < 120 && PortHandover::listening($side); $i++) {
            Heartbeat::sleep(0.25);
        }
        if (ExponentialServe::portSetting($path, 'qbix', $front)) {
            ExponentialServe::clearIniCache($context, $path);
        }
        $new['on_front'] = true;
        $r = $this->velocity($context, $path, 'start');
        for ($i = 0; $i < 240 && !\Exponential\Installer\Stack\Failover::healthy(\Exponential\Installer\Stack\Failover::probe($front, $nft)); $i++) {
            Heartbeat::sleep(0.25);
        }
        if (!\Exponential\Installer\Stack\Failover::healthy(\Exponential\Installer\Stack\Failover::probe($front, $nft))) {
            throw new StepFailed("Velocity does not answer on port $front after its restart: " . $r->tail(4), ErrorClass::SERVE);
        }
        $context->journal->log('switch.new-on-front', ['at' => self::at()]);
        if ($nft) {
            $handover->release($id);
            $context->journal->log('switch.released', ['table' => PortHandover::table($id), 'at' => self::at()]);
            $this->verify($context, $report, $url, $path);
            // requests that went to the bridge finish there before it stops
            Heartbeat::sleep(2.0);
            $this->stopBridge($context, $new['bridge']);
            $new['bridge'] = 0;
        }
    }

    private function stopBridge(Context $context, int $port): void
    {
        $path = (string) ($this->bridgePath ?? '');
        if ($path === '') {
            return;
        }
        $this->velocity($context, $path, 'stop', 'php');
        for ($i = 0; $i < 40 && PortHandover::listening($port); $i++) {
            Heartbeat::sleep(0.25);
        }
        if (ExponentialServe::portSetting($path, 'php', 8087)) {
            ExponentialServe::clearIniCache($context, $path);
        }
    }

    /** The new stack (a web server's site, or Caddy) on the front port and $extra side ports, reloaded gracefully. @param list<int> $extra */
    private function onPorts(Context $context, array $new, array $site, string $url, array $extra, bool $systemd): void
    {
        if ($new['kind'] === 'caddy') {
            (new CaddyServe())->reconfigure($context, $new['path'], $url, $extra);
            return;
        }
        $this->writeVhost($context, $new['layout'], $site + ['extra_ports' => $extra], $new['stack']);
        $this->reloadNew($context, $new['layout'], $systemd);
    }

    /** The new stack answers on the front port itself (asked past the redirect). */
    private function waitHealthy(int $front, bool $nft, string $stack = ''): void
    {
        for ($i = 0; $i < 40 && $nft && !\Exponential\Installer\Stack\Failover::healthy(\Exponential\Installer\Stack\Failover::probe($front, true)); $i++) {
            Heartbeat::sleep(0.25);
        }
        // OpenLiteSpeed answers from its new processes before the old ones have let go of their listeners: connections
        // let through in that moment were reset, so the hold stays a little longer
        if ($nft && isset(self::SETTLE_SECONDS[$stack])) {
            Heartbeat::sleep(self::SETTLE_SECONDS[$stack]);
        }
    }

    /** The site's PHP-FPM pool, which no stack uses any more after a switch to Caddy or Velocity. */
    private function stopPool(Context $context, string $id, bool $systemd): void
    {
        if ($systemd) {
            $context->line("\$ systemctl disable --now $id-fpm");
            $context->runner->run(['systemctl', 'disable', '--now', "$id-fpm"], null, [], null, 60);
            return;
        }
        $pid = (int) trim((string) @file_get_contents("/run/$id-fpm.pid"));
        if ($pid > 1 && function_exists('posix_kill')) {
            $context->line("\$ kill $pid");
            posix_kill($pid, 15);
        }
    }

    /** Stops a whole web server (one the installer brought for this site). */
    private function stopServer(Context $context, array $old, bool $systemd): void
    {
        // and keeps it from taking the port again at the next boot
        $argv = $systemd ? ['systemctl', 'disable', '--now', (string) $old['service']] : (array) $old['server_stop'];
        $context->line('$ ' . implode(' ', $argv));
        $context->runner->run($argv, null, [], null, 60);
    }

    /** The installer's journals for this install say it brought this package (the old stack's web server). */
    public static function installedByInstaller(string $path, string $package): bool
    {
        foreach (\Exponential\Installer\Run\Uninstaller::events($path, Journal::stateDir() . '/runs') as $e) {
            if (($e['kind'] ?? '') === 'packages' && in_array($package, (array) ($e['packages'] ?? []), true)) {
                return true;
            }
        }
        return false;
    }

    private function writeVhost(Context $context, array $l, array $site, string $stack): void
    {
        StackServe::writeConfig($stack, $l, $site);
        $t = $context->runner->run($l['test'], null, [], null, 60);
        if (!StackServe::configOk($stack, $t)) {
            throw new StepFailed('The web server refuses the configuration: ' . $t->tail(4), ErrorClass::SERVE);
        }
    }

    private function reloadNew(Context $context, array $l, bool $systemd): void
    {
        $this->reloadServer($context, $l['reload'], $l['service'], $systemd);
    }

    /** @param list<string> $reload */
    private function reloadServer(Context $context, array $reload, string $service, bool $systemd): void
    {
        $argv = $systemd ? ['systemctl', 'reload', $service] : $reload;
        $context->line('$ ' . implode(' ', $argv));
        $r = $context->runner->run($argv, null, [], null, 60);
        if (!$r->ok()) {
            throw new StepFailed(implode(' ', $argv) . ' ended with exit ' . $r->exit . ': ' . $r->tail(3), ErrorClass::SERVE);
        }
    }

    /** The old server lets go of the port: a graceful reload or stop takes a moment. */
    private function waitFree(int $port): bool
    {
        for ($i = 0; $i < 60 && PortHandover::listening($port); $i++) {
            Heartbeat::sleep(0.25);
        }
        return !PortHandover::listening($port);
    }

    /** The front port answers by itself (asked from a probe port, past a redirect that may still stand). */
    private function answersPastRedirect(string $url): bool
    {
        return \Exponential\Installer\Stack\Failover::healthy(\Exponential\Installer\Stack\Failover::probe((int) (parse_url($url, PHP_URL_PORT) ?: 80), true));
    }
}
