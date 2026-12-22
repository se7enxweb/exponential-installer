<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Run;

use Exponential\Installer\Run\InstallProcesses;
use Exponential\Installer\Run\Uninstaller;
use Exponential\Installer\Support\SymfonyProcessRunner;
use PHPUnit\Framework\TestCase;

/**
 * What an install left running inside its folder is stopped before the uninstall removes the folder: the help manual
 * job (bin/php/expcontentjob.php) kept writing into a removed install and the uninstall failed with files left.
 */
final class InstallProcessesTest extends TestCase
{
    private string $dir;

    /** @var list<resource> */
    private array $spawned = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expi-proc-' . bin2hex(random_bytes(3));
        mkdir($this->dir . '/site/var/exp-install', 0755, true);
        file_put_contents($this->dir . '/site/var/exp-install/report.json', '{}');
    }

    protected function tearDown(): void
    {
        foreach ($this->spawned as $p) {
            $status = proc_get_status($p);
            if ($status['running']) {
                proc_terminate($p, 9);
            }
            proc_close($p);
        }
        if (is_dir($this->dir)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->dir);
        }
    }

    private static function p(int $pid, int $ppid, string $cwd, array $argv, string $state = 'S', string $exe = '/usr/bin/php'): array
    {
        return ['pid' => $pid, 'ppid' => $ppid, 'state' => $state, 'cwd' => $cwd, 'exe' => $exe, 'argv' => $argv];
    }

    public function testProcessesInsideTheFolderAreFoundByWorkingDirectoryExecutableOrArgument(): void
    {
        $table = [
            self::p(1, 0, '/', ['/sbin/init']),
            self::p(10, 1, '/srv/exp', ['php', 'bin/php/expcontentjob.php', '--help-manual']),
            self::p(11, 1, '/', ['php', '/srv/exp/bin/php/console', 'exp:velocity', 'start']),
            self::p(12, 1, '/', ['sh', '-c', "cd '/srv/exp' && php bin/php/runcronjobs.php"]),
            self::p(13, 1, '/', ['exp-install', 'status', '--path=/srv/exp']),
            self::p(14, 1, '/', ['/srv/exp/vendor/bin/worker'], 'S', '/srv/exp/vendor/bin/worker'),
            self::p(20, 1, '/srv/exp2', ['php', '/srv/exp2/index.php']),
            self::p(21, 1, '/srv', ['grep', '-r', 'x', '/srv/exponential']),
            self::p(22, 1, '/srv/exp/var', ['php', 'old'], 'Z'),
            self::p(23, 2, '', [], 'S', ''),
            self::p(30, 1, '/srv/exp', ['bash']),
            self::p(31, 30, '/srv/exp', ['exp-install', 'uninstall', '--path=/srv/exp', '--yes']),
        ];
        $exclude = InstallProcesses::exclusions($table, 31);
        self::assertSame([31, 30, 1], $exclude, 'the uninstaller and every process above it');
        $found = array_column(InstallProcesses::under('/srv/exp/', $table, $exclude), 'pid');
        self::assertSame([10, 11, 12, 13, 14], $found, 'never a sibling folder, a zombie, a kernel thread or the uninstaller with its shell');
        self::assertSame([], InstallProcesses::under('/', $table, []), 'never the whole system');
        self::assertSame([], InstallProcesses::under('/srv', $table, []), 'never a top folder');
        self::assertSame('pid 10: php bin/php/expcontentjob.php --help-manual', InstallProcesses::describe($table[1]));
    }

    public function testTheUninstallPlanStopsWhatRunsInsideRightAfterTheServicesAndNamesIt(): void
    {
        $site = $this->dir . '/site';
        $report = ['services' => [['name' => 'web', 'commands' => ['stop' => 'true']]]];
        $events = [['event' => 'created', 'kind' => 'dir', 'path' => $site], ['event' => 'created', 'kind' => 'crontab', 'match' => $site]];
        $items = Uninstaller::plan($site, $report, $events, ['keep_data' => true, 'stamp' => 'T', 'processes' => [$site => ['pid 4711: php bin/php/expcontentjob.php']]]);
        self::assertSame(['stop', 'processes', 'archive', 'crontab', 'dir'], array_column($items, 'kind'));
        self::assertStringContainsString('pid 4711: php bin/php/expcontentjob.php', $items[1]['what']);
        self::assertStringStartsWith('kill -TERM 4711;', $items[1]['native']);
        $none = Uninstaller::plan($site, $report, $events);
        self::assertStringContainsString('nothing now, checked again then', $none[1]['what']);
        self::assertNotContains('processes', array_column(Uninstaller::plan($site, $report, []), 'kind'), 'an adopted folder is only released');
    }

    /** @param list<string> $argv */
    private function spawn(array $argv, string $cwd): int
    {
        $p = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $cwd);
        self::assertIsResource($p);
        $this->spawned[] = $p;
        return (int) proc_get_status($p)['pid'];
    }

    private static function alive(int $pid): bool
    {
        $stat = @file_get_contents("/proc/$pid/stat");
        return $stat !== false && !str_starts_with(trim((string) substr($stat, (int) strrpos($stat, ')') + 1)), 'Z');
    }

    public function testAJobThatKeepsWritingIsStoppedAndOneThatIgnoresTermIsKilled(): void
    {
        if (!is_dir('/proc/self') || !is_file('/bin/sh')) {
            self::markTestSkipped('needs Linux /proc');
        }
        $site = $this->dir . '/site';
        $writer = $this->spawn(['/bin/sh', '-c', 'while :; do date > var/job.$$; sleep 0.05; done'], $site);
        $stubborn = $this->spawn(['/bin/sh', '-c', 'trap "" TERM; while :; do sleep 0.1; done'], $site);
        $outside = $this->spawn(['/bin/sh', '-c', 'sleep 30'], $this->dir);
        usleep(200000);
        $lines = [];
        $why = (new InstallProcesses(new SymfonyProcessRunner(), '/proc', 0.5))->stop($site, function (string $l) use (&$lines): void {
            $lines[] = $l;
        });
        self::assertSame('', $why);
        self::assertFalse(self::alive($writer));
        self::assertFalse(self::alive($stubborn));
        self::assertTrue(self::alive($outside), 'a process outside the folder is never touched');
        self::assertStringContainsString("pid $writer: /bin/sh -c while", implode("\n", $lines));
        self::assertStringContainsString("pid $stubborn did not end within 0.5 s: killed", implode("\n", $lines));
    }

    public function testTheFolderGoesWhileAJobIsStillWritingIntoIt(): void
    {
        if (!is_dir('/proc/self') || !is_file('/bin/sh')) {
            self::markTestSkipped('needs Linux /proc');
        }
        $site = $this->dir . '/site';
        mkdir("$site/var/cache/help", 0755, true);
        $job = $this->spawn(['/bin/sh', '-c', 'while :; do mkdir -p var/cache/help/$$; date > var/cache/help/$$/page.$(date +%N); sleep 0.01; done'], $site);
        usleep(200000);
        $un = new Uninstaller(new SymfonyProcessRunner(), new InstallProcesses(new SymfonyProcessRunner(), '/proc', 1.0));
        self::assertSame('', $un->apply(['kind' => 'dir', 'what' => '', 'native' => '', 'data' => ['path' => realpath($site)]]));
        self::assertDirectoryDoesNotExist($site);
        self::assertFalse(self::alive($job));
    }
}
