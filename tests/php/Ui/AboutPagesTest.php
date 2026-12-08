<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Ui;

use Exponential\Installer\Ui\AboutPages;
use PHPUnit\Framework\TestCase;

final class AboutPagesTest extends TestCase
{
    /** The mark of the exponential.earth header: two squares, the orange one in front, lower right. */
    public function testTheMarkFollowsTheHeaderSvg(): void
    {
        self::assertSame([
            '┌──────────────┐',
            '│              │',
            '│              │',
            '│     ┌─────────────┐',
            '│     │             │',
            '│     │             │',
            '│     │             │',
            '└─────│             │',
            '      │             │',
            '      └─────────────┘',
        ], AboutPages::boxLines(true));
        // proportions in SVG units (2.3 a column, 4.6 a row): both squares about square, the front one smaller and
        // offset by about 13.6 units both ways, as in the SVG (36 x 37 and 32.6 x 32.5)
        [$bc0, $br0, $bc1, $br1] = AboutPages::BACK;
        [$fc0, $fr0, $fc1, $fr1] = AboutPages::FRONT;
        self::assertEqualsWithDelta(36.0, ($bc1 - $bc0 + 1) * 2.3, 2.5);
        self::assertEqualsWithDelta(37.0, ($br1 - $br0 + 1) * 4.6, 4.6);
        self::assertEqualsWithDelta(32.6, ($fc1 - $fc0 + 1) * 2.3, 2.5);
        self::assertEqualsWithDelta(13.6, ($fc0 - $bc0) * 2.3, 2.5);
        self::assertEqualsWithDelta(13.6, ($fr0 - $br0) * 4.6, 4.6);
        foreach ([true, false] as $utf8) {
            foreach (AboutPages::boxLines($utf8) as $l) {
                self::assertLessThanOrEqual(40, mb_strwidth($l));
                self::assertDoesNotMatchRegularExpression('/[A-Za-z]/', $l, 'no letters: the mark, never a name');
            }
        }
        $roles = array_unique(array_merge(...array_map(fn ($row) => array_column($row, 1), AboutPages::boxes(true))));
        sort($roles);
        self::assertSame(['back', 'front', 'ink'], $roles);
    }

    public function testAboutNamesTheOldProductOnlyAsHistory(): void
    {
        $text = json_encode(AboutPages::about([['name' => 'sevenx_multisite_react', 'summary' => 'React', 'description' => '', 'thumbnail' => '']]));
        self::assertStringContainsString('sevenx_multisite_react', (string) $text);
        foreach (AboutPages::about([]) as $sec) {
            foreach ($sec['lines'] as $line) {
                if (str_contains($line, 'eZ Publish')) {
                    self::assertMatchesRegularExpression('/^(19|20)\d\d\s|^\s{7}/', $line, "eZ Publish only in the dated history: $line");
                }
            }
        }
        self::assertStringContainsString('install.exponential.earth', (string) json_encode(AboutPages::about([])));
    }

    public function testCreditsCarryNamesNeverAddresses(): void
    {
        $data = AboutPages::creditsData();
        self::assertNotSame([], $data['installer']['packages'] ?? [], 'src/Ui/credits.json lists the installer libraries (bin/credits)');
        self::assertStringNotContainsString('@', (string) json_encode($data['kernel']['contributors'] ?? []));
        $titles = array_column(AboutPages::credits($data), 'title');
        self::assertContains('CJW Network', $titles);
        self::assertContains('Libraries of this installer (composer.lock)', $titles);
    }
}
