<?php

declare(strict_types=1);

namespace Exponential\Installer\Tests\Plan;

use Exponential\Installer\Cluster\Controller;
use Exponential\Installer\Cluster\Inventory;
use Exponential\Installer\Cluster\Secrets;
use Exponential\Installer\Cluster\Ssh;
use Exponential\Installer\Recipe\RecipeRepository;
use Exponential\Installer\Step\Action\MariadbCluster;
use Exponential\Installer\Support\SymfonyProcessRunner;
use PHPUnit\Framework\TestCase;

/** The cluster file, its secrets, the controller's plan and the pieces of SSH that need no network. */
final class ClusterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expi-cl-' . bin2hex(random_bytes(3));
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

    private function cluster(string $topology = 'single'): Inventory
    {
        $inv = Inventory::create($this->dir . '/cluster.yaml', 'prod');
        $inv->data['database']['topology'] = $topology;
        $inv->putNode(['name' => 'lb1', 'host' => '192.0.2.1', 'roles' => ['lb']]);
        $inv->putNode(['name' => 'web1', 'host' => '192.0.2.2', 'roles' => ['web', 'cache']]);
        $inv->putNode(['name' => 'web2', 'host' => '192.0.2.3', 'roles' => ['web']]);
        $inv->putNode(['name' => 'db1', 'host' => '192.0.2.4', 'roles' => ['db']]);
        if ($topology === 'replication') {
            $inv->putNode(['name' => 'db2', 'host' => '192.0.2.5', 'roles' => ['db']]);
        }
        $inv->putNode(['name' => 'st1', 'host' => '192.0.2.9', 'roles' => ['storage']]);
        $inv->assignAddresses();
        return $inv;
    }

    public function testTheClusterFileRoundTripsWithAddressesAndNoSecret(): void
    {
        $inv = $this->cluster();
        $inv->save();
        self::assertSame(0600, fileperms($inv->file) & 0777);
        $back = Inventory::load($inv->file);
        self::assertSame(['10.88.0.1', '10.88.0.2', '10.88.0.3', '10.88.0.4', '10.88.0.5'], array_map(fn ($n) => $back->address($n), $back->nodes()));
        $s = Secrets::open($this->dir);
        $s->generate($back);
        $s->save();
        $back->save();
        self::assertStringNotContainsString($s->get('db_password'), (string) file_get_contents($inv->file));
        self::assertStringNotContainsString($s->get('wg_private_db1'), (string) file_get_contents($inv->file));
    }

    public function testValidationNamesEveryProblem(): void
    {
        $inv = $this->cluster();
        $inv->putNode(['name' => 'Bad_Name', 'host' => 'x y', 'roles' => ['dns']]);
        $inv->data['database']['topology'] = 'galera';
        $e = implode("\n", $inv->validate(true));
        self::assertStringNotContainsString('galera', implode("\n", $inv->validate()), 'a planned topology can be saved');
        self::assertStringContainsString('nodes[5].name', $e);
        self::assertStringContainsString('nodes[5].host', $e);
        self::assertStringContainsString("'dns' is not a role", $e);
        self::assertStringContainsString('galera is planned, not applied yet', $e);
        self::assertStringContainsString('three or more db nodes', $e, 'the refusal says why');
        $inv2 = $this->cluster();
        $inv2->data['database']['topology'] = 'replication';
        self::assertStringContainsString('at least two nodes with the role db', implode("\n", $inv2->validate(true)));
        self::assertSame([], Inventory::create($this->dir . '/x.yaml', 'x')->validate(), 'an empty replication cluster can be saved');
        $inv3 = $this->cluster();
        $inv3->data['network'] = ['mode' => 'existing'];
        $inv3->putNode(['name' => 'web1', 'host' => '192.0.2.2', 'roles' => ['web'], 'address' => '']);
        self::assertNotSame([], $inv3->validate());
    }

    public function testRolesGetTheClusterFactsTheyDeclare(): void
    {
        $inv = $this->cluster('replication');
        $v = $inv->vars((array) $inv->node('db2'), 'db');
        self::assertSame('replica', $v['db_role']);
        self::assertSame('2', $v['db_server_id']);
        self::assertSame('10.88.0.4', $v['db_host']);
        self::assertSame('10.88.0.2:8087,10.88.0.3:8087', $inv->vars((array) $inv->node('lb1'), 'lb')['backends']);
    }

    public function testThePlanRunsPhasesInOrderWithOnlyDeclaredParameters(): void
    {
        $inv = $this->cluster('replication');
        $secrets = Secrets::open($this->dir);
        $secrets->generate($inv);
        $c = new Controller($inv, new Ssh($inv, new SymfonyProcessRunner()), $secrets, new RecipeRepository([[RecipeRepository::shippedDir(), 'shipped']]), 'http://127.0.0.1:8099');
        $plan = $c->plan();
        self::assertSame(['network', 'network', 'network', 'network', 'network', 'network', 'db', 'db', 'cache', 'storage', 'web', 'web', 'lb'], array_column($plan, 'phase'));
        $lb = $plan[12];
        self::assertSame('node-lb', $lb['recipe']);
        self::assertSame(['backends' => '10.88.0.2:8087,10.88.0.3:8087'], $lb['set']);
        $db2 = $plan[7];
        self::assertSame('node-db-mariadb', $db2['recipe']);
        self::assertSame('replica', $db2['set']['db_role']);
        self::assertContains('db_password', $db2['secrets']);
        self::assertArrayNotHasKey('db_password', $db2['set'], 'secrets never go on the command line');
        $net = $plan[0]['set'];
        self::assertSame('10.88.0.1/24', $net['address']);
        self::assertSame(5, substr_count($net['peers'], '[Peer]'));
        self::assertStringNotContainsString($secrets->get('wg_private_web1'), $net['peers'], 'only public keys in the peers');
        $cmd = $c->remote($db2);
        self::assertStringContainsString("--set 'db_role=replica'", $cmd);
        self::assertStringNotContainsString($secrets->get('db_password'), $cmd);
    }

    public function testSecretsAreEncryptedAndEachNodeGetsOnlyItsOwn(): void
    {
        $inv = $this->cluster();
        $s = Secrets::open($this->dir);
        $s->generate($inv);
        $s->save();
        $box = (string) file_get_contents($this->dir . '/secrets.box');
        self::assertStringNotContainsString($s->get('db_password'), $box);
        self::assertSame($s->get('db_password'), Secrets::open($this->dir)->get('db_password'), 'kept, not made again');
        $lb = $s->forNode($inv, (array) $inv->node('lb1'));
        self::assertSame(['EXP_SECRET_WG_PRIVATE'], array_keys($lb), 'the load balancer sees no database password');
        $db = $s->forNode($inv, (array) $inv->node('db1'));
        self::assertArrayHasKey('EXP_SECRET_DB_ROOT_PASSWORD', $db);
        self::assertStringContainsString("EXP_SECRET_DB_PASSWORD='", Secrets::envFile($db));
        file_put_contents($this->dir . '/secrets.key', base64_encode(random_bytes(32)));
        $this->expectException(\RuntimeException::class);
        Secrets::open($this->dir);
    }

    public function testWireguardKeysAreX25519(): void
    {
        [$priv, $pub] = Secrets::wireguardPair();
        self::assertSame(44, strlen($priv));
        self::assertSame($pub, Secrets::wireguardPublic($priv));
        // RFC 7748 test vector (Alice)
        $sk = base64_encode((string) hex2bin('77076d0a7318a57d3c16c17251b26645df4c2f87ebc0992ab177fba51db92c2a'));
        self::assertSame(base64_encode((string) hex2bin('8520f0098930a754748b7ddcb43ef75a0dbf3a0d26381af4eba4a98eaa9b4e6a')), Secrets::wireguardPublic($sk));
    }

    public function testFingerprintsMatchSshKeygen(): void
    {
        $blob = 'AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl';
        self::assertSame('SHA256:' . rtrim(base64_encode(hash('sha256', (string) base64_decode($blob), true)), '='), Ssh::fingerprint($blob));
        self::assertMatchesRegularExpression('#^SHA256:[A-Za-z0-9+/]{43}$#', Ssh::fingerprint($blob));
        $inv = $this->cluster();
        $opts = implode(' ', (new Ssh($inv, new SymfonyProcessRunner()))->options((array) $inv->node('web1')));
        self::assertStringContainsString('StrictHostKeyChecking=yes', $opts);
        self::assertStringContainsString('UserKnownHostsFile=' . $this->dir . '/known_hosts', $opts);
        self::assertStringContainsString('BatchMode=yes', $opts);
    }

    public function testRemoteResultsAndVerification(): void
    {
        $out = "noise\n" . json_encode(['ok' => true, 'result' => ['run' => 'r1', 'steps' => ['a' => ['state' => 'skip'], 'svc' => ['state' => 'plan'], 'b' => ['state' => 'plan']], 'plan' => ['steps' => [['id' => 'a', 'action' => 'pkg.ensure'], ['id' => 'svc', 'action' => 'service.systemd'], ['id' => 'b', 'action' => 'file.write']]]]], JSON_PRETTY_PRINT);
        $r = Controller::parse($out, '', 0);
        self::assertTrue($r['ok']);
        self::assertSame('r1', $r['run']);
        self::assertSame(['b'], Controller::pending($r), 'a restarted service does not count; a file still to write does');
        self::assertFalse(Controller::parse('', "ssh: connect to host x port 22: Connection refused\n", 255)['ok']);
    }

    public function testMariadbHostPatternFromCidr(): void
    {
        self::assertSame('10.88.0.0/255.255.255.0', MariadbCluster::hostPattern('10.88.0.0/24'));
        self::assertSame('10.88.0.0/255.255.0.0', MariadbCluster::hostPattern('10.88.7.9/16'));
        self::assertSame("'a\\'b'", MariadbCluster::quote("a'b"));
    }
}
