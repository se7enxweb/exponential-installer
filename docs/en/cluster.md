# Clusters

`exp-install cluster` drives a cluster from one machine, the controller, over SSH. Nothing runs on the nodes
between applies: no agent, no daemon. Each node gets PHP and the verified launcher (`installer.sh --bootstrap`)
and runs the recipe of each of its roles itself, so every step is checked first, applied only when needed and
journaled on the node with the command that undoes it.

    exp-install cluster init prod                       # --network=existing, --cidr=..., --topology=replication
    exp-install cluster node add lb1  --host=203.0.113.10 --roles=lb
    exp-install cluster node add web1 --host=203.0.113.11 --roles=web,cache
    exp-install cluster node add db1  --host=203.0.113.12 --roles=db
    exp-install cluster edit                            # the same in the full-screen editor
    exp-install cluster trust --all                     # pin host keys (shown, confirmed)
    exp-install cluster key                             # the cluster's ed25519 key
    exp-install cluster authorize web1                  # put it on a node with a password asked once
    exp-install cluster plan                            # what apply would run, phase by phase
    exp-install cluster apply                           # parallel per phase, verified, rolled back on failure
    exp-install cluster verify | status
    exp-install cluster adopt old1 --host=...           # read an existing machine's roles, change nothing

## The cluster folder

`~/.config/exp-install/clusters/<name>/` (0700, every file 0600):

| File | What |
|---|---|
| `cluster.yaml` | the cluster file (schema `schema/cluster.schema.json`): nodes, roles, SSH, network, database. Never a secret. |
| `id_ed25519`, `.pub` | the cluster's SSH key (`cluster key`; an existing key or the agent is used as well) |
| `known_hosts` | the pinned host keys; every connection uses only this file with `StrictHostKeyChecking=yes` |
| `secrets.box`, `secrets.key` | the secret bundle (libsodium secretbox) and its key |
| `journal.jsonl` | the controller journal; copied to every node after an apply |

## SSH, keys and host keys

- A node is reached as `user@host:port` (`root`, 22 by default). The controller uses its own key with the cluster's
  `known_hosts` only, `BatchMode=yes`, and one multiplexed connection per node.
- **Host keys are pinned before first use.** `cluster trust <node>` shows the fingerprints the node offers and asks
  you to confirm the ed25519 one (compare it on the machine: `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`).
  Without a question: `--fingerprint=SHA256:...`, or `host_key:` in the cluster file (`node add --host-key=`).
  A key that does not match is refused and nothing is trusted. Later a changed host key makes ssh refuse the node.
- **First login by password.** `cluster authorize <node>` asks for the password once, hands it to ssh through
  `SSH_ASKPASS` in the child's environment only (`EXP_SSH_ONE_TIME_PASSWORD` in automation), and appends the
  cluster's public key to `~/.ssh/authorized_keys`. The password is not written anywhere.

## Secrets

`secrets.box` holds the database root, application and replication passwords, the cache password and each node's
WireGuard private key (X25519, made with libsodium). They are made once and kept. Each node receives only what its
roles need, as `/etc/exp-install/cluster/<name>.env` (0600) written over the SSH connection; the remote run sources
it, and the recipes read their secret parameters from the environment, so no secret is on a command line, in the
cluster file, a journal or a log. An age-compatible export is not there yet.

## Roles

`web`, `db`, `cache`, `lb`, `storage`, `search`, `queue`, `mail`, `monitor`. A role is a recipe: `node-<role>`, or the
one named in the cluster file (`recipes: {db: node-db-mariadb}`). The controller passes a recipe the cluster facts it
declares as parameters (`address`, `network_cidr`, `backends`, `db_host`, `db_role`, `db_server_id`, `cache_host`, ...;
see `Inventory::vars`), so a new role or a different implementation is a recipe, not code.

Shipped: `node-lb` (HAProxy with the web nodes' private addresses), `node-db-mariadb` (MariaDB on the private address,
the database and its users reachable from the private range only), `node-db` (PostgreSQL with PgBouncer),
`node-cache` (Valkey), `node-web` (PHP and the extensions Exponential needs). There are no recipes yet for
`storage`, `search`, `queue`, `mail` and `monitor`: a cluster that uses them is refused at `plan` with the name of
the missing recipe.

## Network

- `wireguard` (default): a mesh built by the installer (recipe `cluster-network`): one interface `wg-exp`, an
  address per node from `network.cidr` (assigned in file order and kept), a peer per other node with only its /32
  routed. After the network phase every node must answer every other one, or the apply stops.
- `existing`: a private network you already have; each node needs its `address`. Nothing is set up.

## Database topologies

| Topology | State |
|---|---|
| `single` | applied: one db node |
| `replication` | applied: MariaDB; the first db node is the primary, every further one replicates from it (GTID, `slave_pos`) |
| `galera`, `patroni` | planned; refused with that reason |

## Apply

Phases in order: network, db, then cache/storage/search/queue/mail/monitor, then web, then lb. Within a phase all
nodes run in parallel. After a phase the controller verifies it: the same recipe as a plan must report every step
done (a service that is always restarted does not count). When a node fails or does not verify, the phase's runs on
the other nodes are rolled back (`exp-install rollback <run>` there; `--no-rollback` keeps them), earlier phases
stay, and the apply stops with FAIL. `--node=<name>` limits an apply to some nodes.

## State

The controller journal (`journal.jsonl`) records every phase, node, run id and result; secrets are masked. After an
apply it is copied to `/var/lib/exp-install/cluster/<name>/journal.jsonl` on every node, and one row per node
(roles, address, last result) is written to the table `exp_cluster_state` in the cluster's database on the primary
(MariaDB/MySQL), for the admin's cluster view.

## Adopt

`cluster adopt <name>` connects to a machine whose host key is pinned and reads what runs there (HAProxy, MariaDB,
MySQL or PostgreSQL, Valkey or Redis, nginx/Apache/PHP-FPM, NFS, Postfix, node exporter) and its private address into
the cluster file. It changes nothing on the machine; `cluster plan` then shows what an apply would do.

## Proven in CI

Four containers (systemd, sshd) driven from the runner: host keys pinned from out-of-band fingerprints (a wrong one
refused), the key authorized with a one-time password, one apply (WireGuard mesh, MariaDB primary and replica over
it, Valkey, PHP, HAProxy), a row written on the primary read on the replica, the web node reaching the database with
the cluster password over the mesh, a second apply, the journal on every node without a secret, the state table,
adopt.

## Not yet

Exponential itself on several web nodes (shared storage and DFS, `cluster join`), Galera and Patroni, TLS for the
cluster (14.11), the age export of the secret bundle, recipes for storage, search, queue, mail and monitor.
