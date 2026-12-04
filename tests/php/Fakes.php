<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Run\Journal;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Support\Http;
use Exponential\Installer\Support\ProcessResult;
use Exponential\Installer\Support\ProcessRunner;

/** Records commands instead of running them. */
final class FakeRunner implements ProcessRunner
{
    /** @var list<list<string>> */
    public array $calls = [];

    /** @param array<string,ProcessResult> $answers by first argv words */
    public function __construct(public array $answers = [])
    {
    }

    public function run(array $argv, ?string $cwd = null, array $env = [], ?\Closure $onLine = null, ?float $timeout = 1800.0): ProcessResult
    {
        $this->calls[] = $argv;
        foreach ($this->answers as $prefix => $result) {
            if (str_starts_with(implode(' ', $argv), $prefix)) {
                return $result;
            }
        }
        return new ProcessResult(0, '', '');
    }

    public function spawn(array $argv, ?string $cwd = null, array $env = [], string $logFile = '/dev/null'): ?int
    {
        $this->calls[] = $argv;
        return 4242;
    }
}

final class FakeHttp extends Http
{
    /** @var list<array{0:string,1:string,2:?string}> */
    public array $requests = [];

    /** @param array<string,array{status:int,headers?:array,body?:string}> $routes */
    public function __construct(public array $routes = [])
    {
        parent::__construct('exp-install/test');
    }

    public function request(string $method, string $url, ?string $body = null, array $headers = [], array $options = []): array
    {
        $this->requests[] = [$method, $url, $body];
        $r = $this->routes["$method $url"] ?? $this->routes[$url] ?? ['status' => 404];
        return ['status' => $r['status'], 'headers' => $r['headers'] ?? [], 'body' => $r['body'] ?? '', 'ms' => 1];
    }
}

final class Fixtures
{
    public static function facts(array $over = []): Facts
    {
        return Facts::fromArray($over + [
            'os' => 'linux', 'distro' => 'debian', 'distro_version' => '12', 'arch' => 'x86_64', 'php_version' => '8.3.14',
            'php_extensions' => ['dom', 'mbstring', 'simplexml', 'iconv', 'session', 'zlib', 'intl', 'xsl', 'sqlite3', 'gd', 'sodium'],
            'package_manager' => 'apt', 'systemd' => false, 'root' => false, 'composer' => '', 'velocity_supported' => true,
        ]);
    }

    public static function context(?FakeRunner $runner = null, ?FakeHttp $http = null, bool $dry = false, array $vars = [], array $facts = []): Context
    {
        return new Context(self::facts($facts), $runner ?? new FakeRunner(), $http ?? new FakeHttp(), Journal::memory(), $vars, $dry);
    }
}
