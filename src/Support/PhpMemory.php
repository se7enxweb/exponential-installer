<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

/**
 * The memory_limit of the installer's own heavy PHP steps (exp:install, console steps, cache clears). A stock PHP CLI
 * ships with 128M, too little for exp:install (it ran out on Plesk's PHP 8.1 CLI, 2026-12-22): when the PHP that runs
 * the site is configured lower than NEEDED, those steps run with -d memory_limit=NEEDED. The site's php.ini is never
 * changed.
 */
final class PhpMemory
{
    public const NEEDED = '1024M';

    /** "128M" -> 134217728, "1G" -> 1073741824, "-1" -> -1 (no limit), '' or garbage -> null (unknown) */
    public static function bytes(string $limit): ?int
    {
        $limit = trim($limit);
        if ($limit === '-1') {
            return -1;
        }
        if (!preg_match('/^(\d+)\s*([kmg]?)$/i', $limit, $m)) {
            return null;
        }
        return (int) $m[1] * match (strtolower($m[2])) {
            'k' => 1024,
            'm' => 1048576,
            'g' => 1073741824,
            default => 1,
        };
    }

    /** Whether a configured memory_limit is enough as it is (no limit, or NEEDED and more). */
    public static function sufficient(string $configured): bool
    {
        $b = self::bytes($configured);
        return $b === -1 || ($b !== null && $b >= (int) self::bytes(self::NEEDED));
    }

    /**
     * The PHP options that raise the limit for one run: [] when the configured limit is enough, else
     * ['-d', 'memory_limit=NEEDED'] (also when the limit is unknown).
     *
     * @return list<string>
     */
    public static function args(string $configured): array
    {
        return self::sufficient($configured) ? [] : ['-d', 'memory_limit=' . self::NEEDED];
    }
}
