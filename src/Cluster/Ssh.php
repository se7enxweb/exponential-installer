<?php

declare(strict_types=1);

namespace Exponential\Installer\Cluster;

use Exponential\Installer\Support\ProcessResult;
use Exponential\Installer\Support\ProcessRunner;

/**
 * The controller's way to a node: OpenSSH, agentless. Every connection uses the cluster's own key and its pinned
 * known_hosts with StrictHostKeyChecking=yes, so a node whose host key changed is refused, never silently trusted.
 * Host keys are pinned on first contact (trust on first use) after their fingerprint was shown and confirmed, or
 * given beforehand in the cluster file (host_key). A first login by password (one time, never stored) puts the
 * cluster's public key on the node; it is handed to ssh through SSH_ASKPASS in the child's environment only.
 */
final class Ssh
{
    public function __construct(private Inventory $inv, private ProcessRunner $runner)
    {
    }

    public function keyFile(): string
    {
        $k = (string) ($this->inv->data['ssh']['key'] ?? 'id_ed25519');
        return str_starts_with($k, '/') || str_starts_with($k, '~') ? str_replace('~', (string) getenv('HOME'), $k) : $this->inv->dir() . '/' . $k;
    }

    public function knownHosts(): string
    {
        return $this->inv->dir() . '/known_hosts';
    }

    /** The cluster key: an existing one is kept; otherwise ed25519 without a passphrase, 0600 (the agent is used too). */
    public function ensureKey(): string
    {
        $key = $this->keyFile();
        if (is_file($key)) {
            return 'kept ' . $key;
        }
        @mkdir(dirname($key), 0700, true);
        $r = $this->runner->run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'exp-install cluster ' . $this->inv->name(), '-f', $key], null, [], null, 60);
        if (!$r->ok()) {
            throw new \RuntimeException('ssh-keygen failed: ' . $r->tail(2));
        }
        @chmod($key, 0600);
        return 'made ' . $key;
    }

    /** @param array<string,mixed> $node */
    public static function target(array $node, array $defaults): string
    {
        return (string) ($node['user'] ?? $defaults['user'] ?? 'root') . '@' . $node['host'];
    }

    /**
     * ssh's options for a node: the cluster key, the pinned known_hosts only, strict checking, no password prompts,
     * and one multiplexed connection per node (ControlMaster) so many commands cost one handshake.
     *
     * @param array<string,mixed> $node
     * @return list<string>
     */
    public function options(array $node, bool $batch = true, bool $mux = true): array
    {
        $ssh = (array) ($this->inv->data['ssh'] ?? []);
        $o = [
            '-p', (string) ($node['port'] ?? $ssh['port'] ?? 22),
            '-o', 'UserKnownHostsFile=' . $this->knownHosts(),
            '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'StrictHostKeyChecking=yes',
            '-o', 'HashKnownHosts=no',
            '-o', 'ConnectTimeout=15',
            '-o', 'ServerAliveInterval=15',
        ];
        if ($mux) {
            array_push($o, '-o', 'ControlMaster=auto', '-o', 'ControlPath=' . sys_get_temp_dir() . '/exp-ssh-%C', '-o', 'ControlPersist=60');
        }
        if (is_file($this->keyFile())) {
            array_push($o, '-i', $this->keyFile(), '-o', 'IdentitiesOnly=' . (getenv('SSH_AUTH_SOCK') ? 'no' : 'yes'));
        }
        if ($batch) {
            array_push($o, '-o', 'BatchMode=yes');
        }
        return $o;
    }

    /**
     * Runs a shell command on a node; $stdin (a script, a secret file) goes through the connection, never on a
     * command line.
     *
     * @param array<string,mixed> $node
     * @return list<string>
     */
    public function argv(array $node, string $command): array
    {
        return ['ssh', ...$this->options($node), self::target($node, (array) ($this->inv->data['ssh'] ?? [])), $command];
    }

    /** @param array<string,mixed> $node */
    public function run(array $node, string $command, ?string $stdin = null, ?\Closure $onLine = null, float $timeout = 1800.0): ProcessResult
    {
        if ($stdin === null) {
            return $this->runner->run($this->argv($node, $command), null, [], $onLine, $timeout);
        }
        $p = new \Symfony\Component\Process\Process($this->argv($node, $command), null, null, $stdin, $timeout);
        $t = microtime(true);
        $p->run($onLine === null ? null : function (string $type, string $data) use ($onLine): void {
            foreach (preg_split('/\R/', rtrim($data)) ?: [] as $l) {
                $onLine($l);
            }
        });
        return new ProcessResult((int) $p->getExitCode(), $p->getOutput(), $p->getErrorOutput(), microtime(true) - $t);
    }

    /**
     * The node's host keys as the network shows them now (ssh-keyscan), with their SHA256 fingerprints.
     *
     * @param array<string,mixed> $node
     * @return list<array{line:string,type:string,fingerprint:string}>
     */
    public function scan(array $node): array
    {
        $port = (string) ($node['port'] ?? $this->inv->data['ssh']['port'] ?? 22);
        $r = $this->runner->run(['ssh-keyscan', '-T', '10', '-p', $port, '-t', 'ed25519,ecdsa,rsa', (string) $node['host']], null, [], null, 60);
        $keys = [];
        foreach (preg_split('/\R/', $r->out) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $parts = preg_split('/\s+/', $line) ?: [];
            if (count($parts) < 3) {
                continue;
            }
            $keys[] = ['line' => $line, 'type' => $parts[1], 'fingerprint' => self::fingerprint($parts[2])];
        }
        return $keys;
    }

    /** SHA256 fingerprint of a base64 public key blob, the way ssh-keygen -l writes it. */
    public static function fingerprint(string $blob): string
    {
        $raw = base64_decode($blob, true);
        return $raw === false ? '' : 'SHA256:' . rtrim(base64_encode(hash('sha256', $raw, true)), '=');
    }

    /**
     * Pins a node's host key in the cluster's known_hosts. With $expected (the cluster file's host_key, or the
     * fingerprint the person confirmed) only a key with that fingerprint is pinned; a mismatch is refused.
     *
     * @param array<string,mixed> $node
     * @return string the pinned fingerprint
     */
    public function pin(array $node, string $expected): string
    {
        $keys = $this->scan($node);
        if ($keys === []) {
            throw new \RuntimeException("No SSH host key from {$node['host']} (is sshd running and the port open?)");
        }
        $match = array_values(array_filter($keys, fn ($k) => $k['fingerprint'] === $expected));
        if ($match === []) {
            throw new \RuntimeException("Host key of {$node['name']} ({$node['host']}) does not match the pinned $expected: it offers " . implode(', ', array_column($keys, 'fingerprint')) . '. Nothing was trusted.');
        }
        $port = (int) ($node['port'] ?? $this->inv->data['ssh']['port'] ?? 22);
        $hostField = $port === 22 ? (string) $node['host'] : '[' . $node['host'] . ']:' . $port;
        $line = $hostField . ' ' . implode(' ', array_slice(preg_split('/\s+/', $match[0]['line']) ?: [], 1, 2));
        $file = $this->knownHosts();
        $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        $lines = array_values(array_filter($lines, fn ($l) => !str_starts_with($l, $hostField . ' ')));
        $lines[] = $line;
        @mkdir(dirname($file), 0700, true);
        file_put_contents($file, implode("\n", $lines) . "\n");
        @chmod($file, 0600);
        return $expected;
    }

    /** @param array<string,mixed> $node */
    public function pinned(array $node): bool
    {
        $port = (int) ($node['port'] ?? $this->inv->data['ssh']['port'] ?? 22);
        $hostField = $port === 22 ? (string) $node['host'] : '[' . $node['host'] . ']:' . $port;
        return is_file($this->knownHosts()) && str_contains("\n" . (string) file_get_contents($this->knownHosts()), "\n" . $hostField . ' ');
    }

    /**
     * Puts the cluster's public key into the node's authorized_keys with a password given once: ssh reads it from
     * an askpass helper that prints an environment variable of its own process; nothing is written or logged.
     *
     * @param array<string,mixed> $node
     */
    public function authorize(array $node, string $password): ProcessResult
    {
        $pub = (string) @file_get_contents($this->keyFile() . '.pub');
        if ($pub === '') {
            throw new \RuntimeException('No public key ' . $this->keyFile() . '.pub');
        }
        $askpass = $this->inv->dir() . '/askpass.sh';
        if (!is_file($askpass)) {
            file_put_contents($askpass, "#!/bin/sh\nprintf '%s\\n' \"\$EXP_SSH_ONE_TIME_PASSWORD\"\n");
            @chmod($askpass, 0700);
        }
        $cmd = 'umask 077; mkdir -p ~/.ssh && touch ~/.ssh/authorized_keys && (grep -qxF ' . escapeshellarg(trim($pub)) . ' ~/.ssh/authorized_keys || printf "%s\n" ' . escapeshellarg(trim($pub)) . ' >> ~/.ssh/authorized_keys)';
        $opts = $this->options($node, false, false);
        $argv = ['ssh', ...$opts, '-o', 'PreferredAuthentications=password,keyboard-interactive', '-o', 'PubkeyAuthentication=no', '-o', 'NumberOfPasswordPrompts=1', self::target($node, (array) ($this->inv->data['ssh'] ?? [])), $cmd];
        return $this->runner->run($argv, null, ['SSH_ASKPASS' => $askpass, 'SSH_ASKPASS_REQUIRE' => 'force', 'DISPLAY' => ':0', 'EXP_SSH_ONE_TIME_PASSWORD' => $password], null, 60);
    }
}
