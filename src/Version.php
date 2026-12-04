<?php

declare(strict_types=1);

namespace Exponential\Installer;

final class Version
{
    /** Replaced by the phar builder with the release version; "dev" in a checkout. */
    public const VERSION = '0.1.0-dev';

    public const MANIFEST_URL = 'https://install.exponential.earth/api/v1/manifest';

    public static function userAgent(string $os = PHP_OS_FAMILY, string $arch = '', string $channel = 'stable'): string
    {
        $arch = $arch !== '' ? $arch : php_uname('m');
        return sprintf('exp-install/%s (%s; %s; php %s; phar; %s)', self::VERSION, strtolower($os), $arch, PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $channel);
    }

    public static function root(): string
    {
        return dirname(__DIR__);
    }
}
