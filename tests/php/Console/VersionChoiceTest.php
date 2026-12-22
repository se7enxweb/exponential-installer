<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Console;

use Exponential\Installer\Console\Application;
use Exponential\Installer\Kernel;
use Exponential\Installer\Manifest\ExponentialVersions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class VersionChoiceTest extends TestCase
{
    public function testVersionChoosesExponentialAndVShowsTheInstaller(): void
    {
        self::assertSame(['x', 'install', '--exponential-version=6.0.14'], Application::rewriteArgv(['x', 'install', '--version=6.0.14']));
        self::assertSame(['x', '--exponential-version=dev-main', '--plain'], Application::rewriteArgv(['x', '--version', 'dev-main', '--plain']));
        self::assertSame(['x', '--exponential-version=', '--plain'], Application::rewriteArgv(['x', '--version', '--plain']));
        self::assertSame(['x', '-V'], Application::rewriteArgv(['x', '--self-version']));
    }

    public function testDefaultIsNewestTagWithExpInstallElseDevMain(): void
    {
        self::assertSame('dev-main', ExponentialVersions::build(['6.0.14', '6.0.13'])['default']);
        self::assertSame('6.0.15', ExponentialVersions::build(['6.0.14', '6.0.15'])['default']);
        self::assertSame('6.0.16', ExponentialVersions::build(['6.0.15', '6.0.16', '6.0.14'])['default']);
        $list = ExponentialVersions::fromPackagist(['packages' => ['se7enxweb/exponential' => [['version' => 'v6.0.14'], ['version' => 'v6.0.0'], ['version' => 'v5.4.0'], ['version' => 'dev-main']]]]);
        self::assertSame(['dev-main', '6.0.14', '6.0.0'], array_column($list['versions'], 'version'), 'every 6.0.x is offered, nothing older');
        self::assertSame('setup wizard', $list['versions'][2]['install']);
        self::assertFalse($list['versions'][1]['unattended']);
        self::assertTrue(ExponentialVersions::hasUnattendedInstall('dev-main'));
        self::assertFalse(ExponentialVersions::hasUnattendedInstall('6.0.14'));
    }

    private function plan(array $argv): array
    {
        $app = new Application(new Kernel(['PATH' => '/usr/bin', 'EXP_INSTALL_OFFLINE' => '1', 'HOME' => sys_get_temp_dir(), 'EXP_INSTALL_NO_JOURNAL' => '1']));
        $app->setAutoExit(false);
        $out = new BufferedOutput();
        $code = $app->run(new ArgvInput(Application::rewriteArgv(['exp-install', ...$argv])), $out);
        $text = $out->fetch();
        $pos = strpos($text, "{\n    \"tool\"");
        return [$code, $pos === false ? $text : json_decode(substr($text, $pos), true)];
    }

    public function testTheChosenVersionReachesTheRecipe(): void
    {
        [$code, $json] = $this->plan(['plan', 'quickstart', '--json', '--version=6.0.14']);
        self::assertSame(0, $code);
        self::assertSame('6.0.14', $json['result']['plan']['parameters']['version']);
        [$code, $json] = $this->plan(['plan', 'quickstart', '--json']);
        self::assertSame('dev-main', $json['result']['plan']['parameters']['version'], 'offline default: dev-main');
        [$code] = $this->plan(['plan', 'quickstart', '--json', '--version=latest!']);
        self::assertSame(2, $code);
        [$code] = $this->plan(['plan', 'velocity', '--json', '--version=6.0.14']);
        self::assertSame(2, $code, 'a recipe that does not install Exponential refuses --version');
    }

    public function testSupportTableAndBundleFloor(): void
    {
        self::assertSame('exp:install', ExponentialVersions::support('dev-main')['install']);
        self::assertSame('setup wizard', ExponentialVersions::support('6.0.14')['install']);
        self::assertSame('setup wizard', ExponentialVersions::support('v6.0.0')['install']);
        self::assertSame('8.1', ExponentialVersions::phpFloor('dev-main'), 'every bundle resolves for the launcher\'s own minimum');
        self::assertTrue(ExponentialVersions::phpSupported('6.0.14', '8.3.37'));
        self::assertFalse(ExponentialVersions::phpSupported('6.0.14', '7.4.33'));
        self::assertTrue(ExponentialVersions::phpSupported('dev-main', '8.6.1'), 'the newest PHP is never dropped');
        self::assertTrue(ExponentialVersions::phpSupported('6.0.15', '8.6.0'));
    }
}
