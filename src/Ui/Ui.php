<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Plan\PlannedStep;
use Exponential\Installer\Recipe\Recipe;

/** Commands talk to the person only through this interface: full screen, Prompts, plain and JSON implement it. */
interface Ui
{
    public function start(string $title): void;

    public function facts(Facts $facts): void;

    /** quickstart, custom, recipe or plan; $seconds of countdown before quickstart is taken. */
    public function chooseMode(int $seconds): string;

    /** @param array<string,Recipe> $recipes */
    public function chooseRecipe(array $recipes, string $default): string;

    /** @param array<string,mixed> $definition */
    public function ask(string $name, array $definition, mixed $default): mixed;

    public function showPlan(Plan $plan): void;

    public function confirm(string $question, bool $default): bool;

    public function stepStarted(PlannedStep $step, int $index, int $total): void;

    public function line(string $text): void;

    /**
     * A step still runs: called several times a second while anything waits (renderers throttle). $lastLine is the
     * latest output line of the step, '' when it printed nothing yet.
     */
    public function heartbeat(PlannedStep $step, float $seconds, string $lastLine): void;

    /** A download: bytes so far of total (0 = unknown) after seconds; called often, renderers throttle. */
    public function progress(string $label, int $done, int $total, float $seconds): void;

    public function stepFinished(PlannedStep $step, string $state, string $detail, float $seconds): void;

    public function notice(string $level, string $text): void;

    /** @param array<string,string> $summary label => value, shown on the done screen */
    public function summary(bool $ok, array $summary): void;

    public function finish(): void;

    /**
     * A page of text (About, Credits): the box mark, then sections of a heading and its lines. The full screen shows a
     * pager (arrows, page keys, q or enter closes it); plain output prints it.
     *
     * @param list<array{title:string,lines:list<string>}> $sections
     */
    public function page(string $title, array $sections, bool $art = true): void;

    public function interactive(): bool;
}
