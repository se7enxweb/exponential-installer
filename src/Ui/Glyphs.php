<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

/** State words and glyphs: every state has a word, so nothing is said by colour alone. */
final class Glyphs
{
    public const SPINNER_UTF8 = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];
    public const SPINNER_ASCII = ['|', '/', '-', '\\'];

    public static function state(string $state, bool $utf8): string
    {
        $u = ['ok' => '✔', 'skip' => '↷', 'fail' => '✘', 'plan' => '•', 'run' => '▶', 'wait' => '·'];
        $a = ['ok' => '+', 'skip' => '=', 'fail' => 'x', 'plan' => '*', 'run' => '>', 'wait' => '.'];
        return ($utf8 ? $u : $a)[$state] ?? '?';
    }

    public static function word(string $state): string
    {
        return ['ok' => 'ok', 'skip' => 'skip', 'fail' => 'FAIL', 'plan' => 'plan', 'run' => 'run', 'wait' => 'wait'][$state] ?? $state;
    }

    public static function seconds(float $s): string
    {
        return $s < 10 ? number_format($s, 1) . 's' : (string) (int) round($s) . 's';
    }
}
