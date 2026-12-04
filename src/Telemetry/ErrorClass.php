<?php

declare(strict_types=1);

namespace Exponential\Installer\Telemetry;

/**
 * The error classes a failure is reported with: a fixed list, so a report can never carry a message, a path, a
 * host name or an environment value.
 */
final class ErrorClass
{
    public const UNKNOWN = 'unknown';
    public const PHP_VERSION = 'php.version';
    public const PHP_EXTENSION = 'php.missing-extension';
    public const PACKAGE_MANAGER = 'pkg.failed';
    public const COMPOSER = 'composer.failed';
    public const NETWORK = 'network.failed';
    public const CHECKSUM = 'verify.checksum';
    public const SIGNATURE = 'verify.signature';
    public const DATABASE = 'db.connect';
    public const INSTALL = 'exponential.install';
    public const KERNEL_TOO_OLD = 'exponential.no-unattended-install';
    public const SERVE = 'serve.failed';
    public const HTTP_CHECK = 'http.check';
    public const LOGIN = 'admin.login';
    public const PERMISSION = 'fs.permission';
    public const DISK = 'fs.disk-full';
    public const SYSTEMD = 'service.failed';
    public const XNE = 'xne.failed';
    public const USER_ABORT = 'user.abort';
    public const TIMEOUT = 'step.timeout';

    /** @return list<string> */
    public static function all(): array
    {
        return array_values((new \ReflectionClass(self::class))->getConstants());
    }
}
