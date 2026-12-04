<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Plan\PlannedStep;
use Exponential\Installer\Run\Executor;
use Exponential\Installer\Step\Action\FileWrite;
use Exponential\Installer\Step\ActionRegistry;
use Exponential\Installer\Step\Action\BaseAction;
use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Tests\Fixtures;
use Exponential\Installer\Ui\PlainUi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

final class Boom extends BaseAction
{
    public function name(): string { return 'test.boom'; }
    public function schema(): array { return ['type' => 'object']; }
    public function describe(array $with): string { return 'boom'; }
    public function check(array $with, Context $context): Check { return Check::needed(); }
    public function apply(array $with, Context $context): Outcome { throw new StepFailed('it broke at /secret/path', 'db.connect'); }
}

final class ExecutorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expi-exec-' . bin2hex(random_bytes(3));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function registry(): ActionRegistry
    {
        $r = new ActionRegistry();
        $r->add(new FileWrite());
        $r->add(new Boom());
        return $r;
    }

    private function plan(bool $withBoom): Plan
    {
        $steps = [new PlannedStep('one', 'file.write', 'one', ['path' => $this->dir . '/one.txt', 'content' => "1\n"], 't')];
        $steps[] = new PlannedStep('two', 'file.write', 'two', ['path' => $this->dir . '/two.txt', 'content' => "2\n"], 't');
        if ($withBoom) {
            $steps[] = new PlannedStep('boom', 'test.boom', 'boom', [], 't');
        }
        return new Plan('t', $steps, []);
    }

    public function testApplyIsIdempotent(): void
    {
        $ui = new PlainUi(new BufferedOutput());
        $ex = new Executor($this->registry());
        $first = $ex->run($this->plan(false), Fixtures::context(), $ui);
        self::assertTrue($first->ok);
        self::assertSame(['ok', 'ok'], array_column($first->steps, 'state'));
        $second = $ex->run($this->plan(false), Fixtures::context(), $ui);
        self::assertSame(['skip', 'skip'], array_column($second->steps, 'state'), 'a second apply changes nothing');
    }

    public function testDryRunChangesNothing(): void
    {
        $result = (new Executor($this->registry()))->run($this->plan(false), Fixtures::context(dry: true), new PlainUi(new BufferedOutput()));
        self::assertSame(['plan', 'plan'], array_column($result->steps, 'state'));
        self::assertFileDoesNotExist($this->dir . '/one.txt');
    }

    public function testFailureRollsBackRegisteredUndosAndKeepsTheErrorClass(): void
    {
        $result = (new Executor($this->registry()))->run($this->plan(true), Fixtures::context(), new PlainUi(new BufferedOutput()));
        self::assertFalse($result->ok);
        self::assertSame('boom', $result->failedStep);
        self::assertSame('db.connect', $result->errorClass);
        self::assertTrue($result->rolledBack);
        self::assertFileDoesNotExist($this->dir . '/one.txt');
        self::assertFileDoesNotExist($this->dir . '/two.txt');
    }

    public function testSecretsNeverReachTheJournal(): void
    {
        $ctx = Fixtures::context();
        $plan = new Plan('t', [new PlannedStep('one', 'file.write', 'one', ['path' => $this->dir . '/one.txt', 'content' => 'hunter2-hunter2'], 't')], ['pw' => 'hunter2-hunter2'], [], ['pw']);
        (new Executor($this->registry()))->run($plan, $ctx, new PlainUi(new BufferedOutput()));
        self::assertStringNotContainsString('hunter2', json_encode($ctx->journal->events()) ?: '');
    }
}
