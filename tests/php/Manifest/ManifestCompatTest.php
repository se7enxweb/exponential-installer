<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Manifest;

use Exponential\Installer\Manifest\Manifest;
use PHPUnit\Framework\TestCase;

/** An older launcher reads a newer manifest: top-level keys a later release adds are accepted (it is signed). */
final class ManifestCompatTest extends TestCase
{
    public function testAKeyOfALaterReleaseIsAccepted(): void
    {
        $now = new \DateTimeImmutable('2026-12-05T00:00:00Z');
        $m = [
            'schema' => 1, 'channel' => 'stable', 'version' => '0.0.0.9', 'issued' => '2026-12-04T00:00:00Z', 'expires' => '2026-12-11T00:00:00Z',
            'launcher' => ['url' => 'https://example.org/l.phar', 'sha256' => str_repeat('a', 64), 'size' => 1, 'version' => '0.0.0.9'],
            'php' => [], 'recipes' => [],
            'php_fpm' => ['linux-x86_64' => ['url' => 'https://example.org/f.tar.gz', 'sha256' => str_repeat('b', 64), 'size' => 1, 'version' => '8.5.8']],
            'something_new' => ['x' => 1],
        ];
        self::assertSame('0.0.0.9', Manifest::fromJson((string) json_encode($m), $now)->version());
    }
}
