<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Host;

use Exponential\Installer\Host\Detector;
use Exponential\Installer\Ui\Theme;
use PHPUnit\Framework\TestCase;

final class DetectorTest extends TestCase
{
    public function testOsRelease(): void
    {
        self::assertSame(['rocky', '9.4'], Detector::parseOsRelease("NAME=\"Rocky Linux\"\nID=\"rocky\"\nVERSION_ID=\"9.4\"\n"));
        self::assertSame(['alpine', '3.20.3'], Detector::parseOsRelease("ID=alpine\nVERSION_ID=3.20.3\n"));
    }

    public function testArchAndColours(): void
    {
        self::assertSame('aarch64', Detector::normaliseArch('arm64'));
        self::assertSame('x86_64', Detector::normaliseArch('amd64'));
        self::assertSame(0, Detector::colorDepth(['NO_COLOR' => '1', 'TERM' => 'xterm-256color'], true));
        self::assertSame(0, Detector::colorDepth(['TERM' => 'dumb'], true));
        self::assertSame(0, Detector::colorDepth(['TERM' => 'xterm'], false));
        self::assertSame(16777216, Detector::colorDepth(['COLORTERM' => 'truecolor'], true));
        self::assertSame(256, Detector::colorDepth(['TERM' => 'xterm-256color'], true));
        self::assertTrue(Detector::isCi(['GITHUB_ACTIONS' => 'true']));
        self::assertFalse(Detector::isCi(['CI' => 'false']));
    }

    public function testPaletteContrastIsAtLeast45(): void
    {
        foreach ([Theme::DARK, Theme::LIGHT] as $p) {
            foreach (['ink', 'muted', 'accent', 'ok', 'warn', 'fail'] as $role) {
                self::assertGreaterThanOrEqual(4.5, Theme::contrast($p[$role], $p['night']), "$role on night");
            }
        }
    }
}
