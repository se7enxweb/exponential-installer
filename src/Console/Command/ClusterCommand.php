<?php

declare(strict_types=1);

namespace Exponential\Installer\Console\Command;

use Exponential\Installer\Cluster\Controller;
use Exponential\Installer\Cluster\Inventory;
use Exponential\Installer\Cluster\Secrets;
use Exponential\Installer\Cluster\Ssh;
use Exponential\Installer\Console\BaseCommand;
use Exponential\Installer\Run\Journal;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * exp-install cluster ...: a cluster managed from this machine (the controller), agentless over SSH.
 *
 *   init <name>                     a cluster file (wireguard network by default; --network=existing)
 *   node add <name> --host=H --roles=web,db [--address=A] [--port=22] [--user=root] [--host-key=SHA256:...]
 *   node remove <name> | list | show | edit (the full-screen editor) | validate
 *   key                             the cluster's ed25519 key (kept when it exists)
 *   trust <node>|--all              pin host keys: shown, confirmed (or --fingerprint), written to known_hosts
 *   authorize <node>                the cluster key onto the node with a password asked once (never stored)
 *   secrets                         make the encrypted bundle's secrets (names shown, never values)
 *   plan | apply [--node=N] [--no-rollback] | verify | status
 *   adopt <name> --host=H           read an existing machine's roles into the cluster file, changing nothing there
 *   join <token-file>               this machine as a DFS cluster node (recipe cluster-join)
 */
final class ClusterCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this->setName('cluster')
            ->setDescription('cluster init|node|edit|set|key|trust|authorize|secrets|plan|apply|verify|status|adopt|join: a cluster driven from this machine over SSH')
            ->addArgument('verb', InputArgument::REQUIRED, 'What to do')
            ->addArgument('a', InputArgument::OPTIONAL, 'A name')
            ->addArgument('b', InputArgument::OPTIONAL, 'A second name')
            ->addOption('cluster', null, InputOption::VALUE_REQUIRED, 'The cluster: its name, or the path of its cluster.yaml (default: EXP_CLUSTER, or the only one)')
            ->addOption('host', null, InputOption::VALUE_REQUIRED, 'node add/adopt: host name or address the controller reaches')
            ->addOption('roles', null, InputOption::VALUE_REQUIRED, 'node add: comma separated (' . implode(', ', Inventory::ROLES) . ')')
            ->addOption('address', null, InputOption::VALUE_REQUIRED, 'node add: the private address (an existing network; WireGuard assigns one)')
            ->addOption('port', null, InputOption::VALUE_REQUIRED, 'node add: SSH port')
            ->addOption('user', null, InputOption::VALUE_REQUIRED, 'node add: SSH user')
            ->addOption('host-key', null, InputOption::VALUE_REQUIRED, 'node add: the host key fingerprint to pin (SHA256:...)')
            ->addOption('network', null, InputOption::VALUE_REQUIRED, 'init: wireguard or existing')
            ->addOption('cidr', null, InputOption::VALUE_REQUIRED, 'init: the WireGuard range (10.88.0.0/24)')
            ->addOption('topology', null, InputOption::VALUE_REQUIRED, 'init: single or replication')
            ->addOption('all', null, InputOption::VALUE_NONE, 'trust: every node')
            ->addOption('fingerprint', null, InputOption::VALUE_REQUIRED, 'trust: the expected fingerprint (no question)')
            ->addOption('node', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'apply: only these nodes')
            ->addOption('no-rollback', null, InputOption::VALUE_NONE, 'apply: keep a failed phase as it is')
            ->addOption('installer-sh', null, InputOption::VALUE_REQUIRED, 'apply: installer.sh from this file instead of the server');
        $this->commonOptions();
    }

    protected function execute(InputInterface $in, OutputInterface $out): int
    {
        $verb = (string) $in->getArgument('verb');
        $a = (string) ($in->getArgument('a') ?? '');
        try {
            switch ($verb) {
                case 'join':
                    return $this->getApplication()?->find('apply')->run(new ArrayInput(['command' => 'apply', 'recipe' => 'cluster-join', '--set' => array_merge((array) $in->getOption('set'), ["token_file=$a"])] + ($in->getOption('yes') ? ['--yes' => true] : []) + ($in->getOption('plain') ? ['--plain' => true] : [])), $out) ?? self::FAIL;
                case 'init':
                    return $this->init($in, $out, $a);
            }
            $inv = Inventory::load($this->file($in));
            $ssh = new Ssh($inv, $this->kernel->runner);
            switch ($verb) {
                case 'node':
                    return $this->node($in, $out, $inv, $a, (string) ($in->getArgument('b') ?? ''));
                case 'list':
                case 'show':
                    return $this->show($out, $inv, $ssh, (bool) $in->getOption('json'));
                case 'validate':
                    $out->writeln('PASS: ' . $inv->file . ' (' . count($inv->nodes()) . ' nodes)');
                    return self::PASS;
                case 'edit':
                    return $this->edit($out, $inv);
                case 'set':
                    // exp-install cluster set exponential.version=6.0.14 [more key=value ...]
                    foreach (array_filter([$a, (string) ($in->getArgument('b') ?? '')]) as $pair) {
                        if (!str_contains($pair, '=')) {
                            throw new \InvalidArgumentException("Use key=value, not '$pair' (" . implode(', ', Inventory::SETTABLE) . ')');
                        }
                        [$k, $v] = explode('=', $pair, 2);
                        $inv->set(trim($k), trim($v));
                    }
                    $inv->save();
                    $out->writeln('PASS: ' . $inv->file);
                    return self::PASS;
                case 'key':
                    $out->writeln($ssh->ensureKey());
                    $out->writeln('public key: ' . trim((string) file_get_contents($ssh->keyFile() . '.pub')));
                    return self::PASS;
                case 'trust':
                    return $this->trust($in, $out, $inv, $ssh, $a);
                case 'authorize':
                    $node = $this->need($inv, $a);
                    $ssh->ensureKey();
                    $pw = getenv('EXP_SSH_ONE_TIME_PASSWORD') ?: password("SSH password for {$node['host']} (used once, never stored)");
                    $r = $ssh->authorize($node, (string) $pw);
                    $out->writeln($r->ok() ? "PASS: the cluster key is authorized on {$node['name']}" : "FAIL: {$node['name']}: " . $r->tail(2));
                    return $r->ok() ? self::PASS : self::FAIL;
                case 'secrets':
                    $s = Secrets::open($inv->dir());
                    $s->generate($inv);
                    $s->save();
                    $out->writeln('secrets.box holds: ' . implode(', ', $s->names()) . ' (values never shown; key in ' . $inv->dir() . '/secrets.key)');
                    return self::PASS;
                case 'plan':
                case 'apply':
                case 'verify':
                    return $this->runCluster($in, $out, $inv, $ssh, $verb);
                case 'status':
                    return $this->status($out, $inv);
                case 'adopt':
                    return $this->adopt($in, $out, $inv, $ssh, $a);
            }
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            $out->writeln('<error>' . $e->getMessage() . '</error>');
            return self::USAGE;
        }
        $out->writeln('<error>Use: exp-install cluster init|node|list|edit|set|key|trust|authorize|secrets|plan|apply|verify|status|adopt|join (exp-install cluster --help)</error>');
        return self::USAGE;
    }

    private function file(InputInterface $in): string
    {
        $c = (string) ($in->getOption('cluster') ?? getenv('EXP_CLUSTER') ?: '');
        if ($c !== '') {
            return Inventory::locate($c);
        }
        $all = glob(Inventory::home() . '/*/cluster.yaml') ?: [];
        if (count($all) === 1) {
            return $all[0];
        }
        throw new \InvalidArgumentException($all === [] ? 'No cluster yet: exp-install cluster init <name>' : 'Several clusters: name one with --cluster=<name> (' . implode(', ', array_map(fn ($f) => basename(dirname($f)), $all)) . ')');
    }

    /** @return array<string,mixed> */
    private function need(Inventory $inv, string $name): array
    {
        $n = $inv->node($name);
        if ($n === null) {
            throw new \InvalidArgumentException("No node '$name' in " . $inv->file);
        }
        return $n;
    }

    private function init(InputInterface $in, OutputInterface $out, string $name): int
    {
        $file = Inventory::locate($in->getOption('cluster') ?? $name);
        if (is_file($file)) {
            $out->writeln("<error>$file exists (exp-install cluster edit changes it)</error>");
            return self::USAGE;
        }
        $inv = Inventory::create($file, $name !== '' ? $name : basename(dirname($file)));
        if ($in->getOption('network')) {
            $inv->data['network']['mode'] = (string) $in->getOption('network');
        }
        if ($in->getOption('cidr')) {
            $inv->data['network']['cidr'] = (string) $in->getOption('cidr');
        }
        if ($in->getOption('topology')) {
            $inv->data['database']['topology'] = (string) $in->getOption('topology');
        }
        $inv->save();
        $out->writeln("PASS: $file");
        $out->writeln('Next: exp-install cluster node add <name> --host=<host> --roles=web,db, then cluster trust --all, cluster key, cluster apply');
        return self::PASS;
    }

    private function node(InputInterface $in, OutputInterface $out, Inventory $inv, string $sub, string $name): int
    {
        if ($sub === 'list') {
            return $this->show($out, $inv, new Ssh($inv, $this->kernel->runner), (bool) $in->getOption('json'));
        }
        if ($sub === 'remove') {
            if (!$inv->removeNode($name)) {
                $out->writeln("<error>No node '$name'</error>");
                return self::USAGE;
            }
            $inv->save();
            $out->writeln("PASS: $name left the cluster file (what runs on it stays; exp-install uninstall there removes it)");
            return self::PASS;
        }
        if ($sub !== 'add' || $name === '') {
            $out->writeln('<error>Use: exp-install cluster node add <name> --host=<host> --roles=<roles> | node remove <name> | node list</error>');
            return self::USAGE;
        }
        $node = array_filter([
            'name' => $name,
            'host' => (string) ($in->getOption('host') ?? ''),
            'roles' => array_values(array_filter(array_map('trim', explode(',', (string) ($in->getOption('roles') ?? ''))))),
            'address' => (string) ($in->getOption('address') ?? ''),
            'port' => $in->getOption('port') !== null ? (int) $in->getOption('port') : null,
            'user' => (string) ($in->getOption('user') ?? ''),
            'host_key' => (string) ($in->getOption('host-key') ?? ''),
        ], fn ($v) => $v !== '' && $v !== null && $v !== []);
        $inv->putNode($node);
        $inv->assignAddresses();
        $inv->save();
        $n = (array) $inv->node($name);
        $out->writeln("PASS: $name ({$n['host']}, " . implode(',', (array) $n['roles']) . ', ' . $inv->address($n) . ')');
        return self::PASS;
    }

    private function show(OutputInterface $out, Inventory $inv, Ssh $ssh, bool $json): int
    {
        if ($json) {
            return $this->json($out, 'cluster', true, self::PASS, ['file' => $inv->file, 'cluster' => $inv->data]);
        }
        $net = (array) $inv->data['network'];
        $out->writeln("cluster {$inv->name()}  ({$inv->file})");
        $out->writeln('network  ' . $net['mode'] . ($net['mode'] === 'wireguard' ? " {$net['cidr']} on {$net['interface']}, port {$net['port']}" : ''));
        $out->writeln('database ' . ($inv->data['database']['engine'] ?? 'mariadb') . ', ' . ($inv->data['database']['topology'] ?? 'single'));
        foreach ($inv->nodes() as $n) {
            $out->writeln(sprintf('  %-12s %-22s %-15s %-24s %s', $n['name'], $n['host'] . (isset($n['port']) ? ':' . $n['port'] : ''), $inv->address($n), implode(',', (array) $n['roles']), $ssh->pinned($n) ? 'host key pinned' : 'host key NOT pinned'));
        }
        return self::PASS;
    }

    /** The full-screen editor (Laravel Prompts): nodes, roles, network and database, saved after validation. */
    private function edit(OutputInterface $out, Inventory $inv): int
    {
        while (true) {
            $choices = ['add' => 'Add a node'];
            foreach ($inv->nodes() as $n) {
                $choices['node:' . $n['name']] = sprintf('%s  %s  [%s]', $n['name'], $n['host'], implode(',', (array) $n['roles']));
            }
            $choices['network'] = 'Network: ' . $inv->data['network']['mode'] . ' ' . ($inv->data['network']['cidr'] ?? '');
            $choices['database'] = 'Database: ' . ($inv->data['database']['engine'] ?? 'mariadb') . ', ' . ($inv->data['database']['topology'] ?? 'single');
            $choices['save'] = 'Save and quit';
            $choices['quit'] = 'Quit without saving';
            $pick = (string) select("Cluster {$inv->name()}", $choices, scroll: 15);
            if ($pick === 'quit') {
                return self::PASS;
            }
            if ($pick === 'save') {
                $inv->assignAddresses();
                $errors = $inv->validate();
                if ($errors === []) {
                    $inv->save();
                    $out->writeln("PASS: saved {$inv->file}");
                    return self::PASS;
                }
                $out->writeln('<error>' . implode("\n", $errors) . '</error>');
                continue;
            }
            if ($pick === 'network') {
                $inv->data['network']['mode'] = (string) select('Private network', ['wireguard' => 'WireGuard mesh built by the installer', 'existing' => 'An existing private network (each node needs its address)'], (string) $inv->data['network']['mode']);
                if ($inv->data['network']['mode'] === 'wireguard') {
                    $inv->data['network']['cidr'] = text('WireGuard range', default: (string) ($inv->data['network']['cidr'] ?? '10.88.0.0/24'));
                }
                continue;
            }
            if ($pick === 'database') {
                $inv->data['database']['topology'] = (string) select('Database topology', ['single' => 'One database node', 'replication' => 'MariaDB primary and replicas (the first db node is the primary)'], (string) ($inv->data['database']['topology'] ?? 'single'));
                continue;
            }
            $node = $pick === 'add' ? ['name' => '', 'host' => '', 'roles' => []] : (array) $inv->node(substr($pick, 5));
            if ($pick !== 'add' && (string) select("Node {$node['name']}", ['edit' => 'Change', 'remove' => 'Remove from the cluster file'], 'edit') === 'remove') {
                if (confirm("Remove {$node['name']} from the cluster file?", false)) {
                    $inv->removeNode((string) $node['name']);
                }
                continue;
            }
            $node['name'] = text('Name', default: (string) $node['name'], required: true, validate: fn ($v) => preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $v) ? null : 'lower case letters, digits and dashes');
            $node['host'] = text('Host the controller reaches (name or address)', default: (string) $node['host'], required: true);
            $node['roles'] = array_values(multiselect('Roles', array_combine(Inventory::ROLES, Inventory::ROLES), (array) $node['roles'], required: true));
            if ($inv->data['network']['mode'] === 'existing') {
                $node['address'] = text('Its address in the private network', default: (string) ($node['address'] ?? ''), required: true);
            }
            if ($pick !== 'add' && substr($pick, 5) !== $node['name']) {
                $inv->removeNode(substr($pick, 5));
            }
            $inv->putNode($node);
        }
    }

    private function trust(InputInterface $in, OutputInterface $out, Inventory $inv, Ssh $ssh, string $name): int
    {
        $nodes = $in->getOption('all') ? $inv->nodes() : [$this->need($inv, $name)];
        $fails = 0;
        foreach ($nodes as $node) {
            $expected = (string) ($in->getOption('fingerprint') ?? $node['host_key'] ?? '');
            if ($expected === '') {
                $keys = $ssh->scan($node);
                if ($keys === []) {
                    $out->writeln("FAIL: no host key from {$node['name']} ({$node['host']})");
                    $fails++;
                    continue;
                }
                $out->writeln("{$node['name']} ({$node['host']}) offers:");
                foreach ($keys as $k) {
                    $out->writeln("  {$k['type']}  {$k['fingerprint']}");
                }
                $best = $keys[array_search('ssh-ed25519', array_column($keys, 'type'), true) ?: 0];
                $ok = $in->getOption('yes') ? false : confirm("Is {$best['fingerprint']} the host key of {$node['name']}? Compare it on the machine itself: ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub", false);
                if (!$ok) {
                    $out->writeln("  not trusted (confirm it, or pass --fingerprint=SHA256:... / host_key in the cluster file)");
                    $fails++;
                    continue;
                }
                $expected = $best['fingerprint'];
            }
            $ssh->pin($node, $expected);
            $node['host_key'] = $expected;
            $inv->putNode($node);
            $out->writeln("ok   {$node['name']}: pinned $expected");
        }
        $inv->save();
        return $fails === 0 ? self::PASS : self::FAIL;
    }

    private function controller(InputInterface $in, OutputInterface $out, Inventory $inv, Ssh $ssh, Secrets $secrets): Controller
    {
        $base = (string) (getenv('EXP_INSTALL_BASE') ?: 'https://install.exponential.earth');
        return new Controller($inv, $ssh, $secrets, $this->kernel->recipes(), rtrim($base, '/'), fn (string $l) => $out->writeln($l), $this->kernel->channel($in->getOption('channel')));
    }

    private function runCluster(InputInterface $in, OutputInterface $out, Inventory $inv, Ssh $ssh, string $verb): int
    {
        $secrets = Secrets::open($inv->dir());
        $secrets->generate($inv);
        $secrets->save();
        $c = $this->controller($in, $out, $inv, $ssh, $secrets);
        $plan = $c->plan();
        if ($verb === 'plan') {
            if ($in->getOption('json')) {
                return $this->json($out, 'cluster plan', true, self::PASS, ['plan' => $plan]);
            }
            foreach ($plan as $i => $p) {
                $out->writeln(sprintf('%3d. %-8s %-10s %s', $i + 1, $p['phase'], $p['node'], $p['recipe']) . ($p['secrets'] !== [] ? '  (secrets: ' . implode(', ', $p['secrets']) . ')' : ''));
            }
            return self::PASS;
        }
        if ($verb === 'verify') {
            $bad = 0;
            foreach ($c->runParallel($plan, 'plan', 600) as $key => $r) {
                $left = $r['ok'] ? Controller::pending($r) : ['the plan failed: ' . $r['error']];
                $out->writeln(($left === [] ? 'ok   ' : 'FAIL ') . $key . ($left === [] ? '' : ': ' . implode(', ', $left)));
                $bad += $left === [] ? 0 : 1;
            }
            if (($inv->data['network']['mode'] ?? '') === 'wireguard') {
                $bad += count($c->meshCheck());
            }
            $out->writeln($bad === 0 ? 'PASS' : 'FAIL');
            return $bad === 0 ? self::PASS : self::FAIL;
        }
        $sh = $in->getOption('installer-sh');
        if ($sh !== null) {
            $script = (string) @file_get_contents((string) $sh);
        } else {
            $base = (string) (getenv('EXP_INSTALL_BASE') ?: 'https://install.exponential.earth');
            $script = (string) ($this->kernel->http()->get(rtrim($base, '/') . '/installer.sh')['body'] ?? '');
        }
        if (!str_starts_with($script, '#!/bin/sh')) {
            $out->writeln('<error>No installer.sh to bootstrap the nodes with (--installer-sh=<file>)</error>');
            return self::FAIL;
        }
        $journal = new Journal('cluster-' . gmdate('Ymd-His'), $inv->dir() . '/journal.jsonl');
        foreach (['db_root_password', 'db_password', 'db_replication_password', 'cache_password'] as $n) {
            $journal->secret($secrets->get($n));
        }
        $ok = $c->apply($journal, $script, array_values((array) $in->getOption('node')), !$in->getOption('no-rollback'));
        $c->mirror($journal);
        $state = [];
        foreach ($inv->nodes() as $n) {
            $state[(string) $n['name']] = $ok ? 'ok' : 'failed';
        }
        $out->writeln('state: ' . $c->recordState($state));
        $out->writeln($ok ? 'PASS: the cluster is applied and verified' : 'FAIL: see ' . $journal->file);
        return $ok ? self::PASS : self::FAIL;
    }

    private function status(OutputInterface $out, Inventory $inv): int
    {
        $file = $inv->dir() . '/journal.jsonl';
        $events = is_file($file) ? Journal::read($file) : [];
        $last = [];
        foreach ($events as $e) {
            if (isset($e['what']) && in_array($e['event'], ['applied', 'failed', 'verified', 'unverified', 'rolled-back'], true)) {
                $last[(string) $e['what']] = $e['event'] . ' ' . ($e['t'] ?? '');
            }
        }
        $out->writeln("cluster {$inv->name()}: " . count($inv->nodes()) . ' nodes, journal ' . $file);
        foreach ($last as $what => $s) {
            $out->writeln("  $what: $s");
        }
        $end = array_values(array_filter($events, fn ($e) => in_array($e['event'] ?? '', ['done', 'stopped'], true)));
        $out->writeln('last apply: ' . ($end === [] ? 'none' : end($end)['event'] . ' ' . (end($end)['t'] ?? '')));
        return self::PASS;
    }

    /** Reads what runs on a machine (services, its private address) into the cluster file. Nothing changes there. */
    private function adopt(InputInterface $in, OutputInterface $out, Inventory $inv, Ssh $ssh, string $name): int
    {
        $node = $inv->node($name) ?? ['name' => $name, 'host' => (string) ($in->getOption('host') ?? ''), 'roles' => ['web']] + array_filter(['port' => $in->getOption('port') !== null ? (int) $in->getOption('port') : null, 'user' => $in->getOption('user')]);
        if (!$ssh->pinned($node)) {
            $out->writeln("<error>Pin its host key first: exp-install cluster node add $name --host={$node['host']} --roles=web, then cluster trust $name</error>");
            return self::USAGE;
        }
        $probe = 'for u in haproxy mariadb mysql mysqld postgresql valkey valkey-server redis redis-server nginx apache2 httpd nfs-server nfs-kernel-server postfix prometheus-node-exporter node_exporter; do systemctl is-active --quiet "$u" 2>/dev/null && echo "unit $u"; done; '
            . 'ls /etc/php*/fpm 2>/dev/null >/dev/null && echo "unit php-fpm"; ls -d /run/php-fpm 2>/dev/null >/dev/null && echo "unit php-fpm"; '
            . 'ip -4 -o addr show 2>/dev/null | awk \'{print "addr", $2, $4}\'';
        $r = $ssh->run($node, $probe, null, null, 60);
        if ($r->exit === 255) {
            $out->writeln("<error>{$node['name']}: SSH failed: " . $r->tail(2) . '</error>');
            return self::FAIL;
        }
        $map = ['haproxy' => 'lb', 'mariadb' => 'db', 'mysql' => 'db', 'mysqld' => 'db', 'postgresql' => 'db', 'valkey' => 'cache', 'valkey-server' => 'cache', 'redis' => 'cache', 'redis-server' => 'cache',
            'nginx' => 'web', 'apache2' => 'web', 'httpd' => 'web', 'php-fpm' => 'web', 'nfs-server' => 'storage', 'nfs-kernel-server' => 'storage', 'postfix' => 'mail', 'prometheus-node-exporter' => 'monitor', 'node_exporter' => 'monitor'];
        $roles = [];
        $address = '';
        foreach (preg_split('/\R/', $r->out) ?: [] as $line) {
            $p = explode(' ', trim($line));
            if ($p[0] === 'unit' && isset($map[$p[1] ?? ''])) {
                $roles[] = $map[$p[1]];
            }
            if ($p[0] === 'addr' && isset($p[2]) && ($p[1] === ($inv->data['network']['interface'] ?? 'wg-exp') || ($address === '' && preg_match('/^(10\.|172\.(1[6-9]|2\d|3[01])\.|192\.168\.)/', $p[2]) && $p[1] !== 'lo'))) {
                $address = explode('/', $p[2])[0];
            }
        }
        $roles = array_values(array_unique($roles));
        if ($roles === []) {
            $out->writeln("<error>{$node['name']}: no role found (none of haproxy, mariadb/mysql/postgresql, valkey/redis, nginx/apache/php-fpm, nfs, postfix, node exporter runs)</error>");
            return self::FAIL;
        }
        $node['roles'] = $roles;
        if ($address !== '') {
            $node['address'] = $address;
        }
        $node['adopted'] = gmdate('Y-m-d\TH:i:s\Z');
        $inv->putNode($node);
        $inv->save();
        $out->writeln("PASS: adopted {$node['name']}: roles " . implode(', ', $roles) . ($address !== '' ? ", address $address" : '') . ' (nothing changed there; cluster plan shows what apply would do)');
        return self::PASS;
    }
}
