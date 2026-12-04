<?php

declare(strict_types=1);

namespace Exponential\Installer\Manifest;

/**
 * The Exponential versions a person can choose (--version=<v>): the stable tags of se7enxweb/exponential from
 * Packagist plus dev-main, newest first. The server's /api/v1/versions answers the same list (so a new tag shows up
 * the day it is made, without a new installer); Packagist directly is the fallback.
 *
 * The unattended install (exp:install) arrived with 6.0.15; older 6.0.x versions install through their setup
 * wizard with a kickstart.ini. The default is the newest stable tag with exp:install, else dev-main.
 */
final class ExponentialVersions
{
    public const FIRST_UNATTENDED = '6.0.15';
    public const OLDEST_SUPPORTED = '6.0.14';

    /**
     * @param array<string,mixed> $p2 Packagist's p2 JSON of se7enxweb/exponential (tags)
     * @return array{default:string,versions:list<array{version:string,kind:string,unattended:bool}>}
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
        $tags = array_keys($tags);
        usort($tags, fn ($a, $b) => version_compare($b, $a));
        return self::build($tags);
    }

    /** @param list<string> $tags stable versions, any order */
    public static function build(array $tags): array
    {
        usort($tags, fn ($a, $b) => version_compare($b, $a));
        $versions = [['version' => 'dev-main', 'kind' => 'branch', 'unattended' => true]];
        $default = 'dev-main';
        foreach ($tags as $t) {
            $unattended = version_compare($t, self::FIRST_UNATTENDED, '>=');
            $versions[] = ['version' => $t, 'kind' => 'tag', 'unattended' => $unattended];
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
}
