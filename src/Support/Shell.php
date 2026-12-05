<?php

declare(strict_types=1);

namespace Exponential\Installer\Support;

/** A native command line (the report's commands) as argv for the host's shell: sh on Unix, cmd.exe on Windows. */
final class Shell
{
    /** @return list<string> */
    public static function argv(string $command, string $family = PHP_OS_FAMILY): array
    {
        return $family === 'Windows' ? ['cmd.exe', '/d', '/s', '/c', $command] : ['sh', '-c', $command];
    }
}
