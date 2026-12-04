<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

/**
 * The palette (design doc section 7). Each pair reaches 4.5:1 on its background. Light terminals swap ink and
 * night. ANSI fallbacks for 16 colours.
 */
final class Theme
{
    public const DARK = [
        'night' => '#0E1117', 'ink' => '#E6E8EF', 'muted' => '#94A3B8', 'accent' => '#9B85FF',
        'ok' => '#2DD4BF', 'warn' => '#F5A524', 'fail' => '#FB7185', 'panel' => '#161B26', 'border' => '#334155',
    ];
    public const LIGHT = [
        'night' => '#FFFFFF', 'ink' => '#0F172A', 'muted' => '#475569', 'accent' => '#5B3FE0',
        'ok' => '#0F766E', 'warn' => '#9A5B00', 'fail' => '#BE123C', 'panel' => '#F8FAFC', 'border' => '#CBD5E1',
    ];
    public const ANSI = ['ink' => '0', 'muted' => '90', 'accent' => '35', 'ok' => '32', 'warn' => '33', 'fail' => '31', 'border' => '90'];

    /** @param array<string,string> $env */
    public static function isLight(array $env, ?string $forced = null): bool
    {
        if ($forced !== null) {
            return $forced === 'light';
        }
        $fgbg = $env['COLORFGBG'] ?? '';
        if (preg_match('/;(\d+)$/', $fgbg, $m)) {
            return in_array((int) $m[1], [7, 15], true);
        }
        return false;
    }

    /** @return array{0:int,1:int,2:int} */
    public static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    /** WCAG contrast ratio of two colours. */
    public static function contrast(string $a, string $b): float
    {
        $l = static function (string $hex): float {
            $c = array_map(static function (int $v): float {
                $s = $v / 255;
                return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
            }, self::rgb($hex));
            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        [$x, $y] = [$l($a), $l($b)];
        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /** One colour of the sweep across the logo: accent to teal and back, by position 0..1. */
    public static function sweep(float $t): string
    {
        $from = self::rgb('#7C5CFF');
        $to = self::rgb('#2DD4BF');
        $k = 0.5 - 0.5 * cos(2 * M_PI * $t);
        return sprintf('#%02X%02X%02X', ...array_map(fn ($i) => (int) round($from[$i] + ($to[$i] - $from[$i]) * $k), [0, 1, 2]));
    }
}
