<?php

declare(strict_types=1);

namespace Exponential\Installer\Run;

/**
 * The run's journal: JSON lines, one per event, mode 0600 in a 0700 directory. Secrets registered with secret()
 * are replaced by "***" in every line written after.
 */
final class Journal
{
    /** @var list<string> */
    private array $secrets = [];

    /** @var list<array<string,mixed>> */
    private array $events = [];

    public function __construct(public readonly string $runId, public readonly ?string $file)
    {
        if ($file !== null) {
            $dir = dirname($file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            if (!is_file($file)) {
                touch($file);
                chmod($file, 0600);
            }
        }
    }

    public static function newRunId(?\DateTimeImmutable $now = null): string
    {
        return ($now ?? new \DateTimeImmutable())->format('Ymd-His') . '-' . bin2hex(random_bytes(2));
    }

    public static function stateDir(): string
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            return '/var/log/exp-install';
        }
        $base = getenv('XDG_STATE_HOME') ?: ((getenv('HOME') ?: getenv('USERPROFILE') ?: sys_get_temp_dir()) . '/.local/state');
        return $base . '/exp-install';
    }

    public static function open(?string $runId = null, ?string $dir = null): self
    {
        $runId ??= self::newRunId();
        $dir ??= self::stateDir() . '/runs';
        return new self($runId, "$dir/$runId.jsonl");
    }

    public static function memory(): self
    {
        return new self('test', null);
    }

    public function secret(string $value): void
    {
        if ($value !== '') {
            $this->secrets[] = $value;
        }
    }

    /** @param array<string,mixed> $data */
    public function log(string $event, array $data = []): void
    {
        $entry = ['t' => gmdate('Y-m-d\TH:i:s\Z'), 'run' => $this->runId, 'event' => $event] + $data;
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        foreach ($this->secrets as $s) {
            $line = str_replace([$s, json_encode($s) ? trim((string) json_encode($s), '"') : $s], '***', $line);
        }
        $this->events[] = json_decode($line, true) ?: [];
        if ($this->file !== null) {
            file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /** @return list<array<string,mixed>> */
    public function events(): array
    {
        return $this->events;
    }

    /** @return list<array<string,mixed>> */
    public static function read(string $file): array
    {
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $d = json_decode($line, true);
            if (is_array($d)) {
                $out[] = $d;
            }
        }
        return $out;
    }
}
