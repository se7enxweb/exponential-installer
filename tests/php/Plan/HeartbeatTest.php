<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Plan\PlannedStep;
use Exponential\Installer\Run\Executor;
use Exponential\Installer\Step\Action\BaseAction;
use Exponential\Installer\Step\ActionRegistry;
use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Support\Heartbeat;
use Exponential\Installer\Support\RawHttp;
use Exponential\Installer\Support\SymfonyProcessRunner;
use Exponential\Installer\Telemetry\ErrorClass;
use Exponential\Installer\Tests\Fixtures;
use Exponential\Installer\Ui\PlainUi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

/** A step that waits (as a download, a child or a wizard page does) and says one line first. */
final class Waits extends BaseAction
{
    public function name(): string { return 'test.waits'; }
    public function schema(): array { return ['type' => 'object']; }
    public function describe(array $with): string { return 'waits'; }
    public function check(array $with, Context $context): Check { return Check::needed(); }
    public function apply(array $with, Context $context): Outcome
    {
        $context->line('downloading the thing');
        if (!empty($with['abort'])) {
            Heartbeat::requestAbort();
        }
        Heartbeat::sleep((float) $with['seconds']);
        return new Outcome('waited');
    }
}

/** Nothing waits silently: heartbeats, step timeouts, Ctrl-C, and the non-blocking waits that feed them. */
final class HeartbeatTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('EXP_INSTALL_STEP_TIMEOUT');
        Heartbeat::listen(null);
    }

    private function run1(array $with): array
    {
        $r = new ActionRegistry();
        $r->add(new Waits());
        $out = new BufferedOutput();
        $result = (new Executor($r))->run(new Plan('t', [new PlannedStep('wait', 'test.waits', 'wait', $with, 't')], []), Fixtures::context(), new PlainUi($out));
        return [$result, $out->fetch()];
    }

    public function testAQuietStepPrintsAHeartbeatWithItsLastLine(): void
    {
        [$result, $text] = $this->run1(['seconds' => 5.6]);
        self::assertTrue($result->ok);
        self::assertMatchesRegularExpression('/\[\.\.\] wait still running, 5s - last: downloading the thing/', $text);
    }

    public function testAStepPastItsLimitFailsNamingTheStep(): void
    {
        putenv('EXP_INSTALL_STEP_TIMEOUT=1');
        [$result, $text] = $this->run1(['seconds' => 30]);
        self::assertFalse($result->ok);
        self::assertSame(ErrorClass::TIMEOUT, $result->errorClass);
        self::assertStringContainsString('Step wait did not finish within 1 s', $text);
        self::assertStringContainsString('EXP_INSTALL_STEP_TIMEOUT', $text);
    }

    public function testCtrlCStopsCleanlyAndKeepsTheJournal(): void
    {
        $t = microtime(true);
        [$result, $text] = $this->run1(['seconds' => 30, 'abort' => true]);
        self::assertLessThan(5, microtime(true) - $t, 'the wait ends at once');
        self::assertFalse($result->ok);
        self::assertSame(ErrorClass::USER_ABORT, $result->errorClass);
        self::assertFalse($result->rolledBack, 'nothing is undone on its own');
        self::assertStringContainsString('Run the same command again to continue', $text);
    }

    public function testAQuietChildIsWatchedAndCanBeEnded(): void
    {
        $beats = 0;
        Heartbeat::listen(function () use (&$beats): void {
            if (++$beats > 4) {
                throw new \RuntimeException('enough');
            }
        });
        $t = microtime(true);
        try {
            (new SymfonyProcessRunner())->run(['sleep', '20']);
            self::fail('the listener must be able to end a quiet child');
        } catch (\RuntimeException $e) {
            self::assertSame('enough', $e->getMessage());
        }
        self::assertLessThan(5, microtime(true) - $t);
    }

    public function testRawHttpBeatsWhileTheServerThinks(): void
    {
        $dir = sys_get_temp_dir() . '/expi-raw-' . bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents("$dir/r.php", '<?php sleep(2); header("Set-Cookie: s=1"); echo "slow " . ($_POST["a"] ?? "");');
        // a port the system says is free
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($probe, false), strrpos((string) stream_socket_get_name($probe, false), ':') + 1);
        fclose($probe);
        $srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$dir/r.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 200 && !@fsockopen('127.0.0.1', $port); $i++) {
                usleep(100000);
            }
            $beats = 0;
            Heartbeat::listen(function () use (&$beats): void {
                $beats++;
            });
            $answer = RawHttp::request('POST', "http://127.0.0.1:$port/x", ['Content-Type' => 'application/x-www-form-urlencoded'], 'a=b', 10);
            self::assertSame(200, $answer['status']);
            self::assertSame('slow b', $answer['body']);
            self::assertContains('Set-Cookie: s=1', $answer['headers']);
            self::assertGreaterThan(5, $beats, 'it beats while it waits');
            $this->expectException(\RuntimeException::class);
            RawHttp::request('GET', "http://127.0.0.1:$port/x", [], '', 0.5);
        } finally {
            proc_terminate($srv);
            proc_close($srv);
            unlink("$dir/r.php");
            rmdir($dir);
        }
    }
}
