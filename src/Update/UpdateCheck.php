<?php

declare(strict_types=1);

namespace Exponential\Installer\Update;

use Exponential\Installer\Manifest\Manifest;

/**
 * The update notice: at most once every 24 hours the channel's signed manifest is asked for the launcher's version,
 * and when it is newer than this one, one line says so. It never updates and never asks; it stays silent offline and
 * on any error, and a manifest is used only when its signature verified (the fetch closure is ManifestClient::fetch,
 * the same check self-update makes). The last check is kept in a small state file with its time.
 */
final class UpdateCheck
{
    public const INTERVAL = 86400;
    public const TIMEOUT = 3.0;
    public const RELEASES = 'https://github.com/se7enxweb/exponential-installer/releases/tag/v';

    /** Commands with no notice: self-update says it itself, self-version and completion are read by people and scripts. */
    public const SKIPPED_COMMANDS = ['self-update', 'self-version', 'completion', '_complete'];

    /**
     * @param \Closure():?Manifest $fetch the channel's verified manifest (throws or returns null when there is none)
     * @param \Closure():int|null $clock
     */
    public function __construct(private string $stateFile, private string $current, private string $channel, private \Closure $fetch, private ?\Closure $clock = null)
    {
    }

    /**
     * Why no check is made, or null when one may be made.
     *
     * @param array<string,string> $env
     */
    public static function skipReason(array $env, string $command, bool $optOut, bool $json, string $current): ?string
    {
        $yes = fn (string $v) => !in_array(strtolower(trim($v)), ['', '0', 'false', 'no', 'off'], true);
        return match (true) {
            $optOut => '--no-update-check',
            $yes((string) ($env['EXP_INSTALL_NO_UPDATE_CHECK'] ?? '')) => 'EXP_INSTALL_NO_UPDATE_CHECK',
            $yes((string) ($env['CI'] ?? '')) => 'CI',
            ($env['EXP_INSTALL_OFFLINE'] ?? '') === '1' => 'EXP_INSTALL_OFFLINE',
            $json => '--json',
            in_array($command, self::SKIPPED_COMMANDS, true) => $command,
            !self::isVersion($current) => 'not a release',
            default => null,
        };
    }

    public static function isVersion(string $v): bool
    {
        return (bool) preg_match('/^\d+\.\d+\.\d+(\.\d+)?(-[a-z0-9.]+)?$/', $v);
    }

    /** The notice line when $latest is newer than $current, else null. */
    public static function notice(string $latest, string $current): ?string
    {
        if (!self::isVersion($latest) || !self::isVersion($current) || !version_compare($latest, $current, '>')) {
            return null;
        }
        return "exp-install $latest is available (this is $current): run exp-install self-update";
    }

    /**
     * Checks when the last check is 24 hours old (or of another channel, or missing) and returns the notice, else null.
     * The time of the attempt is written before the manifest is asked, so a failing or slow server is asked once a
     * day too; when the state cannot be written, nothing is asked at all.
     */
    public function run(): ?string
    {
        try {
            $now = $this->now();
            $state = $this->load();
            if ($state !== null && $state['channel'] === $this->channel && $state['checked'] <= $now && $now - $state['checked'] < self::INTERVAL) {
                return null;
            }
            $previous = $state !== null && $state['channel'] === $this->channel ? $state['latest'] : null;
            if (!$this->save($now, $previous, false)) {
                return null;
            }
            $latest = null;
            try {
                $latest = ($this->fetch)()?->version();
            } catch (\Throwable) {
            }
            if ($latest === null) {
                return null;
            }
            $this->save($now, $latest, true);
            return self::notice($latest, $this->current);
        } catch (\Throwable) {
            return null;
        }
    }

    /** self-update has just read the verified manifest: that counts as today's check. */
    public function record(string $latest): void
    {
        try {
            $this->save($this->now(), $latest, true);
        } catch (\Throwable) {
        }
    }

    /** @return array{checked:int,channel:string,latest:?string,ok:bool}|null */
    public function load(): ?array
    {
        $data = is_file($this->stateFile) ? json_decode((string) @file_get_contents($this->stateFile), true) : null;
        if (!is_array($data) || !is_int($data['checked'] ?? null) || !is_string($data['channel'] ?? null)) {
            return null;
        }
        $latest = $data['latest'] ?? null;
        return ['checked' => $data['checked'], 'channel' => $data['channel'], 'latest' => is_string($latest) ? $latest : null, 'ok' => (bool) ($data['ok'] ?? false)];
    }

    private function save(int $now, ?string $latest, bool $ok): bool
    {
        $dir = dirname($this->stateFile);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return false;
        }
        $json = json_encode(['checked' => $now, 'channel' => $this->channel, 'latest' => $latest, 'ok' => $ok, 'current' => $this->current], JSON_UNESCAPED_SLASHES) . "\n";
        $tmp = $this->stateFile . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json) === false) {
            return false;
        }
        if (!@rename($tmp, $this->stateFile)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    /**
     * The changelog highlights a manifest carries for the versions after $from up to and including $to, oldest first.
     *
     * @param mixed $highlights the manifest's "highlights": {"0.0.0.7": ["Added: ...", ...], ...}
     * @return array<string,list<string>>
     */
    public static function highlights(mixed $highlights, string $from, string $to): array
    {
        if (!is_array($highlights)) {
            return [];
        }
        $out = [];
        foreach ($highlights as $version => $lines) {
            $version = (string) $version;
            if (!self::isVersion($version) || !is_array($lines) || !version_compare($version, $from, '>') || !version_compare($version, $to, '<=')) {
                continue;
            }
            $lines = array_values(array_filter($lines, fn ($l) => is_string($l) && trim($l) !== ''));
            if ($lines !== []) {
                $out[$version] = $lines;
            }
        }
        uksort($out, 'version_compare');
        return $out;
    }
}
