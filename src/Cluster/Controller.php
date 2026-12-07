<?php

declare(strict_types=1);

namespace Exponential\Installer\Cluster;

use Exponential\Installer\Recipe\RecipeRepository;
use Exponential\Installer\Run\Journal;
use Symfony\Component\Process\Process;

/**
 * Applies a cluster file from the controller, agentless, over SSH.
 *
 * Phases, in this order: network (WireGuard mesh, or nothing on an existing network), then db, then cache, storage,
 * search, queue, mail and monitor, then web, then lb. Within a phase every node runs in parallel, except that the first web
 * node runs before the other web nodes (it installs Exponential; the others join with its installation, waves()). Each node runs the
 * role's recipe node-<role> with its own exp-install (installer.sh --bootstrap puts PHP and the verified launcher
 * there), so every step is checked first, applied only when needed and journaled on the node with its undo. After a
 * phase the controller verifies it (the same recipe as a plan: every step reports done). When a node fails, the
 * phase's runs on the other nodes are rolled back (exp-install rollback <run>), earlier phases stay, and the apply
 * stops. Every event goes to the controller journal (journal.jsonl in the cluster folder), which is copied to each
 * node afterwards, and the cluster's state is written to the database primary (table exp_cluster_state).
 */
final class Controller
{
    public const PHASES = [['network'], ['db'], ['cache', 'storage', 'search', 'queue', 'mail', 'monitor'], ['web'], ['lb']];
    /** Where a node keeps the cluster's files: its secrets environment and the mirrored journal. */
    public const NODE_DIR = '/etc/exp-install/cluster';
    public const NODE_STATE = '/var/lib/exp-install/cluster';

    /** @var \Closure(string):void */
    private \Closure $say;

    public function __construct(
        private Inventory $inv,
        private Ssh $ssh,
        private Secrets $secrets,
        private RecipeRepository $recipes,
        private string $base,
        ?\Closure $say = null,
        private string $channel = 'stable',
    ) {
        $this->say = $say ?? fn (string $l) => null;
    }

    /**
     * The plan: per phase, per node, the recipe and its parameters (no secret values; those are named only).
     *
     * @return list<array{phase:string,node:string,recipe:string,set:array<string,string>,secrets:list<string>}>
     */
    public function plan(): array
    {
        $errors = $this->inv->validate(true);
        if ($errors !== []) {
            throw new \RuntimeException("The cluster cannot be applied yet:\n  - " . implode("\n  - ", $errors));
        }
        $out = [];
        foreach (self::PHASES as $roles) {
            foreach ($this->inv->nodes() as $node) {
                foreach ($roles as $role) {
                    if ($role === 'network') {
                        if (($this->inv->data['network']['mode'] ?? '') === 'wireguard') {
                            $out[] = ['phase' => 'network', 'node' => (string) $node['name'], 'recipe' => 'cluster-network', 'set' => $this->networkSet($node), 'secrets' => ['wg_private']];
                        }
                        continue;
                    }
                    if (!in_array($role, (array) $node['roles'], true)) {
                        continue;
                    }
                    $recipe = $this->inv->recipeFor($role);
                    if (!$this->recipes->has($recipe)) {
                        throw new \RuntimeException("No recipe $recipe for the role $role on {$node['name']} (add recipes/$recipe.yaml, or name another in the cluster file's recipes.$role)");
                    }
                    $params = $this->recipes->get($recipe)->parameters();
                    $vars = $this->inv->vars($node, $role);
                    $set = array_intersect_key($vars, $params);
                    $secrets = array_keys(array_filter($params, fn ($d) => ($d['type'] ?? '') === 'secret'));
                    $out[] = ['phase' => $role, 'node' => (string) $node['name'], 'recipe' => $recipe, 'set' => $set, 'secrets' => $secrets];
                }
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $node @return array<string,string> */
    private function networkSet(array $node): array
    {
        $net = (array) $this->inv->data['network'];
        $peers = [];
        foreach ($this->inv->nodes() as $peer) {
            if ($peer['name'] === $node['name']) {
                continue;
            }
            $pub = Secrets::wireguardPublic($this->secrets->get('wg_private_' . $peer['name']));
            $peers[] = "[Peer]\n# {$peer['name']}\nPublicKey = $pub\nEndpoint = " . self::endpoint((string) $peer['host'], (int) ($net['port'] ?? 51820))
                . "\nAllowedIPs = " . $this->inv->address($peer) . "/32\nPersistentKeepalive = 25\n";
        }
        return [
            'interface' => (string) ($net['interface'] ?? 'wg-exp'),
            'address' => $this->inv->address($node) . '/' . explode('/', (string) $net['cidr'])[1],
            'listen_port' => (string) ($net['port'] ?? 51820),
            'peers' => implode("\n", $peers),
        ];
    }

    private static function endpoint(string $host, int $port): string
    {
        return (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[$host]" : $host) . ':' . $port;
    }

    /** First contact: host keys pinned (or checked against the file), the key authorized, exp-install on the node. */
    public function prepare(array $node, string $installerSh): string
    {
        if (!$this->ssh->pinned($node)) {
            if (empty($node['host_key'])) {
                throw new \RuntimeException("{$node['name']}: its host key is not pinned (exp-install cluster trust {$node['name']})");
            }
            $this->ssh->pin($node, (string) $node['host_key']);
        }
        $r = $this->ssh->run($node, 'EXP_INSTALL_TELEMETRY=0 EXP_INSTALL_BASE=' . escapeshellarg($this->base) . ' EXP_INSTALL_CHANNEL=' . escapeshellarg($this->channel) . ' sh -s -- --bootstrap --plain', $installerSh, null, 900);
        if (!$r->ok()) {
            throw new \RuntimeException("{$node['name']}: bootstrap failed: " . $r->tail(4));
        }
        $env = Secrets::envFile($this->secrets->forNode($this->inv, $node));
        $file = self::NODE_DIR . '/' . $this->inv->name() . '.env';
        $w = $this->ssh->run($node, 'umask 077; mkdir -p ' . self::NODE_DIR . ' && cat > ' . escapeshellarg($file . '.tmp') . ' && mv ' . escapeshellarg($file . '.tmp') . ' ' . escapeshellarg($file), $env, null, 60);
        if (!$w->ok()) {
            throw new \RuntimeException("{$node['name']}: cannot write its secrets: " . $w->tail(2));
        }
        return 'ready';
    }

    /**
     * The remote command for one item: the node's secrets sourced into the environment (the recipe parameters read
     * them through their env), then exp-install with the cluster's facts as --set.
     *
     * @param array{recipe:string,set:array<string,string>} $item
     */
    public function remote(array $item, string $verb = 'apply'): string
    {
        $env = escapeshellarg(self::NODE_DIR . '/' . $this->inv->name() . '.env');
        $cmd = 'set -a; [ -f ' . $env . ' ] && . ' . $env . '; set +a; EXP_INSTALL_TELEMETRY=0 "$HOME/.exp-install/bin/exp-install" ' . $verb . ' ' . escapeshellarg($item['recipe']) . ' --yes --json';
        foreach ($item['set'] as $k => $v) {
            $cmd .= ' --set ' . escapeshellarg("$k=$v");
        }
        return $cmd;
    }

    /**
     * Runs one phase on its nodes in parallel. Returns per node: ok, run id, the JSON result's error.
     *
     * @param list<array{phase:string,node:string,recipe:string,set:array<string,string>,secrets:list<string>}> $items
     * @return array<string,array{ok:bool,run:string,error:string,steps:array<string,mixed>}>
     */
    public function runParallel(array $items, string $verb, float $timeout = 3600.0): array
    {
        $procs = [];
        foreach ($items as $i => $item) {
            $node = $this->inv->node($item['node']);
            if ($node === null) {
                continue;
            }
            $p = new Process($this->ssh->argv($node, $this->remote($item, $verb)), null, null, null, $timeout);
            $p->start();
            $procs[$i] = $p;
            ($this->say)("  {$item['node']}: $verb {$item['recipe']} (started)");
        }
        $results = [];
        $last = microtime(true);
        while ($procs !== []) {
            foreach ($procs as $i => $p) {
                if ($p->isRunning()) {
                    continue;
                }
                $item = $items[$i];
                $results[$item['node'] . '/' . $item['recipe']] = self::parse($p->getOutput(), $p->getErrorOutput(), (int) $p->getExitCode());
                $r = $results[$item['node'] . '/' . $item['recipe']];
                ($this->say)(sprintf('  %s: %s %s %s', $item['node'], $verb, $item['recipe'], $r['ok'] ? 'ok' : 'FAILED: ' . $r['error']));
                unset($procs[$i]);
            }
            if ($procs !== [] && microtime(true) - $last > 15) {
                ($this->say)('  ... still running: ' . implode(', ', array_map(fn ($i) => $items[$i]['node'], array_keys($procs))));
                $last = microtime(true);
            }
            usleep(200000);
        }
        return $results;
    }

    /** @return array{ok:bool,run:string,error:string,steps:array<string,mixed>,actions?:array<string,string>} */
    public static function parse(string $out, string $err, int $exit): array
    {
        $start = strpos($out, "{\n");
        $json = $start === false ? null : json_decode(substr($out, $start), true);
        if (!is_array($json)) {
            $tail = array_slice(array_filter(array_map('trim', preg_split('/\R/', $err . "\n" . $out) ?: [])), -3);
            return ['ok' => false, 'run' => '', 'error' => "exit $exit: " . implode(' | ', $tail), 'steps' => []];
        }
        $res = (array) ($json['result'] ?? []);
        return [
            'ok' => (bool) ($json['ok'] ?? false) && $exit === 0,
            'run' => (string) ($res['run'] ?? ''),
            'error' => (string) ($res['error'] ?? ($json['ok'] ?? false ? '' : "exit $exit")),
            'steps' => (array) ($res['steps'] ?? []),
            'actions' => array_column((array) ($res['plan']['steps'] ?? []), 'action', 'id'),
        ];
    }

    /**
     * Verified when a plan of the same recipe has nothing left to do: every step reports done, except steps that
     * always act (a service restarted or reloaded, an HTTP check, a login check).
     *
     * @param array{steps:array<string,mixed>,actions?:array<string,string>} $planResult
     * @return list<string> the steps still to do
     */
    public static function pending(array $planResult): array
    {
        $left = [];
        foreach ($planResult['steps'] as $id => $s) {
            if (($s['state'] ?? '') === 'skip') {
                continue;
            }
            if (in_array($planResult['actions'][$id] ?? '', ['service.systemd', 'http.check', 'admin.login'], true)) {
                continue;
            }
            $detail = trim((string) ($s['detail'] ?? ''));
            $left[] = (string) $id . ($detail !== '' ? " ($detail)" : '');
        }
        return $left;
    }

    /**
     * Applies the whole cluster. Returns true when every phase applied and verified.
     *
     * @param list<string> $only node names (empty: all)
     */
    public function apply(Journal $journal, string $installerSh, array $only = [], bool $rollback = true): bool
    {
        $plan = array_values(array_filter($this->plan(), fn ($i) => $only === [] || in_array($i['node'], $only, true)));
        $journal->log('apply', ['nodes' => array_values(array_unique(array_column($plan, 'node'))), 'items' => count($plan)]);
        // prepare every node in parallel is not worth the complexity: bootstrap is cached after the first time
        foreach (array_unique(array_column($plan, 'node')) as $name) {
            $node = $this->inv->node($name);
            ($this->say)("prepare $name ({$node['host']})");
            $this->prepare((array) $node, $installerSh);
            $journal->log('prepared', ['node' => $name]);
        }
        foreach (self::PHASES as $roles) {
            $items = array_values(array_filter($plan, fn ($i) => in_array($i['phase'], $roles, true)));
            if ($items === []) {
                continue;
            }
            $phase = implode('+', array_unique(array_column($items, 'phase')));
            ($this->say)("phase $phase: " . count($items) . ' run(s)');
            $results = [];
            foreach ($this->waves($items) as $wave) {
                $results += $this->runParallel($wave, 'apply');
                if (array_filter($results, fn ($r) => !$r['ok']) !== []) {
                    break;
                }
            }
            foreach ($results as $key => $r) {
                $journal->log($r['ok'] ? 'applied' : 'failed', ['phase' => $phase, 'what' => $key, 'run' => $r['run'], 'error' => $r['error']]);
            }
            $failed = array_filter($results, fn ($r) => !$r['ok']);
            if ($failed === []) {
                $verify = $this->runParallel($items, 'plan', 600);
                foreach ($verify as $key => $r) {
                    $left = $r['ok'] ? self::pending($r) : ['(the plan failed: ' . $r['error'] . ')'];
                    $journal->log($left === [] ? 'verified' : 'unverified', ['phase' => $phase, 'what' => $key, 'left' => $left]);
                    if ($left !== []) {
                        ($this->say)("  $key: not verified, still to do: " . implode(', ', $left));
                    }
                    if ($left !== []) {
                        $failed[$key] = ['ok' => false, 'run' => $results[$key]['run'] ?? '', 'error' => 'not verified: ' . implode(', ', $left), 'steps' => []];
                    }
                }
            }
            if ($failed === [] && $phase === 'network') {
                foreach ($this->meshCheck() as $node => $why) {
                    $journal->log('unverified', ['phase' => $phase, 'what' => $node, 'left' => [$why]]);
                    $failed[$node] = ['ok' => false, 'run' => '', 'error' => $why, 'steps' => []];
                }
            }
            if ($failed !== []) {
                if ($rollback) {
                    $this->rollback($items, $results, $journal);
                }
                $journal->log('stopped', ['phase' => $phase, 'failed' => array_keys($failed)]);
                return false;
            }
        }
        $journal->log('done', ['nodes' => count(array_unique(array_column($plan, 'node')))]);
        return true;
    }

    /**
     * The runs of a phase in the order they may start: the first web node installs Exponential and writes the join
     * bundle that every further web node unpacks, so it runs alone before the others. Within a wave a node runs one
     * recipe at a time (two roles of one node, such as storage and cache, would share its package manager's lock):
     * its second recipe goes to the next wave. Every node runs in parallel with the others.
     *
     * @param list<array{phase:string,node:string,recipe:string,set:array<string,string>,secrets:list<string>}> $items
     * @return list<list<array{phase:string,node:string,recipe:string,set:array<string,string>,secrets:list<string>}>>
     */
    public function waves(array $items): array
    {
        $web = $this->inv->withRole('web');
        $first = $web !== [] ? (string) $web[0]['name'] : '';
        $lead = array_values(array_filter($items, fn ($i) => $i['phase'] === 'web' && $i['node'] === $first));
        $rest = array_values(array_filter($items, fn ($i) => !($i['phase'] === 'web' && $i['node'] === $first)));
        $out = [];
        foreach ([$lead, $rest] as $group) {
            $waves = [];
            $seen = [];
            foreach ($group as $item) {
                $k = $seen[$item['node']] = ($seen[$item['node']] ?? -1) + 1;
                $waves[$k][] = $item;
            }
            foreach ($waves as $w) {
                $out[] = $w;
            }
        }
        return $out;
    }

    /**
     * Every node reaches every other node's private address (the mesh works both ways).
     *
     * @return array<string,string> node => what failed; empty when all answer
     */
    public function meshCheck(): array
    {
        $bad = [];
        foreach ($this->inv->nodes() as $node) {
            $peers = array_map(fn ($p) => $this->inv->address($p), array_filter($this->inv->nodes(), fn ($p) => $p['name'] !== $node['name']));
            if ($peers === []) {
                continue;
            }
            $cmd = 'rc=0; for a in ' . implode(' ', array_map('escapeshellarg', $peers)) . '; do ok=no; for i in 1 2 3 4 5 6 7 8 9 10; do if ping -c1 -W2 "$a" >/dev/null 2>&1; then ok=yes; break; fi; sleep 1; done; [ $ok = yes ] || { echo "no answer from $a"; rc=1; }; done; exit $rc';
            $r = $this->ssh->run($node, $cmd, null, null, 300);
            ($this->say)("  mesh {$node['name']}: " . ($r->ok() ? 'every peer answers' : trim($r->out)));
            if (!$r->ok()) {
                $bad[(string) $node['name']] = 'mesh: ' . trim($r->out . ' ' . $r->err);
            }
        }
        return $bad;
    }

    /**
     * @param list<array{phase:string,node:string,recipe:string,set:array<string,string>,secrets:list<string>}> $items
     * @param array<string,array{ok:bool,run:string,error:string,steps:array<string,mixed>}> $results
     */
    private function rollback(array $items, array $results, Journal $journal): void
    {
        foreach ($items as $item) {
            $key = $item['node'] . '/' . $item['recipe'];
            $run = $results[$key]['run'] ?? '';
            if (!($results[$key]['ok'] ?? false) || $run === '') {
                continue;
            }
            $node = (array) $this->inv->node($item['node']);
            ($this->say)("  roll back {$item['node']}: run $run");
            // the node's secrets in the environment, as for the run itself: an undo may need one (dropping an install's tables)
            $env = escapeshellarg(self::NODE_DIR . '/' . $this->inv->name() . '.env');
            $r = $this->ssh->run($node, 'set -a; [ -f ' . $env . ' ] && . ' . $env . '; set +a; "$HOME/.exp-install/bin/exp-install" rollback ' . escapeshellarg($run) . ' --yes --plain', null, null, 1800);
            $journal->log($r->ok() ? 'rolled-back' : 'rollback-failed', ['what' => $key, 'run' => $run, 'error' => $r->ok() ? '' : $r->tail(2)]);
        }
    }

    /** Copies the controller journal to every node (NODE_STATE/<cluster>/journal.jsonl), 0600. */
    public function mirror(Journal $journal): void
    {
        $data = (string) @file_get_contents($journal->file);
        foreach ($this->inv->nodes() as $node) {
            $dir = self::NODE_STATE . '/' . $this->inv->name();
            $r = $this->ssh->run($node, 'umask 077; mkdir -p ' . escapeshellarg($dir) . ' && cat > ' . escapeshellarg("$dir/journal.jsonl"), $data, null, 60);
            ($this->say)("  journal -> {$node['name']}: " . ($r->ok() ? 'ok' : 'FAILED ' . $r->tail(1)));
        }
    }

    /**
     * The cluster's state in its database (the primary), for the admin's cluster view: one row per node with its
     * roles, address and last result. MariaDB/MySQL only for now; skipped without a db node.
     *
     * @param array<string,string> $lastResult node => ok|failed
     */
    public function recordState(array $lastResult): string
    {
        $db = $this->inv->withRole('db');
        if ($db === [] || ($this->inv->data['database']['engine'] ?? 'mariadb') === 'postgresql') {
            return 'skipped (no MariaDB/MySQL db node)';
        }
        $name = (string) ($this->inv->data['database']['name'] ?? 'exponential');
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            return 'skipped (database name)';
        }
        $q = fn (string $s) => "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $s) . "'";
        $sql = "CREATE TABLE IF NOT EXISTS `$name`.exp_cluster_state (cluster VARCHAR(32) NOT NULL, node VARCHAR(32) NOT NULL, roles VARCHAR(255) NOT NULL, address VARCHAR(64) NOT NULL, result VARCHAR(16) NOT NULL, updated DATETIME NOT NULL, PRIMARY KEY (cluster, node));\n";
        foreach ($this->inv->nodes() as $n) {
            $sql .= "REPLACE INTO `$name`.exp_cluster_state VALUES (" . implode(', ', [$q($this->inv->name()), $q((string) $n['name']), $q(implode(',', (array) $n['roles'])), $q($this->inv->address($n)), $q($lastResult[$n['name']] ?? 'unknown'), 'UTC_TIMESTAMP()']) . ");\n";
        }
        $r = $this->ssh->run($db[0], 'mysql', $sql, null, 60);
        return $r->ok() ? 'written to ' . $db[0]['name'] : 'not written: ' . $r->tail(1);
    }
}
