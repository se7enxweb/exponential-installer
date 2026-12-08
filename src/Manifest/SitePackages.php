<?php

declare(strict_types=1);

namespace Exponential\Installer\Manifest;

use Exponential\Installer\Step\Action\ExponentialInstall;
use Exponential\Installer\Support\Http;

/**
 * The site packages the setup wizard can install, read from the package index the wizard itself uses (index.xml in
 * the version's folder of the package server): every package of type "site" with its summary, description and
 * thumbnail. Nothing is hard-coded, so a new site package (sevenx_multisite_react, a CJW site) is offered as soon as
 * the index lists it.
 */
final class SitePackages
{
    /** The folder whose index serves a version without a folder of its own (dev-main, a version not mirrored). */
    public const NEWEST_FOLDER = '6.0.15';

    /**
     * @return list<array{name:string,summary:string,description:string,thumbnail:string}> site packages, index order
     */
    public static function parse(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if ($doc === false) {
            return [];
        }
        $out = [];
        foreach ($doc->package as $p) {
            $name = (string) $p['name'];
            if ((string) $p['type'] !== 'site' || !preg_match('/^[a-z0-9_]+$/', $name)) {
                continue;
            }
            $out[] = ['name' => $name, 'summary' => (string) $p['summary'], 'description' => (string) $p['description'],
                      'thumbnail' => (string) $p['thumbnail_url']];
        }
        return $out;
    }

    /** The index URLs to try for an Exponential version: its own folder, then the newest. @return list<string> */
    public static function indexUrls(string $version, string $server = ExponentialInstall::PACKAGE_SERVER): array
    {
        $server = rtrim($server, '/') . '/';
        $urls = [];
        if (preg_match('/^v?(6\.0\.\d+)$/', $version, $m)) {
            $urls[] = $server . $m[1] . '/index.xml';
        }
        $urls[] = $server . self::NEWEST_FOLDER . '/index.xml';
        return array_values(array_unique($urls));
    }

    /**
     * The site packages for a version from the package server; an empty list when no index answers (offline): then
     * any package name is passed to the wizard as given.
     *
     * @return list<array{name:string,summary:string,description:string,thumbnail:string}>
     */
    public static function fetch(Http $http, string $version, string $server = ExponentialInstall::PACKAGE_SERVER): array
    {
        foreach (self::indexUrls($version, $server) as $url) {
            try {
                $r = $http->get($url);
            } catch (\Throwable) {
                continue;
            }
            if ($r['status'] === 200 && ($list = self::parse((string) $r['body'])) !== []) {
                return $list;
            }
        }
        return [];
    }

    /**
     * Checks a chosen package against the list; the message names every package the wizard offers.
     *
     * @param list<array{name:string,summary:string,description:string,thumbnail:string}> $list
     */
    public static function check(string $package, array $list): void
    {
        if ($list === [] || $package === '' || in_array($package, array_column($list, 'name'), true)) {
            return;
        }
        throw new \InvalidArgumentException("The setup wizard has no site package '$package'. Site packages: "
            . implode(', ', array_column($list, 'name')) . ' (exp-install packages)');
    }
}
