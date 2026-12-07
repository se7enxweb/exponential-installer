<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Console;

use Exponential\Installer\Console\BaseCommand;
use PHPUnit\Framework\TestCase;

/** The launcher tells installer.sh that its interface takes over, so the spinner of its first seconds stops. */
final class StartedSignalTest extends TestCase
{
    public function testWithoutTheVariableNothingHappens(): void
    {
        self::assertFalse(BaseCommand::signalStarted([], 0.0));
    }

    /** @runInSeparateProcess */
    public function testCreatesTheFileAndWaitsForTheAnswer(): void
    {
        $dir = sys_get_temp_dir() . '/exp-started-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = "$dir/launcher.started";
        // no answer: it gives up after the wait and reports that nobody answered
        $t = microtime(true);
        self::assertFalse(BaseCommand::signalStarted(['EXP_INSTALL_STARTED_FILE' => $file], 0.2));
        self::assertFileExists($file);
        self::assertLessThan(1.0, microtime(true) - $t);
        // once per run only
        touch("$file.ack");
        self::assertFalse(BaseCommand::signalStarted(['EXP_INSTALL_STARTED_FILE' => $file], 0.2));
        @unlink("$file.ack");
        @unlink($file);
        @rmdir($dir);
    }

    /** @runInSeparateProcess */
    public function testAnAnswerEndsTheWait(): void
    {
        $dir = sys_get_temp_dir() . '/exp-started-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = "$dir/launcher.started";
        touch("$file.ack");
        self::assertTrue(BaseCommand::signalStarted(['EXP_INSTALL_STARTED_FILE' => $file], 5.0));
        @unlink("$file.ack");
        @unlink($file);
        @rmdir($dir);
    }
}
