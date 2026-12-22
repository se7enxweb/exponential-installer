<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Manifest;

use Exponential\Installer\Manifest\ServedFiles;
use PHPUnit\Framework\TestCase;

final class ServedFilesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expi-served-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/dl/php', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['dl/php/php.tar.gz', 'dl/bundle.tar.gz', 'dl/exp-install.phar'] as $f) {
            @unlink("$this->dir/$f");
        }
        @rmdir("$this->dir/dl/php");
        @rmdir("$this->dir/dl");
        @rmdir($this->dir);
    }

    /** @return array<mixed> */
    private function manifest(string $bundle, string $phar): array
    {
        return [
            'launcher' => ['url' => 'https://install.example.org/dl/exp-install.phar', 'sha256' => hash('sha256', $phar), 'size' => strlen($phar)],
            'php_fpm' => ['linux-x86_64' => ['url' => 'https://install.example.org/dl/php/php.tar.gz', 'sha256' => hash('sha256', 'php'), 'size' => 3]],
            'artifacts' => [
                'composer' => ['url' => 'https://getcomposer.org/download/composer.phar', 'sha256' => str_repeat('a', 64)],
                'exponential-main' => ['url' => 'https://install.example.org/dl/bundle.tar.gz', 'sha256' => hash('sha256', $bundle), 'size' => strlen($bundle)],
            ],
            'recipes' => ['x' => ['url' => 'https://install.example.org/api/v1/recipes/x', 'sha256' => str_repeat('b', 64)]],
        ];
    }

    public function testOnlyOurDlFilesAreNamed(): void
    {
        $named = ServedFiles::named($this->manifest('bundle', 'phar'));
        self::assertSame(['dl/bundle.tar.gz', 'dl/exp-install.phar', 'dl/php/php.tar.gz'], array_keys($named));
        self::assertSame(6, $named['dl/bundle.tar.gz']['size']);
    }

    public function testAFolderWithEveryFilePasses(): void
    {
        file_put_contents("$this->dir/dl/bundle.tar.gz", 'bundle');
        file_put_contents("$this->dir/dl/exp-install.phar", 'phar');
        file_put_contents("$this->dir/dl/php/php.tar.gz", 'php');
        self::assertSame([], ServedFiles::problems($this->dir, ServedFiles::named($this->manifest('bundle', 'phar'))));
    }

    public function testARemovedBundleIsReported(): void
    {
        // the outage of 2026-12-22: the manifest still named the bundle, a disk cleanup had removed it
        file_put_contents("$this->dir/dl/exp-install.phar", 'phar');
        file_put_contents("$this->dir/dl/php/php.tar.gz", 'php');
        self::assertSame(['MISSING dl/bundle.tar.gz'], ServedFiles::problems($this->dir, ServedFiles::named($this->manifest('bundle', 'phar'))));
    }

    public function testAChangedFileIsReported(): void
    {
        file_put_contents("$this->dir/dl/bundle.tar.gz", 'BUNDLE');
        file_put_contents("$this->dir/dl/exp-install.phar", 'phar!');
        file_put_contents("$this->dir/dl/php/php.tar.gz", 'php');
        $problems = ServedFiles::problems($this->dir, ServedFiles::named($this->manifest('bundle', 'phar')));
        self::assertSame(['SHA256 dl/bundle.tar.gz does not match the manifest', 'SIZE dl/exp-install.phar is 5 bytes, the manifest says 4'], $problems);
        // without hashing, only the size difference is seen
        self::assertSame(['SIZE dl/exp-install.phar is 5 bytes, the manifest says 4'], ServedFiles::problems($this->dir, ServedFiles::named($this->manifest('bundle', 'phar')), false));
    }
}
