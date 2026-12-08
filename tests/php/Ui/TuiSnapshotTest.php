<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Ui;

use Exponential\Installer\Ui\Tui\TuiState;
use Exponential\Installer\Ui\Tui\TuiView;
use PhpTui\Tui\Display\Backend\DummyBackend;
use PhpTui\Tui\DisplayBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every screen of the full-screen interface, rendered on php-tui's dummy backend at 80x24 and 120x40 (colour off,
 * so the snapshot is the text a person sees). UPDATE_SNAPSHOTS=1 rewrites tests/snapshots/.
 */
final class TuiSnapshotTest extends TestCase
{
    public static function screens(): array
    {
        $cases = [];
        foreach (['splash', 'mode', 'recipe', 'apply', 'download', 'done', 'help', 'ascii-apply', 'about', 'credits', 'quit', 'ascii-about'] as $screen) {
            foreach ([[80, 24], [120, 40]] as [$w, $h]) {
                $cases["$screen-{$w}x$h"] = [$screen, $w, $h];
            }
        }
        return $cases;
    }

    public static function state(string $screen): TuiState
    {
        $s = new TuiState();
        $s->colors = 0;
        $s->reducedMotion = true;
        $s->startedAt = 1000.0;
        $s->now = 1064.2;
        $s->facts = [['system', 'debian 12', 'ok'], ['arch', 'x86_64', 'ok'], ['php', '8.3.14', 'ok'], ['database', 'sqlite', 'ok'], ['serve', 'Velocity', 'ok']];
        $s->recipes = [
            ['name' => 'quickstart', 'title' => 'Quickstart', 'summary' => 'Install, log in, go live.'],
            ['name' => 'multisite', 'title' => 'Multisite', 'summary' => 'Several sites by host name.'],
            ['name' => 'cluster', 'title' => 'Cluster', 'summary' => 'HAProxy in front of web nodes.'],
        ];
        $s->recipeIndex = 1;
        $s->steps = [
            ['id' => 'php', 'title' => 'PHP 8.1+', 'state' => 'skip', 'seconds' => 0.0, 'detail' => ''],
            ['id' => 'code', 'title' => 'Get Exponential', 'state' => 'ok', 'seconds' => 21.4, 'detail' => ''],
            ['id' => 'install', 'title' => 'Install the site (exp:install)', 'state' => 'run', 'seconds' => 0.0, 'detail' => ''],
            ['id' => 'serve', 'title' => 'Serve the site', 'state' => 'wait', 'seconds' => 0.0, 'detail' => ''],
            ['id' => 'login', 'title' => 'Administrator login works', 'state' => 'wait', 'seconds' => 0.0, 'detail' => ''],
        ];
        $s->current = 2;
        $s->log = ['▶ install: Install the site (exp:install)', 'Creating the database exponential.db', 'Importing the package sevenx_multisite'];
        $s->activity = [1, 3, 2, 5, 8, 3, 1, 0, 4];
        $s->screen = match ($screen) {
            'ascii-apply', 'help', 'download' => 'apply',
            default => $screen,
        };
        if ($screen === 'ascii-apply') {
            $s->utf8 = false;
            $s->log = ['> install: Install the site (exp:install)', 'Creating the database exponential.db'];
        }
        if ($screen === 'download') {
            $s->download = ['label' => 'Exponential dev-main', 'done' => 211812352, 'total' => 562402469, 'seconds' => 4.0];
        }
        if ($screen === 'help') {
            $s->help = true;
        }
        if ($screen === 'quit') {
            $s->screen = 'mode';
            $s->countdownActive = false;
            $s->quitAsk = true;
        }
        if ($screen === 'ascii-about') {
            $s->utf8 = false;
            $screen = 'about';
        }
        if ($screen === 'about' || $screen === 'credits') {
            $s->screen = 'page';
            $s->pageTitle = ucfirst($screen);
            $s->pageSections = $screen === 'about'
                ? \Exponential\Installer\Ui\AboutPages::about([['name' => 'sevenx_multisite_react', 'summary' => '7x MultiSite Default Installation (React media design)', 'description' => '', 'thumbnail' => ''],
                    ['name' => 'plain_site', 'summary' => 'Plain site', 'description' => '', 'thumbnail' => '']], 'dev-main', '1.2.3')
                : \Exponential\Installer\Ui\AboutPages::credits(['installer' => ['packages' => [['name' => 'symfony/console', 'license' => 'MIT', 'description' => 'Eases the creation of beautiful and testable command line interfaces']], 'contributors' => ['7x']],
                    'kernel' => ['packages' => [['name' => 'se7enxweb/expui', 'license' => 'GPL-2.0-or-later', 'description' => 'The admin UI']], 'contributors' => ['Ada Example', 'Bo Example']]]);
            $s->pageScroll = $screen === 'credits' ? 3 : 0;
        }
        if ($screen === 'mode') {
            $s->countdown = 3.2;
        }
        if ($screen === 'done') {
            $s->ok = true;
            $s->summary = ['Site' => 'http://localhost:8087/site/', 'Admin login' => 'http://localhost:8087/admin/user/login', 'User' => 'admin', 'Password' => 'xxxxxxxxxxxxxxxxxxxxxxxx  (shown once; saved 0600)', 'Time' => '64.2 s'];
            $s->question = 'Share anonymous install results?';
        }
        return $s;
    }

    public static function render(TuiState $s, int $w, int $h): string
    {
        $backend = DummyBackend::fromDimensions($w, $h);
        $display = DisplayBuilder::default($backend)->build();
        $display->draw((new TuiView($s))->render($w, $h));
        return implode("\n", array_map('rtrim', explode("\n", $backend->toString()))) . "\n";
    }

    #[DataProvider('screens')]
    public function testScreen(string $screen, int $w, int $h): void
    {
        $text = self::render(self::state($screen), $w, $h);
        $file = dirname(__DIR__, 2) . "/snapshots/$screen-{$w}x$h.txt";
        if (getenv('UPDATE_SNAPSHOTS') === '1' || !is_file($file)) {
            file_put_contents($file, $text);
        }
        self::assertSame((string) file_get_contents($file), $text, "snapshot $screen {$w}x$h (UPDATE_SNAPSHOTS=1 to accept)");
        foreach (explode("\n", rtrim($text)) as $line) {
            self::assertLessThanOrEqual($w, mb_strwidth($line), 'no line wider than the terminal');
        }
    }

    public function testDoneScreenShowsLinksPasswordAndTheQuestion(): void
    {
        $text = self::render(self::state('done'), 120, 40);
        self::assertStringContainsString('http://localhost:8087/admin/user/login', $text);
        self::assertStringContainsString('Share anonymous install results?', $text);
        self::assertStringContainsString('[ No ]', $text, 'the answer is No until changed');
    }

    public function testADownloadShowsPercentSpeedAndEta(): void
    {
        $text = self::render(self::state('download'), 120, 40);
        self::assertStringContainsString('Exponential dev-main', $text);
        self::assertStringContainsString('38%', $text);
        self::assertStringContainsString('50.5 MB/s', $text);
        self::assertStringContainsString('ETA', $text);
    }

    public function testModeScreenOffersTheFourChoicesAndTheCountdown(): void
    {
        $text = self::render(self::state('mode'), 120, 40);
        foreach (['Quickstart', 'Custom install', 'Pick a recipe', 'Plan only', 'press any key to choose instead'] as $want) {
            self::assertStringContainsString($want, $text);
        }
    }
}
