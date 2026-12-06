# Clusters

`exp-install cluster` drives a cluster from one machine, the controller, over SSH. Nothing runs on the nodes
between applies: no agent, no daemon. Each node gets PHP and the verified launcher (`installer.sh --bootstrap`)
and runs the recipe of each of its roles itself, so every step is checked first, applied only when needed and
journaled on the node with the command that undoes it.

    exp-install cluster init prod                       # --network=existing, --cidr=..., --topology=replication
    exp-install cluster node add lb1  --host=203.0.113.10 --roles=lb
    exp-install cluster node add web1 --host=203.0.113.11 --roles=web
    exp-install cluster node add web2 --host=203.0.113.12 --roles=web
    exp-install cluster node add db1  --host=203.0.113.13 --roles=db
    exp-install cluster node add st1  --host=203.0.113.14 --roles=storage,cache
    exp-install cluster edit                            # the same in the full-screen editor
    exp-install cluster set exponential.version=6.0.14  # the site's settings (see "Exponential on several web nodes")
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
`node-cache` (Valkey: the distribution's on loopback, and the cluster's own instance on the private address),
`node-storage` (an NFS export to the private network), `node-web` (PHP, then Exponential: see below). There are no
recipes yet for `search`, `queue`, `mail` and `monitor`: a cluster that uses them is refused at `plan` with the name
of the missing recipe.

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
| `galera` | planned; refused (see below) |
| `patroni` | planned; refused (see below) |

Why Galera and Patroni are refused for now (decision of 2026-12-06): a database topology that is half made loses
data, so it is applied only when every step can be checked, applied, verified and undone, and a fail-over is proven
in CI.

- **Galera** needs three or more db nodes, a bootstrap of the first one (`galera_new_cluster`) and a recovery path
  after a full stop or a lost quorum (the node with the newest `seqno` starts first). The installer cannot yet undo or
  re-run that safely.
- **Patroni** needs a consensus store (etcd with three members), Patroni from upstream packages, PgBouncer and a proxy
  that follows the leader, and a fail-over drill. None of these is a recipe yet.

`plan` names the reason. Until then: MariaDB with `replication`, or one PostgreSQL db node.

## Exponential on several web nodes

With nodes for `web`, `db`, `storage` and `cache`, one apply makes a site that every web node serves:

1. **Storage** (`node-storage`): `/srv/exp-share/<cluster>` exported over NFS to the private network only, in a file
   of the installer's own (`/etc/exports.d/exp-install-*.exports`). Every client user is mapped to one owner
   (`all_squash`, uid 65534), so the web nodes write as that owner whatever user their PHP runs as, and a client's
   root has no root rights on the share.
2. **Cache** (`node-cache`): the cluster's Valkey, `exp-valkey.service`, listening on the node's private address only,
   without persistence.
3. **The first web node**: mounts the share at `/mnt/exp-share` (a systemd mount unit, `mnt-exp\x2dshare.mount`,
   never a line in `/etc/fstab`), installs Exponential into the cluster database (`exp:install`), switches on the
   kernel's DFS cluster on the share (`exp:cluster:enable --share=/mnt/exp-share/dfs`: the cluster tables in the
   site's database, the stored files moved in), and writes its installation as a join bundle onto the share
   (`/mnt/exp-share/join/<cluster>.tar.gz`, 0600; caches, logs and stored files stay out). Cronjobs run here only.
4. **Every further web node** runs after the first one: it mounts the share and unpacks the join bundle into the same
   path, so code, settings and extensions are identical on all nodes (the kernel's guide for several web nodes).
5. **Each web node** serves the site with Apache or nginx and its own PHP-FPM pool on the site port (8087). The vhost
   sends stored images and the public cache to the kernel's cluster gateway, `index_cluster.php`, so a file another
   node made is answered from the shared storage. The pool keeps the sessions in Valkey
   (`session.save_handler = redis`, prefix `exp_<cluster>_sess_`), so a visitor stays signed in whichever node answers.
6. **The load balancer** (`node-lb`): HAProxy round robin over the web nodes, `X-Forwarded-For` for the kernel
   (`TrustedProxies`), and `X-Exp-Backend` naming the node that answered.

Settings (`exp-install cluster set <key>=<value>`, or the `exponential:` block of the cluster file):

| Key | Default | Meaning |
|---|---|---|
| `exponential.install` | `yes` | `no`: the web nodes get PHP only |
| `exponential.version` | the manifest's | the Exponential version |
| `exponential.url` | `http://<first lb>` | the site's address |
| `exponential.path` | `/var/www/exponential` | where the site goes on every web node |
| `exponential.port` | `8087` | the port each web node serves on (the load balancer's backends) |
| `exponential.stack` | `apache-fpm` | or `nginx-fpm` |
| `exponential.share` | `/mnt/exp-share` | where the web nodes mount the storage |
| `exponential.share_type`, `exponential.share_options` | `nfs4`, `rw,hard,_netdev,noatime` | how the share is mounted (`nfs` with `vers=3` where the server cannot serve NFSv4, as in CI) |
| `exponential.storage_server` | `kernel` | the storage node's NFS server: the kernel's, or `ganesha` (NFS-Ganesha in user space, NFSv4) where the kernel's cannot run, such as in a container (CI); Ganesha maps every client to root on the share, as its file handles need, so the private network is the boundary |
| `exponential.export` | `/srv/exp-share/<cluster>` | the storage node's exported folder |
| `exponential.sessions` | `valkey` with a cache node, else `local` | `local` (PHP's files) works for one web node only |

`plan` refuses two or more web nodes without a `storage` node or without a `cache` node, and web nodes without a
`db` node. The Valkey cache has no password, because the kernel's cache extension cannot send one: it listens on
the private network only. The content caches are kept in step by the DFS cluster (the kernel's way); the
`sevenx_valkey_cache` extension is not installed by the cluster yet.

A web node of the RHEL family needs PHP's redis extension from EPEL (`php-pecl-redis5`) for sessions in Valkey; the
recipe installs it on Debian and Ubuntu only.

## Apply

Phases in order: network, db, then cache/storage/search/queue/mail/monitor, then web, then lb. Within a phase all
nodes run in parallel, except that the first web node runs before the other web nodes (they join with its
installation). After a phase the controller verifies it: the same recipe as a plan must report every step
done (a service that is always restarted, an HTTP check and a login check do not count). When a node fails or does not verify, the phase's runs on
the other nodes are rolled back (`exp-install rollback <run> --yes` there: the services the run started stop, each step's undo runs, and what the run created is removed as uninstall does; `--no-rollback` keeps them), earlier phases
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

Exponential on several web nodes (job `cluster-web`): five containers, lb1, web1, web2, db1 and st1 (storage and
cache; the storage node runs NFS-Ganesha, because the kernel's NFS server cannot serve NFSv4 from inside a container). First a forced failure: web2's folder is taken, so its join fails after web1 installed; the apply stops,
web1's run is rolled back from the controller (its site, port and mount are gone) and the earlier phases stay (the
database, the export). Then the same apply passes and verifies: each web node answers by itself, requests through
HAProxy are served by both, a folder published on web1 is shown by web2, a file web1 stores through the kernel's
cluster file handler is read on web2, the administrator signs in through the load balancer while the requests
alternate between the nodes, the sessions are in Valkey, and a second apply passes.

The cluster core (job `cluster`): four containers (systemd, sshd) driven from the runner: host keys pinned from out-of-band fingerprints (a wrong one
refused), the key authorized with a one-time password, one apply (WireGuard mesh, MariaDB primary and replica over
it, Valkey, PHP, HAProxy), a row written on the primary read on the replica, the web node reaching the database with
the cluster password over the mesh, a second apply, the journal on every node without a secret, the state table,
adopt.

## Not yet

Galera and Patroni, TLS for the cluster (14.11), the `sevenx_valkey_cache` extension on the web nodes, the age export
of the secret bundle, recipes for search, queue, mail and monitor, adding a web node to a running cluster with a
rebalance (day 2, 14.14).
