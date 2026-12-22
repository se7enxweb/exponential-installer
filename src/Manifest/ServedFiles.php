<?php

declare(strict_types=1);

namespace Exponential\Installer\Manifest;

/**
 * The files a signed manifest names under the published folder's dl/, and whether the folder still has them.
 *
 * A manifest is only as good as the files it points at: a bundle removed from one node while the manifest still
 * names it makes every install fail at "code" with a 404 (2026-12-22). The release tool runs this check before a
 * manifest goes live and on every re-sign, so a missing or changed file is reported instead of served.
 */
final class ServedFiles
{
    /**
     * Every {url, sha256[, size]} entry of the manifest whose URL path starts with /dl/, keyed by that path
     * ("dl/exponential-dev-main-ea94acd54e09.tar.gz"). URLs on other hosts (Composer, FrankenPHP, Microsoft) are
     * not ours to check and are left out.
     *
     * @param array<mixed> $manifest
     * @return array<string,array{sha256:string,size:?int}>
     */
    public static function named(array $manifest): array
    {
        $found = [];
        $walk = static function (array $node) use (&$walk, &$found): void {
            if (isset($node['url'], $node['sha256']) && is_string($node['url']) && is_string($node['sha256'])) {
                $path = (string) parse_url($node['url'], PHP_URL_PATH);
                if (str_starts_with($path, '/dl/') && !str_contains($path, '..')) {
                    $found[ltrim($path, '/')] = ['sha256' => strtolower($node['sha256']), 'size' => isset($node['size']) ? (int) $node['size'] : null];
                }
            }
            foreach ($node as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        $walk($manifest);
        ksort($found);
        return $found;
    }

    /**
     * What is wrong with the folder for these entries: one line per missing or different file, [] when all is there.
     * With $hash false only presence and size are compared (cheap enough for a frequent check).
     *
     * @param array<string,array{sha256:string,size:?int}> $named
     * @return list<string>
     */
    public static function problems(string $folder, array $named, bool $hash = true): array
    {
        $out = [];
        foreach ($named as $rel => $want) {
            $file = rtrim($folder, '/') . '/' . $rel;
            if (!is_file($file)) {
                $out[] = "MISSING $rel";
                continue;
            }
            $size = filesize($file);
            if ($want['size'] !== null && $size !== $want['size']) {
                $out[] = "SIZE $rel is $size bytes, the manifest says {$want['size']}";
                continue;
            }
            if ($hash && hash_file('sha256', $file) !== $want['sha256']) {
                $out[] = "SHA256 $rel does not match the manifest";
            }
        }
        return $out;
    }
}
