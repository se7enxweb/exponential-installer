<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Host\Facts;
use Exponential\Installer\Stack\StackChooser;
use PHPUnit\Framework\TestCase;

/** Which stack serves a new site: respect an existing front server, then Velocity, Apache, nginx, PHP's server. */
final class StackChooserTest extends TestCase
{
    private function facts(array $extra = []): Facts
    {
        return Facts::fromArray($extra + [
            'root' => true, 'systemd' => true, 'velocity_supported' => true, 'php_extensions' => ['sockets', 'pcntl', 'posix'],
            'listeners' => [], 'web_servers' => [], 'package_manager' => 'apt',
        ]);
    }

    public function testAnExistingFrontServerStaysWithVelocityBehindIt(): void
    {
        $d = StackChooser::choose($this->facts(['listeners' => [80 => 'nginx', 443 => 'nginx']]), ['velocity_in_kernel' => true]);
        self::assertSame(['velocity', 'nginx'], [$d['stack'], $d['front']]);
        $d = StackChooser::choose($this->facts(['listeners' => [443 => 'httpd']]), ['velocity_in_kernel' => false]);
        self::assertSame(['apache-fpm', 'apache'], [$d['stack'], $d['front']], 'without Velocity the front serves PHP through FPM');
    }

    public function testTheOrderWithoutAFrontServer(): void
    {
        self::assertSame('velocity', StackChooser::choose($this->facts(), ['velocity_in_kernel' => true])['stack']);
        self::assertSame('apache-fpm', StackChooser::choose($this->facts(), ['velocity_in_kernel' => false])['stack'], 'Apache is installed from the distribution');
        self::assertSame('nginx-fpm', StackChooser::choose($this->facts(['web_servers' => ['nginx']]), ['velocity_in_kernel' => false])['stack']);
        self::assertSame('velocity', StackChooser::choose($this->facts(['velocity_supported' => true, 'php_extensions' => ['pcntl', 'posix', 'sockets']]), ['velocity_in_kernel' => true])['stack']);
        self::assertSame('apache-fpm', StackChooser::choose($this->facts(['php_extensions' => []]), ['velocity_in_kernel' => true])['stack'], 'Velocity needs sockets');
    }

    public function testPhpsOwnServerIsForDevelopmentAndNeverSilentOnProduction(): void
    {
        $dev = StackChooser::choose($this->facts(['root' => false]), ['velocity_in_kernel' => false]);
        self::assertSame(['php-server', ''], [$dev['stack'], $dev['warning']]);
        $container = StackChooser::choose($this->facts(['systemd' => false]), ['velocity_in_kernel' => false]);
        self::assertSame('php-server', $container['stack']);
        $noPkg = StackChooser::choose($this->facts(['package_manager' => '']), ['velocity_in_kernel' => false]);
        self::assertSame('php-server', $noPkg['stack']);
        self::assertStringStartsWith('WARNING:', $noPkg['warning']);
        $asked = StackChooser::choose($this->facts(), ['velocity_in_kernel' => true, 'asked' => 'php-server']);
        self::assertSame('php-server', $asked['stack']);
        self::assertStringStartsWith('WARNING:', $asked['warning']);
    }

    public function testSsOutputIsRead(): void
    {
        $ss = "LISTEN 0      511          0.0.0.0:80        0.0.0.0:*    users:((\"nginx\",pid=1,fd=6),(\"nginx\",pid=2,fd=6))\n"
            . "LISTEN 0      511             [::]:443          [::]:*    users:((\"nginx\",pid=1,fd=7))\n"
            . "LISTEN 0      80         127.0.0.1:3306      0.0.0.0:*    users:((\"mariadbd\",pid=3,fd=18))\n"
            . "LISTEN 0      128        127.0.0.1:8087      0.0.0.0:*\n";
        self::assertSame([80 => 'nginx', 443 => 'nginx', 3306 => 'mariadbd', 8087 => ''], StackChooser::parseSs($ss));
        self::assertSame('nginx', StackChooser::frontServer(StackChooser::parseSs($ss)));
        self::assertNull(StackChooser::frontServer([3306 => 'mariadbd']));
    }
}
