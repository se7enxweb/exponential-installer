<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Console\Command\ServiceCommand;
use Exponential\Installer\Host\Facts;
use Exponential\Installer\Plan\Plan;
use Exponential\Installer\Run\Report;
use Exponential\Installer\Run\RunResult;
use Exponential\Installer\Run\Uninstaller;
use PHPUnit\Framework\TestCase;

/** The results report, the service commands it drives, and the uninstall plan made from the journals. */
final class ReportUninstallTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expi-rep-' . bin2hex(random_bytes(3));
        mkdir($this->dir . '/site/var/storage/sqlite3', 0755, true);
        touch($this->dir . '/site/var/storage/sqlite3/exponential.db');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function report(string $engine = 'qbix'): Report
    {
        $site = $this->dir . '/site';
        $result = new RunResult('20261205-000000-abcd', true, [], [
            'code' => ['path' => $site],
            'install' => ['url' => 'http://localhost:8087', 'site_url' => 'http://localhost:8087/site/', 'admin_url' => 'http://localhost:8087/admin/user/login', 'admin_user' => 'admin', 'password_file' => "$site/var/log/initial-admin-password", 'admin_password' => 'SECRET-never-in-report'],
            'serve' => ['engine' => $engine],
            'cron' => ['unit' => 'exp-cron-1234abcd'],
        ], null, null, null, false, 42.0);
        $plan = new Plan('quickstart', [], ['path' => $site, 'database' => 'sqlite', 'version' => '6.0.14', 'package' => 'sevenx_multisite', 'url' => 'http://localhost:8087']);
        return Report::build($result, $plan, Facts::fromArray(['php_binary' => '/usr/bin/php8.3', 'php_version' => '8.3.6', 'php_static' => false]), '/var/log/exp-install/runs/x.jsonl');
    }

    public function testTheReportTeachesWhatIsWhereAndNeverHoldsThePassword(): void
    {
        $r = $this->report();
        $text = implode("\n", $r->lines());
        foreach (['What was installed', '6.0.14, site package sevenx_multisite', 'PHP              8.3.6 /usr/bin/php8.3', 'SQLite, ' . $this->dir . '/site/var/storage/sqlite3/exponential.db',
                  'http://localhost:8087/admin/user/login', 'initial-admin-password (0600', 'exp:velocity start --engine=qbix', 'systemctl stop exp-cron-1234abcd.timer',
                  'journalctl -u exp-cron-1234abcd.service', 'Next steps'] as $needle) {
            self::assertStringContainsString($needle, $text);
        }
        $file = $r->save();
        self::assertNotNull($file);
        self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        self::assertStringNotContainsString('SECRET-never-in-report', (string) file_get_contents($file));
        self::assertStringNotContainsString('SECRET-never-in-report', (string) file_get_contents(dirname($file) . '/report.txt'));
        self::assertEquals($r->data, Report::load($this->dir . '/site')->data);
    }

    public function testServiceCommandsComeFromTheReport(): void
    {
        $r = $this->report('php');
        $stop = ServiceCommand::commands($r, 'stop', 'all');
        self::assertSame(['web', 'cron'], array_column($stop, 'service'));
        self::assertStringContainsString("pkill -f -- '-S 127.0.0.1:8087 index[.]php'", $stop[0]['command']);
        self::assertSame([['service' => 'cron', 'command' => 'systemctl restart exp-cron-1234abcd.timer']], ServiceCommand::commands($r, 'reload', 'cron'), 'reload falls back to restart');
    }

    public function testUninstallRemovesOnlyWhatWasCreatedInReverseOrderFolderLast(): void
    {
        $site = $this->dir . '/site';
        $r = $this->report();
        $r->save();
        $events = [
            ['event' => 'created', 'kind' => 'dir', 'path' => $site],
            ['event' => 'created', 'kind' => 'crontab', 'match' => $site],
            ['event' => 'created', 'kind' => 'mysql.database', 'name' => 'exponential', 'host' => 'localhost'],
            ['event' => 'created', 'kind' => 'systemd.unit', 'unit' => 'exp-cron-1234abcd.timer', 'files' => ['/etc/systemd/system/exp-cron-1234abcd.timer']],
        ];
        $kinds = array_column(Uninstaller::plan($site, $r->data, $events), 'kind');
        self::assertSame(['stop', 'stop', 'processes', 'systemd', 'drop-db', 'crontab', 'dir'], $kinds);
        $kept = array_column(Uninstaller::plan($site, $r->data, $events, ['keep_db' => true, 'keep_data' => true, 'stamp' => 'T']), 'kind');
        self::assertSame(['stop', 'stop', 'processes', 'archive', 'systemd', 'crontab', 'dir'], $kept);
        $plan = Uninstaller::plan($site, $r->data, $events, ['keep_data' => true, 'stamp' => 'T']);
        self::assertSame($this->dir . '/site-data-T.tar.gz', $plan[3]['data']['archive']);
    }

    public function testAnAdoptedInstallIsReleasedNotRemoved(): void
    {
        $site = $this->dir . '/site';
        $r = $this->report();
        $items = Uninstaller::plan($site, $r->data, []);
        self::assertSame(['stop', 'stop', 'release'], array_column($items, 'kind'));
    }

    public function testFoldersWithoutTheMarkerOrSystemFoldersAreNeverRemoved(): void
    {
        self::assertFalse(Uninstaller::removable($this->dir . '/site'), 'no marker yet');
        $this->report()->save();
        self::assertTrue(Uninstaller::removable($this->dir . '/site'));
        self::assertFalse(Uninstaller::removable('/'));
        self::assertFalse(Uninstaller::removable('/tmp'));
        self::assertFalse(Uninstaller::removable($this->dir . '/missing'));
    }

    public function testJournalsOfTheInstallAreFoundByTheirPlanPath(): void
    {
        $site = $this->dir . '/site';
        mkdir($this->dir . '/runs');
        $line = fn (array $e) => json_encode($e) . "\n";
        file_put_contents($this->dir . '/runs/a.jsonl', $line(['event' => 'plan', 'parameters' => ['path' => './site'], 'cwd' => $this->dir]) . $line(['event' => 'created', 'kind' => 'dir', 'path' => './site']));
        file_put_contents($this->dir . '/runs/b.jsonl', $line(['event' => 'plan', 'parameters' => ['path' => '/elsewhere'], 'cwd' => '/']) . $line(['event' => 'created', 'kind' => 'dir', 'path' => '/elsewhere']));
        file_put_contents($this->dir . '/runs/c.jsonl', $line(['event' => 'plan', 'parameters' => ['path' => $site], 'dry_run' => true]) . $line(['event' => 'created', 'kind' => 'dir', 'path' => $site]));
        $events = Uninstaller::events($site, $this->dir . '/runs');
        self::assertCount(1, $events, 'only the real run that installed into this folder');
        self::assertSame($this->dir . '/./site', $events[0]['path']);
    }

    public function testWindowsDrivePathsAreAbsoluteAndCompareAsOne(): void
    {
        foreach (['C:\\exp\\exponential', 'C:/exp/exponential', 'c:\\exp', '\\exp', '/srv/x'] as $abs) {
            self::assertTrue(Uninstaller::isAbsolute($abs), $abs);
        }
        foreach (['exp', './site', '', 'C:exp'] as $rel) {
            self::assertFalse(Uninstaller::isAbsolute($rel), $rel);
        }
        self::assertSame(Uninstaller::canon('C:\\exp\\exponential'), Uninstaller::canon('c:/exp/exponential/'));
        self::assertSame('C:/exp/exponential', Uninstaller::canon('C:\\exp\\exponential'));
    }

    public function testAWindowsJournalIsNeverJoinedToItsCwd(): void
    {
        // a run on Windows journals C:\exp\exponential: joined to its cwd it would never match the install again
        mkdir($this->dir . '/runs');
        $line = fn (array $e) => json_encode($e) . "\n";
        file_put_contents($this->dir . '/runs/a.jsonl', $line(['event' => 'plan', 'parameters' => ['path' => 'C:\\exp\\exponential'], 'cwd' => 'D:\\a\\work'])
            . $line(['event' => 'created', 'kind' => 'dir', 'path' => 'C:/exp/exponential'])
            . $line(['event' => 'created', 'kind' => 'commands', 'what' => 'the scheduled task', 'undo' => [['schtasks.exe', '/delete', '/tn', '\\Exponential\\exp-cron-1', '/f']]]));
        $events = Uninstaller::events('C:/exp/exponential', $this->dir . '/runs');
        self::assertCount(2, $events);
        self::assertSame('C:/exp/exponential', $events[0]['path']);
    }

    public function testAWindowsScheduledTaskIsControlledWithSchtasks(): void
    {
        $site = $this->dir . '/site';
        $result = new RunResult('20261205-000000-abcd', true, [], [
            'code' => ['path' => $site],
            'install' => ['url' => 'http://localhost:8087'],
            'serve' => ['engine' => 'iis'],
            'cron' => ['task' => '\\Exponential\\exp-cron-1234abcd'],
        ], null, null, null, false, 1.0);
        $plan = new Plan('quickstart', [], ['path' => $site, 'database' => 'sqlite', 'url' => 'http://localhost:8087']);
        $r = Report::build($result, $plan, Facts::fromArray(['php_binary' => 'php.exe', 'php_version' => '8.5.13', 'php_static' => false]), 'x.jsonl');
        $cron = array_values(array_filter($r->data['services'], fn ($s) => $s['name'] === 'cron'))[0];
        self::assertSame('scheduled-task', $cron['kind']);
        self::assertStringStartsWith('schtasks.exe /query /tn', $cron['commands']['status']);
        self::assertStringNotContainsString('crontab', json_encode($cron) ?: '');
    }

    public function testKeepDataOnWindowsIsAZipWrittenByPhp(): void
    {
        $site = $this->dir . '/site';
        $this->report('iis')->save();
        file_put_contents("$site/var/storage/sqlite3/exponential.db", 'db');
        mkdir("$site/var/storage/original/image", 0755, true);
        file_put_contents("$site/var/storage/original/image/a.png", 'png');
        $items = Uninstaller::plan($site, $this->report('iis')->data, [], ['keep_data' => true, 'stamp' => 'T', 'windows' => true]);
        $archive = array_values(array_filter($items, fn ($i) => $i['kind'] === 'archive'))[0];
        self::assertStringEndsWith('-data-T.zip', $archive['data']['archive']);
        self::assertStringNotContainsString('tar ', $archive['native']);
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('no zip extension here');
        }
        self::assertSame('', (new Uninstaller(new \Exponential\Installer\Support\SymfonyProcessRunner()))->apply($archive));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archive['data']['archive']));
        self::assertSame('db', $zip->getFromName('var/storage/sqlite3/exponential.db'));
        self::assertSame('png', $zip->getFromName('var/storage/original/image/a.png'));
        $zip->close();
        unlink($archive['data']['archive']);
    }

    public function testPathsVelocityCreatedAreRemovedOnlyUnderItsRoots(): void
    {
        $r = $this->report();
        $ev = ['event' => 'created', 'kind' => 'paths', 'by' => 'exp:velocity start', 'roots' => ['/etc/vc', '/root/config', '/etc'],
            'paths' => ['/etc/vc', '/etc/vc/vc.conf', '/root/config', '/root/config/certs', '/etc/passwd', '/etc']];
        $items = array_values(array_filter(Uninstaller::plan($this->dir . '/site', $r->data, [$ev]), fn ($i) => $i['kind'] === 'paths'));
        self::assertCount(1, $items);
        self::assertSame(['/etc/vc', '/etc/vc/vc.conf', '/root/config', '/root/config/certs'], $items[0]['data']['paths'], 'never /etc itself or another file of it');
        self::assertTrue(Uninstaller::underAllowedRoot('/var/lib/vc/sites/localhost.json', ['/var/lib/vc']));
        self::assertFalse(Uninstaller::underAllowedRoot('/var/lib/vcx', ['/var/lib/vc']));
    }

    public function testAnInstallMadeTwiceIntoTheSameFolderListsEachTargetOnce(): void
    {
        $site = $this->dir . '/site';
        $r = $this->report();
        $run = fn (array $extraPaths) => [
            ['event' => 'created', 'kind' => 'dir', 'path' => $site],
            ['event' => 'created', 'kind' => 'packages', 'pm' => 'apt', 'packages' => ['nginx', 'php8.3-fpm']],
            ['event' => 'created', 'kind' => 'systemd.unit', 'unit' => 'exp-cron-1234abcd.timer', 'files' => ['/etc/systemd/system/exp-cron-1234abcd.timer']],
            ['event' => 'created', 'kind' => 'crontab', 'match' => $site],
            ['event' => 'created', 'kind' => 'paths', 'by' => 'exp:velocity start', 'roots' => ['/etc/vc'], 'paths' => array_merge(['/etc/vc', '/etc/vc/vc.conf'], $extraPaths)],
            ['event' => 'created', 'kind' => 'dirs', 'by' => 'the web server', 'dirs' => ['/etc/nginx/sites-enabled']],
            ['event' => 'created', 'kind' => 'mysql.database', 'name' => 'exponential', 'host' => 'localhost'],
        ];
        // two journals for the same folder: the second run made one more path
        $events = array_merge($run([]), $run(['/etc/vc/sites-available']));
        $items = Uninstaller::plan($site, $r->data, $events);
        $kinds = array_column($items, 'kind');
        foreach (['systemd', 'crontab', 'dirs', 'dir', 'processes', 'drop-db', 'packages'] as $kind) {
            self::assertSame(1, count(array_keys($kinds, $kind, true)), "$kind appears once: " . implode(', ', $kinds));
        }
        self::assertSame(1, count(array_keys($kinds, 'stop', true)) - 2, 'nginx is stopped once (plus the two services of the report)');
        $paths = array_merge(...array_map(fn ($i) => $i['data']['paths'], array_values(array_filter($items, fn ($i) => $i['kind'] === 'paths'))));
        sort($paths);
        self::assertSame(['/etc/vc', '/etc/vc/sites-available', '/etc/vc/vc.conf'], $paths, 'every path once, none lost');
        self::assertSame($kinds, array_column(Uninstaller::plan($site, $r->data, $run(['/etc/vc/sites-available'])), 'kind'), 'the same plan as one run');
    }

    public function testARemovedUnitIsResetSoNoFailedUnitIsLeftListed(): void
    {
        $runner = new \Exponential\Installer\Tests\FakeRunner();
        $e = ['event' => 'created', 'kind' => 'systemd.unit', 'unit' => 'exp-cron-1234abcd.timer', 'files' => ['/nonexistent/exp-cron-1234abcd.timer', '/nonexistent/exp-cron-1234abcd.service', '/etc/passwd']];
        self::assertSame(['exp-cron-1234abcd.timer', 'exp-cron-1234abcd.service'], Uninstaller::unitNames($e));
        self::assertSame('', (new Uninstaller($runner))->apply(['kind' => 'systemd', 'what' => '', 'native' => '', 'data' => $e]));
        self::assertContains(['systemctl', 'reset-failed', 'exp-cron-1234abcd.timer', 'exp-cron-1234abcd.service'], $runner->calls);
        $plan = Uninstaller::plan($this->dir . '/site', $this->report()->data, [$e]);
        self::assertStringContainsString('systemctl reset-failed exp-cron-1234abcd.timer exp-cron-1234abcd.service', implode("\n", array_column($plan, 'native')));
    }
}
