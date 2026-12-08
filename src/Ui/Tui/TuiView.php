<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui\Tui;

use Exponential\Installer\Ui\Glyphs;
use Exponential\Installer\Ui\Logo;
use Exponential\Installer\Ui\Theme;
use PhpTui\Tui\Color\AnsiColor;
use PhpTui\Tui\Color\Color;
use PhpTui\Tui\Color\RgbColor;
use PhpTui\Tui\Extension\Core\Widget\Block\Padding;
use PhpTui\Tui\Extension\Core\Widget\BlockWidget;
use PhpTui\Tui\Extension\Core\Widget\GaugeWidget;
use PhpTui\Tui\Extension\Core\Widget\GridWidget;
use PhpTui\Tui\Extension\Core\Widget\ParagraphWidget;
use PhpTui\Tui\Extension\Core\Widget\SparklineWidget;
use PhpTui\Tui\Layout\Constraint;
use PhpTui\Tui\Style\Modifier;
use PhpTui\Tui\Style\Style;
use PhpTui\Tui\Text\Line;
use PhpTui\Tui\Text\Span;
use PhpTui\Tui\Text\Title;
use PhpTui\Tui\Widget\Borders;
use PhpTui\Tui\Widget\BorderType;
use PhpTui\Tui\Widget\Direction;
use PhpTui\Tui\Widget\HorizontalAlignment;
use PhpTui\Tui\Widget\Widget;

/**
 * Pure rendering: TuiState + size -> one widget tree. No I/O here, so every screen is snapshot-tested on php-tui's
 * DummyBackend. Layout is tiled like a window manager: titled panes with rounded borders, the focused pane's border
 * in the accent colour.
 */
final class TuiView
{
    public function __construct(private TuiState $s)
    {
    }

    public function render(int $width, int $height): Widget
    {
        if ($this->s->help) {
            return $this->layout($height, $this->help());
        }
        return match ($this->s->screen) {
            'splash' => $this->splash($height),
            'mode' => $this->layout($height, $this->mode()),
            'recipe' => $this->layout($height, $this->recipeMenu()),
            'done' => $this->layout($height, $this->done()),
            'page' => $this->layout($height, $this->page($width, $height)),
            // a question before the work starts ("Run these 9 steps?") must be on the screen, never only in state
            default => $this->s->question !== null ? $this->layout($height, $this->confirmPane()) : $this->layout($height, $this->work($width)),
        };
    }

    private function confirmPane(): Widget
    {
        $lines = [Line::fromString('')];
        foreach ($this->s->steps as $i => $step) {
            $lines[] = Line::fromSpans(
                Span::styled(sprintf('  %2d. ', $i + 1), $this->st('muted')),
                Span::styled(str_pad((string) $step['id'], 14), $this->st('ink', true)),
                Span::styled((string) $step['title'], $this->st('muted')),
            );
        }
        $lines[] = Line::fromString('');
        $lines[] = Line::fromSpans(
            Span::styled('  ' . $this->s->question . '  ', $this->st('ink', true)),
            Span::styled($this->s->questionAnswer ? '[ Yes ]  No ' : ' Yes  [ No ]', $this->st('accent', true)),
        );
        $lines[] = Line::fromSpan(Span::styled('  y / n, ' . ($this->s->utf8 ? '←→' : 'left/right') . ' and enter', $this->st('muted')));
        return $this->pane('Confirm', ParagraphWidget::fromLines(...$lines), true);
    }

    private function c(string $role): Color
    {
        $palette = $this->s->light ? Theme::LIGHT : Theme::DARK;
        if ($this->s->colors >= 16777216) {
            [$r, $g, $b] = Theme::rgb($palette[$role] ?? $palette['ink']);
            return RgbColor::fromRgb($r, $g, $b);
        }
        return match ($role) {
            'accent' => AnsiColor::Magenta,
            'ok' => AnsiColor::Green,
            'warn' => AnsiColor::Yellow,
            'fail' => AnsiColor::Red,
            'muted', 'border' => AnsiColor::DarkGray,
            default => AnsiColor::Reset,
        };
    }

    private function st(string $role, bool $bold = false): Style
    {
        $style = $this->s->colors === 0 ? Style::default() : Style::default()->fg($this->c($role));
        return $bold ? $style->addModifier(Modifier::BOLD) : $style;
    }

    private function pane(string $title, Widget $inner, bool $focused = false): BlockWidget
    {
        return BlockWidget::default()
            ->borders(Borders::ALL)
            ->borderType($this->s->utf8 ? BorderType::Rounded : BorderType::Plain)
            ->borderStyle($this->st($focused ? 'accent' : 'border'))
            ->titles(Title::fromLine(Line::fromSpan(Span::styled(" $title ", $this->st($focused ? 'accent' : 'ink', true)))))
            ->padding(Padding::horizontal(1))
            ->widget($inner);
    }

    private function spinner(): string
    {
        $frames = $this->s->utf8 ? Glyphs::SPINNER_UTF8 : Glyphs::SPINNER_ASCII;
        return $this->s->reducedMotion ? ($this->s->utf8 ? '▶' : '>') : $frames[$this->s->frame % count($frames)];
    }

    /** Header bar, body, key hints. */
    private function layout(int $height, Widget $body): Widget
    {
        $elapsed = $this->s->elapsed() > 0 ? '  ' . Glyphs::seconds($this->s->elapsed()) : '';
        $header = ParagraphWidget::fromLines(Line::fromSpans(
            Span::styled($this->s->utf8 ? ' ◆ ' : ' * ', $this->st('accent', true)),
            Span::styled('Exponential Installer', $this->st('ink', true)),
            Span::styled('  ' . $this->s->recipe . $elapsed, $this->st('muted')),
        ));
        $keys = \Exponential\Installer\Ui\Keys::hint($this->s->question !== null && $this->s->screen !== 'done' ? 'confirm' : $this->s->screen, $this->s->utf8);
        $footer = ParagraphWidget::fromLines(Line::fromSpan(Span::styled(' ' . $keys, $this->st('muted'))));
        return GridWidget::default()
            ->direction(Direction::Vertical)
            ->constraints(Constraint::length(1), Constraint::min(3), Constraint::length(1))
            ->widgets($header, $body, $footer);
    }

    private function splash(int $height): Widget
    {
        $lines = [];
        $logo = Logo::lines($this->s->utf8);
        $pad = max(0, intdiv($height - count($logo) - 4, 2));
        for ($i = 0; $i < $pad; $i++) {
            $lines[] = Line::fromString('');
        }
        foreach ($logo as $row => $text) {
            $t = $this->s->reducedMotion ? 0.0 : fmod($this->s->frame / 18 + $row / 12, 1.0);
            $style = $this->s->colors >= 16777216 ? Style::default()->fg(RgbColor::fromHex(Theme::sweep($t))) : $this->st('accent', true);
            $lines[] = Line::fromSpan(Span::styled($text, $style))->alignment(HorizontalAlignment::Center);
        }
        $lines[] = Line::fromString('');
        $lines[] = Line::fromSpan(Span::styled('Exponential Installer', $this->st('ink', true)))->alignment(HorizontalAlignment::Center);
        $lines[] = Line::fromSpan(Span::styled('install, log in, go live', $this->st('muted')))->alignment(HorizontalAlignment::Center);
        return ParagraphWidget::fromLines(...$lines);
    }

    /** About / Credits: the box mark, then each section's heading and its lines, wrapped, scrolled as a pager. */
    private function page(int $width, int $height): Widget
    {
        $wrap = max(20, $width - 8);
        $lines = [];
        if ($this->s->pageArt) {
            $lines[] = Line::fromString('');
            foreach (\Exponential\Installer\Ui\AboutPages::boxes($this->s->utf8, $this->s->colors > 0) as $row) {
                $spans = [Span::fromString('  ')];
                foreach ($row as [$text, $role]) {
                    $spans[] = Span::styled($text, $this->markStyle($role));
                }
                $lines[] = Line::fromSpans(...$spans);
            }
        }
        foreach ($this->s->pageSections as $sec) {
            $lines[] = Line::fromString('');
            $lines[] = Line::fromSpan(Span::styled(($this->s->utf8 ? '▌ ' : '# ') . $sec['title'], $this->st('accent', true)));
            foreach ($sec['lines'] as $text) {
                foreach (\Exponential\Installer\Ui\AboutPages::wrap($text, $wrap) as $part) {
                    $lines[] = Line::fromSpan(Span::styled('  ' . $part, $this->st('ink')));
                }
            }
        }
        $visible = max(1, $height - 4);
        $offset = min($this->s->pageScroll, max(0, count($lines) - $visible));
        $shown = array_slice($lines, $offset, $visible);
        $pos = count($lines) > $visible ? sprintf(' %d-%d of %d', $offset + 1, $offset + count($shown), count($lines)) : '';
        return $this->pane($this->s->pageTitle . $pos, ParagraphWidget::fromLines(...$shown), true);
    }

    /**
     * The mark's fills: the orange of the logo (#f05a28; xterm 202 has no php-tui name, so 16 colours use red) and
     * light gray, both with dark outlines, which read on light and dark terminals alike. Without colour: outlines.
     */
    private function markStyle(string $role): Style
    {
        if ($this->s->colors === 0 || $role === 'ink') {
            return $role === 'ink' ? Style::default() : $this->st('ink', true);
        }
        $truecolor = $this->s->colors >= 16777216;
        $fill = $role === 'front'
            ? ($truecolor ? RgbColor::fromHex('#f05a28') : AnsiColor::Red)
            : ($truecolor ? RgbColor::fromHex('#dee2e6') : AnsiColor::Gray);
        return Style::default()->bg($fill)->fg($truecolor ? RgbColor::fromHex('#212529') : AnsiColor::Black);
    }

    private function mode(): Widget
    {
        $lines = [Line::fromString('')];
        $i = 0;
        foreach (TuiState::MODES as $key => [$label, $hint]) {
            $sel = $i === $this->s->menuIndex;
            $lines[] = Line::fromSpans(
                Span::styled($sel ? ($this->s->utf8 ? ' ❯ ' : ' > ') : '   ', $this->st('accent', true)),
                Span::styled(str_pad($label, 18), $this->st($sel ? 'accent' : 'ink', $sel)),
                Span::styled($hint, $this->st('muted')),
            );
            $i++;
        }
        $lines[] = Line::fromString('');
        if ($this->s->quitAsk) {
            $lines[] = Line::fromSpans(Span::styled('   Quit the installer? ', $this->st('ink', true)), Span::styled('y / n', $this->st('accent', true)));
        }
        if ($this->s->countdownActive) {
            $left = max(0, (int) ceil($this->s->countdown));
            $bar = str_repeat($this->s->utf8 ? '━' : '=', $left * 6) . str_repeat($this->s->utf8 ? '─' : '-', (5 - $left) * 6);
            $lines[] = Line::fromSpans(
                Span::styled('   Quickstart (recommended) starts in ' . $left . 's - press any key to choose instead  ', $this->st('ink')),
                Span::styled($bar, $this->st('accent')),
            );
        }
        return $this->pane('How do you want to install?', ParagraphWidget::fromLines(...$lines), true);
    }

    private function recipeMenu(): Widget
    {
        $lines = [];
        foreach ($this->s->recipes as $i => $r) {
            $sel = $i === $this->s->recipeIndex;
            $lines[] = Line::fromSpans(
                Span::styled($sel ? ($this->s->utf8 ? ' ❯ ' : ' > ') : '   ', $this->st('accent', true)),
                Span::styled(str_pad($r['name'], 14), $this->st($sel ? 'accent' : 'ink', $sel)),
                Span::styled($r['title'], $this->st('ink')),
            );
        }
        $current = $this->s->recipes[$this->s->recipeIndex] ?? ['title' => '', 'summary' => '', 'name' => ''];
        $detail = ParagraphWidget::fromLines(
            Line::fromSpan(Span::styled($current['title'], $this->st('ink', true))),
            Line::fromString(''),
            Line::fromSpan(Span::styled($current['summary'], $this->st('muted'))),
        );
        return GridWidget::default()->direction(Direction::Horizontal)
            ->constraints(Constraint::percentage(45), Constraint::percentage(55))
            ->widgets($this->pane('Recipes', ParagraphWidget::fromLines(...$lines), true), $this->pane('About', $detail));
    }

    /** Detect, plan and apply: host facts and steps on the left, the live log in the middle, gauges on the right. */
    private function work(int $width): Widget
    {
        $stepLines = [];
        foreach ($this->s->steps as $i => $step) {
            $state = $step['state'];
            $glyph = $state === 'run' ? $this->spinner() : Glyphs::state($state, $this->s->utf8);
            $role = ['ok' => 'ok', 'skip' => 'muted', 'fail' => 'fail', 'run' => 'accent', 'plan' => 'accent'][$state] ?? 'muted';
            $time = in_array($state, ['ok', 'fail'], true) ? Glyphs::seconds($step['seconds']) : ($state === 'skip' ? 'skip' : '');
            $stepLines[] = Line::fromSpans(
                Span::styled(" $glyph ", $this->st($role, true)),
                Span::styled(str_pad(mb_strimwidth($step['id'], 0, 16), 17), $this->st($state === 'run' ? 'ink' : ($state === 'wait' ? 'muted' : 'ink'), $state === 'run')),
                Span::styled($time, $this->st('muted')),
            );
        }
        $factLines = [];
        foreach ($this->s->facts as [$label, $value, $state]) {
            $factLines[] = Line::fromSpans(
                Span::styled(' ' . Glyphs::state($state, $this->s->utf8) . ' ', $this->st($state === 'ok' ? 'ok' : ($state === 'fail' ? 'fail' : 'warn'))),
                Span::styled(str_pad($label, 9), $this->st('muted')),
                Span::styled($value, $this->st('ink')),
            );
        }
        $left = GridWidget::default()->direction(Direction::Vertical)
            ->constraints(Constraint::length(count($factLines) + 2), Constraint::min(3))
            ->widgets($this->pane('Host', ParagraphWidget::fromLines(...$factLines)), $this->pane('Steps', ParagraphWidget::fromLines(...($stepLines ?: [Line::fromString('')])), $this->s->focus === 'steps'));

        $logLines = array_map(fn (string $l) => Line::fromSpan(Span::styled(mb_strimwidth($l, 0, 400), $this->st(str_contains($l, 'FAIL') || str_contains($l, 'rror') ? 'fail' : 'muted'))), $this->visibleLog());
        $logBody = ParagraphWidget::fromLines(...($logLines ?: [Line::fromString('')]));
        if ($this->s->download !== null) {
            // a download is never a silent wait: a bar with percent, size, speed and ETA above the log
            $d = $this->s->download;
            $ratio = $d['total'] > 0 ? min(1.0, $d['done'] / $d['total']) : 0.0;
            $gauge = GaugeWidget::default()->ratio($ratio)->style($this->st('ok'))
                ->label(Span::styled(sprintf('%d%%  %s', (int) round($ratio * 100), Glyphs::speed($d['done'], $d['total'], $d['seconds'])), $this->st('ink', true)));
            $caption = ParagraphWidget::fromLines(Line::fromSpans(
                Span::styled($this->spinner() . ' ' . $d['label'] . '  ', $this->st('accent', true)),
                Span::styled(Glyphs::size($d['done'], $d['total']), $this->st('ink')),
            ));
            $logBody = GridWidget::default()->direction(Direction::Vertical)
                ->constraints(Constraint::length(1), Constraint::length(1), Constraint::min(1))
                ->widgets($caption, $gauge, $logBody);
        }
        $log = $this->pane('Log', $logBody, $this->s->focus === 'log');

        $progress = $this->s->progress();
        $gauge = GaugeWidget::default()->ratio($progress)->style($this->st('accent'))->label(Span::styled(sprintf('%d%%', (int) round($progress * 100)), $this->st('ink', true)));
        $current = $this->s->steps[$this->s->current] ?? null;
        $info = ParagraphWidget::fromLines(
            Line::fromSpan(Span::styled('now', $this->st('muted'))),
            Line::fromSpan(Span::styled($current !== null ? mb_strimwidth($current['title'], 0, 60) : '-', $this->st('ink'))),
            Line::fromString(''),
            Line::fromSpan(Span::styled('elapsed ' . Glyphs::seconds($this->s->elapsed()), $this->st('muted'))),
        );
        $spark = SparklineWidget::fromData(...(array_slice($this->s->activity, -60) ?: [0]))->style($this->st('ok'));
        $right = GridWidget::default()->direction(Direction::Vertical)
            ->constraints(Constraint::length(3), Constraint::length(7), Constraint::min(3))
            ->widgets($this->pane('Progress', $gauge), $this->pane('Status', $info), $this->pane('Activity', $spark));

        if ($this->s->zoomLog) {
            return $log;
        }
        if ($width < 100) {
            return GridWidget::default()->direction(Direction::Horizontal)
                ->constraints(Constraint::percentage(42), Constraint::percentage(58))
                ->widgets($left, $log);
        }
        return GridWidget::default()->direction(Direction::Horizontal)
            ->constraints(Constraint::length(34), Constraint::min(30), Constraint::length(28))
            ->widgets($left, $log, $right);
    }

    /** @return list<string> */
    private function visibleLog(): array
    {
        $n = count($this->s->log);
        $end = max(0, $n - $this->s->logScroll);
        return array_slice($this->s->log, max(0, $end - 200), min(200, $end));
    }

    private function done(): Widget
    {
        $ok = $this->s->ok === true;
        $lines = [Line::fromString('')];
        $lines[] = Line::fromSpans(
            Span::styled($ok ? ($this->s->utf8 ? '  ✔ ' : '  + ') : ($this->s->utf8 ? '  ✘ ' : '  x '), $this->st($ok ? 'ok' : 'fail', true)),
            Span::styled($ok ? 'Exponential is installed and live.' : 'The install stopped.', $this->st('ink', true)),
            Span::styled('  ' . Glyphs::seconds($this->s->elapsed()), $this->st('muted')),
        );
        $lines[] = Line::fromString('');
        foreach ($this->s->summary as $label => $value) {
            $lines[] = Line::fromSpans(
                Span::styled('  ' . str_pad($label, 18), $this->st('muted')),
                Span::styled($value, $this->st(str_starts_with($value, 'http') ? 'accent' : 'ink', str_starts_with($value, 'http'))),
            );
        }
        if ($this->s->question !== null) {
            $lines[] = Line::fromString('');
            $lines[] = Line::fromSpans(
                Span::styled('  ' . $this->s->question . '  ', $this->st('ink', true)),
                Span::styled($this->s->questionAnswer ? '[ Yes ]  No ' : ' Yes  [ No ]', $this->st('accent', true)),
            );
            $lines[] = Line::fromSpan(Span::styled('  y / n, ←→ and enter. What would be sent: exp-install telemetry show', $this->st('muted')));
        }
        return $this->pane($ok ? 'Done' : 'Stopped', ParagraphWidget::fromLines(...$lines), true);
    }

    private function help(): Widget
    {
        $rows = [
            ['tab / shift-tab', 'move focus between panes'], ['↑ ↓ / j k', 'move or scroll'], ['l', 'log pane full height'],
            ['z', 'zoom the focused pane'], ['enter', 'select'], ['?', 'this help'], ['q', 'quit (asks while a step runs)'],
            ['--plain', 'one line per event, for screen readers and CI'], ['--reduced-motion', 'no animation'],
        ];
        $lines = array_map(fn ($r) => Line::fromSpans(Span::styled('  ' . str_pad($r[0], 20), $this->st('accent', true)), Span::styled($r[1], $this->st('ink'))), $rows);
        return $this->pane('Keys', ParagraphWidget::fromLines(Line::fromString(''), ...$lines), true);
    }
}
