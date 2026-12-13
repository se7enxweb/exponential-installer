<?php

declare(strict_types=1);

namespace Exponential\Installer\Telemetry;

/**
 * The person's telemetry choice. Never pre-ticked: null means "not asked yet", which counts as off. In --yes and
 * CI runs it is off unless EXP_INSTALL_TELEMETRY=1. The install id is random, made when telemetry is turned on,
 * and forgotten when it is turned off.
 */
final class Settings
{
    /** @param array<string,mixed> $data */
    private function __construct(private string $file, private array $data)
    {
    }

    public static function defaultFile(): string
    {
        return (getenv('XDG_CONFIG_HOME') ?: ((getenv('HOME') ?: getenv('USERPROFILE') ?: sys_get_temp_dir()) . '/.config')) . '/exp-install/telemetry.json';
    }

    public static function load(?string $file = null): self
    {
        $file ??= self::defaultFile();
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return new self($file, is_array($data) ? $data : ['enabled' => null]);
    }

    /** @param array<string,string> $env */
    public function enabled(array $env = [], bool $unattended = false): bool
    {
        if (self::optedOut($env)) {
            return false;
        }
        $forced = $env['EXP_INSTALL_TELEMETRY'] ?? '';
        if ($forced === '1') {
            return true;
        }
        if ($forced === '0' || $unattended) {
            return false;
        }
        return ($this->data['enabled'] ?? null) === true;
    }

    public function asked(): bool
    {
        return array_key_exists('enabled', $this->data) && $this->data['enabled'] !== null;
    }

    public function set(bool $on): void
    {
        $this->data['enabled'] = $on;
        $this->data['changed'] = gmdate('c');
        if ($on && empty($this->data['install_id'])) {
            $this->data['install_id'] = bin2hex(random_bytes(16));
        }
        if (!$on) {
            unset($this->data['install_id']);
        }
        $this->save();
    }

    /**
     * The opt-outs every Exponential install path honours, whatever was chosen before: EXP_SETUP_TELEMETRY=0 (the
     * kernel's switch) and DO_NOT_TRACK=1 (consoledonottrack.com). They win over EXP_INSTALL_TELEMETRY=1 and "on".
     *
     * @param array<string,string> $env
     */
    public static function optedOut(array $env): bool
    {
        $dnt = trim((string) ($env['DO_NOT_TRACK'] ?? ''));
        return ($env['EXP_SETUP_TELEMETRY'] ?? '') === '0' || ($dnt !== '' && $dnt !== '0' && strtolower($dnt) !== 'false');
    }

    /**
     * Our own automation (demo rebuilds, CI, test installs) marks its runs with EXP_TELEMETRY_CHANNEL_INTERNAL=1:
     * install.exponential.earth counts them on a line of their own, never in the public figures.
     *
     * @param array<string,string> $env
     */
    public static function internal(array $env): bool
    {
        return ($env['EXP_TELEMETRY_CHANNEL_INTERNAL'] ?? '') === '1';
    }

    private static ?string $runId = null;

    /**
     * The id of this install run (one per process, random): sent as run_id with the outcome and handed to the
     * kernel's kickstarter (EXP_TELEMETRY_RUN), so install.exponential.earth counts the run once.
     */
    public static function runId(): string
    {
        return self::$runId ??= bin2hex(random_bytes(16));
    }

    /**
     * The environment for the kernel's installer (exp:install, the kickstarter): the install path is the Exponential
     * Installer and the run is this one; when this installer does not report (not asked yet, asked No, unattended
     * without EXP_INSTALL_TELEMETRY=1), the kernel does not either (EXP_SETUP_TELEMETRY=0).
     *
     * @param array<string,string> $env
     * @return array<string,string>
     */
    public function kernelEnv(array $env = [], bool $unattended = false): array
    {
        $out = ['EXP_TELEMETRY_CHANNEL' => 'installer', 'EXP_TELEMETRY_RUN' => self::runId()];
        if (self::internal($env)) {
            $out['EXP_TELEMETRY_CHANNEL_INTERNAL'] = '1';
        }
        if (!$this->enabled($env, $unattended)) {
            $out['EXP_SETUP_TELEMETRY'] = '0';
        }
        return $out;
    }

    public function installId(): string
    {
        if (empty($this->data['install_id'])) {
            $this->data['install_id'] = bin2hex(random_bytes(16));
        }
        return $this->data['install_id'];
    }

    public function status(): string
    {
        return match ($this->data['enabled'] ?? null) {
            true => 'on',
            false => 'off',
            default => 'off (not asked yet)',
        };
    }

    private function save(): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($this->file, json_encode($this->data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        chmod($this->file, 0600);
    }
}
