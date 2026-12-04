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

    public static function bytes(int $b): string
    {
        return match (true) {
            $b >= 1073741824 => number_format($b / 1073741824, 1) . ' GB',
            $b >= 1048576 => number_format($b / 1048576, 1) . ' MB',
            $b >= 1024 => (int) ($b / 1024) . ' KB',
            default => $b . ' B',
        };
    }

    public static function size(int $done, int $total): string
    {
        $mb = fn (int $b): string => $b >= 1048576 ? (string) (int) round($b / 1048576) : number_format($b / 1048576, 1);
        return $total > 0 ? $mb($done) . '/' . $mb($total) . ' MB' : self::bytes($done);
    }

    public static function speed(int $done, int $total, float $seconds): string
    {
        $speed = $seconds > 0 ? (int) ($done / $seconds) : 0;
        $text = self::bytes($speed) . '/s';
        if ($total > 0 && $speed > 0 && $done < $total) {
            $text .= '  ETA ' . self::seconds(($total - $done) / $speed);
        }
        return $text;
    }

    /** "31.4 MB of 562.4 MB, 48.2 MB/s, ETA 11s" */
    public static function download(int $done, int $total, float $seconds): string
    {
        $speed = $seconds > 0 ? (int) ($done / $seconds) : 0;
        $mb = fn (int $b): string => $b >= 1048576 ? (string) (int) round($b / 1048576) : number_format($b / 1048576, 1);
        $text = $total > 0 ? $mb($done) . '/' . $mb($total) . ' MB' : self::bytes($done);
        $text .= '  ' . self::bytes($speed) . '/s';
        if ($total > 0 && $speed > 0 && $done < $total) {
            $text .= '  ETA ' . self::seconds(($total - $done) / $speed);
        }
        return $text;
    }

    public static function seconds(float $s): string
    {
        return $s < 10 ? number_format($s, 1) . 's' : (string) (int) round($s) . 's';
    }
}
