<?php

declare(strict_types=1);

namespace Exponential\Installer\Update;

/**
 * The highlights of CHANGELOG.md for the signed manifest (bin/release manifest): per released version, the first
 * sentence of each "Added:", "Updated:", "Removed:" or "Renamed:" entry. self-update shows those of the versions it
 * skips over.
 */
final class Changelog
{
    /**
     * @param ?string $upTo only this version and the ones before it (a manifest never names a later one)
     * @return array<string,list<string>> newest version first, at most $versions versions and $perVersion lines each
     */
    public static function highlights(string $markdown, int $versions = 10, int $perVersion = 8, int $width = 160, ?string $upTo = null): array
    {
        // first the entries, each with its version (null outside a released version's section)
        $entries = [];
        $version = null;
        $current = -1;
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (preg_match('/^##\s+v?(\d+\.\d+\.\d+(?:\.\d+)?(?:-[a-z0-9.]+)?)\s*$/', $line, $m)) {
                $version = $m[1];
                $current = -1;
            } elseif (str_starts_with($line, '#')) {
                $version = null;
                $current = -1;
            } elseif ($version !== null && preg_match('/^(Added|Updated|Removed|Renamed|Fixed):\s/', $line)) {
                $entries[] = [$version, trim($line)];
                $current = count($entries) - 1;
            } elseif (trim($line) === '') {
                $current = -1;
            } elseif ($current >= 0) {
                $entries[$current][1] .= ' ' . trim($line);
            }
        }
        $out = [];
        foreach ($entries as [$v, $text]) {
            if ($upTo !== null && version_compare($v, $upTo, '>')) {
                continue;
            }
            if (!isset($out[$v]) && count($out) >= $versions) {
                break;
            }
            $out[$v] ??= [];
            if (count($out[$v]) < $perVersion) {
                $out[$v][] = self::sentence($text, $width);
            }
        }
        return $out;
    }

    /** The first sentence of an entry, without Markdown backticks, cut to $width characters. */
    public static function sentence(string $entry, int $width = 160): string
    {
        $entry = str_replace('`', '', preg_replace('/\s+/', ' ', $entry) ?? $entry);
        if (preg_match('/^(.+?[.!?])(\s|$)/', $entry, $m) && !preg_match('/\b(e\.g|i\.e|etc)\.$/', $m[1])) {
            $entry = $m[1];
        }
        $entry = rtrim($entry, '.');
        return strlen($entry) > $width ? rtrim(substr($entry, 0, $width - 3)) . '...' : $entry;
    }
}
