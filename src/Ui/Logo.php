<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

final class Logo
{
    /** @return list<string> */
    public static function lines(bool $utf8): array
    {
        if (!$utf8) {
            return [
                ' ___                                  _   _      _ ',
                '| __|_ ___ __  ___ _ _  ___ _ _| |_(_)__ _| |',
                "| _|\\ \\ / '_ \\/ _ \\ ' \\/ -_) ' \\  _| / _` | |",
                '|___/_\\_\\ .__/\\___/_||_\\___|_||_\\__|_\\__,_|_|',
                '        |_|              Installer',
            ];
        }
        return [
            '███████╗██╗  ██╗██████╗ ',
            '██╔════╝╚██╗██╔╝██╔══██╗',
            '█████╗   ╚███╔╝ ██████╔╝',
            '██╔══╝   ██╔██╗ ██╔═══╝ ',
            '███████╗██╔╝ ██╗██║     ',
            '╚══════╝╚═╝  ╚═╝╚═╝     ',
        ];
    }
}
