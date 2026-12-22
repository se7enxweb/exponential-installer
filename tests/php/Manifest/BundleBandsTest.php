<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Manifest;

use Exponential\Installer\Manifest\BundleBands;
use Exponential\Installer\Manifest\Manifest;
use Exponential\Installer\Manifest\ServedFiles;
use Exponential\Installer\Recipe\SchemaValidator;
use Exponential\Installer\Step\Action\ComposerCreateProject;
use Exponential\Installer\Version;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One Exponential bundle per PHP band: the installer downloads the one whose range holds the PHP it found, Composer
 * when none does, and a manifest without bands (0.0.0.16 and earlier, a single-bundle build) works as before.
 */
final class BundleBandsTest extends TestCase
{
    private const B81 = 'https://install.example.test/dl/exponential-dev-main-aaaaaaaaaaaa.tar.gz';
    private const B84 = 'https://install.example.test/dl/exponential-dev-main-php8.4-bbbbbbbbbbbb.tar.gz';

    /** @return array<string,mixed> the manifest variables of a release with two bands */
    private static function manifest(): array
    {
        $low = ['url' => self::B81, 'sha256' => str_repeat('a', 64), 'size' => 10, 'version' => 'dev-main'];
        return [
            'artifacts' => ['exponential-main' => $low],
            'bundles' => ['exponential-main' => [
                ['php_min' => '8.1', 'php_max' => '8.3'] + $low,
                ['php_min' => '8.4', 'php_max' => '', 'url' => self::B84, 'sha256' => str_repeat('b', 64), 'size' => 11, 'version' => 'dev-main'],
            ]],
        ];
    }

    /** @return iterable<string,array{string,?string}> */
    public static function phps(): iterable
    {
        yield 'PHP 8.1' => ['8.1.31', self::B81];
        yield 'PHP 8.3' => ['8.3.14', self::B81];
        yield 'PHP 8.4' => ['8.4.0', self::B84];
        yield 'PHP 8.5' => ['8.5.8', self::B84];
        yield 'PHP 9.0 (open upper end)' => ['9.0.0-dev', self::B84];
        yield 'PHP 8.0 (no band)' => ['8.0.30', null];
        yield 'PHP 7.4 (no band)' => ['7.4.33', null];
        yield 'no PHP version' => ['', null];
    }

    #[DataProvider('phps')]
    public function testTheBandThatHoldsThePhpIsChosen(string $php, ?string $url): void
    {
        [$bundle, $why] = BundleBands::select(self::manifest(), 'exponential-main', $php);
        self::assertSame($url, $bundle['url'] ?? null);
        if ($url === null) {
            self::assertStringContainsString('no prebuilt bundle for PHP', $why);
            self::assertStringContainsString('PHP 8.4 and later', $why);
        } else {
            self::assertSame('', $why);
        }
    }

    public function testAManifestWithoutBandsKeepsItsOneBundleForEveryPhp(): void
    {
        $m = self::manifest();
        unset($m['bundles']);
        foreach (['8.1.0', '8.3.1', '8.4.2', '8.5.8'] as $php) {
            self::assertSame(self::B81, BundleBands::select($m, 'exponential-main', $php)[0]['url'] ?? null, $php);
        }
        self::assertSame([null, ''], BundleBands::select([], 'exponential-main', '8.4.0'));
    }

    public function testTheStepChoosesByVersionThenChannel(): void
    {
        $m = self::manifest();
        self::assertSame(self::B84, ComposerCreateProject::chooseBundle($m, 'dev-main', 'main', '8.5.1')[0]['url'] ?? null);
        self::assertSame(self::B81, ComposerCreateProject::chooseBundle($m, 'dev-main', 'main', '8.2.1')[0]['url'] ?? null);
        // a version-keyed entry wins over the channel's
        $m['artifacts']['exponential-6.0.14'] = ['url' => 'https://install.example.test/dl/exponential-6.0.14.tar.gz', 'sha256' => str_repeat('c', 64), 'version' => '6.0.14'];
        self::assertSame('https://install.example.test/dl/exponential-6.0.14.tar.gz', ComposerCreateProject::chooseBundle($m, '6.0.14', 'main', '8.5.1')[0]['url'] ?? null);
        // no band for the PHP: explained only when the bands are of the asked version
        self::assertNotSame('', ComposerCreateProject::chooseBundle($m, 'dev-main', 'main', '8.0.30')[1]);
        self::assertSame([null, ''], ComposerCreateProject::chooseBundle($m, '6.0.13', 'main', '8.0.30'));
    }

    public function testBands(): void
    {
        self::assertSame('8.1', BundleBands::lowest());
        self::assertSame(['php_min' => '8.4', 'php_max' => ''], BundleBands::band('8.4'));
        self::assertSame('PHP 8.1 to 8.3', BundleBands::label('8.1', '8.3'));
        self::assertSame('8.4', BundleBands::xy('8.4.0-dev'));
        $this->expectException(\InvalidArgumentException::class);
        BundleBands::band('8.2');
    }

    /** @return iterable<string,array{string,string,bool}> */
    public static function platformChecks(): iterable
    {
        $check = static fn (int $id): string => "<?php\n\$issues = array();\nif (!(PHP_VERSION_ID >= $id)) {\n    \$issues[] = 'x';\n}\n";
        yield '8.1 band, check 8.1' => [$check(80100), '8.1', true];
        yield '8.1 band, no check' => ['', '8.1', true];
        yield '8.1 band, check 8.2 (the bundle of PHP 8.1 must run on 8.1)' => [$check(80200), '8.1', false];
        yield '8.1 band, check 8.4 (the 8.4 set published as the 8.1 band)' => [$check(80400), '8.1', false];
        yield '8.4 band, check 8.4' => [$check(80400), '8.4', true];
        yield '8.4 band, check 8.1 (the 8.1 set published as the 8.4 band)' => [$check(80100), '8.4', false];
        yield '8.4 band, no check' => ['', '8.4', false];
        yield '8.4 band, check 8.5' => [$check(80500), '8.4', false];
    }

    #[DataProvider('platformChecks')]
    public function testTheReleaseGuardMatchesEachBundleToItsBand(string $check, string $min, bool $fits): void
    {
        [$ok, $line] = BundleBands::checkPlatform($check, $min);
        self::assertSame($fits, $ok, $line);
    }

    /** @return array<string,mixed> a signed-manifest body with bands */
    private static function fullManifest(): array
    {
        return [
            'schema' => 1, 'channel' => 'main', 'version' => '0.0.0.17', 'issued' => '2026-12-22T00:00:00Z', 'expires' => '2026-12-29T00:00:00Z',
            'launcher' => ['url' => 'https://install.example.test/dl/exp-install-0.0.0.17.phar', 'sha256' => str_repeat('d', 64), 'size' => 1, 'version' => '0.0.0.17'],
            'php' => [], 'recipes' => [],
        ] + self::manifest();
    }

    public function testTheSchemaAcceptsBandsAndRefusesABrokenOne(): void
    {
        $now = new \DateTimeImmutable('2026-12-23T00:00:00Z');
        self::assertSame('0.0.0.17', Manifest::fromJson((string) json_encode(self::fullManifest()), $now)->version());
        self::assertSame(self::manifest()['bundles'], Manifest::fromJson((string) json_encode(self::fullManifest()), $now)->toVars()['bundles']);
        $bad = self::fullManifest();
        $bad['bundles']['exponential-main'][1]['sha256'] = 'not-a-sum';
        $this->expectExceptionMessage('sha256');
        Manifest::fromJson((string) json_encode($bad), $now);
    }

    public function testAnOlderInstallerStillReadsTheNewManifest(): void
    {
        // the schema of 0.0.0.16 and earlier: the same, without "bundles" (a top-level key it does not know)
        $schema = json_decode((string) file_get_contents(Version::root() . '/schema/manifest.schema.json'), true);
        unset($schema['properties']['bundles'], $schema['$defs']['band']);
        self::assertSame([], (new SchemaValidator())->validate(self::fullManifest(), $schema));
        // and its lookup (artifacts.exponential-<channel>) lands on the lowest band
        self::assertSame(self::B81, self::fullManifest()['artifacts']['exponential-main']['url']);
    }

    public function testTheServedCheckCoversEveryBand(): void
    {
        $named = ServedFiles::named(self::fullManifest());
        self::assertArrayHasKey('dl/exponential-dev-main-aaaaaaaaaaaa.tar.gz', $named);
        self::assertArrayHasKey('dl/exponential-dev-main-php8.4-bbbbbbbbbbbb.tar.gz', $named);
    }
}
