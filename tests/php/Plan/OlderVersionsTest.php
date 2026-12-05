<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Step\Action\ComposerCreateProject;
use Exponential\Installer\Step\Action\ExponentialInstall;
use Exponential\Installer\Ui\UiFactory;
use PHPUnit\Framework\TestCase;

/** What makes Exponential 6.0.0 ... 6.0.14 install today: composer.json fix-ups and the package server. */
final class OlderVersionsTest extends TestCase
{
    private function fix(array $json, bool $noDev): array
    {
        $file = tempnam(sys_get_temp_dir(), 'cj');
        file_put_contents($file, json_encode($json));
        $changes = ComposerCreateProject::fixComposerJson($file, $noDev);
        $out = json_decode((string) file_get_contents($file), true);
        unlink($file);
        return [$changes, $out];
    }

    public function testRetiredNamesDevRequirementsAndPlugins(): void
    {
        // the shape of 6.0.0's composer.json
        [$changes, $json] = $this->fix(['require' => ['php' => '^7.4 || ^8.1', 'se7enxweb/ezmultiupload-ls' => '~5.3', 'se7enxweb/ezgmaplocation-ls-extension' => '~6.0'],
            'require-dev' => ['phpunit/phpunit' => '10.0.0']], true);
        self::assertSame('~5.3', $json['require']['se7enxweb/ezmultiupload']);
        self::assertSame('~6.0', $json['require']['se7enxweb/ezgmaplocation']);
        self::assertArrayNotHasKey('se7enxweb/ezmultiupload-ls', $json['require']);
        self::assertArrayNotHasKey('require-dev', $json);
        self::assertTrue($json['config']['allow-plugins']['se7enxweb/ezpublish-legacy-installer']);
        self::assertCount(7, $changes);
        // development tools stay when asked for
        [, $json] = $this->fix(['require' => [], 'require-dev' => ['phpunit/phpunit' => '^10']], false);
        self::assertArrayHasKey('require-dev', $json);
        // an up to date composer.json is left alone
        [$changes] = $this->fix(['require' => ['php' => '^8.1'], 'config' => ['allow-plugins' => array_fill_keys(ComposerCreateProject::ALLOWED_PLUGINS, true)]], true);
        self::assertSame([], $changes);
    }

    public function testRetiredPackageServerIsReplacedKeepingTheVersionFolder(): void
    {
        self::assertSame('https://exponential.packages.exponential.earth/exponential/6.0/6.0.4', // 6.0.0-6.0.3 lack ezwt_extension
            ExponentialInstall::packageIndexOverride("[RepositorySettings]\nRemotePackagesIndexURL=https://packages.ezpublishlegacy.se7enx.com/ezpublish/6.0/6.0.0\n"));
        self::assertSame('https://exponential.packages.exponential.earth/exponential/6.0/6.0.7',
            ExponentialInstall::packageIndexOverride("RemotePackagesIndexURL=https://ezpublish.packages.ezpublish.one/ezpublish/6.0/6.0.7\n"));
        self::assertNull(ExponentialInstall::packageIndexOverride("RemotePackagesIndexURL=https://exponential.packages.exponential.earth/exponential/6.0/6.0.10\n"));
        self::assertNull(ExponentialInstall::packageIndexOverride(''));
    }

    public function testDoneScreenNeverWaitsForNobody(): void
    {
        self::assertSame(0.0, UiFactory::doneWait([], true, true), '--yes');
        self::assertSame(0.0, UiFactory::doneWait([], false, false), 'no terminal on stdin');
        self::assertSame(0.0, UiFactory::doneWait(['CI' => 'true'], false, true));
        self::assertSame(20.0, UiFactory::doneWait([], false, true));
        self::assertSame(5.0, UiFactory::doneWait(['EXP_INSTALL_DONE_WAIT' => '5'], false, true));
        self::assertSame(120.0, UiFactory::doneWait(['EXP_INSTALL_DONE_WAIT' => '9999'], false, true));
    }

    public function testTheRootPackageGetsTheVersionThatWasAskedFor(): void
    {
        $json = json_encode(['extra' => ['branch-alias' => ['dev-main' => '6.0.x-dev']]]);
        self::assertSame('6.0.x-dev', ComposerCreateProject::rootVersion($json, 'dev-main'));
        self::assertSame('6.0.13', ComposerCreateProject::rootVersion($json, 'v6.0.13'));
        self::assertSame('dev-feature', ComposerCreateProject::rootVersion($json, 'dev-feature'));
        self::assertSame('', ComposerCreateProject::rootVersion($json, ''));
    }

    public function testTheKernelVersionIsReadFromItsOwnFile(): void
    {
        $dir = sys_get_temp_dir() . '/expi-kv-' . bin2hex(random_bytes(3));
        mkdir("$dir/lib", 0755, true);
        file_put_contents("$dir/lib/version.php", "<?php class eZPublishSDK {\n    const VERSION_MAJOR = 6;\n    const VERSION_MINOR = 0;\n    const VERSION_RELEASE = 0;\n}\n");
        self::assertSame('6.0.0', ExponentialInstall::kernelVersion($dir));
        unlink("$dir/lib/version.php");
        rmdir("$dir/lib");
        rmdir($dir);
        self::assertSame('', ExponentialInstall::kernelVersion($dir));
    }
}
