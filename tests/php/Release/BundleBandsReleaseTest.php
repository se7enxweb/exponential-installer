<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Release;

use Exponential\Installer\Manifest\Manifest;
use PHPUnit\Framework\TestCase;

/**
 * The release tool with one bundle per PHP band: bundle-check holds each bundle to its band (the guard of
 * bin/publish-release build), and manifest lists every band with its range while artifacts.exponential-<channel>
 * stays the PHP 8.1 band, so an older installer installs as before.
 */
final class BundleBandsReleaseTest extends TestCase
{
    private static string $dir;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/exp-bands-test-' . bin2hex(random_bytes(4));
        mkdir(self::$dir, 0700, true);
        [$rc, $out] = self::release(['keygen', '--dir=' . self::$dir . '/key']);
        self::assertSame(0, $rc, $out);
        file_put_contents(self::$dir . '/exp-install.phar', 'phar');
        self::bundle('b81', 80100);
        self::bundle('b84', 80400);
        self::bundle('none', null);
    }

    public static function tearDownAfterClass(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::$dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir(self::$dir);
    }

    /** A stand-in bundle: exponential/vendor/composer/platform_check.php demanding $id (none when null). */
    private static function bundle(string $name, ?int $id): void
    {
        $root = self::$dir . "/src-$name";
        mkdir("$root/exponential/vendor/composer", 0700, true);
        file_put_contents("$root/exponential/composer.json", '{}');
        if ($id !== null) {
            file_put_contents("$root/exponential/vendor/composer/platform_check.php", "<?php\n\$issues = array();\nif (!(PHP_VERSION_ID >= $id)) {\n    \$issues[] = 'php';\n}\n");
        }
        exec(sprintf('tar -czf %s -C %s exponential', escapeshellarg(self::$dir . "/$name.tar.gz"), escapeshellarg($root)), $o, $rc);
        self::assertSame(0, $rc);
    }

    /**
     * @param list<string> $args
     * @return array{0:int,1:string}
     */
    private static function release(array $args): array
    {
        $root = dirname(__DIR__, 3);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/bin/release") . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $rc);
        return [$rc, implode("\n", $out)];
    }

    public function testBundleCheckHoldsEachBundleToItsBand(): void
    {
        $d = self::$dir;
        self::assertSame(0, self::release(['bundle-check', "$d/b81.tar.gz", '--band=8.1'])[0]);
        self::assertSame(0, self::release(['bundle-check', "$d/none.tar.gz", '--band=8.1'])[0]);
        self::assertSame(0, self::release(['bundle-check', "$d/b84.tar.gz", '--band=8.4'])[0]);
        [$rc, $out] = self::release(['bundle-check', "$d/b84.tar.gz", '--band=8.1']);
        self::assertSame(1, $rc, 'the 8.4 package set published as the 8.1 band');
        self::assertStringContainsString('above PHP 8.1', $out);
        [$rc, $out] = self::release(['bundle-check', "$d/b81.tar.gz", '--band=8.4']);
        self::assertSame(1, $rc, 'the 8.1 package set published as the 8.4 band');
        self::assertStringContainsString('lower PHP', $out);
        self::assertSame(1, self::release(['bundle-check', "$d/none.tar.gz", '--band=8.4'])[0]);
        self::assertSame(2, self::release(['bundle-check', "$d/b81.tar.gz", '--band=8.2'])[0], 'no such band');
    }

    /** @return array<string,mixed> */
    private static function manifest(string $out, string ...$extra): array
    {
        $d = self::$dir;
        [$rc, $text] = self::release(['manifest', "--out=$out", '--channel=main', '--base=https://install.example.test', "--key=$d/key/minisign.key",
            "--phar=$d/exp-install.phar", '--version=9.8.7.6', "--bundle=$d/b81.tar.gz", ...$extra]);
        self::assertSame(0, $rc, $text);
        $json = (string) file_get_contents("$out/manifest-main.json");
        return Manifest::fromJson($json)->data;
    }

    public function testTheManifestListsEveryBandAndKeepsTheOldField(): void
    {
        $d = self::$dir;
        $m = self::manifest("$d/two", "--bundles=8.4:$d/b84.tar.gz");
        self::assertSame('https://install.example.test/dl/b81.tar.gz', $m['artifacts']['exponential-main']['url'], 'older installers read the 8.1 band');
        self::assertSame(['url', 'sha256', 'size', 'version'], array_keys($m['artifacts']['exponential-main']), 'the old field keeps its form');
        $bands = $m['bundles']['exponential-main'];
        self::assertSame([['8.1', '8.3'], ['8.4', '']], array_map(static fn (array $b): array => [$b['php_min'], $b['php_max']], $bands));
        self::assertSame(hash_file('sha256', "$d/b81.tar.gz"), $bands[0]['sha256']);
        self::assertSame(hash_file('sha256', "$d/b84.tar.gz"), $bands[1]['sha256']);
        self::assertSame('https://install.example.test/dl/b84.tar.gz', $bands[1]['url']);
        self::assertSame('dev-main', $bands[1]['version']);
        [$rc] = self::release(['check-served', "$d/two", '--list']);
        self::assertSame(0, $rc);
    }

    public function testASingleBundleBuildHasNoBands(): void
    {
        $m = self::manifest(self::$dir . '/one');
        self::assertArrayNotHasKey('bundles', $m);
        self::assertSame('https://install.example.test/dl/b81.tar.gz', $m['artifacts']['exponential-main']['url']);
    }

    public function testBadBandOptionsAreRefused(): void
    {
        $d = self::$dir;
        $base = ['manifest', "--out=$d/bad", '--channel=main', '--base=https://install.example.test', "--key=$d/key/minisign.key", "--phar=$d/exp-install.phar", '--version=9.8.7.6'];
        self::assertSame(2, self::release([...$base, "--bundles=8.4:$d/b84.tar.gz"])[0], '--bundles without --bundle');
        self::assertSame(2, self::release([...$base, "--bundle=$d/b81.tar.gz", "--bundles=8.1:$d/b84.tar.gz"])[0], 'the 8.1 band twice');
        self::assertSame(2, self::release([...$base, "--bundle=$d/b81.tar.gz", "--bundles=8.4:$d/missing.tar.gz"])[0], 'a missing file');
        self::assertSame(2, self::release([...$base, "--bundle=$d/b81.tar.gz", "--bundles=8.2:$d/b84.tar.gz"])[0], 'no 8.2 band');
    }
}
