<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Ui\Tui\TuiState;
use Exponential\Installer\Ui\Tui\TuiUi;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Picks the renderer: --json, then --plain (or no TTY, or TERM=dumb), then the full screen when the terminal is at
 * least 80x24 and --prompts was not asked for, else Laravel Prompts.
 */
final class UiFactory
{
    /** @param array<string,string> $env */
    public static function choose(InputInterface $in, OutputInterface $out, Facts $facts, array $env): string
    {
        if ($in->hasOption('json') && $in->getOption('json')) {
            return 'json';
        }
        if (($in->hasOption('plain') && $in->getOption('plain')) || !$facts->get('tty') || ($env['TERM'] ?? '') === 'dumb') {
            return 'plain';
        }
        if (($in->hasOption('prompts') && $in->getOption('prompts')) || $facts->get('columns') < 80 || $facts->get('lines') < 24) {
            return 'prompts';
        }
        return 'tui';
    }

    /** @param array<string,string> $env */
    public static function make(string $kind, InputInterface $in, OutputInterface $out, Facts $facts, array $env): Ui
    {
        $color = (int) $facts->get('colors') > 0;
        $verbose = $out->isVerbose();
        return match ($kind) {
            'json' => new JsonUi($out instanceof ConsoleOutputInterface ? $out->getErrorOutput() : $out),
            'plain' => new PlainUi($out, (bool) $in->getOption('yes') || !$in->hasOption('yes'), $color && !($in->hasOption('plain') && $in->getOption('plain')), $verbose),
            'prompts' => new PromptsUi($out, $color),
            default => (function () use ($in, $out, $facts, $env, $color): Ui {
                $state = new TuiState();
                $state->utf8 = (bool) $facts->get('utf8') && !($in->hasOption('ascii') && $in->getOption('ascii'));
                $state->colors = (int) $facts->get('colors');
                $state->light = Theme::isLight($env, $in->hasOption('theme') ? $in->getOption('theme') : null);
                $state->reducedMotion = ($in->hasOption('reduced-motion') && $in->getOption('reduced-motion')) || ($env['EXP_INSTALL_REDUCED_MOTION'] ?? '') === '1';
                return new TuiUi($state, new PromptsUi($out, $color));
            })(),
        };
    }
}
