<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Server;

use PHPUnit\Framework\TestCase;

/**
 * The install and upgrade runs of every install path (POST /api/v1/telemetry, schema 2) on SQLite, DB-less: the
 * validator follows the published schema, a run reported twice counts once and in one channel, our own automation
 * has its own line, upgrades are never installations, the installer's own outcomes land in the same store, old rows
 * fold into totals, and the published copy of the schema is the repository's.
 */
final class RunsTest extends TestCase
{
    private \expInstallerPdoDb $db;
    /** @var array<string,array> */
    private array $kv = [];

    public static function setUpBeforeClass(): void
    {
        $dir = dirname(__DIR__, 2) . '/server/expinstaller/classes';
        foreach (['expinstallerdb', 'expinstallerreport', 'expinstallerruns', 'expinstallerrunstore'] as $f) {
            require_once "$dir/$f.php";
        }
    }

    protected function setUp(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/server/expinstaller/sql/sqlite/schema.sql'));
        $this->db = new \expInstallerPdoDb($pdo);
        $this->kv = [];
    }

    private function store(array $settings = []): \expInstallerRunStore
    {
        return new \expInstallerRunStore($this->db, 'sqlite', $settings + ['RebuildSeconds' => 0], function (string $name, ?array $value) {
            if ($value !== null) {
                $this->kv[$name] = $value;
            }
            return $this->kv[$name] ?? null;
        });
    }

    private function report(array $over = []): array
    {
        return $over + ['kind' => 'run', 'schema' => 2, 'run_id' => str_repeat('a', 32), 'channel' => 'wizard', 'exponential' => '6.0.15',
                        'php' => '8.5', 'db' => 'mysqli', 'reinstall' => false, 'via' => 'server', 'events' => ['start', 'view.Welcome']];
    }

    private function valid(array $p): array
    {
        $error = null;
        $r = \expInstallerRuns::validate($p, $error);
        self::assertNotNull($r, (string) $error);
        return $r;
    }

    public function testValidatorFollowsTheSchema(): void
    {
        $r = $this->valid($this->report());
        self::assertSame('wizard', $r['channel']);
        self::assertSame('new', $r['kind']);
        $bad = [
            'extra key' => $this->report(['ip' => '203.0.113.7']),
            'schema 1' => $this->report(['schema' => 1]),
            'run id' => $this->report(['run_id' => 'xyz']),
            'channel' => $this->report(['channel' => 'ftp']),
            'internal not bool' => $this->report(['internal' => 1]),
            'step' => $this->report(['events' => ['view.Hack']]),
            'upgrade without from' => $this->report(['type' => 'upgrade', 'events' => ['start']]),
            'from without upgrade' => $this->report(['upgrade_from' => '6.0.14']),
            'steps in an upgrade' => $this->report(['type' => 'upgrade', 'upgrade_from' => '6.0.14', 'events' => ['view.Welcome']]),
            'too many events' => $this->report(['events' => array_fill(0, 25, 'start')]),
            'version' => $this->report(['exponential' => '6.0.15<script>']),
        ];
        foreach ($bad as $name => $p) {
            self::assertNull(\expInstallerRuns::validate($p), $name);
        }
    }

    public function testEveryChannelCountsOnceAndInternalHasItsOwnLine(): void
    {
        $s = $this->store();
        $now = gmmktime(12, 0, 0, 12, 13, 2026);
        // the wizard: server and browser of the same pages
        foreach (['server', 'browser'] as $via) {
            $s->record($this->valid($this->report(['via' => $via, 'events' => ['start', 'view.Welcome']])), $now);
            $s->record($this->valid($this->report(['via' => $via, 'events' => ['view.Final', 'result.success']])), $now);
        }
        // the kickstarter: its start and its result
        $cli = ['run_id' => str_repeat('b', 32), 'channel' => 'cli'];
        $s->record($this->valid($this->report($cli + ['events' => ['start']])), $now);
        $s->record($this->valid($this->report($cli + ['events' => ['auto.Welcome', 'auto.CreateSites', 'auto.Final', 'result.success']])), $now);
        // a requirements check in the wizard, our own CI install
        $s->record($this->valid($this->report(['run_id' => str_repeat('c', 32), 'events' => ['start', 'view.Welcome', 'view.SystemCheck']])), $now);
        $s->record($this->valid($this->report(['run_id' => str_repeat('d', 32), 'channel' => 'cli', 'internal' => true, 'events' => ['auto.Final', 'result.success']])), $now);
        // a kickstarter run that only reported its start: left, not a requirements check
        $s->record($this->valid($this->report(['run_id' => str_repeat('9', 32), 'channel' => 'cli', 'events' => ['start']])), $now);
        $view = $s->rebuild($now);
        self::assertSame(2, $view['totals']['installs']);
        self::assertSame(4, $view['totals']['runs']);
        self::assertSame(1, $view['totals']['incomplete']);
        self::assertSame(1, $view['totals']['check']);
        self::assertSame(1, $view['internal']['installs']);
        $by = array_column($view['channels'], null, 'channel');
        self::assertSame(['wizard', 'kickstart', 'cli', 'installer', 'basic', 'xne', 'cjw'], array_keys($by));
        self::assertSame(1, $by['wizard']['installs']);
        self::assertSame(1, $by['cli']['installs']);
        self::assertSame(1, $view['totals']['confirmed_both']);
        $row = $this->db->rows("SELECT viewed, auto, events FROM expinstaller_run WHERE run_id = :id", [':id' => str_repeat('b', 32)])[0];
        self::assertSame(0, (int) $row['viewed'], 'the kickstarter shows no page');
        self::assertGreaterThan(0, (int) $row['auto']);
        self::assertSame(2, (int) $row['events']);
    }

    public function testUpgradesAreNeverInstallsAndFoldIntoMonths(): void
    {
        $s = $this->store(['KeepRunDays' => 30]);
        $now = gmmktime(12, 0, 0, 12, 13, 2026);
        $up = ['run_id' => str_repeat('e', 32), 'type' => 'upgrade', 'channel' => 'xne', 'upgrade_from' => '6.0.14'];
        $s->record($this->valid($this->report($up + ['exponential' => '6.0.14', 'events' => ['start']])), $now);
        $s->record($this->valid($this->report($up + ['exponential' => '6.0.15', 'events' => ['result.success']])), $now);
        $view = $s->rebuild($now);
        self::assertSame(0, $view['totals']['runs']);
        self::assertSame(1, $view['upgrades']['total_ok']);
        self::assertSame(['6.0.14', '6.0.15'], [$view['upgrades']['rows'][0]['from'], $view['upgrades']['rows'][0]['to']]);
        $this->db->run("UPDATE expinstaller_upgrade SET day = '2026-01-05'");
        self::assertSame(1, $s->compact($now));
        self::assertSame([['month' => '2026-01', 'ok' => 1]], array_map(fn ($r) => ['month' => $r['month'], 'ok' => (int) $r['ok']],
            $this->db->rows('SELECT month, ok FROM expinstaller_upgrade_month')));
        self::assertSame(1, $s->rebuild($now)['upgrades']['total_ok'], 'a folded month still counts');
    }

    public function testTheInstallersOutcomeIsARunOfTheChannelInstaller(): void
    {
        $outcome = \expInstallerReport::parse((string) json_encode(['kind' => 'outcome', 'schema' => 1, 'install_id' => str_repeat('f', 32), 'recipe' => 'dev',
            'ok' => true, 'installer' => '0.0.0.12', 'exponential' => '6.0.15', 'os' => 'linux', 'arch' => 'x86_64', 'php' => '8.4.3', 'db' => 'sqlite', 'steps' => []]));
        self::assertNotNull($outcome);
        $run = \expInstallerRuns::fromOutcome($outcome);
        self::assertSame('installer', $run['channel']);
        self::assertSame('8.4', $run['php']);
        $s = $this->store();
        $now = gmmktime(12, 0, 0, 12, 13, 2026);
        // the installer's own start under the same id (schema 2), then its outcome: one run
        $s->record($this->valid($this->report(['run_id' => str_repeat('f', 32), 'channel' => 'installer', 'events' => ['start']])), $now);
        $s->record($run, $now);
        $view = $s->rebuild($now);
        self::assertSame(1, $view['totals']['installs']);
        self::assertSame(1, array_column($view['channels'], null, 'channel')['installer']['installs']);
    }

    public function testThePublishedSchemaIsTheRepositorys(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertFileEquals("$root/schema/telemetry.schema.json", "$root/server/expinstaller/doc/schema/telemetry.schema.json");
        $schema = json_decode((string) file_get_contents("$root/schema/telemetry.schema.json"), true);
        $run = $schema['oneOf'][2]['properties'];
        self::assertSame(array_keys(\expInstallerRuns::CHANNELS), $run['channel']['enum']);
        self::assertSame(\expInstallerRuns::DATABASES, $run['db']['enum']);
        self::assertSame(\expInstallerRuns::MAX_EVENTS, $run['events']['maxItems']);
    }
}
