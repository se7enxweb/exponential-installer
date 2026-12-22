<?php

declare(strict_types=1);

namespace Exponential\Installer\Manifest;

/**
 * One prebuilt Exponential bundle per PHP band. Exponential 6.0.15 and later require se7enxweb/exponential-php-floor,
 * which has one release line per PHP range (1.2 for PHP 8.1 to 8.3, 1.3 for 8.4 and later), so the bundle resolved
 * for PHP 8.1 is not the package set Composer would choose on PHP 8.4 or 8.5. The release builds one bundle per band
 * and the signed manifest lists them under "bundles" with their range; the installer downloads the one whose range
 * holds the PHP it found, and builds with Composer when none does.
 *
 * The manifest keeps "artifacts.exponential-<channel>" pointing at the bundle of the lowest band, unchanged in form, so
 * an installer that does not know "bundles" still installs as before.
 */
final class BundleBands
{
    /**
     * The bands: [lowest PHP, highest PHP ('' = no upper end)]. Kept in step with the release lines of
     * se7enxweb/exponential-php-floor. The first band is the one older installers get.
     */
    public const BANDS = [['8.1', '8.3'], ['8.4', '']];

    /** @return array{php_min:string,php_max:string} the band that starts at $min */
    public static function band(string $min): array
    {
        foreach (self::BANDS as [$lo, $hi]) {
            if ($lo === $min) {
                return ['php_min' => $lo, 'php_max' => $hi];
            }
        }
        throw new \InvalidArgumentException("No bundle band starts at PHP $min (bands: " . implode(', ', array_map(static fn (array $b): string => self::label($b[0], $b[1]), self::BANDS)) . ')');
    }

    public static function lowest(): string
    {
        return self::BANDS[0][0];
    }

    public static function label(string $min, string $max): string
    {
        return $max === '' ? "PHP $min and later" : ($min === $max ? "PHP $min" : "PHP $min to $max");
    }

    /** "8.4.3", "8.4.0-dev", "8.4" -> "8.4" */
    public static function xy(string $php): string
    {
        return preg_match('/^(\d+)\.(\d+)/', $php, $m) ? "$m[1].$m[2]" : '';
    }

    /** @param array<string,mixed> $entry a band entry (php_min, php_max) */
    public static function contains(array $entry, string $php): bool
    {
        $xy = self::xy($php);
        $min = (string) ($entry['php_min'] ?? '');
        $max = (string) ($entry['php_max'] ?? '');
        if ($xy === '' || $min === '') {
            return false;
        }
        return version_compare($xy, $min, '>=') && ($max === '' || version_compare($xy, $max, '<='));
    }

    /**
     * The bundle to download for $key ("exponential-main") on PHP $php, from the manifest's variables (artifacts,
     * bundles). With bands listed: the band that holds $php, or null with the reason when none does. Without bands
     * (a manifest of 0.0.0.16 and earlier, or a single-bundle build): the one artifact, as before.
     *
     * @param array<string,mixed> $manifest
     * @return array{0:?array<string,mixed>,1:string} [bundle or null, why there is none ('' when there is one or never was)]
     */
    public static function select(array $manifest, string $key, string $php): array
    {
        $bands = $manifest['bundles'][$key] ?? null;
        if (is_array($bands) && $bands !== []) {
            $ranges = [];
            foreach ($bands as $b) {
                if (!is_array($b) || !isset($b['url'], $b['sha256'])) {
                    continue;
                }
                if (self::contains($b, $php)) {
                    return [$b, ''];
                }
                $ranges[] = self::label((string) ($b['php_min'] ?? '?'), (string) ($b['php_max'] ?? ''));
            }
            return [null, 'no prebuilt bundle for PHP ' . (self::xy($php) ?: $php) . ' (bundles for ' . implode('; ', $ranges) . ')'];
        }
        $one = $manifest['artifacts'][$key] ?? null;
        return [is_array($one) ? $one : null, ''];
    }

    /**
     * Whether a bundle's Composer platform check (vendor/composer/platform_check.php, '' when it has none) fits the
     * band that starts at $min: the PHP it demands must be at most $min (the bundle runs on the band's lowest PHP),
     * and for a band above the lowest at least $min (it holds that band's package set, not the one of PHP 8.1).
     *
     * @return array{0:bool,1:string} [fits, the line to print]
     */
    public static function checkPlatform(string $platformCheck, string $min): array
    {
        [$maj, $mn] = array_map('intval', explode('.', $min) + [1 => '0']);
        $low = $maj * 10000 + $mn * 100;
        $needsFloor = version_compare($min, self::lowest(), '>');
        if (!preg_match('/PHP_VERSION_ID >= (\d+)/', $platformCheck, $m)) {
            return $needsFloor
                ? [false, "the bundle has no platform check, so it was not resolved for PHP $min (the PHP $min band holds a package set that demands it)"]
                : [true, "no platform check in the bundle (PHP $min)"];
        }
        $id = (int) $m[1];
        if ($id > $low + 99) {
            return [false, "the bundle's platform check needs PHP_VERSION_ID >= $id, above PHP $min"];
        }
        if ($needsFloor && $id < $low) {
            return [false, "the bundle's platform check needs only PHP_VERSION_ID >= $id: it was resolved for a lower PHP than the PHP $min band"];
        }
        return [true, "platform check PHP_VERSION_ID >= $id accepts PHP $min" . ($needsFloor ? " and matches its band" : '')];
    }
}
