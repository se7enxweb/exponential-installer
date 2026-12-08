<?php

declare(strict_types=1);

namespace Exponential\Installer\Run;

use Exponential\Installer\Support\Aborted;
use Exponential\Installer\Support\Heartbeat;

use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Plan\Planner;
use Exponential\Installer\Recipe\Expression;
use Exponential\Installer\Step\ActionRegistry;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;
use Exponential\Installer\Ui\Ui;

/**
 * Runs a plan: for every step check first, apply only when needed, journal everything, stop at the first failure
 * and replay the registered undos in reverse. A dry run checks and reports, and changes nothing.
 */
final class Executor
{
    public function __construct(private ActionRegistry $actions)
    {
    }

    public function run(Plan $plan, Context $context, Ui $ui): RunResult
    {
        Heartbeat::trapSignals();
        try {
            return $this->runSteps($plan, $context, $ui);
        } finally {
            Heartbeat::listen(null);
            // what steps set up only for the run itself (such as RootDelay=0 for the kernel's console as root)
            foreach (array_reverse($context->cleanups) as $label => $cleanup) {
                try {
                    $cleanup();
                    $context->journal->log('cleanup', ['what' => (string) $label]);
                } catch (\Throwable $e) {
                    $context->journal->log('cleanup.fail', ['what' => (string) $label, 'error' => $e->getMessage()]);
                }
            }
            $context->cleanups = [];
        }
    }

    private function stepTimeout(Context $context): float
    {
        $v = getenv('EXP_INSTALL_STEP_TIMEOUT');
        return is_string($v) && is_numeric($v) && (float) $v > 0 ? (float) $v : 1800.0;
    }

    private function runSteps(Plan $plan, Context $context, Ui $ui): RunResult
    {
        $journal = $context->journal;
        foreach ($plan->secretNames as $n) {
            if (is_string($plan->parameters[$n] ?? null)) {
                $journal->secret($plan->parameters[$n]);
            }
        }
        $journal->log('plan', $plan->toArray() + ['dry_run' => $context->dryRun, 'cwd' => (string) getcwd()]);
        $start = microtime(true);
        $states = [];
        $exports = [];
        $undos = [];
        $total = count($plan->steps);
        // a rerun: the steps an earlier run finished (their checks say done) and the step it picks up at
        $skippedDone = 0;
        $resumedAt = null;

        foreach ($plan->steps as $i => $step) {
            $action = $this->actions->get($step->action);
            $ui->stepStarted($step, $i, $total);
            try {
                $with = self::late($step->with, $context->vars + ['out' => $exports]);
            } catch (\InvalidArgumentException $e) {
                if (!$context->dryRun) {
                    throw $e;
                }
                // a dry run has no outputs of earlier steps: the step is planned as it stands
                $states[$step->id] = ['state' => 'plan', 'seconds' => 0.0, 'detail' => $step->title . ' (uses the result of an earlier step)'];
                $ui->stepFinished($step, 'plan', $states[$step->id]['detail'], 0.0);
                continue;
            }
            $t0 = microtime(true);
            $journal->log('step.start', ['step' => $step->id, 'action' => $step->action]);
            $context->lastLine = '';
            $limit = $this->stepTimeout($context);
            // while this step waits on anything, the interface shows it is alive, and the step ends past its limit
            Heartbeat::listen(static function () use ($ui, $step, $t0, $context, $limit): void {
                $s = microtime(true) - $t0;
                if ($s > $limit) {
                    throw new StepFailed(sprintf('Step %s did not finish within %d s', $step->id, (int) $limit), ErrorClass::TIMEOUT,
                        'The journal has everything it printed: ' . ($context->journal->file ?? 'see exp-install status') . '. Raise the limit with EXP_INSTALL_STEP_TIMEOUT=<seconds>.');
                }
                $ui->heartbeat($step, $s, $context->lastLine);
            });
            try {
                if (Heartbeat::abortRequested()) {
                    Heartbeat::beat();
                }
                $check = $action->check($with, $context);
                $journal->log('step.check', ['step' => $step->id, 'done' => $check->done, 'detail' => $check->detail]);
                if ($check->done) {
                    foreach ($check->secrets as $secret) {
                        $journal->secret($secret);
                    }
                    if ($check->exports !== [] || $check->secrets !== []) {
                        $exports[$step->id] = $check->exports + $check->secrets;
                        $context->vars['out'] = $exports;
                    }
                    $states[$step->id] = ['state' => 'skip', 'seconds' => microtime(true) - $t0, 'detail' => $check->detail];
                    $ui->stepFinished($step, 'skip', $check->detail, microtime(true) - $t0);
                    // the first step checks the host (PHP), which is done on any machine; later skips mean an earlier run
                    if ($i > 0) {
                        $skippedDone++;
                    }
                    continue;
                }
                if ($skippedDone > 0 && $resumedAt === null && !$context->dryRun) {
                    // a rerun: say where it picks up
                    $resumedAt = $step->id;
                    $journal->log('run.resume', ['step' => $step->id, 'done_before' => $skippedDone]);
                    $ui->notice('info', sprintf('continuing at step %s: the %d step(s) before it are done', $step->id, $skippedDone));
                }
                if ($context->dryRun) {
                    $detail = $check->detail !== '' ? $check->detail : $action->describe($with);
                    $states[$step->id] = ['state' => 'plan', 'seconds' => 0.0, 'detail' => $detail];
                    $ui->stepFinished($step, 'plan', $detail, 0.0);
                    continue;
                }
                $outcome = $action->apply($with, $context);
                foreach ($outcome->secrets as $secret) {
                    $journal->secret($secret);
                }
                $exports[$step->id] = $outcome->exports + $outcome->secrets;
                $context->vars['out'] = $exports;
                if ($outcome->undo !== null) {
                    $undos[] = [$step, $outcome->undo];
                    self::saveUndos($journal, $undos);
                }
                $seconds = microtime(true) - $t0;
                $journal->log('step.done', ['step' => $step->id, 'seconds' => round($seconds, 3), 'detail' => $outcome->detail, 'exports' => $outcome->exports, 'undo' => $outcome->undo !== null]);
                $states[$step->id] = ['state' => 'ok', 'seconds' => $seconds, 'detail' => $outcome->detail];
                $ui->stepFinished($step, 'ok', $outcome->detail, $seconds);
            } catch (Aborted $e) {
                // Ctrl-C: stop here; nothing is undone on its own, the journal keeps what was done for a rerun
                // (finished steps are skipped by their checks) or for exp-install rollback <run>
                $seconds = microtime(true) - $t0;
                $msg = 'Stopped by Ctrl-C during ' . $step->id . '. Run the same command again to continue, or exp-install rollback ' . $journal->runId . ' to undo.';
                $journal->log('run.aborted', ['step' => $step->id, 'seconds' => round($seconds, 3)]);
                $states[$step->id] = ['state' => 'fail', 'seconds' => $seconds, 'detail' => $msg];
                $ui->stepFinished($step, 'fail', $msg, $seconds);
                return new RunResult($journal->runId, false, $states, $exports, $step->id, ErrorClass::USER_ABORT, $msg, false, microtime(true) - $start);
            } catch (\Throwable $e) {
                $seconds = microtime(true) - $t0;
                $class = $e instanceof StepFailed ? $e->errorClass : ErrorClass::UNKNOWN;
                $hint = $e instanceof StepFailed ? $e->hint : '';
                $journal->log('step.fail', ['step' => $step->id, 'seconds' => round($seconds, 3), 'error' => $e->getMessage(), 'error_class' => $class]);
                $states[$step->id] = ['state' => 'fail', 'seconds' => $seconds, 'detail' => $e->getMessage()];
                $ui->stepFinished($step, 'fail', $e->getMessage() . ($hint !== '' ? "\n$hint" : ''), $seconds);
                if ($step->continueOnError) {
                    continue;
                }
                $rolledBack = $this->rollback($undos, $context, $ui);
                if ($journal->file !== null) {
                    // undone already: a later exp-install rollback <run> must not replay it
                    @unlink(self::undoFile($journal->file));
                }
                return new RunResult($journal->runId, false, $states, $exports, $step->id, $class, $e->getMessage(), $rolledBack, microtime(true) - $start);
            }
        }
        $journal->log('run.done', ['seconds' => round(microtime(true) - $start, 3)]);
        return new RunResult($journal->runId, true, $states, $exports, null, null, null, false, microtime(true) - $start);
    }

    /** Where a run keeps its undo data: beside its journal, 0600 (it may hold the old content of a file). */
    public static function undoFile(string $journalFile): string
    {
        return (string) preg_replace('/\.jsonl$/', '', $journalFile) . '.undo.json';
    }

    /**
     * The undo data of a run's finished steps, so `exp-install rollback <run>` can undo a run that ended (a cluster
     * rolls back a phase whose other nodes failed). Never in the journal itself.
     *
     * @param list<array{0:\Exponential\Installer\Plan\PlannedStep,1:array}> $undos
     */
    private static function saveUndos(Journal $journal, array $undos): void
    {
        if ($journal->file === null) {
            return;
        }
        $file = self::undoFile($journal->file);
        $data = array_map(fn ($u) => ['step' => $u[0]->id, 'action' => $u[0]->action, 'undo' => $u[1]], $undos);
        $old = umask(0077);
        @file_put_contents("$file.tmp", (string) json_encode($data, JSON_UNESCAPED_SLASHES));
        umask($old);
        @chmod("$file.tmp", 0600);
        @rename("$file.tmp", $file);
    }

    /** @param list<array{0:\Exponential\Installer\Plan\PlannedStep,1:array}> $undos */
    public function rollback(array $undos, Context $context, Ui $ui): bool
    {
        if ($undos === []) {
            return false;
        }
        foreach (array_reverse($undos) as [$step, $undo]) {
            try {
                $this->actions->get($step->action)->undo($undo, $context);
                $context->journal->log('step.undo', ['step' => $step->id]);
                $ui->notice('info', "undone: {$step->id}");
            } catch (\Throwable $e) {
                $context->journal->log('step.undo-fail', ['step' => $step->id, 'error' => $e->getMessage()]);
                $ui->notice('warn', "undo of {$step->id} failed: " . $e->getMessage());
            }
        }
        return true;
    }

    private static function late(array $with, array $vars): array
    {
        $out = [];
        foreach ($with as $k => $v) {
            $out[$k] = is_array($v) ? self::late($v, $vars) : (Planner::isDeferred($v) ? Expression::render($v, $vars) : $v);
        }
        return $out;
    }
}
