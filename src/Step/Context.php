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

    /** @var list<string>|null the memory_limit options of the heavy PHP steps, once known */
    private ?array $memoryArgs = null;

    /**
     * The command line head of the installer's own heavy PHP steps (exp:install, console steps, cache clears): the
     * site's PHP, with -d memory_limit=1024M when its configured limit is lower (a stock CLI has 128M). Said once in
     * the output.
     *
     * @return list<string>
     */
    public function phpHeavy(): array
    {
        if ($this->memoryArgs === null) {
            $php = $this->php();
            $configured = $php === PHP_BINARY ? (string) ini_get('memory_limit')
                : trim($this->runner->run([$php, '-r', 'echo ini_get("memory_limit");'], null, [], null, 30)->out);
            $this->memoryArgs = \Exponential\Installer\Support\PhpMemory::args($configured);
            $this->memoryConfigured = $configured;
            if ($this->memoryArgs !== []) {
                $this->line('PHP\'s memory_limit is ' . ($configured !== '' ? $configured : 'unknown') . ', below the ' . \Exponential\Installer\Support\PhpMemory::NEEDED
                    . ' the install needs: its PHP steps run with -d memory_limit=' . \Exponential\Installer\Support\PhpMemory::NEEDED . ' (php.ini is not changed)');
                $this->journal->log('php.memory_limit', ['configured' => $configured, 'used' => \Exponential\Installer\Support\PhpMemory::NEEDED]);
            }
        }
        return [$this->php(), ...$this->memoryArgs];
    }

    /** '' or what phpHeavy() raised, for a step's result line: "PHP memory_limit 128M, run with 1024M" */
    public function memoryNote(): string
    {
        return $this->memoryArgs !== null && $this->memoryArgs !== [] ? 'PHP memory_limit ' . ($this->memoryConfigured !== '' ? $this->memoryConfigured : 'unknown') . ', run with ' . \Exponential\Installer\Support\PhpMemory::NEEDED : '';
    }

    private string $memoryConfigured = '';

    public function php(): string
    {
        return (string) ($this->facts->get('php_binary') ?: PHP_BINARY);
    }
}
