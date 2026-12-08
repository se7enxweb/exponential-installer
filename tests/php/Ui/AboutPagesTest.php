<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Ui;

use Exponential\Installer\Ui\AboutPages;
use PHPUnit\Framework\TestCase;

final class AboutPagesTest extends TestCase
{
    public function testTheMarkIsBoxesOnlyAndFitsEightyColumns(): void
    {
        foreach ([[true, true], [true, false], [false, false], [false, true]] as [$utf8, $color]) {
            $lines = AboutPages::boxLines($utf8, $color);
            self::assertLessThanOrEqual(7, count($lines));
            foreach ($lines as $l) {
                self::assertLessThanOrEqual(40, mb_strwidth($l));
                self::assertDoesNotMatchRegularExpression('/[A-Za-z]/', $l, 'no letters: the mark, never a name');
            }
        }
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
