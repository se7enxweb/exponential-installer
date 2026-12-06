# Cluster

`exp-install cluster` steuert einen Cluster von einer Maschine aus, dem Controller, über SSH. Auf den Knoten läuft
zwischen zwei Durchläufen nichts: kein Agent, kein Dienst. Jeder Knoten bekommt PHP und den geprüften Launcher
(`installer.sh --bootstrap`) und führt das Rezept jeder seiner Rollen selbst aus: jeder Schritt wird zuerst geprüft,
nur bei Bedarf ausgeführt und auf dem Knoten mit dem Befehl protokolliert, der ihn rückgängig macht.

    exp-install cluster init prod                       # --network=existing, --cidr=..., --topology=replication
    exp-install cluster node add lb1  --host=203.0.113.10 --roles=lb
    exp-install cluster node add web1 --host=203.0.113.11 --roles=web
    exp-install cluster node add web2 --host=203.0.113.12 --roles=web
    exp-install cluster node add db1  --host=203.0.113.13 --roles=db
    exp-install cluster node add st1  --host=203.0.113.14 --roles=storage,cache
    exp-install cluster edit                            # dasselbe im Vollbild-Editor
    exp-install cluster set exponential.version=6.0.14  # Einstellungen der Site (siehe "Exponential auf mehreren Web-Knoten")
    exp-install cluster trust --all                     # Host-Schlüssel festlegen (gezeigt, bestätigt)
    exp-install cluster key                             # der ed25519-Schlüssel des Clusters
    exp-install cluster authorize web1                  # auf einen Knoten bringen, Passwort einmal gefragt
    exp-install cluster plan                            # was apply ausführen würde, Phase für Phase
    exp-install cluster apply                           # parallel je Phase, geprüft, bei Fehler zurückgerollt
    exp-install cluster verify | status
    exp-install cluster adopt alt1 --host=...           # Rollen einer bestehenden Maschine lesen, nichts ändern

## Der Cluster-Ordner

`~/.config/exp-install/clusters/<name>/` (0700, jede Datei 0600): `cluster.yaml` (die Cluster-Datei, Schema
`schema/cluster.schema.json`, nie ein Geheimnis), `id_ed25519` (der SSH-Schlüssel des Clusters), `known_hosts` (die
festgelegten Host-Schlüssel; jede Verbindung nutzt nur diese Datei mit `StrictHostKeyChecking=yes`), `secrets.box`
und `secrets.key` (das verschlüsselte Geheimnis-Bündel, libsodium secretbox, und sein Schlüssel), `journal.jsonl`
(das Controller-Journal, nach jedem apply auf jeden Knoten kopiert).

## SSH, Schlüssel, Host-Schlüssel

- **Host-Schlüssel werden vor der ersten Nutzung festgelegt.** `cluster trust <knoten>` zeigt die Fingerabdrücke und
  fragt nach Bestätigung des ed25519-Schlüssels (auf der Maschine vergleichen: `ssh-keygen -lf
  /etc/ssh/ssh_host_ed25519_key.pub`). Ohne Frage: `--fingerprint=SHA256:...` oder `host_key:` in der Cluster-Datei.
  Ein abweichender Schlüssel wird abgelehnt; später lehnt ssh einen Knoten mit geändertem Schlüssel ab.
- **Erste Anmeldung per Passwort.** `cluster authorize <knoten>` fragt das Passwort einmal ab, gibt es ssh nur über
  `SSH_ASKPASS` in der Umgebung des Kindprozesses (`EXP_SSH_ONE_TIME_PASSWORD` in Automatisierung) und hängt den
  öffentlichen Schlüssel an `~/.ssh/authorized_keys`. Das Passwort wird nirgends gespeichert.

## Geheimnisse

`secrets.box` enthält die Datenbank-Passwörter (root, Anwendung, Replikation), das Cache-Passwort und je Knoten den
privaten WireGuard-Schlüssel. Sie werden einmal erzeugt und behalten. Jeder Knoten bekommt nur, was seine Rollen
brauchen, als `/etc/exp-install/cluster/<name>.env` (0600) über die SSH-Verbindung; die Rezepte lesen ihre
geheimen Parameter aus der Umgebung. Kein Geheimnis steht in einer Befehlszeile, der Cluster-Datei, einem Journal
oder einem Log. Ein age-kompatibler Export fehlt noch.

## Rollen

`web`, `db`, `cache`, `lb`, `storage`, `search`, `queue`, `mail`, `monitor`. Eine Rolle ist ein Rezept: `node-<rolle>`
oder das in der Cluster-Datei genannte (`recipes: {db: node-db-mariadb}`). Der Controller gibt einem Rezept die
Cluster-Fakten, die es als Parameter deklariert (`address`, `network_cidr`, `backends`, `db_host`, `db_role`, ...).
Mitgeliefert: `node-lb` (HAProxy), `node-db-mariadb`, `node-db` (PostgreSQL mit PgBouncer), `node-cache` (Valkey:
das der Distribution auf Loopback, das des Clusters auf der privaten Adresse), `node-storage` (ein NFS-Export ins
private Netz), `node-web` (PHP, dann Exponential: siehe unten). Für `search`, `queue`, `mail` und `monitor` gibt es
noch keine Rezepte; `plan` lehnt einen solchen Cluster mit dem Namen des fehlenden Rezepts ab.

## Netz

`wireguard` (Standard): ein Mesh vom Installer (Rezept `cluster-network`), eine Adresse je Knoten aus
`network.cidr`, je anderem Knoten ein Peer mit nur seiner /32. Nach der Netz-Phase muss jeder Knoten jeden anderen
erreichen, sonst hält apply an. `existing`: ein vorhandenes privates Netz; jeder Knoten braucht seine `address`.

## Datenbank-Topologien

`single` (ein db-Knoten) und `replication` (MariaDB; der erste db-Knoten ist der Primary, jeder weitere repliziert
per GTID) werden angewendet. `galera` und `patroni` sind geplant und werden abgelehnt (Entscheidung vom
2026-12-06): eine halb eingerichtete Topologie verliert Daten, daher wird sie erst angewendet, wenn jeder Schritt
geprüft, ausgeführt, verifiziert und rückgängig gemacht werden kann und ein Failover in CI belegt ist.

- **Galera** braucht drei oder mehr db-Knoten, einen Bootstrap des ersten (`galera_new_cluster`) und einen Weg zurück
  nach einem vollständigen Halt oder verlorenem Quorum (der Knoten mit der neuesten `seqno` startet zuerst). Das kann
  der Installer noch nicht sicher rückgängig machen oder wiederholen.
- **Patroni** braucht einen Konsens-Speicher (etcd mit drei Mitgliedern), Patroni aus den Upstream-Paketen, PgBouncer
  und einen Proxy, der dem Leader folgt, und eine Failover-Probe. Nichts davon ist schon ein Rezept.

`plan` nennt den Grund. Bis dahin: MariaDB mit `replication` oder ein PostgreSQL-db-Knoten.

## Exponential auf mehreren Web-Knoten

Mit Knoten für `web`, `db`, `storage` und `cache` entsteht in einem apply eine Site, die jeder Web-Knoten ausliefert:

1. **Speicher** (`node-storage`): `/srv/exp-share/<cluster>` per NFS nur ins private Netz exportiert, in einer eigenen
   Datei (`/etc/exports.d/exp-install-*.exports`). Jeder Benutzer eines Clients wird auf einen Eigentümer abgebildet
   (`all_squash`, uid 65534): die Web-Knoten schreiben als dieser Eigentümer, gleich unter welchem Benutzer ihr PHP
   läuft, und root eines Clients hat auf dem Share keine root-Rechte.
2. **Cache** (`node-cache`): das Valkey des Clusters, `exp-valkey.service`, nur auf der privaten Adresse, ohne
   Persistenz.
3. **Der erste Web-Knoten** hängt den Share unter `/mnt/exp-share` ein (eine systemd-Mount-Unit, nie eine Zeile in
   `/etc/fstab`), installiert Exponential in die Cluster-Datenbank (`exp:install`), schaltet den DFS-Cluster des
   Kernels auf dem Share ein (`exp:cluster:enable --share=/mnt/exp-share/dfs`: die Cluster-Tabellen in der Datenbank
   der Site, die gespeicherten Dateien hinein) und schreibt seine Installation als Join-Paket auf den Share
   (`/mnt/exp-share/join/<cluster>.tar.gz`, 0600; Caches, Logs und gespeicherte Dateien bleiben draußen). Nur hier
   laufen die Cronjobs.
4. **Jeder weitere Web-Knoten** läuft nach dem ersten: er hängt den Share ein und entpackt das Join-Paket in denselben
   Pfad. Code, Einstellungen und Erweiterungen sind so auf allen Knoten gleich (der Leitfaden des Kernels für mehrere
   Web-Knoten).
5. **Jeder Web-Knoten** liefert die Site mit Apache oder nginx und einem eigenen PHP-FPM-Pool auf dem Site-Port (8087)
   aus. Der vhost gibt gespeicherte Bilder und den öffentlichen Cache an das Cluster-Gateway des Kernels,
   `index_cluster.php`: eine Datei, die ein anderer Knoten erzeugt hat, kommt vom gemeinsamen Speicher. Der Pool legt
   die Sitzungen in Valkey ab (`session.save_handler = redis`, Präfix `exp_<cluster>_sess_`): ein Besucher bleibt
   angemeldet, welcher Knoten auch antwortet.
6. **Der Load Balancer** (`node-lb`): HAProxy round robin über die Web-Knoten, `X-Forwarded-For` für den Kernel
   (`TrustedProxies`) und `X-Exp-Backend` mit dem Knoten, der geantwortet hat.

Einstellungen (`exp-install cluster set <schlüssel>=<wert>` oder der Block `exponential:` der Cluster-Datei):

| Schlüssel | Standard | Bedeutung |
|---|---|---|
| `exponential.install` | `yes` | `no`: die Web-Knoten bekommen nur PHP |
| `exponential.version` | die des Manifests | die Exponential-Version |
| `exponential.url` | `http://<erster lb>` | die Adresse der Site |
| `exponential.path` | `/var/www/exponential` | wohin die Site auf jedem Web-Knoten kommt |
| `exponential.port` | `8087` | der Port jedes Web-Knotens (die Backends des Load Balancers) |
| `exponential.stack` | `apache-fpm` | oder `nginx-fpm` |
| `exponential.share` | `/mnt/exp-share` | wo die Web-Knoten den Speicher einhängen |
| `exponential.share_type`, `exponential.share_options` | `nfs4`, `rw,hard,_netdev,noatime` | wie der Share eingehängt wird (`nfs` mit `vers=3`, wo der Server kein NFSv4 liefert, wie in CI) |
| `exponential.storage_server` | `kernel` | der NFS-Server des Speicher-Knotens: der des Kernels, oder `ganesha` (NFS-Ganesha im User-Space, NFSv4), wo der des Kernels nicht läuft, etwa in einem Container (CI); Ganesha bildet jeden Client auf root am Share ab, wie seine Dateihandles es brauchen, die Grenze ist das private Netz |
| `exponential.export` | `/srv/exp-share/<cluster>` | der exportierte Ordner des Speicher-Knotens |
| `exponential.sessions` | `valkey` mit cache-Knoten, sonst `local` | `local` (PHPs Dateien) nur mit einem Web-Knoten |

`plan` lehnt zwei oder mehr Web-Knoten ohne `storage`- oder ohne `cache`-Knoten ab, und Web-Knoten ohne `db`-Knoten.
Das Valkey des Clusters hat kein Passwort, weil die Cache-Erweiterung des Kernels keines senden kann: es lauscht nur
im privaten Netz. Die Inhalts-Caches hält der DFS-Cluster gleich (der Weg des Kernels); die Erweiterung
`sevenx_valkey_cache` installiert der Cluster noch nicht.

Ein Web-Knoten der RHEL-Familie braucht für Sitzungen in Valkey PHPs redis-Erweiterung aus EPEL
(`php-pecl-redis5`); das Rezept installiert sie nur auf Debian und Ubuntu.

## Apply

Phasen: Netz, db, dann cache/storage/search/queue/mail/monitor, dann web, dann lb; innerhalb einer Phase alle Knoten
parallel, nur der erste Web-Knoten läuft vor den anderen (sie treten mit seiner Installation bei). Nach jeder Phase
prüft der Controller: dasselbe Rezept als Plan muss jeden Schritt als erledigt melden (ein immer neu gestarteter
Dienst, eine HTTP-Prüfung und eine Anmeldeprüfung zählen nicht).
Scheitert ein Knoten, werden die Läufe der Phase auf den anderen Knoten zurückgerollt (`exp-install rollback <lauf> --yes` dort: die Dienste des Laufs halten an, jeder Schritt wird rückgängig gemacht, und was der Lauf angelegt hat, wird wie bei uninstall entfernt; `--no-rollback` behält sie),
frühere Phasen bleiben, apply endet mit FAIL.

## Zustand

Das Controller-Journal verzeichnet Phase, Knoten, Lauf und Ergebnis (Geheimnisse maskiert); nach apply liegt es auf
jedem Knoten unter `/var/lib/exp-install/cluster/<name>/journal.jsonl`. Je Knoten eine Zeile in der Tabelle
`exp_cluster_state` der Cluster-Datenbank auf dem Primary (MariaDB/MySQL), für die Cluster-Ansicht im Admin.

## Adopt

`cluster adopt <name>` liest auf einer Maschine mit festgelegtem Host-Schlüssel, was dort läuft, und ihre private
Adresse in die Cluster-Datei. Auf der Maschine ändert sich nichts.

## In CI belegt

Exponential auf mehreren Web-Knoten (Job `cluster-web`): fünf Container, lb1, web1, web2, db1 und st1 (Speicher und
Cache; der Speicher-Knoten nutzt NFS-Ganesha, weil der NFS-Server des Kernels aus einem Container kein NFSv4 liefert). Zuerst ein erzwungener Fehler: der Ordner auf web2 ist belegt, sein Beitritt scheitert, nachdem web1
installiert hat; apply hält an, der Lauf auf web1 wird vom Controller zurückgerollt (Site, Port und Mount sind weg),
frühere Phasen bleiben (Datenbank, Export). Danach läuft dasselbe apply durch und ist geprüft: jeder Web-Knoten
antwortet selbst, Anfragen über HAProxy bedienen beide, ein auf web1 veröffentlichter Ordner erscheint auf web2, eine
Datei, die web1 über den Cluster-Dateihandler des Kernels speichert, liest web2, der Administrator meldet sich über den
Load Balancer an, während die Anfragen zwischen den Knoten wechseln, die Sitzungen liegen in Valkey, und ein zweites
apply läuft durch.

Der Cluster-Kern (Job `cluster`): vier Container (systemd, sshd) vom Runner gesteuert: Host-Schlüssel aus Fingerabdrücken festgelegt (ein falscher
abgelehnt), Schlüssel mit Einmal-Passwort hinterlegt, ein apply (WireGuard-Mesh, MariaDB Primary und Replica darüber,
Valkey, PHP, HAProxy), eine Zeile vom Primary auf der Replica gelesen, der Web-Knoten erreicht die Datenbank über das
Mesh, ein zweites apply, das Journal ohne Geheimnis auf jedem Knoten, die Zustandstabelle, adopt.

## Noch nicht

Galera und Patroni, TLS für den Cluster (14.11), die Erweiterung `sevenx_valkey_cache` auf den Web-Knoten, der
age-Export, Rezepte für search, queue, mail und monitor, ein Web-Knoten mehr in einem laufenden Cluster mit
Neuverteilung (Tag 2, 14.14).
