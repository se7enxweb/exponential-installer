<?php

declare(strict_types=1);

namespace Exponential\Installer\Step;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Run\Journal;
use Exponential\Installer\Support\Http;
use Exponential\Installer\Support\ProcessRunner;

/** Everything an action may use. Actions reach the system only through the runner and the HTTP client. */
final class Context
{
    /** @param array<string,mixed> $vars */
    public function __construct(
        public readonly Facts $facts,
        public readonly ProcessRunner $runner,
        public readonly Http $http,
        public readonly Journal $journal,
        public array $vars = [],
        public readonly bool $dryRun = false,
        /** @var \Closure(string):void|null */
        public readonly ?\Closure $output = null,
        /** @var \Closure(string,int,int,float):void|null label, bytes so far, total (0: unknown), seconds */
        public readonly ?\Closure $progressOut = null,
    ) {
    }

    /** The latest output line of the running step (for heartbeats). */
    public string $lastLine = '';

    public function line(string $text): void
    {
        if (trim($text) !== '') {
            $this->lastLine = $text;
        }
        if ($this->output !== null) {
            ($this->output)($text);
        }
    }

    /** A closure for Http::download that reports a download to the interface (bar, speed, ETA). */
    public function progress(string $label): ?\Closure
    {
        if ($this->progressOut === null) {
            return null;
        }
        $out = $this->progressOut;
        return static function (int $done, int $total, float $seconds) use ($out, $label): void {
            $out($label, $done, $total, $seconds);
        };
    }

    /** @var array<string,\Closure():void> run-scoped undo, keyed by what it undoes; the executor runs them when the run ends */
    public array $cleanups = [];

    public function php(): string
    {
        return (string) ($this->facts->get('php_binary') ?: PHP_BINARY);
    }
}
