<?php

declare(strict_types=1);

namespace Exponential\Installer\Manifest;

use Exponential\Installer\Sign\Minisign;
use Exponential\Installer\Sign\SignatureError;
use Exponential\Installer\Support\Http;
use Exponential\Installer\Telemetry\Reporter;
use Exponential\Installer\Version;

/**
 * Fetches a channel's manifest and its signature and verifies both against the release public key. A failure is
 * reported (minimal, always: see Reporter) and stops the run. Server recipes are written to the recipe directory
 * only when their sha256 matches the signed manifest.
 */
final class ManifestClient
{
    public function __construct(private Http $http, private string $publicKey, private ?Reporter $reporter = null, private string $url = Version::MANIFEST_URL)
    {
    }

    public static function publicKey(): string
    {
        return (string) file_get_contents(Version::root() . '/keys/minisign.pub');
    }

    public function fetch(string $channel): Manifest
    {
        $url = $this->url . (str_contains($this->url, '?') ? '&' : '?') . 'channel=' . rawurlencode($channel);
        $json = $this->http->get($url);
        $sig = $this->http->get(preg_replace('/(\?|$)/', '.minisig$1', $url, 1) ?? $url);
        if ($json['status'] !== 200 || $sig['status'] !== 200) {
            throw new ManifestError("The manifest server answered {$json['status']}/{$sig['status']}", 'network');
        }
        try {
            $trusted = Minisign::verify($json['body'], $sig['body'], $this->publicKey);
        } catch (SignatureError $e) {
            $this->reporter?->verifyFailure('signature', 'manifest', (string) parse_url($url, PHP_URL_HOST), '', hash('sha256', $json['body']));
            throw new ManifestError('The manifest signature is not valid: ' . $e->getMessage());
        }
        try {
            $manifest = Manifest::fromJson($json['body']);
        } catch (ManifestError $e) {
            if ($e->check === 'expired') {
                $this->reporter?->verifyFailure('expired', 'manifest', (string) parse_url($url, PHP_URL_HOST), '', hash('sha256', $json['body']));
            }
            throw $e;
        }
        if (!str_contains($trusted, 'channel=' . $manifest->channel())) {
            throw new ManifestError('The signature belongs to another channel');
        }
        return $manifest;
    }

    /** Downloads the server recipes the manifest lists into $dir, each checked against its sha256. */
    public function syncRecipes(Manifest $manifest, string $dir): int
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $n = 0;
        foreach ($manifest->recipes() as $name => $artifact) {
            $target = "$dir/$name.yaml";
            if (is_file($target) && hash_file('sha256', $target) === $artifact['sha256']) {
                continue;
            }
            try {
                $this->http->download($artifact['url'], $target, $artifact['sha256']);
                $n++;
            } catch (\Exponential\Installer\Support\ChecksumMismatch $e) {
                $this->reporter?->verifyFailure('checksum', 'recipe', (string) parse_url($artifact['url'], PHP_URL_HOST), $e->expected, $e->actual);
                throw $e;
            }
        }
        return $n;
    }
}
