<?php

declare(strict_types=1);

namespace Exponential\Installer\Stack;

use Exponential\Installer\Support\ProcessRunner;

/**
 * Automatic failover on one node, like Velocity's own fallback: a health watcher (a systemd timer, every 10 s) asks
 * the primary stack on the front port and the fallback stack on its side port. After FAIL_AFTER failed checks in a
 * row (and a healthy fallback) the front port is redirected to the fallback; after RECOVER_AFTER good checks of the
 * primary in a row it goes back. The hysteresis keeps a flapping primary from flipping the site to and fro; every
 * flip is journaled.
 *
 * The primary is asked past the redirect: the probe connects from a source port in PROBE_PORTS, which the redirect
 * table lets through (PortHandover::ruleset with the bypass), so a recovered primary is seen while the fallback
 * still serves.
 */
final class Failover
{
    public const FAIL_AFTER = 3;
    public const RECOVER_AFTER = 5;
    public const PROBE_PORTS = [61000, 61099];

    /**
     * One tick of the watcher (pure, tested).
     *
     * @param array{mode?:string,fails?:int,oks?:int} $state
     * @return array{0:array{mode:string,fails:int,oks:int},1:?string} the new state and 'failover', 'recover' or null
     */
    public static function decide(array $state, bool $primaryOk, bool $fallbackOk, int $failAfter = self::FAIL_AFTER, int $recoverAfter = self::RECOVER_AFTER): array
    {
        $s = ['mode' => (string) ($state['mode'] ?? 'primary'), 'fails' => (int) ($state['fails'] ?? 0), 'oks' => (int) ($state['oks'] ?? 0)];
        if ($s['mode'] === 'primary') {
            $s['oks'] = 0;
            $s['fails'] = $primaryOk ? 0 : $s['fails'] + 1;
            if ($s['fails'] >= $failAfter && $fallbackOk) {
                return [['mode' => 'fallback', 'fails' => 0, 'oks' => 0], 'failover'];
            }
            return [$s, null];
        }
        $s['fails'] = 0;
        $s['oks'] = $primaryOk ? $s['oks'] + 1 : 0;
        if ($s['oks'] >= $recoverAfter) {
            return [['mode' => 'primary', 'fails' => 0, 'oks' => 0], 'recover'];
        }
        return [$s, null];
    }

    /**
     * Asks http://127.0.0.1:<port>/ and gives the status code (0: no answer). With $bypass the connection leaves from a
     * port in PROBE_PORTS, so a redirect of the port does not apply to it.
     */
    public static function probe(int $port, bool $bypass = false, float $timeout = 5.0): int
    {
        $tries = $bypass ? 5 : 1;
        for ($t = 0; $t < $tries; $t++) {
            $opts = $bypass ? ['socket' => ['bindto' => '127.0.0.1:' . random_int(self::PROBE_PORTS[0], self::PROBE_PORTS[1])]] : [];
            $fp = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $err, $timeout, STREAM_CLIENT_CONNECT, stream_context_create($opts));
            if ($fp === false) {
                // a source port still in use: another one; a refused connection: no answer
                if ($bypass && $errno === 98) {
                    continue;
                }
                return 0;
            }
            stream_set_timeout($fp, (int) ceil($timeout));
            fwrite($fp, "GET / HTTP/1.0\r\nHost: localhost\r\nUser-Agent: exp-install-failover\r\nConnection: close\r\n\r\n");
            $line = (string) fgets($fp, 256);
            fclose($fp);
            return preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#', $line, $m) ? (int) $m[1] : 0;
        }
        return 0;
    }

    public static function healthy(int $status): bool
    {
        return in_array($status, [200, 301, 302], true);
    }

    /** The watcher's files: the settings in the install, the state and the flip journal under the installer's state. */
    public static function configFile(string $path): string
    {
        return rtrim($path, '/') . '/var/exp-install/failover.json';
    }

    public static function stateFile(string $stateDir, string $id): string
    {
        return rtrim($stateDir, '/') . "/failover/$id.json";
    }

    public static function logFile(string $stateDir, string $id): string
    {
        return rtrim($stateDir, '/') . "/failover/$id.jsonl";
    }

    /**
     * One tick: probe, decide, act, record. Returns a line for the log.
     *
     * @param array{id:string,front:int,side:int,fail_after?:int,recover_after?:int} $config
     */
    public static function tick(array $config, ProcessRunner $runner, string $stateDir): string
    {
        $id = $config['id'];
        $stateFile = self::stateFile($stateDir, $id);
        @mkdir(dirname($stateFile), 0700, true);
        $state = is_file($stateFile) ? (array) json_decode((string) file_get_contents($stateFile), true) : [];
        $primary = self::probe((int) $config['front'], true);
        $fallback = self::probe((int) $config['side']);
        [$new, $action] = self::decide($state, self::healthy($primary), self::healthy($fallback), (int) ($config['fail_after'] ?? self::FAIL_AFTER), (int) ($config['recover_after'] ?? self::RECOVER_AFTER));
        $handover = new PortHandover($runner, $stateDir . '/switch');
        $note = '';
        if ($action === 'failover') {
            $err = $handover->redirect($id, (int) $config['front'], (int) $config['side'], self::PROBE_PORTS);
            if ($err !== null) {
                $new = ['mode' => 'primary', 'fails' => self::FAIL_AFTER, 'oks' => 0];
                $note = "; the redirect failed: $err";
                $action = 'failover-failed';
            }
        } elseif ($action === 'recover') {
            $handover->release($id);
        } elseif ($new['mode'] === 'fallback' && !$handover->active($id)) {
            // the redirect went away (a reboot, a firewall reload): put it back while the primary is still down
            $handover->redirect($id, (int) $config['front'], (int) $config['side'], self::PROBE_PORTS);
            $note = '; the redirect was gone and is back';
        }
        file_put_contents($stateFile, json_encode($new));
        $line = sprintf('%s primary %d, fallback %d, mode %s%s%s', gmdate('c'), $primary, $fallback, $new['mode'], $action !== null ? ", $action" : '', $note);
        if ($action !== null || $note !== '') {
            file_put_contents(self::logFile($stateDir, $id), json_encode(['when' => gmdate('c'), 'action' => $action, 'primary' => $primary, 'fallback' => $fallback, 'note' => ltrim($note, '; ')]) . "\n", FILE_APPEND);
        }
        return $line;
    }

    /** The systemd units of the watcher. @return array{service:string,timer:string} */
    public static function units(string $id, string $command, string $root): array
    {
        return [
            'service' => "[Unit]\nDescription=Failover watcher for Exponential in $root (exp-install)\nAfter=network.target\n\n"
                . "[Service]\nType=oneshot\nExecStart=$command\n",
            'timer' => "[Unit]\nDescription=Failover watcher for Exponential in $root, every 10 s (exp-install)\n\n"
                . "[Timer]\nOnBootSec=30s\nOnUnitActiveSec=10s\nAccuracySec=1s\n\n[Install]\nWantedBy=timers.target\n",
        ];
    }
}
