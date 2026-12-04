<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Host\Facts;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Host readiness, read only. */
final class DoctorCommand extends BaseCommand
{
    public const EXTENSIONS = ['dom', 'mbstring', 'json', 'iconv', 'simplexml', 'session', 'zlib', 'intl', 'xsl', 'curl', 'gd', 'openssl', 'sqlite3'];

    protected function configure(): void
    {
        $this->setName('doctor')->setDescription('Check this host for Exponential: PHP, extensions, database, server, disk, memory (read only)');
        $this->commonOptions();
    }

    /** @return list<array{check:string,state:string,detail:string}> */
    public static function checks(Facts $f): array
    {
        $rows = [];
        $rows[] = ['check' => 'php', 'state' => $f->phpAtLeast('8.1') ? 'ok' : 'fail', 'detail' => 'PHP ' . $f->get('php_version') . ($f->get('php_static') ? ' (static build)' : '')];
        $missing = array_values(array_filter(self::EXTENSIONS, fn ($e) => !$f->hasExtension($e)));
        $rows[] = ['check' => 'extensions', 'state' => $missing === [] ? 'ok' : (array_intersect($missing, ['dom', 'mbstring', 'simplexml', 'sqlite3', 'intl', 'xsl']) ? 'fail' : 'warn'), 'detail' => $missing === [] ? 'all present' : 'missing: ' . implode(', ', $missing)];
        $rows[] = ['check' => 'composer', 'state' => $f->get('composer') ? 'ok' : 'warn', 'detail' => $f->get('composer') ?: 'not found; the installer brings composer.phar'];
        $rows[] = ['check' => 'database', 'state' => 'ok', 'detail' => 'sqlite' . ($f->get('databases') ? ', local ' . implode(', ', $f->get('databases')) : '')];
        $rows[] = ['check' => 'serve', 'state' => 'ok', 'detail' => $f->get('velocity_supported') ? 'Exponential Velocity (qbix)' : 'PHP server (exp:velocity --engine=php)'];
        $rows[] = ['check' => 'web servers', 'state' => 'ok', 'detail' => $f->get('web_servers') ? implode(', ', $f->get('web_servers')) : 'none found'];
        $rows[] = ['check' => 'systemd', 'state' => $f->get('systemd') ? 'ok' : 'warn', 'detail' => $f->get('systemd') ? 'cronjobs as timers' : 'cronjobs through crontab'];
        $disk = (int) $f->get('disk_free_mb');
        $rows[] = ['check' => 'disk', 'state' => $disk >= 1024 ? 'ok' : ($disk >= 400 ? 'warn' : 'fail'), 'detail' => $disk . ' MB free here (1 GB recommended)'];
        $mem = (int) $f->get('memory_mb');
        $rows[] = ['check' => 'memory', 'state' => $mem === 0 || $mem >= 1024 ? 'ok' : 'warn', 'detail' => $mem > 0 ? "$mem MB" : 'unknown'];
        return $rows;
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $f = $this->kernel->facts();
        $rows = self::checks($f);
        $ok = !in_array('fail', array_column($rows, 'state'), true);
        if ($in->getOption('json')) {
            return $this->json($out, 'doctor', $ok, $ok ? self::PASS : self::FAIL, ['checks' => $rows, 'facts' => $f->toArray()]);
        }
        foreach ($rows as $r) {
            $tag = ['ok' => '<info>ok  </info>', 'warn' => '<comment>warn</comment>', 'fail' => '<error>FAIL</error>'][$r['state']];
            $out->writeln(sprintf('%s %-12s %s', $tag, $r['check'], $r['detail']));
        }
        $out->writeln($ok ? 'PASS: this host can run Exponential' : 'FAIL: fix the FAIL lines first');
        return $ok ? self::PASS : self::FAIL;
    }
}
