<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui\Tui;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Plan\PlannedStep;
use Exponential\Installer\Ui\PromptsUi;
use Exponential\Installer\Ui\Ui;
use Exponential\Installer\Ui\GoBack;
use Exponential\Installer\Ui\Keys;
use PhpTui\Term\Actions;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\Event\MouseEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\MouseEventKind;
use PhpTui\Term\Terminal;
use PhpTui\Tui\Bridge\PhpTerm\PhpTermBackend;
use PhpTui\Tui\Display\Display;
use PhpTui\Tui\DisplayBuilder;

/**
 * The full-screen interface (php-tui). Frames are drawn only when something changed, at most 30 per second.
 * Text questions of a custom install leave the full screen for a moment and use Laravel Prompts.
 */
final class TuiUi implements Ui
{
    private Terminal $terminal;
    private Display $display;
    private ?\Exponential\Installer\Support\UiBudget $frames = null;
    private bool $active = false;

    public function __construct(private TuiState $state, private PromptsUi $prompts)
    {
        $this->terminal = Terminal::new();
    }

    private function enter(): void
    {
        if ($this->active) {
            return;
        }
        $this->terminal->execute(Actions::alternateScreenEnable(), Actions::cursorHide(), Actions::enableMouseCapture());
        $this->terminal->enableRawMode();
        $this->display = DisplayBuilder::default(PhpTermBackend::new($this->terminal))->fullscreen()->build();
        $this->active = true;
        register_shutdown_function(fn () => $this->leave());
    }

    private function leave(): void
    {
        if (!$this->active) {
            return;
        }
        $this->active = false;
        $this->terminal->disableRawMode();
        $this->terminal->execute(Actions::disableMouseCapture(), Actions::cursorShow(), Actions::alternateScreenDisable());
    }

    private function draw(bool $force = false): void
    {
        $frame = function (): void {
            $this->state->tick(microtime(true));
            $area = $this->display->viewportArea();
            $this->display->draw((new TuiView($this->state))->render($area->width, $area->height));
        };
        if ($force) {
            $frame();
            return;
        }
        // at most 30 frames a second, and on a large or slow terminal at most a fifth of the time: the step the
        // screen shows (a download above all) keeps the rest
        ($this->frames ??= new \Exponential\Installer\Support\UiBudget(1 / 30, 4.0))->run($frame);
    }

    /** Handles pending input; returns the last key (char or KeyCode name) or null. */
    private function input(): ?string
    {
        $last = null;
        while (($event = $this->terminal->events()->next()) !== null) {
            if ($event instanceof CharKeyEvent && $event->char === 'c' && ($event->modifiers & \PhpTui\Term\KeyModifiers::CONTROL) !== 0) {
                // raw mode turns Ctrl-C into a key: the run stops at its next clean point, the journal kept
                $this->state->addLog('ctrl-c: stopping at the next clean point');
                \Exponential\Installer\Support\Heartbeat::requestAbort();
                $last = 'CtrlC';
            } elseif ($event instanceof CharKeyEvent) {
                $last = $event->char;
                $this->globalKey($last);
            } elseif ($event instanceof CodedKeyEvent) {
                $last = $event->code->name === 'Left' && ($event->modifiers & \PhpTui\Term\KeyModifiers::ALT) !== 0 ? 'AltLeft' : $event->code->name;
                $this->globalKey($last);
            } elseif ($event instanceof MouseEvent) {
                if ($event->kind === MouseEventKind::ScrollUp) {
                    $this->state->logScroll = min(count($this->state->log), $this->state->logScroll + 3);
                } elseif ($event->kind === MouseEventKind::ScrollDown) {
                    $this->state->logScroll = max(0, $this->state->logScroll - 3);
                }
                $last = 'mouse';
            }
        }
        return $last;
    }

    private function globalKey(string $key): void
    {
        match ($key) {
            '?' => $this->state->help = !$this->state->help,
            'Tab', 'BackTab' => $this->state->focus = $this->state->focus === 'steps' ? 'log' : 'steps',
            'l', 'z' => $this->state->zoomLog = !$this->state->zoomLog,
            'Up', 'k' => $this->state->logScroll = min(count($this->state->log), $this->state->logScroll + 1),
            'Down', 'j' => $this->state->logScroll = max(0, $this->state->logScroll - 1),
            'q' => $this->quit(),
            default => null,
        };
    }

    /** The quit question of the main menu, when it is shown: true when the key was its answer. */
    private function quitAnswer(?string $key): bool
    {
        if ($key === 'CtrlC') {
            $this->quitNow();
        }
        if (!$this->state->quitAsk || $key === null) {
            return false;
        }
        if ($key === 'y' || $key === 'Y') {
            $this->quitNow();
        }
        if (in_array($key, ['n', 'N', 'Esc', 'Backspace', 'Left', 'AltLeft'], true)) {
            $this->state->quitAsk = false;
        }
        return true;
    }

    private function quitNow(): void
    {
        $this->leave();
        exit(130);
    }

    private function quit(): void
    {
        if ($this->state->screen === 'page') {
            $this->state->pageClose = true;
            return;
        }
        if ($this->state->screen === 'mode' || $this->state->screen === 'recipe') {
            // the main menu asks first: y quits, n or Esc stays
            $this->state->quitAsk = true;
            $this->state->countdownActive = false;
            return;
        }
        if (in_array($this->state->screen, ['apply'], true)) {
            $this->state->addLog('q pressed: the running step finishes first; press ctrl-c to stop at once');
            return;
        }
        $this->leave();
        exit(130);
    }

    /** Runs the event loop for $seconds (animations, input). */
    private function pump(float $seconds, ?\Closure $onKey = null): void
    {
        $until = microtime(true) + $seconds;
        do {
            $key = $this->input();
            if ($key !== null && $onKey !== null && $onKey($key) === true) {
                return;
            }
            $this->draw();
            usleep(15000);
        } while (microtime(true) < $until);
    }

    public function start(string $title): void
    {
        $this->enter();
        $this->state->title = $title;
        $this->state->screen = 'splash';
        $this->state->startedAt = microtime(true);
        $this->pump($this->state->reducedMotion ? 0.05 : 0.6, fn () => true);
    }

    public function facts(Facts $facts): void
    {
        $php = $facts->get('php_version') . ($facts->get('php_static') ? ' static' : '');
        $this->state->facts = [
            ['system', trim($facts->get('distro') . ' ' . $facts->get('distro_version')) ?: (string) $facts->get('os'), 'ok'],
            ['arch', (string) $facts->get('arch'), 'ok'],
            ['php', $php, $facts->phpAtLeast('8.1') ? 'ok' : 'fail'],
            ['database', $facts->get('databases') ? implode(', ', $facts->get('databases')) . ', sqlite' : 'sqlite', 'ok'],
            ['serve', $facts->get('velocity_supported') ? 'Velocity' : 'PHP server', 'ok'],
        ];
        $this->draw(true);
    }

    public function chooseMode(int $seconds): string
    {
        $this->state->screen = 'mode';
        $this->state->countdown = $seconds;
        $this->state->countdownActive = $seconds > 0;
        $keys = array_keys(TuiState::MODES);
        $chosen = null;
        $start = microtime(true);
        while ($chosen === null) {
            $key = $this->input();
            if ($this->quitAnswer($key)) {
                $this->draw();
                continue;
            }
            if ($key !== null && $this->state->countdownActive) {
                $this->state->countdownActive = false;   // any key stops the countdown
                if (!in_array($key, ['Enter'], true)) {
                    $key = null;
                }
            }
            if ($key === 'Up' || $key === 'k') {
                $this->state->menuIndex = max(0, $this->state->menuIndex - 1);
            } elseif ($key === 'Down' || $key === 'j') {
                $this->state->menuIndex = min(count($keys) - 1, $this->state->menuIndex + 1);
            } elseif ($key === 'Enter') {
                $chosen = $keys[$this->state->menuIndex];
            }
            if ($this->state->countdownActive) {
                $this->state->countdown = $seconds - (microtime(true) - $start);
                if ($this->state->countdown <= 0) {
                    $chosen = 'quickstart';
                }
            }
            $this->draw();
            usleep(15000);
        }
        return $chosen;
    }

    public function page(string $title, array $sections, bool $art = true): void
    {
        $this->enter();
        $back = $this->state->screen;
        $this->state->screen = 'page';
        $this->state->pageTitle = $title;
        $this->state->pageSections = $sections;
        $this->state->pageArt = $art;
        $this->state->pageScroll = 0;
        $this->state->pageClose = false;
        $this->draw(true);
        while (!$this->state->pageClose) {
            $key = $this->input();
            $page = 10;
            match ($key) {
                'Up', 'k' => $this->state->pageScroll = max(0, $this->state->pageScroll - 1),
                'Down', 'j' => $this->state->pageScroll++,
                'PageUp', 'b' => $this->state->pageScroll = max(0, $this->state->pageScroll - $page),
                'PageDown', ' ' => $this->state->pageScroll += $page,
                'Home', 'g' => $this->state->pageScroll = 0,
                'Enter', 'Esc', 'Backspace', 'Left', 'AltLeft' => $this->state->pageClose = true,
                'CtrlC' => $this->quitNow(),
                default => null,
            };
            $this->draw($key !== null);
            usleep(15000);
        }
        $this->state->screen = $back === 'page' ? 'mode' : $back;
        $this->state->help = false;
    }

    public function chooseRecipe(array $recipes, string $default): string
    {
        $this->state->screen = 'recipe';
        $this->state->recipes = array_values(array_map(fn ($r) => ['name' => $r->name(), 'title' => $r->title(), 'summary' => $r->summary()], $recipes));
        $names = array_column($this->state->recipes, 'name');
        $this->state->recipeIndex = max(0, (int) array_search($default, $names, true));
        $chosen = null;
        while ($chosen === null) {
            $key = $this->input();
            if ($this->quitAnswer($key)) {
                $this->draw();
                continue;
            }
            if ($key === 'Up' || $key === 'k') {
                $this->state->recipeIndex = max(0, $this->state->recipeIndex - 1);
            } elseif ($key === 'Down' || $key === 'j') {
                $this->state->recipeIndex = min(count($names) - 1, $this->state->recipeIndex + 1);
            } elseif ($key === 'Enter') {
                $chosen = $names[$this->state->recipeIndex];
            } elseif ($key !== null && Keys::isBack($key)) {
                throw new GoBack('recipe');
            }
            $this->draw();
            usleep(15000);
        }
        $this->state->recipe = $chosen;
        return $chosen;
    }

    public function ask(string $name, array $definition, mixed $default): mixed
    {
        $this->leave();
        try {
            return $this->prompts->ask($name, $definition, $default);
        } finally {
            $this->enter();
            $this->draw(true);
        }
    }

    public function showPlan(Plan $plan): void
    {
        $this->state->recipe = $plan->recipe;
        $this->state->screen = 'apply';
        $this->state->steps = array_map(fn (PlannedStep $s) => ['id' => $s->id, 'title' => $s->title, 'state' => 'wait', 'seconds' => 0.0, 'detail' => ''], $plan->steps);
        $this->draw(true);
    }

    public function confirm(string $question, bool $default): bool
    {
        $this->state->screen = $this->state->screen === 'done' ? 'done' : $this->state->screen;
        $this->state->question = $question;
        $this->state->questionAnswer = $default;
        $answer = null;
        while ($answer === null) {
            $key = $this->input();
            if ($key === 'y' || $key === 'Y') {
                $answer = true;
            } elseif ($key === 'n' || $key === 'N' || $key === 'Esc' || $key === 'AltLeft') {
                $answer = false;
            } elseif ($key === 'CtrlC') {
                $this->quitNow();
            } elseif ($key === 'Left' || $key === 'Right' || $key === 'h') {
                $this->state->questionAnswer = !$this->state->questionAnswer;
            } elseif ($key === 'Enter') {
                $answer = $this->state->questionAnswer;
            }
            $this->draw();
            usleep(15000);
        }
        $this->state->question = null;
        return $answer;
    }

    public function stepStarted(PlannedStep $step, int $index, int $total): void
    {
        $this->state->current = $index;
        $this->state->steps[$index]['state'] = 'run';
        $this->state->addLog('▶ ' . $step->id . ': ' . $step->title);
        $this->input();
        $this->draw(true);
    }

    public function line(string $text): void
    {
        $this->state->addLog($text);
        $this->input();
        $this->draw();
    }

    public function progress(string $label, int $done, int $total, float $seconds): void
    {
        $this->state->download = ['label' => $label, 'done' => $done, 'total' => $total, 'seconds' => $seconds];
        $this->state->linesThisTick += 1;
        if ($total > 0 && $done >= $total) {
            $this->state->addLog($label . ': ' . \Exponential\Installer\Ui\Glyphs::download($done, $total, $seconds));
            $this->state->download = null;
        }
        $this->input();
        $this->draw();
    }

    public function stepFinished(PlannedStep $step, string $state, string $detail, float $seconds): void
    {
        $this->state->download = null;
        foreach ($this->state->steps as $i => $s) {
            if ($s['id'] === $step->id) {
                $this->state->steps[$i] = ['id' => $s['id'], 'title' => $s['title'], 'state' => $state, 'seconds' => $seconds, 'detail' => $detail];
            }
        }
        if ($detail !== '') {
            foreach (explode("\n", $detail) as $l) {
                $this->state->addLog(($state === 'fail' ? 'FAIL ' : '  ') . $l);
            }
        }
        $this->draw(true);
    }

    public function notice(string $level, string $text): void
    {
        $this->state->addLog("$level: $text");
        $this->draw();
    }

    public function summary(bool $ok, array $summary): void
    {
        $this->state->ok = $ok;
        $this->state->summary = $summary;
        $this->state->screen = 'done';
        $this->draw(true);
    }

    public function finish(): void
    {
        // the command prints the summary into the scrollback after this, so a short wait loses nothing
        if ($this->active && $this->state->screen === 'done' && $this->state->doneWait > 0) {
            $this->pump($this->state->doneWait, fn (string $k) => in_array($k, ['Enter', 'q', 'Esc'], true));
        }
        $this->leave();
    }

    public function heartbeat(PlannedStep $step, float $seconds, string $lastLine): void
    {
        if ($this->active) {
            $this->input();
            $this->draw();
        }
    }

    public function interactive(): bool
    {
        return true;
    }
}
