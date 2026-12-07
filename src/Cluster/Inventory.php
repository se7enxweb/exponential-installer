<?php

declare(strict_types=1);

namespace Exponential\Installer\Cluster;

use Symfony\Component\Yaml\Yaml;

/**
 * The cluster file (YAML, schema/cluster.schema.json): the nodes, their roles, how the controller reaches them over
 * SSH, the private network and the database topology. It never holds a secret: passwords and keys live in the
 * encrypted bundle beside it (Secrets). Built and edited by `exp-install cluster edit` or by hand.
 *
 * The cluster's folder (Inventory::dir) holds cluster.yaml, the controller's SSH key, the pinned known_hosts, the
 * secret bundle and its key, and the controller journal; 0700, every file 0600.
 */
final class Inventory
{
    /** The roles a node can have; each is the recipe node-<role>, so a role is extended by a recipe, not by code. */
    public const ROLES = ['web', 'db', 'cache', 'lb', 'storage', 'search', 'queue', 'mail', 'monitor'];
    public const TOPOLOGIES = ['single', 'replication', 'galera', 'patroni'];
    /** Topologies the installer applies today; the others are planned (14.10) and refused with that reason. */
    public const APPLIED_TOPOLOGIES = ['single', 'replication'];
    /**
     * Why a planned topology is refused (decision of 2026-12-06, docs/en/cluster.md "Database topologies"): each needs
     * more than a recipe that can be checked, applied and undone step by step, and a half-made one loses data.
     */
    public const PLANNED_WHY = [
        'galera' => 'Galera needs three or more db nodes, a bootstrap of the first one (galera_new_cluster) and a recovery path after a full stop or a lost quorum (the node with the newest seqno starts first); exp-install cannot yet undo or re-run that safely. Use replication.',
        'patroni' => 'Patroni needs a consensus store (etcd, three members), Patroni itself from upstream packages, PgBouncer and a proxy that follows the leader, and a fail-over drill to prove it; none of these is a recipe yet. Use one PostgreSQL db node, or MariaDB with replication.',
    ];

    /** @param array<string,mixed> $data */
    public function __construct(public array $data, public readonly string $file)
    {
    }

    /** The clusters' home: $XDG_CONFIG_HOME/exp-install/clusters, or ~/.config/exp-install/clusters. */
    public static function home(): string
    {
        $base = getenv('XDG_CONFIG_HOME') ?: ((getenv('HOME') ?: getenv('USERPROFILE') ?: sys_get_temp_dir()) . '/.config');
        return rtrim($base, '/\\') . '/exp-install/clusters';
    }

    /** A cluster by name (in home()) or by the path of its cluster.yaml or folder. */
    public static function locate(string $nameOrPath): string
    {
        if (str_contains($nameOrPath, '/') || str_contains($nameOrPath, '\\') || str_ends_with($nameOrPath, '.yaml')) {
            return is_dir($nameOrPath) ? rtrim($nameOrPath, '/\\') . '/cluster.yaml' : $nameOrPath;
        }
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $nameOrPath)) {
            throw new \InvalidArgumentException("A cluster name is lower case letters, digits and dashes (up to 32), not '$nameOrPath'");
        }
        return self::home() . "/$nameOrPath/cluster.yaml";
    }

    public static function create(string $file, string $name): self
    {
        return new self([
            'schema' => 1,
            'name' => $name,
            'ssh' => ['user' => 'root', 'port' => 22, 'key' => 'id_ed25519'],
            'network' => ['mode' => 'wireguard', 'cidr' => '10.88.0.0/24', 'port' => 51820, 'interface' => 'wg-exp'],
            'database' => ['engine' => 'mariadb', 'topology' => 'single', 'name' => 'exponential', 'user' => 'exponential'],
            // a role's recipe; a role not listed runs node-<role>
            'recipes' => ['db' => 'node-db-mariadb'],
            'nodes' => [],
        ], $file);
    }

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new \InvalidArgumentException("No cluster file $file (exp-install cluster init <name> makes one)");
        }
        $data = Yaml::parseFile($file);
        if (!is_array($data)) {
            throw new \InvalidArgumentException("$file is not a cluster file");
        }
        $inv = new self($data, $file);
        $errors = $inv->validate();
        if ($errors !== []) {
            throw new \InvalidArgumentException("$file:\n  - " . implode("\n  - ", $errors));
        }
        return $inv;
    }

    public function dir(): string
    {
        return dirname($this->file);
    }

    public function name(): string
    {
        return (string) $this->data['name'];
    }

    public function save(): void
    {
        $errors = $this->validate();
        if ($errors !== []) {
            throw new \InvalidArgumentException("Not saved:\n  - " . implode("\n  - ", $errors));
        }
        $dir = $this->dir();
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new \RuntimeException("Cannot create $dir");
        }
        @chmod($dir, 0700);
        $yaml = "# Exponential cluster file (exp-install cluster edit; schema/cluster.schema.json). No secrets here:\n"
            . "# passwords and keys are in secrets.box beside it, encrypted.\n" . Yaml::dump($this->data, 6, 2);
        $tmp = $this->file . '.tmp';
        file_put_contents($tmp, $yaml);
        @chmod($tmp, 0600);
        rename($tmp, $this->file);
    }

    /** @return list<array<string,mixed>> */
    public function nodes(): array
    {
        return array_values(array_filter((array) ($this->data['nodes'] ?? []), 'is_array'));
    }

    /** @return array<string,mixed>|null */
    public function node(string $name): ?array
    {
        foreach ($this->nodes() as $n) {
            if (($n['name'] ?? '') === $name) {
                return $n;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $node */
    public function putNode(array $node): void
    {
        $nodes = $this->nodes();
        foreach ($nodes as $i => $n) {
            if ($n['name'] === $node['name']) {
                $nodes[$i] = $node + $n;
                $this->data['nodes'] = $nodes;
                return;
            }
        }
        $nodes[] = $node;
        $this->data['nodes'] = $nodes;
    }

    public function removeNode(string $name): bool
    {
        $before = count($this->nodes());
        $this->data['nodes'] = array_values(array_filter($this->nodes(), fn ($n) => $n['name'] !== $name));
        return count($this->data['nodes']) < $before;
    }

    /** The recipe a role runs: the cluster file's recipes.<role>, else node-<role>. */
    public function recipeFor(string $role): string
    {
        return (string) ($this->data['recipes'][$role] ?? 'node-' . $role);
    }

    /** @return list<array<string,mixed>> nodes with the role, in file order */
    public function withRole(string $role): array
    {
        return array_values(array_filter($this->nodes(), fn ($n) => in_array($role, (array) ($n['roles'] ?? []), true)));
    }

    /**
     * The private address of a node: given (an existing network) or assigned in the WireGuard network by its place
     * in the file (.1 for the first node). A node keeps its address once written (assignAddresses).
     *
     * @param array<string,mixed> $node
     */
    public function address(array $node): string
    {
        if (!empty($node['address'])) {
            return (string) $node['address'];
        }
        return (string) $node['host'];
    }

    /** WireGuard: every node without an address gets the next free one in the network's range. */
    public function assignAddresses(): void
    {
        if (($this->data['network']['mode'] ?? '') !== 'wireguard') {
            return;
        }
        [$base, $bits] = explode('/', (string) $this->data['network']['cidr']) + [1 => '24'];
        $start = ip2long($base);
        $size = 2 ** (32 - (int) $bits);
        $used = array_filter(array_map(fn ($n) => (string) ($n['address'] ?? ''), $this->nodes()));
        $nodes = $this->nodes();
        foreach ($nodes as $i => $n) {
            if (!empty($n['address'])) {
                continue;
            }
            for ($k = 1; $k < $size - 1; $k++) {
                $ip = long2ip((int) $start + $k);
                if (!in_array($ip, $used, true)) {
                    $nodes[$i]['address'] = $ip;
                    $used[] = $ip;
                    break;
                }
            }
        }
        $this->data['nodes'] = $nodes;
    }

    /**
     * What a role's recipe may be given: the cluster's facts as parameters. A recipe takes the ones it declares, so a
     * new role is a recipe node-<role> that declares the names it needs (exp-install recipe show node-web).
     *
     * @param array<string,mixed> $node
     * @return array<string,string>
     */
    public function vars(array $node, string $role): array
    {
        $addr = fn (array $list) => implode(',', array_map(fn ($n) => $this->address($n), $list));
        $db = $this->withRole('db');
        $dbIndex = array_search($node['name'], array_column($db, 'name'), true);
        $database = (array) ($this->data['database'] ?? []);
        $network = (array) ($this->data['network'] ?? []);
        $exp = (array) ($this->data['exponential'] ?? []);
        $port = (int) ($exp['port'] ?? 8087);
        $web = $this->withRole('web');
        $lb = $this->withRole('lb');
        $share = rtrim((string) ($exp['share'] ?? '/mnt/exp-share'), '/');
        $path = (string) ($exp['path'] ?? '/var/www/exponential');
        return [
            'cluster' => $this->name(),
            'node' => (string) $node['name'],
            'role' => $role,
            'address' => $this->address($node),
            'network_cidr' => ($network['mode'] ?? '') === 'wireguard' ? (string) $network['cidr'] : (string) ($network['cidr'] ?? ''),
            'web_nodes' => $addr($this->withRole('web')),
            'backends' => implode(',', array_map(fn ($n) => $this->address($n) . ':' . $port, $this->withRole('web'))),
            'db_host' => $db !== [] ? $this->address($db[0]) : '',
            'db_nodes' => $addr($db),
            'db_engine' => (string) ($database['engine'] ?? 'mariadb'),
            'db_topology' => (string) ($database['topology'] ?? 'single'),
            'db_name' => (string) ($database['name'] ?? 'exponential'),
            'db_user' => (string) ($database['user'] ?? 'exponential'),
            'db_role' => $dbIndex === false ? '' : ($dbIndex === 0 ? 'primary' : 'replica'),
            'db_server_id' => $dbIndex === false ? '0' : (string) ($dbIndex + 1),
            'cache_host' => ($c = $this->withRole('cache')) !== [] ? $this->address($c[0]) : '',
            // the storage node's private address, or an NFS server the cluster does not manage (exponential.storage_host)
            'storage_host' => (string) ($exp['storage_host'] ?? (($s = $this->withRole('storage')) !== [] ? $this->address($s[0]) : '')),
            'storage_export' => (string) ($exp['export'] ?? '/srv/exp-share/' . $this->name()),
            'exponential_version' => (string) ($exp['version'] ?? ''),
            'exponential_path' => $path,
            'path' => $path,
            'port' => (string) $port,
            // web nodes: the first one installs Exponential, every further one joins with its installation
            'web_first' => $web !== [] && $web[0]['name'] === $node['name'] ? '1' : '0',
            'share_path' => $share,
            // how the web nodes mount the export: NFSv4 by default; nfs with vers=3 where the server cannot serve v4
            'share_type' => (string) ($exp['share_type'] ?? 'nfs4'),
            'share_options' => (string) ($exp['share_options'] ?? 'rw,hard,_netdev,noatime'),
            'join_bundle' => $share . '/join/' . $this->name() . '.tar.gz',
            // the site's address: the cluster file's exponential.url, else the first load balancer
            'site_url' => rtrim((string) ($exp['url'] ?? ($lb !== [] ? 'http://' . self::urlHost((string) $lb[0]['host']) : 'http://' . self::urlHost($this->address($node)) . ':' . $port)), '/'),
            'local_url' => 'http://' . self::urlHost($this->address($node)) . ':' . $port,
            'stack' => (string) ($exp['stack'] ?? 'apache-fpm'),
            'install' => self::flag($exp['install'] ?? true) ? '1' : '0',
            'db_type' => ($database['engine'] ?? 'mariadb') === 'postgresql' ? 'pgsql' : 'mysql',
            // sessions: in Valkey on the cache node (PHP's redis handler in the site's PHP-FPM pool), seen by every web
            // node; local: PHP's files on the node (one web node only)
            'sessions' => (string) ($exp['sessions'] ?? ($this->withRole('cache') !== [] ? 'valkey' : 'local')),
        ];
    }

    /** Settings `exp-install cluster set <key>=<value>` may change (validate() checks the values). */
    public const SETTABLE = ['exponential.install', 'exponential.version', 'exponential.path', 'exponential.port', 'exponential.url',
        'exponential.stack', 'exponential.share', 'exponential.share_type', 'exponential.share_options', 'exponential.export', 'exponential.storage_host', 'exponential.sessions', 'database.name', 'database.user', 'database.engine', 'database.topology'];

    /** Sets one of SETTABLE ('' removes it, back to the default). */
    public function set(string $key, string $value): void
    {
        if (!in_array($key, self::SETTABLE, true)) {
            throw new \InvalidArgumentException("Not a setting: $key (" . implode(', ', self::SETTABLE) . ')');
        }
        [$a, $b] = explode('.', $key, 2);
        if ($value === '') {
            unset($this->data[$a][$b]);
            return;
        }
        $this->data[$a][$b] = match ($key) {
            'exponential.install' => self::flag($value),
            'exponential.port' => (int) $value,
            default => $value,
        };
    }

    public static function flag(mixed $v): bool
    {
        return is_bool($v) ? $v : !in_array(strtolower(trim((string) $v)), ['0', 'no', 'false', 'off', ''], true);
    }

    private static function urlHost(string $host): string
    {
        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[$host]" : $host;
    }

    /**
     * What is wrong, empty when the file is good. $forApply adds what only matters for running it (a file being
     * built may lack its second db node, or name a topology that is planned).
     *
     * @return list<string>
     */
    public function validate(bool $forApply = false): array
    {
        $e = [];
        $d = $this->data;
        if (($d['schema'] ?? null) !== 1) {
            $e[] = 'schema: must be 1';
        }
        if (!is_string($d['name'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $d['name'])) {
            $e[] = 'name: lower case letters, digits and dashes';
        }
        $mode = $d['network']['mode'] ?? '';
        if (!in_array($mode, ['wireguard', 'existing'], true)) {
            $e[] = 'network.mode: wireguard or existing';
        }
        if ($mode === 'wireguard' && !preg_match('#^(\d{1,3}\.){3}\d{1,3}/(1[6-9]|2[0-9])$#', (string) ($d['network']['cidr'] ?? ''))) {
            $e[] = 'network.cidr: an IPv4 range /16 to /29, such as 10.88.0.0/24';
        }
        $topology = $d['database']['topology'] ?? 'single';
        if (!in_array($topology, self::TOPOLOGIES, true)) {
            $e[] = 'database.topology: one of ' . implode(', ', self::TOPOLOGIES);
        }
        if (!in_array($d['database']['engine'] ?? 'mariadb', ['mariadb', 'mysql', 'postgresql'], true)) {
            $e[] = 'database.engine: mariadb, mysql or postgresql';
        }
        foreach ((array) ($d['recipes'] ?? []) as $role => $recipe) {
            if (!in_array($role, self::ROLES, true) || !is_string($recipe) || !preg_match('/^[a-z][a-z0-9-]*$/', $recipe)) {
                $e[] = "recipes.$role: a role and a recipe name";
            }
        }
        if ($forApply && !in_array($topology, self::APPLIED_TOPOLOGIES, true)) {
            $e[] = "database.topology $topology is planned, not applied yet (single or replication today): " . self::PLANNED_WHY[$topology];
        }
        $names = [];
        $hosts = [];
        foreach ((array) ($d['nodes'] ?? []) as $i => $n) {
            $at = 'nodes[' . $i . ']';
            if (!is_array($n)) {
                $e[] = "$at: a mapping";
                continue;
            }
            $name = (string) ($n['name'] ?? '');
            if (!preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/', $name)) {
                $e[] = "$at.name: lower case letters, digits and dashes";
            } elseif (in_array($name, $names, true)) {
                $e[] = "$at.name: $name is used twice";
            }
            $names[] = $name;
            $host = (string) ($n['host'] ?? '');
            if (!preg_match('/^[A-Za-z0-9.:-]+$/', $host)) {
                $e[] = "$at.host: a host name or address";
            } elseif (in_array($host . ':' . ($n['port'] ?? ''), $hosts, true)) {
                $e[] = "$at.host: $host is used twice";
            }
            $hosts[] = $host . ':' . ($n['port'] ?? '');
            $roles = (array) ($n['roles'] ?? []);
            if ($roles === []) {
                $e[] = "$at.roles: at least one of " . implode(', ', self::ROLES);
            }
            foreach ($roles as $r) {
                if (!in_array($r, self::ROLES, true)) {
                    $e[] = "$at.roles: '$r' is not a role (" . implode(', ', self::ROLES) . ')';
                }
            }
            if ($mode === 'existing' && empty($n['address'])) {
                $e[] = "$at.address: the node's address in the existing private network";
            }
            if (isset($n['address']) && $n['address'] !== '' && !filter_var($n['address'], FILTER_VALIDATE_IP)) {
                $e[] = "$at.address: an IP address";
            }
            if (isset($n['host_key']) && !preg_match('#^SHA256:[A-Za-z0-9+/]{43}$#', (string) $n['host_key'])) {
                $e[] = "$at.host_key: a SHA256 fingerprint as ssh-keygen -l prints it";
            }
            if (isset($n['port']) && ((int) $n['port'] < 1 || (int) $n['port'] > 65535)) {
                $e[] = "$at.port: 1-65535";
            }
        }
        $exp = (array) ($d['exponential'] ?? []);
        if (isset($exp['stack']) && !in_array($exp['stack'], ['apache-fpm', 'nginx-fpm'], true)) {
            $e[] = 'exponential.stack: apache-fpm or nginx-fpm (the stacks a cluster web node serves with the cluster gateway)';
        }
        if (isset($exp['share_type']) && !in_array($exp['share_type'], ['nfs4', 'nfs'], true)) {
            $e[] = 'exponential.share_type: nfs4 or nfs';
        }
        if (isset($exp['share_options']) && !preg_match('/^[A-Za-z0-9_=,.-]+$/', (string) $exp['share_options'])) {
            $e[] = 'exponential.share_options: mount options, comma separated';
        }
        if (isset($exp['sessions']) && !in_array($exp['sessions'], ['valkey', 'local'], true)) {
            $e[] = 'exponential.sessions: valkey or local';
        }
        if (isset($exp['port']) && ((int) $exp['port'] < 1 || (int) $exp['port'] > 65535)) {
            $e[] = 'exponential.port: 1-65535';
        }
        foreach (['path', 'share', 'export'] as $k) {
            if (isset($exp[$k]) && !preg_match('#^/[A-Za-z0-9._/-]+$#', (string) $exp[$k])) {
                $e[] = "exponential.$k: an absolute path";
            }
        }
        if (isset($exp['url']) && !preg_match('#^https?://[^\s/]+(/\S*)?$#', (string) $exp['url'])) {
            $e[] = 'exponential.url: http:// or https:// and a host';
        }
        $count = fn (string $role) => count(array_filter((array) ($d['nodes'] ?? []), fn ($n) => is_array($n) && in_array($role, (array) ($n['roles'] ?? []), true)));
        if ($forApply && self::flag($exp['install'] ?? true) && $count('web') > 0 && $count('db') === 0) {
            $e[] = 'the web nodes install Exponential into the cluster database: add a node with the role db (or exp-install cluster set exponential.install=no)';
        }
        if (isset($exp['storage_host']) && !preg_match('/^[A-Za-z0-9.:-]+$/', (string) $exp['storage_host'])) {
            $e[] = 'exponential.storage_host: a host name or address';
        }
        if ($forApply && self::flag($exp['install'] ?? true) && $count('web') > 1 && $count('storage') === 0 && empty($exp['storage_host'])) {
            $e[] = 'two or more web nodes share their files: add a node with the role storage (NFS for the DFS cluster), or name an NFS server you have with exponential.storage_host and exponential.export';
        }
        if ($forApply && ($exp['sessions'] ?? '') === 'valkey' && $count('cache') === 0) {
            $e[] = 'exponential.sessions valkey needs a node with the role cache';
        }
        if ($forApply && self::flag($exp['install'] ?? true) && $count('web') > 1 && ($exp['sessions'] ?? ($count('cache') > 0 ? 'valkey' : 'local')) === 'local') {
            $e[] = 'two or more web nodes share their sessions in Valkey: add a node with the role cache';
        }
        if ($forApply && $topology === 'replication' && count(array_filter((array) ($d['nodes'] ?? []), fn ($n) => is_array($n) && in_array('db', (array) ($n['roles'] ?? []), true))) < 2) {
            $e[] = 'database.topology replication needs at least two nodes with the role db (the first is the primary)';
        }
        return $e;
    }
}
