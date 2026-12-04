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
    ) {
    }

    public function line(string $text): void
    {
        if ($this->output !== null) {
            ($this->output)($text);
        }
    }

    public function php(): string
    {
        return (string) ($this->facts->get('php_binary') ?: PHP_BINARY);
    }
}
