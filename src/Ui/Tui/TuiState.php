<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui\Tui;

/** The model of the full-screen interface. TuiView renders it; TuiUi changes it from events and the executor. */
final class TuiState
{
    public string $screen = 'splash';      // splash, mode, recipe, plan, apply, done
    public int $frame = 0;
    public string $title = 'Exponential Installer';
    public string $recipe = 'quickstart';
    public bool $utf8 = true;
    public bool $light = false;
    public bool $reducedMotion = false;
    public int $colors = 16777216;
    /** Seconds the done screen stays up for Enter (0 when nobody is at the keyboard); the summary is then printed. */
    public float $doneWait = 20.0;

    /** @var list<array{0:string,1:string,2:string}> label, value, state */
    public array $facts = [];

    /** mode menu */
    public int $menuIndex = 0;
    public float $countdown = 5.0;
    public bool $countdownActive = true;

    /** @var list<array{name:string,title:string,summary:string}> */
    public array $recipes = [];
    public int $recipeIndex = 0;

    /** @var list<array{id:string,title:string,state:string,seconds:float,detail:string}> */
    public array $steps = [];
    public int $current = -1;

    /** @var list<string> */
    public array $log = [];
    public int $logScroll = 0;

    /** @var list<int> lines of output per tick, for the activity sparkline */
    public array $activity = [];
    public int $linesThisTick = 0;

    public float $startedAt = 0.0;
    public float $now = 0.0;

    public string $focus = 'steps';         // steps, log
    public bool $zoomLog = false;
    public bool $help = false;

    public ?bool $ok = null;
    /** @var array<string,string> */
    public array $summary = [];
    public ?string $question = null;
    public bool $questionDefault = false;
    public bool $questionAnswer = false;

    /** @var array{label:string,done:int,total:int,seconds:float}|null the running download */
    public ?array $download = null;

    public const MODES = [
        'quickstart' => ['Quickstart', 'recommended: SQLite, demo site, live in ~2 min'],
        'package' => ['Site package', 'quickstart with another setup wizard package'],
        'custom' => ['Custom install', 'answer a few questions'],
        'recipe' => ['Pick a recipe', 'multisite, cluster, Velocity, headless ...'],
        'plan' => ['Plan only', 'show the steps, change nothing'],
        'about' => ['About', 'what Exponential and this installer are'],
        'credits' => ['Credits', 'the people and projects behind it'],
    ];

    /** The page screen (About, Credits): its title, sections, the box mark and the scroll offset in lines. */
    public string $pageTitle = '';
    /** @var list<array{title:string,lines:list<string>}> */
    public array $pageSections = [];
    public bool $pageArt = true;
    public int $pageScroll = 0;
    public bool $pageClose = false;
    /** q on the main menu: the quit question is shown (y quits, n or Esc stays). */
    public bool $quitAsk = false;

    public function addLog(string $line): void
    {
        // a progress line redrawn in place ("[kickstart] Installing ... 54%") replaces the previous one
        $last = end($this->log);
        if ($last !== false && strlen($line) > 24 && substr($last, 0, 24) === substr($line, 0, 24) && preg_match('/\d+(\.\d+)?%/', $line)) {
            $this->log[count($this->log) - 1] = $line;
            $this->linesThisTick++;
            return;
        }
        $this->log[] = $line;
        if (count($this->log) > 500) {
            array_splice($this->log, 0, count($this->log) - 500);
        }
        $this->linesThisTick++;
    }

    public function tick(float $now): void
    {
        $this->now = $now;
        $this->frame++;
        $this->activity[] = $this->linesThisTick;
        $this->linesThisTick = 0;
        if (count($this->activity) > 120) {
            array_shift($this->activity);
        }
    }

    public function progress(): float
    {
        if ($this->steps === []) {
            return 0.0;
        }
        $done = 0;
        foreach ($this->steps as $s) {
            if (in_array($s['state'], ['ok', 'skip', 'fail', 'plan'], true)) {
                $done++;
            }
        }
        return $done / count($this->steps);
    }

    public function elapsed(): float
    {
        return $this->startedAt > 0 ? max(0.0, $this->now - $this->startedAt) : 0.0;
    }
}
