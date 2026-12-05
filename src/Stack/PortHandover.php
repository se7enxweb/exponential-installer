<?php

declare(strict_types=1);

namespace Exponential\Installer\Stack;

use Exponential\Installer\Support\ProcessRunner;

/**
 * Hands a port from one web server to another without a refused connection: while both run, the kernel's own NAT
 * (nftables) sends new connections for the front port to the side port where the new server already answers; the
 * old server stops, the new one takes the front port, the redirect goes away. Connections that are open keep going
 * where they went (connection tracking). Only connections to this host's own addresses are redirected, never
 * outgoing ones to other hosts on the same port.
 *
 * The rules live in a table of their own (one per site), so taking them out never touches any other rule.
 */
final class PortHandover
{
    public function __construct(private ProcessRunner $runner, private string $stateDir)
    {
    }

    public static function table(string $id): string
    {
        return 'exp_switch_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($id));
    }

    /**
     * The nftables ruleset that redirects $front to $side for this host's own addresses (pure, tested). $bypass, a
     * source port range [from, to], lets local connections from those ports through: the failover watcher asks the
     * primary that way while the redirect stands.
     *
     * @param array{0:int,1:int}|null $bypass
     */
    public static function ruleset(string $id, int $front, int $side, ?array $bypass = null): string
    {
        $t = self::table($id);
        $skip = $bypass !== null ? sprintf("        tcp sport %d-%d return\n", $bypass[0], $bypass[1]) : '';
        return "table inet $t {\n"
            . "    chain pre {\n        type nat hook prerouting priority dstnat; policy accept;\n        fib daddr type local tcp dport $front redirect to :$side\n    }\n"
            . "    chain out {\n        type nat hook output priority -100; policy accept;\n$skip        fib daddr type local tcp dport $front redirect to :$side\n    }\n"
            . "}\n";
    }

    /**
     * Holds new connections to a port for a moment (pure, tested): their first packet is dropped, so the client
     * sends it again a second later instead of meeting a web server in the middle of a reload (Apache's graceful
     * reload with a changed set of listeners drops what is queued on them). The probe ports are let through, so the
     * switch can see when the server answers again.
     */
    public static function holdRuleset(string $id, int $port): string
    {
        $t = 'exp_hold_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($id));
        $rule = sprintf("        tcp dport %d tcp sport != %d-%d ct state new drop\n", $port, Failover::PROBE_PORTS[0], Failover::PROBE_PORTS[1]);
        return "table inet $t {\n"
            . "    chain in {\n        type filter hook input priority -10; policy accept;\n$rule    }\n"
            . "    chain out {\n        type filter hook output priority -10; policy accept;\n$rule    }\n"
            . "}\n";
    }

    public function hold(string $id, int $port): ?string
    {
        @mkdir($this->stateDir, 0700, true);
        $t = 'exp_hold_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($id));
        $file = rtrim($this->stateDir, '/') . "/$t.nft";
        file_put_contents($file, "add table inet $t\ndelete table inet $t\n" . self::holdRuleset($id, $port));
        $r = $this->runner->run(['nft', '-f', $file], null, [], null, 30);
        return $r->ok() ? null : trim($r->tail(3));
    }

    public function unhold(string $id): void
    {
        $t = 'exp_hold_' . preg_replace('/[^a-z0-9_]/', '_', strtolower($id));
        $this->runner->run(['nft', 'delete', 'table', 'inet', $t], null, [], null, 30);
        @unlink(rtrim($this->stateDir, '/') . "/$t.nft");
    }

    /** nftables is there and may be changed (root, a kernel with nf_tables). */
    public function available(): bool
    {
        $r = $this->runner->run(['nft', 'list', 'tables'], null, [], null, 15);
        return $r->ok();
    }

    /** @param array{0:int,1:int}|null $bypass */
    public function redirect(string $id, int $front, int $side, ?array $bypass = null): ?string
    {
        @mkdir($this->stateDir, 0700, true);
        $file = rtrim($this->stateDir, '/') . '/' . self::table($id) . '.nft';
        // one transaction: a table that is there already is replaced as a whole, with no moment without it
        $t = self::table($id);
        file_put_contents($file, "add table inet $t\ndelete table inet $t\n" . self::ruleset($id, $front, $side, $bypass));
        $r = $this->runner->run(['nft', '-f', $file], null, [], null, 30);
        return $r->ok() ? null : trim($r->tail(3));
    }

    public function release(string $id): void
    {
        $this->runner->run(['nft', 'delete', 'table', 'inet', self::table($id)], null, [], null, 30);
        @unlink(rtrim($this->stateDir, '/') . '/' . self::table($id) . '.nft');
    }

    public function active(string $id): bool
    {
        return $this->runner->run(['nft', 'list', 'table', 'inet', self::table($id)], null, [], null, 15)->ok();
    }

    /** Some process listens on this TCP port (IPv4 or IPv6), read from /proc, so the redirect does not hide it. */
    public static function listening(int $port, ?string $procNet = null): bool
    {
        $hex = sprintf('%04X', $port);
        foreach ($procNet !== null ? [$procNet] : ['/proc/net/tcp', '/proc/net/tcp6'] as $f) {
            foreach (@file($f) ?: [] as $line) {
                $cols = preg_split('/\s+/', trim($line)) ?: [];
                // local_address is ip:PORT; state 0A is LISTEN
                if (isset($cols[1], $cols[3]) && $cols[3] === '0A' && str_ends_with($cols[1], ':' . $hex)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** A free TCP port for the side server, from $from up. */
    public static function freePort(int $from): int
    {
        for ($p = max(1024, $from); $p < 65000; $p++) {
            if (self::listening($p)) {
                continue;
            }
            $s = @stream_socket_server("tcp://0.0.0.0:$p");
            if ($s !== false) {
                fclose($s);
                return $p;
            }
        }
        throw new \RuntimeException("No free port from $from");
    }
}
