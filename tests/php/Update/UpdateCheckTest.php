<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Update;

use Exponential\Installer\Console\Application;
use Exponential\Installer\Console\Command\SelfUpdateCommand;
use Exponential\Installer\Kernel;
use Exponential\Installer\Sign\Minisign;
use Exponential\Installer\Support\Http;
use Exponential\Installer\Tests\FakeHttp;
use Exponential\Installer\Update\Changelog;
use Exponential\Installer\Update\UpdateCheck;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * The update notice: a newer launcher in the verified manifest gives one line, the same or an older one none; one
 * check a day at most; silent offline and on a bad signature; the opt-outs; self-update's highlights.
 */
final class UpdateCheckTest extends TestCase
{
    private const URL = 'https://manifest.test/api/v1/manifest';

    private string $dir;
    /** @var array{public:string,secret:string,id:string} */
    private static array $key;
    private int $now = 1_800_000_000;

    public static function setUpBeforeClass(): void
    {
        self::$key = Minisign::generate('test key');
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/exp-update-check-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        file_put_contents($this->dir . '/minisign.pub', self::$key['public']);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    /** @return array<string,array{status:int,body:string}> */
    private function routes(string $version, ?string $secret = null, array $extra = []): array
    {
        $m = [
            'schema' => 1, 'channel' => 'stable', 'version' => $version, 'issued' => gmdate('Y-m-d\TH:i:s\Z'), 'expires' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 7),
            'launcher' => ['url' => "https://manifest.test/dl/exp-install-$version.phar", 'sha256' => str_repeat('a', 64), 'size' => 1, 'version' => $version],
            'php' => [], 'recipes' => [],
        ] + $extra;
        $json = json_encode($m, JSON_UNESCAPED_SLASHES) . "\n";
        $sig = Minisign::sign($json, $secret ?? self::$key['secret'], "channel=stable version=$version");
        return [
            self::URL . '?channel=stable' => ['status' => 200, 'body' => $json],
            'https://manifest.test/api/v1/manifest.minisig?channel=stable' => ['status' => 200, 'body' => $sig],
        ];
    }

    private function kernel(Http $http, array $env = []): Kernel
    {
        $k = new Kernel($env + ['HOME' => $this->dir, 'XDG_CONFIG_HOME' => $this->dir . '/config', 'EXP_INSTALL_MANIFEST_URL' => self::URL, 'EXP_INSTALL_PUBLIC_KEY_FILE' => $this->dir . '/minisign.pub', 'EXP_INSTALL_TELEMETRY' => '0']);
        $k->updateHttp = $http;
        $k->clock = fn () => $this->now;
        return $k;
    }

    public function testANewerVersionGivesOneLine(): void
    {
        $http = new FakeHttp($this->routes('0.0.0.10'));
        $line = $this->kernel($http)->updateCheck('stable', '0.0.0.9')->run();
        self::assertSame('exp-install 0.0.0.10 is available (this is 0.0.0.9): run exp-install self-update', $line);
        $state = json_decode((string) file_get_contents($this->dir . '/config/exp-install/update-check.json'), true);
        self::assertSame(['checked' => $this->now, 'channel' => 'stable', 'latest' => '0.0.0.10', 'ok' => true], array_intersect_key($state, array_flip(['checked', 'channel', 'latest', 'ok'])));
    }

    public function testTheSameOrAnOlderVersionGivesNothing(): void
    {
        self::assertNull($this->kernel(new FakeHttp($this->routes('0.0.0.9')))->updateCheck('stable', '0.0.0.9')->run());
        $this->now += UpdateCheck::INTERVAL;
        self::assertNull($this->kernel(new FakeHttp($this->routes('0.0.0.8')))->updateCheck('stable', '0.0.0.9')->run());
        self::assertNull(UpdateCheck::notice('0.0.1', '0.0.1.0'));
        self::assertNotNull(UpdateCheck::notice('0.0.1.1', '0.0.1'));
    }

    public function testOneCheckADay(): void
    {
        $http = new FakeHttp($this->routes('1.0.0'));
        $k = $this->kernel($http);
        self::assertNotNull($k->updateCheck('stable', '0.0.0.9')->run());
        self::assertCount(2, $http->requests, 'the manifest and its signature');
        $this->now += UpdateCheck::INTERVAL - 1;
        self::assertNull($this->kernel($http)->updateCheck('stable', '0.0.0.9')->run(), 'within 24 hours: no check, no notice');
        self::assertCount(2, $http->requests);
        $this->now += 1;
        self::assertNotNull($this->kernel($http)->updateCheck('stable', '0.0.0.9')->run(), '24 hours later: checked again');
        self::assertCount(4, $http->requests);
        // a clock set back, or the state of another channel, is not fresh
        $this->now -= 3600;
        self::assertNotNull($this->kernel($http)->updateCheck('stable', '0.0.0.9')->run());
        $this->now += 10;
        $beta = new FakeHttp();
        self::assertNull($this->kernel($beta)->updateCheck('beta', '0.0.0.9')->run());
        self::assertNotSame([], $beta->requests, 'the stable state does not count for beta');
    }

    public function testOfflineIsSilentAndAskedOnceADay(): void
    {
        $down = new class () extends Http {
            /** @var list<array{0:string,1:string,2:?string}> */
            public array $requests = [];

            public function __construct()
            {
                parent::__construct('exp-install/test');
            }

            public function request(string $method, string $url, ?string $body = null, array $headers = [], array $options = []): array
            {
                $this->requests[] = [$method, $url, $body];
                throw new \RuntimeException("HTTP $method $url failed: no answer");
            }
        };
        self::assertNull($this->kernel($down)->updateCheck('stable', '0.0.0.9')->run());
        self::assertCount(1, $down->requests);
        self::assertNull($this->kernel($down)->updateCheck('stable', '0.0.0.9')->run());
        self::assertCount(1, $down->requests, 'a failed check counts as the check of the day');
        // a 404 or 500 is silent as well
        $this->now += UpdateCheck::INTERVAL;
        self::assertNull($this->kernel(new FakeHttp())->updateCheck('stable', '0.0.0.9')->run());
    }

    public function testABadSignatureIsIgnored(): void
    {
        $other = Minisign::generate('not the release key');
        $http = new FakeHttp($this->routes('9.9.9', $other['secret']));
        self::assertNull($this->kernel($http)->updateCheck('stable', '0.0.0.9')->run());
        self::assertCount(2, $http->requests);
        // a manifest changed after signing as well
        $this->now += UpdateCheck::INTERVAL;
        $routes = $this->routes('9.9.9');
        $routes[self::URL . '?channel=stable']['body'] = str_replace('9.9.9', '9.9.10', $routes[self::URL . '?channel=stable']['body']);
        self::assertNull($this->kernel(new FakeHttp($routes))->updateCheck('stable', '0.0.0.9')->run());
        $state = json_decode((string) file_get_contents($this->dir . '/config/exp-install/update-check.json'), true);
        self::assertFalse($state['ok']);
        self::assertNull($state['latest']);
    }

    public function testNoStateNoCheck(): void
    {
        file_put_contents($this->dir . '/config', 'a file where the folder should be');
        $http = new FakeHttp($this->routes('9.9.9'));
        self::assertNull($this->kernel($http)->updateCheck('stable', '0.0.0.9')->run());
        self::assertSame([], $http->requests, 'without a place for the state nothing is asked (it would be asked on every run)');
    }

    public function testOptOuts(): void
    {
        self::assertNull(UpdateCheck::skipReason([], 'install', false, false, '0.0.0.9'));
        self::assertNull(UpdateCheck::skipReason(['CI' => 'false', 'EXP_INSTALL_NO_UPDATE_CHECK' => '0'], 'install', false, false, '0.0.0.9'));
        self::assertSame('--no-update-check', UpdateCheck::skipReason([], 'install', true, false, '0.0.0.9'));
        self::assertSame('EXP_INSTALL_NO_UPDATE_CHECK', UpdateCheck::skipReason(['EXP_INSTALL_NO_UPDATE_CHECK' => '1'], 'install', false, false, '0.0.0.9'));
        self::assertSame('CI', UpdateCheck::skipReason(['CI' => 'true'], 'install', false, false, '0.0.0.9'));
        self::assertSame('CI', UpdateCheck::skipReason(['CI' => '1'], 'plan', false, false, '0.0.0.9'));
        self::assertSame('EXP_INSTALL_OFFLINE', UpdateCheck::skipReason(['EXP_INSTALL_OFFLINE' => '1'], 'install', false, false, '0.0.0.9'));
        self::assertSame('--json', UpdateCheck::skipReason([], 'install', false, true, '0.0.0.9'));
        self::assertSame('self-update', UpdateCheck::skipReason([], 'self-update', false, false, '0.0.0.9'));
        self::assertSame('self-version', UpdateCheck::skipReason([], 'self-version', false, false, '0.0.0.9'));
        self::assertSame('not a release', UpdateCheck::skipReason([], 'install', false, false, 'dev'));
    }

    public function testTheNoticeComesAfterTheOutputOnStderrOnceADay(): void
    {
        $http = new FakeHttp($this->routes('99.0.0'));
        $run = function (array $args, array $env = []) use ($http): ApplicationTester {
            $app = new Application($this->kernel($http, $env));
            $app->setAutoExit(false);
            $t = new ApplicationTester($app);
            $t->run($args, ['capture_stderr_separately' => true]);
            return $t;
        };
        foreach ([[['command' => 'channel', '--no-update-check' => true], []], [['command' => 'channel', '--json' => true], []], [['command' => 'channel'], ['CI' => 'true']], [['command' => 'channel'], ['EXP_INSTALL_NO_UPDATE_CHECK' => '1']], [['command' => 'self-version'], []]] as [$args, $env]) {
            $t = $run($args, $env);
            self::assertSame(0, $t->getStatusCode());
            self::assertSame('', $t->getErrorOutput(), json_encode($args + $env) . ' asks nothing');
        }
        self::assertSame([], $http->requests);
        $t = $run(['command' => 'channel']);
        self::assertSame(0, $t->getStatusCode());
        self::assertSame("stable\n", $t->getDisplay(), 'stdout is the command\'s own output');
        self::assertSame(1, substr_count($t->getErrorOutput(), 'exp-install 99.0.0 is available'));
        self::assertStringEndsWith(": run exp-install self-update\n", $t->getErrorOutput());
        self::assertSame('', $run(['command' => 'channel'])->getErrorOutput(), 'the second run of the day says nothing');
    }

    public function testSelfUpdateHighlights(): void
    {
        $h = ['0.0.0.12' => ['Added: twelve'], '0.0.0.10' => ['Added: ten', 'Updated: ten'], '0.0.0.9' => ['Added: nine'], '0.0.0.11' => [], 'nonsense' => ['x']];
        self::assertSame(['0.0.0.10' => ['Added: ten', 'Updated: ten'], '0.0.0.12' => ['Added: twelve']], UpdateCheck::highlights($h, '0.0.0.9', '0.0.0.12'));
        $lines = SelfUpdateCommand::whatsNew($h, '0.0.0.9', '0.0.0.10');
        self::assertSame(['', 'What is new in 0.0.0.10:', '  - Added: ten', '  - Updated: ten', '', 'Release notes: https://github.com/se7enxweb/exponential-installer/releases/tag/v0.0.0.10'], $lines);
        self::assertSame(['Release notes: https://github.com/se7enxweb/exponential-installer/releases/tag/v0.0.0.10'], SelfUpdateCommand::whatsNew(null, '0.0.0.9', '0.0.0.10'));
    }

    public function testSelfUpdateRecordsTheCheck(): void
    {
        $http = new FakeHttp($this->routes('0.0.0.10'));
        $this->kernel($http)->updateCheck('stable', '0.0.0.9')->record('0.0.0.10');
        self::assertNull($this->kernel($http)->updateCheck('stable', '0.0.0.9')->run());
        self::assertSame([], $http->requests);
    }

    public function testChangelogHighlightsForTheManifest(): void
    {
        $md = "# Changelog\n\n## Unreleased\n\nAdded: not yet.\n\n## 0.0.0.7\n\nAdded: The update notice: once a day the signed\nmanifest is asked. More text here.\nUpdated: `self-update` shows this.\n\n## 0.0.0.6\n\nRemoved: an old thing\n\n## 0.0.0.5\n\nAdded: five.\n";
        $h = Changelog::highlights($md, 2);
        self::assertSame(['0.0.0.7' => ['Added: The update notice: once a day the signed manifest is asked', 'Updated: self-update shows this'], '0.0.0.6' => ['Removed: an old thing']], $h);
        self::assertSame(1, count(Changelog::highlights($md, 10, 1)['0.0.0.7']));
        // the window ends at the given version: the versions after it neither show nor take a place
        self::assertSame(['0.0.0.6', '0.0.0.5'], array_keys(Changelog::highlights($md, 2, upTo: '0.0.0.6')));
        self::assertSame(20, strlen(Changelog::sentence('Added: ' . str_repeat('x', 100), 20)));
    }

    public function testTheReleaseManifestCarriesHighlightsAndStillVerifies(): void
    {
        $root = dirname(__DIR__, 3);
        file_put_contents($this->dir . '/minisign.key', self::$key['secret']);
        exec(sprintf('%s %s manifest --out=%s --channel=stable --base=https://manifest.test --key=%s --phar=%s --version=0.0.0.5 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg("$root/bin/release"),
            escapeshellarg($this->dir . '/m'), escapeshellarg($this->dir . '/minisign.key'), escapeshellarg("$root/bin/exp-install")), $out, $rc);
        self::assertSame(0, $rc, implode("\n", $out));
        $json = (string) file_get_contents($this->dir . '/m/manifest-stable.json');
        $m = \Exponential\Installer\Manifest\Manifest::fromJson($json);
        self::assertArrayHasKey('0.0.0.5', $m->data['highlights']);
        foreach (array_keys($m->data['highlights']) as $v) {
            self::assertTrue(version_compare((string) $v, '0.0.0.5', '<='), "no highlights of a later version ($v)");
        }
        Minisign::verify($json, (string) file_get_contents($this->dir . '/m/manifest-stable.json.minisig'), self::$key['public']);
    }
}
