<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Step\Action\ExponentialInstall;
use Exponential\Installer\Support\SetupWizard;
use PHPUnit\Framework\TestCase;

/** The path of Exponential before 6.0.15: kickstart.ini and the setup wizard's forms. */
final class SetupWizardTest extends TestCase
{
    public function testKickstartContinuesEveryStepAndMapsThePackage(): void
    {
        $ini = SetupWizard::kickstartIni(ExponentialInstall::kickstartBlocks(['db' => 'sqlite', 'package' => 'sevenx_multisite', 'title' => 'T'], 'pw-123456789012', 'http://localhost:8087'));
        self::assertSame(10, substr_count($ini, 'Continue=true'));
        self::assertStringContainsString("[database_choice]\nContinue=true\nType=sqlite3", $ini);
        self::assertStringContainsString('Site_package=sevenx_site', $ini, 'sevenx_multisite arrived with 6.0.15');
        self::assertStringContainsString("Languages[]\n", $ini);
        self::assertStringContainsString('Password=pw-123456789012', $ini);
    }

    public function testFormFieldsKeepHiddenStateAndPressNext(): void
    {
        $html = '<form method="post" action="/index.php"><input type="hidden" name="eZSetup_current_step" value="SystemCheck" />'
              . '<input type="checkbox" name="timezone_Ignore" value="1" /><input type="checkbox" name="other_Ignore" value="1" />'
              . '<select name="Lang"><option value="a">A</option><option value="b" selected="selected">B</option></select>'
              . '<input type="submit" name="eZSetup_next_button" value="Next &gt;" /></form>';
        $f = SetupWizard::fields($html);
        self::assertSame('SystemCheck', $f['eZSetup_current_step']);
        self::assertSame('1', $f['timezone_Ignore'], 'UTC is accepted');
        self::assertArrayNotHasKey('other_Ignore', $f, 'every other failed check stops the walk');
        self::assertSame('b', $f['Lang']);
        self::assertSame('Next', $f['eZSetup_next_button']);
    }
}
