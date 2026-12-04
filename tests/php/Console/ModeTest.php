<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Console;

use Exponential\Installer\Console\Application;
use Exponential\Installer\Console\Command\InstallCommand;
use Exponential\Installer\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class ModeTest extends TestCase
{
    private function mode(array $args, array $env = []): array
    {
        $app = new Application(new Kernel(['PATH' => '/usr/bin'] + $env));
        $cmd = $app->find('install');
        $in = new ArrayInput($args, $cmd->getDefinition());
        return InstallCommand::modeFrom($in, $env);
    }

    public function testFlagsThenEnvironment(): void
    {
        self::assertSame(['', null], $this->mode([]));
        self::assertSame(['quickstart', null], $this->mode(['--quickstart' => true]));
        self::assertSame(['custom', null], $this->mode(['--custom' => true]));
        self::assertSame(['plan', null], $this->mode(['--plan' => true]));
        self::assertSame(['recipe', 'multisite'], $this->mode(['--recipe' => 'multisite']));
        self::assertSame(['recipe', 'velocity'], $this->mode([], ['EXP_INSTALL_MODE' => 'recipe:velocity']));
        self::assertSame(['plan', null], $this->mode([], ['EXP_INSTALL_MODE' => 'plan']));
        self::assertSame(['custom', null], $this->mode(['--custom' => true], ['EXP_INSTALL_MODE' => 'plan']), 'flags win');
    }

    public function testWithoutATerminalPlanJsonRunsQuickstart(): void
    {
        $app = new Application(new Kernel(['PATH' => '/usr/bin', 'EXP_INSTALL_OFFLINE' => '1', 'HOME' => sys_get_temp_dir(), 'EXP_INSTALL_NO_JOURNAL' => '1']));
        $app->setAutoExit(false);
        $out = new BufferedOutput();
        $code = $app->run(new ArrayInput(['command' => 'install', '--plan' => true, '--json' => true]), $out);
        $text = $out->fetch();
        $json = json_decode(substr($text, (int) strpos($text, "{\n    \"tool\"")), true);
        self::assertSame(0, $code);
        self::assertSame('quickstart', $json['result']['recipe']);
        self::assertSame('plan', $json['result']['mode']);
    }

    public function testHelpCarriesThePrivacyNote(): void
    {
        $app = new Application(new Kernel(['PATH' => '/usr/bin']));
        self::assertStringContainsString('privacy', $app->find('install')->getHelp());
        self::assertStringContainsString('5 seconds', $app->find('install')->getHelp());
    }
}
