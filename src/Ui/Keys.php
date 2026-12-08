<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

/**
 * One meaning for the back keys on every screen. Esc and Alt+Left always go back one level. On menus, lists and
 * pagers Backspace and Left do too; inside text input (and a yes/no toggle) they keep their editing meaning.
 */
final class Keys
{
    /** Raw terminal sequences (Laravel Prompts reads these). */
    public const RAW_ALWAYS = ["\e", "\e\e[D", "\e[1;3D", "\e[1;9D", "\eb"];
    public const RAW_LISTS = ["\177", "\x08", "\e[D", "\eOD"];

    /** Key names of the full screen (php-tui). */
    public const NAMES_ALWAYS = ['Esc', 'AltLeft'];
    public const NAMES_LISTS = ['Backspace', 'Left'];

    public static function isBack(string $key, bool $textInput = false): bool
    {
        if (in_array($key, self::RAW_ALWAYS, true) || in_array($key, self::NAMES_ALWAYS, true)) {
            return true;
        }
        return !$textInput && (in_array($key, self::RAW_LISTS, true) || in_array($key, self::NAMES_LISTS, true));
    }

    /** The footer hint of a screen; without UTF-8 the arrows and dots become words. */
    public static function hint(string $screen, bool $utf8): string
    {
        $hint = match ($screen) {
            'mode' => '↑↓ move · Enter select · ? help · q quit',
            'recipe' => '↑↓ move · Enter select · Esc back · q quit',
            'page' => '↑↓ scroll · Space/b page · Esc back · q close',
            'question' => 'Enter accept · Esc back · Ctrl+C quit',
            'confirm' => 'y/n · ←→ choose · Enter accept · Esc no',
            'done' => 'Enter print the summary and exit · ? help',
            default => 'Tab focus · l log · z zoom · ↑↓ scroll · ? help · q quit',
        };
        return $utf8 ? $hint : strtr($hint, ['↑↓' => 'up/down', '←→' => 'left/right', ' · ' => ' - ']);
    }
}
