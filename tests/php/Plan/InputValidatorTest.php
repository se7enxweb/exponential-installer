<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Plan\InputValidator;
use PHPUnit\Framework\TestCase;

/** Every answer is checked before the first change, with a sentence that says what to do. */
final class InputValidatorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expi-val-' . bin2hex(random_bytes(3));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (['busy/file.txt', 'mine/var/exp-install.done'] as $f) {
            @unlink("$this->dir/$f");
        }
        foreach (['mine/var', 'mine', 'busy'] as $d) {
            @rmdir("$this->dir/$d");
        }
        rmdir($this->dir);
    }

    private function facts(array $extra = []): Facts
    {
        return Facts::fromArray($extra + ['php_version' => '8.3.6', 'root' => false, 'php_extensions' => ['sqlite3', 'mysqli']]);
    }

    private function check(array $p, ?array $versions = null, bool $portBusy = false, string $db = '', array $facts = []): array
    {
        $v = new InputValidator(fn (int $port) => $portBusy, fn (array $x) => $db);
        return $v->validate($p + ['path' => "$this->dir/site", 'port' => 8087, 'domain' => '', 'database' => 'sqlite', 'version' => '6.0.14'], $this->facts($facts), $versions);
    }

    public function testNearDefaultsPass(): void
    {
        self::assertSame(['problems' => [], 'notes' => []], $this->check([], ['6.0.14', '6.0.13']));
    }

    public function testTheFolder(): void
    {
        mkdir("$this->dir/busy");
        touch("$this->dir/busy/file.txt");
        self::assertStringContainsString('exists and is not empty', $this->check(['path' => "$this->dir/busy"])['problems'][0]);
        mkdir("$this->dir/mine/var", 0755, true);
        touch("$this->dir/mine/var/exp-install.done");
        self::assertSame([], $this->check(['path' => "$this->dir/mine"], null, true)['problems'], 'a rerun of our own install: folder and its port are fine');
    }

    public function testThePort(): void
    {
        self::assertStringContainsString('already in use', $this->check([], null, true)['problems'][0]);
        self::assertStringContainsString('needs root', $this->check(['port' => 80])['problems'][0]);
        self::assertSame([], $this->check(['port' => 80, 'domain' => 'example.com'], null, true)['problems'], 'with a domain the port is the web server\'s');
    }

    public function testTheVersionAndItsPhp(): void
    {
        self::assertStringContainsString('is not offered', $this->check(['version' => '6.0.99'], ['6.0.14', '6.0.0'])['problems'][0]);
        self::assertSame([], $this->check(['version' => 'dev-main'], ['6.0.14'])['problems']);
        self::assertStringContainsString('needs PHP 8.1 or newer', $this->check([], null, false, '', ['php_version' => '7.4.33'])['problems'][0]);
        self::assertStringContainsString('may work', $this->check([], null, false, '', ['php_version' => '8.6.0'])['notes'][0]);
    }

    public function testTheDatabase(): void
    {
        self::assertStringContainsString('6.0.0 has no SQLite', $this->check(['version' => '6.0.0'])['problems'][0]);
        self::assertSame([], $this->check(['version' => '6.0.0', 'database' => 'mysql'])['problems']);
        self::assertSame(['MySQL says no'], $this->check(['database' => 'mysql'], null, false, 'MySQL says no')['problems']);
        self::assertStringContainsString('no SQLite extension', $this->check([], null, false, '', ['php_extensions' => []])['problems'][0]);
        self::assertStringContainsString('Unknown database', $this->check(['database' => 'oracle'])['problems'][0]);
    }

    public function testTheDomain(): void
    {
        self::assertSame([], $this->check(['domain' => 'shop.example.com'])['problems']);
        self::assertStringContainsString('is not a domain name', $this->check(['domain' => 'https://example.com/x'])['problems'][0]);
    }
}
