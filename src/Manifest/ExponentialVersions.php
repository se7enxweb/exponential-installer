<?php

declare(strict_types=1);

namespace Exponential\Installer\Manifest;

/**
 * The Exponential versions a person can choose (--version=<v>): every stable tag of se7enxweb/exponential from 6.0.0
 * on, plus dev-main, newest first. The server's /api/v1/versions answers the same list (so a new tag shows up the day
 * it is made, without a new installer); Packagist directly is the fallback.
 *
 * How each version installs (support()): exp:install from 6.0.15 (dev-main) on; before that the setup wizard driven
 * by a generated kickstart.ini. The PHP range is what the CI install matrix proved for the version (front page 200 and
 * an administrator login), not only what its composer.json allows: the tags carry no composer.lock, so they resolve
 * today's libraries.
 */
final class ExponentialVersions
{
    public const FIRST_UNATTENDED = '6.0.15';
    public const OLDEST_SUPPORTED = '6.0.0';

    /** The lowest PHP every bundle is resolved for: the launcher's own minimum. */
    public const PHP_FLOOR = '8.1';

    /**
     * Proven per version line: [first version, php min, php max (tested), install path, notes]. The first row whose
     * first version is <= the asked version applies. Kept in step with the CI matrix (versions job) and the
     * compatibility table of the docs.
     */
    public const SUPPORT = [
        ['6.0.15', '8.1', '8.5', 'exp:install', 'Velocity, Smarty, cronjob timers, every recipe'],
        ['6.0.10', '8.1', '8.5', 'setup wizard', 'PHP\'s own server (no Velocity before 6.0.15); single-site recipes only'],
        ['6.0.0', '8.1', '8.5', 'setup wizard', 'PHP\'s own server; single-site recipes only; site packages from the current package server'],
    ];

    /**
     * @param array<string,mixed> $p2 Packagist's p2 JSON of se7enxweb/exponential (tags)
     * @return array{default:string,versions:list<array<string,mixed>>}
     */
    public static function fromPackagist(array $p2): array
    {
        $tags = [];
        foreach ($p2['packages']['se7enxweb/exponential'] ?? [] as $p) {
            $v = ltrim((string) ($p['version'] ?? ''), 'v');
            if (preg_match('/^\d+\.\d+\.\d+(\.\d+)?$/', $v) && version_compare($v, self::OLDEST_SUPPORTED, '>=')) {
                $tags[$v] = true;
            }
        }
        return self::build(array_keys($tags));
    }

    /**
     * @param list<string> $tags stable versions, any order
     * @return array{default:string,versions:list<array<string,mixed>>}
     */
    public static function build(array $tags): array
    {
        usort($tags, fn ($a, $b) => version_compare($b, $a));
        $versions = [['version' => 'dev-main', 'kind' => 'branch', 'unattended' => true] + self::support('dev-main')];
        $default = 'dev-main';
        foreach ($tags as $t) {
            $unattended = version_compare($t, self::FIRST_UNATTENDED, '>=');
            $versions[] = ['version' => $t, 'kind' => 'tag', 'unattended' => $unattended] + self::support($t);
            if ($unattended && $default === 'dev-main') {
                $default = $t;
            }
        }
        return ['default' => $default, 'versions' => $versions];
    }

    public static function hasUnattendedInstall(string $version): bool
    {
        return str_starts_with($version, 'dev-') || version_compare(ltrim($version, 'v'), self::FIRST_UNATTENDED, '>=');
    }

    /** @return array{php_min:string,php_max:string,install:string,notes:string} */
    public static function support(string $version): array
    {
        $v = str_starts_with($version, 'dev-') ? '9999' : ltrim($version, 'v');
        $row = self::SUPPORT[array_key_last(self::SUPPORT)];
        foreach (self::SUPPORT as $r) {
            if (version_compare($v, $r[0], '>=')) {
                $row = $r;
                break;
            }
        }
        $notes = $row[4] . ($v === '6.0.0' ? '; no SQLite (MySQL/MariaDB); the plain site (no demo content)' : '');
        return ['php_min' => $row[1], 'php_max' => $row[2], 'install' => $row[3], 'notes' => $notes];
    }

    /** The PHP a bundle of this version is resolved for (config.platform.php). */
    public static function phpFloor(string $version): string
    {
        $min = self::support($version)['php_min'];
        return version_compare($min, self::PHP_FLOOR, '>') ? $min : self::PHP_FLOOR;
    }

    /** Whether PHP $php (x.y or x.y.z) is in the proven range of $version. */
    public static function phpSupported(string $version, string $php): bool
    {
        $s = self::support($version);
        $xy = implode('.', array_slice(explode('.', $php), 0, 2));
        return version_compare($xy, $s['php_min'], '>=') && version_compare($xy, $s['php_max'], '<=');
    }
}
