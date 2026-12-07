<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Cluster\Controller;
use Exponential\Installer\Cluster\Inventory;
use Exponential\Installer\Cluster\Secrets;
use Exponential\Installer\Cluster\Ssh;
use Exponential\Installer\Recipe\RecipeRepository;
use Exponential\Installer\Stack\Vhost;
use Exponential\Installer\Step\Action\ExponentialBundle;
use Exponential\Installer\Step\Action\FsMount;
use Exponential\Installer\Step\Action\NfsExport;
use Exponential\Installer\Step\Action\SystemdUnit;
use Exponential\Installer\Support\SymfonyProcessRunner;
use PHPUnit\Framework\TestCase;

/** Exponential across several web nodes: shared storage, the join of further web nodes, sessions, the gateway. */
final class ClusterWebTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expi-cw-' . bin2hex(random_bytes(3));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function cluster(): Inventory
    {
        $inv = Inventory::create($this->dir . '/cluster.yaml', 'ci');
        $inv->putNode(['name' => 'lb1', 'host' => '172.31.0.11', 'roles' => ['lb']]);
        $inv->putNode(['name' => 'web1', 'host' => '172.31.0.12', 'roles' => ['web']]);
        $inv->putNode(['name' => 'web2', 'host' => '172.31.0.13', 'roles' => ['web']]);
        $inv->putNode(['name' => 'db1', 'host' => '172.31.0.14', 'roles' => ['db']]);
        $inv->putNode(['name' => 'st1', 'host' => '172.31.0.15', 'roles' => ['storage', 'cache']]);
        $inv->assignAddresses();
        return $inv;
    }

    public function testTheFirstWebNodeInstallsAndTheOthersJoinThroughTheShare(): void
    {
        $inv = $this->cluster();
        $w1 = $inv->vars((array) $inv->node('web1'), 'web');
        $w2 = $inv->vars((array) $inv->node('web2'), 'web');
        self::assertSame(['1', '0'], [$w1['web_first'], $w2['web_first']]);
        self::assertSame('http://172.31.0.11', $w1['site_url'], 'the site is reached through the first load balancer');
        self::assertSame('http://10.88.0.3:8087', $w2['local_url']);
        self::assertSame('10.88.0.5', $w1['storage_host']);
        self::assertSame('/srv/exp-share/ci', $w1['storage_export']);
        self::assertSame('/mnt/exp-share/join/ci.tar.gz', $w2['join_bundle']);
        self::assertSame('valkey', $w1['sessions'], 'a cache node keeps the sessions');
        self::assertSame('10.88.0.5', $w1['cache_host']);
        self::assertSame('mysql', $w1['db_type']);
        self::assertSame([], $inv->validate(true));
    }

    public function testSeveralWebNodesNeedStorageAndSharedSessions(): void
    {
        $inv = $this->cluster();
        $inv->removeNode('st1');
        $errors = implode("\n", $inv->validate(true));
        self::assertStringContainsString('role storage', $errors);
        self::assertStringContainsString('role cache', $errors);
        $inv->set('exponential.install', 'no');
        self::assertSame([], $inv->validate(true), 'PHP-only web nodes need neither');
        $inv->set('exponential.install', '');
        $inv->set('exponential.storage_host', '192.0.2.50');
        $inv->set('exponential.export', '/volume1/exponential');
        self::assertStringNotContainsString('role storage', implode("\n", $inv->validate(true)), 'a NAS of your own stands in for the storage node');
        self::assertSame('192.0.2.50', $inv->vars((array) $inv->node('web1'), 'web')['storage_host']);
        $inv->set('exponential.storage_host', '');
        $inv->set('exponential.install', 'no');
        $inv->set('exponential.install', '');
        $inv->set('exponential.stack', 'caddy-frankenphp');
        self::assertStringContainsString('exponential.stack', implode("\n", $inv->validate()));
        $this->expectException(\InvalidArgumentException::class);
        $inv->set('ssh.user', 'x');
    }

    public function testTheFirstWebNodeRunsAloneBeforeTheOtherWebNodes(): void
    {
        $inv = $this->cluster();
        $secrets = Secrets::open($this->dir);
        $secrets->generate($inv);
        $c = new Controller($inv, new Ssh($inv, new SymfonyProcessRunner()), $secrets, new RecipeRepository([[RecipeRepository::shippedDir(), 'shipped']]), 'http://127.0.0.1:8099');
        $plan = $c->plan();
        $web = array_values(array_filter($plan, fn ($i) => $i['phase'] === 'web'));
        $waves = $c->waves($web);
        self::assertSame([['web1'], ['web2']], array_map(fn ($w) => array_column($w, 'node'), $waves));
        self::assertSame('1', $web[0]['set']['web_first']);
        self::assertArrayNotHasKey('db_password', $web[0]['set'], 'the database password comes from the node\'s secrets, never the command line');
        self::assertContains('db_password', $web[0]['secrets']);
        $db = array_values(array_filter($plan, fn ($i) => $i['phase'] === 'db'));
        self::assertCount(1, $c->waves($db), 'every other phase is one parallel wave');
        $st = array_values(array_filter($plan, fn ($i) => in_array($i['phase'], ['cache', 'storage'], true)));
        self::assertSame([['st1'], ['st1']], array_map(fn ($w) => array_column($w, 'node'), $c->waves($st)), 'two roles of one node run one after the other');
        $storage = array_values(array_filter($plan, fn ($i) => $i['phase'] === 'storage'))[0];
        self::assertSame(['network_cidr' => '10.88.0.0/24', 'storage_export' => '/srv/exp-share/ci'], $storage['set']);
    }

    public function testTheVhostsAnswerStoredFilesThroughTheClusterGateway(): void
    {
        $htaccess = "RewriteEngine On\n#RewriteRule ^var/([^/]+/)?storage/images(-versioned)?/.* index_cluster.php [L]\n#RewriteRule ^var/([^/]+/)?cache/(texttoimage|public)/.* index_cluster.php [L]\n#RewriteRule ^index_cluster\\.php - [L]\nRewriteRule .* index.php [L]\n";
        $on = Vhost::clusterHtaccess($htaccess);
        self::assertStringNotContainsString('#RewriteRule', $on);
        self::assertSame(3, substr_count($on, 'index_cluster'));
        $old = Vhost::clusterHtaccess("RewriteEngine On\nRewriteRule .* index.php [L]\n");
        self::assertLessThan(strpos($old, 'index.php [L]'), strpos($old, 'index_cluster.php [L]'), 'a version without the lines gets them before its own rules');
        $site = ['id' => 'exp_x', 'root' => '/var/www/exponential', 'server_name' => 'n', 'port' => 8087, 'socket' => '/run/x.sock', 'php_user' => 'root', 'web_user' => 'www-data',
                 'htaccess' => $htaccess, 'cluster' => true, 'php_admin' => ['session.save_handler' => 'redis', 'session.save_path' => 'tcp://10.88.0.5:6379?prefix=exp_ci_sess_']];
        self::assertStringContainsString("RewriteRule ^var/([^/]+/)?storage/images(-versioned)?/.* index_cluster.php [L]\n", Vhost::apache($site));
        $nginx = Vhost::nginx($site);
        self::assertStringContainsString('fastcgi_param SCRIPT_FILENAME $document_root/index_cluster.php', $nginx);
        self::assertLessThan(strpos($nginx, 'storage/images(-versioned)?/ {'), strpos($nginx, 'index_cluster.php'), 'the gateway comes before the file locations');
        $fpm = Vhost::fpm($site, '/run/x.pid', '/tmp/x.log');
        self::assertStringContainsString("php_admin_value[session.save_path] = \"tcp://10.88.0.5:6379?prefix=exp_ci_sess_\"\n", $fpm);
        self::assertStringContainsString('#RewriteRule ^index_cluster', Vhost::apache(['cluster' => false] + $site), 'without the cluster the lines stay commented out');
    }

    public function testStorageMountUnitAndBundle(): void
    {
        self::assertSame('mnt-exp\\x2dshare', SystemdUnit::escapePath('/mnt/exp-share'));
        self::assertSame('mnt-exp\\x2dshare.mount', FsMount::unitName('/mnt/exp-share/'));
        $unit = FsMount::unit(['source' => '10.88.0.5:/srv/exp-share/ci', 'target' => '/mnt/exp-share', 'type' => 'nfs4', 'after' => 'wg-quick@wg-exp.service']);
        self::assertStringContainsString("What=10.88.0.5:/srv/exp-share/ci\nWhere=/mnt/exp-share\nType=nfs4\n", $unit);
        self::assertStringContainsString('After=network-online.target wg-quick@wg-exp.service', $unit);
        self::assertStringContainsString("/srv/exp-share/ci 10.88.0.0/24(rw,sync,no_subtree_check,all_squash,anonuid=65534,anongid=65534,fsid=" . NfsExport::fsid('/srv/exp-share/ci') . ")\n", NfsExport::line(['path' => '/srv/exp-share/ci', 'network' => '10.88.0.0/24']));
        self::assertSame('/etc/exports.d/exp-install-srv-exp-share-ci.exports', NfsExport::file('/srv/exp-share/ci'));
        $argv = ExponentialBundle::packArgv('/var/www/exponential/', '/mnt/exp-share/join/ci.tar.gz.tmp');
        self::assertSame(['tar', '-C', '/var/www/exponential'], array_slice($argv, 0, 3));
        self::assertContains('--exclude=./var/*/cache', $argv);
        self::assertContains('--exclude=./var/log', $argv);
        self::assertSame(['-czf', '/mnt/exp-share/join/ci.tar.gz.tmp', '.'], array_slice($argv, -3));
    }

    public function testARunsOwnEventsAndUndoFileAreFoundForItsRollback(): void
    {
        @mkdir($this->dir, 0700, true);
        $file = $this->dir . '/20261206-120000-abcd.jsonl';
        $lines = [
            ['event' => 'plan', 'cwd' => '/root', 'parameters' => ['path' => 'site']],
            ['event' => 'created', 'kind' => 'files', 'files' => ['/etc/x.conf']],
            ['event' => 'exec', 'argv' => ['true']],
            ['event' => 'created', 'kind' => 'crontab', 'match' => 'site'],
        ];
        file_put_contents($file, implode("\n", array_map('json_encode', $lines)) . "\n");
        $run = \Exponential\Installer\Run\Uninstaller::runEvents($file);
        self::assertSame('/root/site', $run['path']);
        self::assertCount(2, $run['events']);
        self::assertSame('/root/site', $run['events'][1]['match']);
        self::assertSame($this->dir . '/20261206-120000-abcd.undo.json', \Exponential\Installer\Run\Executor::undoFile($file));
    }
}
