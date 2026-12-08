<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Plan\PlannedStep;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One line per event, no cursor movement, no animation: for CI logs, screen readers, pipes. Colour only when
 * the output supports it and NO_COLOR is not set; every state is also a word.
 */
class PlainUi implements Ui
{
    protected bool $color;

    public function __construct(protected OutputInterface $out, protected bool $yes = true, bool $color = false, protected bool $verbose = false)
    {
        $this->color = $color;
    }

    protected function paint(string $role, string $text): string
    {
        return $this->color ? "\033[" . (Theme::ANSI[$role] ?? '0') . 'm' . $text . "\033[0m" : $text;
    }

    public function start(string $title): void
    {
        $this->out->writeln($this->paint('accent', $title));
    }

    public function facts(Facts $facts): void
    {
        $this->out->writeln(sprintf('host: %s %s %s, PHP %s%s, %s', $facts->get('distro') ?: $facts->get('os'), $facts->get('distro_version'), $facts->get('arch'), $facts->get('php_version'), $facts->get('php_static') ? ' (static)' : '', $facts->get('root') ? 'root' : 'user'));
    }

    public function chooseMode(int $seconds): string
    {
        return 'quickstart';
    }

    public function chooseRecipe(array $recipes, string $default): string
    {
        return $default;
    }

    public function ask(string $name, array $definition, mixed $default): mixed
    {
        return $default;
    }

    public function showPlan(Plan $plan): void
    {
        $this->out->writeln("plan: {$plan->recipe}, " . count($plan->steps) . ' steps');
        foreach ($plan->steps as $i => $s) {
            $this->out->writeln(sprintf('  %2d. %-14s %s', $i + 1, $s->id, $s->title));
        }
    }

    public function confirm(string $question, bool $default): bool
    {
        return $this->yes ? $default : false;   // no terminal to ask: only --yes agrees
    }

    public function stepStarted(PlannedStep $step, int $index, int $total): void
    {
        $this->out->writeln(sprintf('[%d/%d] %s: %s', $index + 1, $total, $step->id, $step->title));
    }

    private float $lastBeat = 0.0;

    /** One line every 5 s while a step runs, so a quiet step is never mistaken for a hang (CI logs, screen readers). */
    public function heartbeat(PlannedStep $step, float $seconds, string $lastLine): void
    {
        $now = microtime(true);
        if ($seconds < 5 || $now - $this->lastBeat < 5) {
            return;
        }
        $this->lastBeat = $now;
        $this->out->writeln(sprintf('[..] %s still running, %ds%s', $step->id, (int) $seconds, $lastLine !== '' ? ' - last: ' . mb_strimwidth(trim($lastLine), 0, 100, '...') : ''));
    }

    public function line(string $text): void
    {
        if ($this->verbose) {
            $this->out->writeln('    ' . $text);
        }
    }

    private float $lastProgress = 0.0;

    /** Plain: a line every 2 seconds and at the end; never a silent wait. */
    public function progress(string $label, int $done, int $total, float $seconds): void
    {
        $end = $total > 0 && $done >= $total;
        if (!$end && microtime(true) - $this->lastProgress < 2.0) {
            return;
        }
        $this->lastProgress = microtime(true);
        $pct = $total > 0 ? sprintf('%3d%% ', (int) (100 * $done / max(1, $total))) : '';
        $this->out->writeln('    ' . $label . ': ' . $pct . Glyphs::download($done, $total, $seconds));
    }

    public function stepFinished(PlannedStep $step, string $state, string $detail, float $seconds): void
    {
        $role = ['ok' => 'ok', 'skip' => 'muted', 'fail' => 'fail', 'plan' => 'accent'][$state] ?? 'ink';
        $this->out->writeln(sprintf('[%s] %s %s%s', $this->paint($role, Glyphs::word($state)), $step->id, Glyphs::seconds($seconds), $detail !== '' ? ' - ' . str_replace("\n", "\n      ", $detail) : ''));
    }

    public function notice(string $level, string $text): void
    {
        $this->out->writeln($this->paint($level === 'warn' ? 'warn' : ($level === 'error' ? 'fail' : 'muted'), "$level: $text"));
    }

    public function summary(bool $ok, array $summary): void
    {
        $this->out->writeln($ok ? $this->paint('ok', 'PASS') : $this->paint('fail', 'FAIL'));
        foreach ($summary as $k => $v) {
            $this->out->writeln(sprintf('  %-16s %s', $k, $v));
        }
    }

    public function finish(): void
    {
    }

    public function page(string $title, array $sections, bool $art = true): void
    {
        if ($art) {
            // the mark: orange (xterm 202) and light gray fills with dark outlines on a colour terminal, outlines without
            $fills = ['front' => '48;5;202;30', 'back' => '47;30'];
            foreach (\Exponential\Installer\Ui\AboutPages::boxes(false, $this->color) as $row) {
                $this->out->writeln('  ' . implode('', array_map(fn (array $run): string => $this->color && isset($fills[$run[1]])
                    ? "\033[" . $fills[$run[1]] . 'm' . $run[0] . "\033[0m" : $run[0], $row)));
            }
            $this->out->writeln('');
        }
        $this->out->writeln($this->paint('accent', $title));
        foreach ($sections as $sec) {
            $this->out->writeln('');
            $this->out->writeln($this->paint('accent', '== ' . $sec['title']));
            foreach ($sec['lines'] as $line) {
                // 80 columns: longer lines continue indented
                foreach (\Exponential\Installer\Ui\AboutPages::wrap($line, 76) as $part) {
                    $this->out->writeln('  ' . $part);
                }
            }
        }
    }

    public function interactive(): bool
    {
        return false;
    }
}
