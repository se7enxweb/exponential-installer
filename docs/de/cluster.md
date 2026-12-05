# Cluster

`exp-install cluster` steuert einen Cluster von einer Maschine aus, dem Controller, über SSH. Auf den Knoten läuft
zwischen zwei Durchläufen nichts: kein Agent, kein Dienst. Jeder Knoten bekommt PHP und den geprüften Launcher
(`installer.sh --bootstrap`) und führt das Rezept jeder seiner Rollen selbst aus: jeder Schritt wird zuerst geprüft,
nur bei Bedarf ausgeführt und auf dem Knoten mit dem Befehl protokolliert, der ihn rückgängig macht.

    exp-install cluster init prod                       # --network=existing, --cidr=..., --topology=replication
    exp-install cluster node add lb1  --host=203.0.113.10 --roles=lb
    exp-install cluster node add web1 --host=203.0.113.11 --roles=web,cache
    exp-install cluster node add db1  --host=203.0.113.12 --roles=db
    exp-install cluster edit                            # dasselbe im Vollbild-Editor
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
Mitgeliefert: `node-lb` (HAProxy), `node-db-mariadb`, `node-db` (PostgreSQL mit PgBouncer), `node-cache` (Valkey),
`node-web` (PHP). Für `storage`, `search`, `queue`, `mail` und `monitor` gibt es noch keine Rezepte; `plan` lehnt
einen solchen Cluster mit dem Namen des fehlenden Rezepts ab.

## Netz

`wireguard` (Standard): ein Mesh vom Installer (Rezept `cluster-network`), eine Adresse je Knoten aus
`network.cidr`, je anderem Knoten ein Peer mit nur seiner /32. Nach der Netz-Phase muss jeder Knoten jeden anderen
erreichen, sonst hält apply an. `existing`: ein vorhandenes privates Netz; jeder Knoten braucht seine `address`.

## Datenbank-Topologien

`single` (ein db-Knoten) und `replication` (MariaDB; der erste db-Knoten ist der Primary, jeder weitere repliziert
per GTID) werden angewendet. `galera` und `patroni` sind geplant und werden mit diesem Grund abgelehnt.

## Apply

Phasen: Netz, db, dann cache/storage/search/queue/mail/monitor, dann web, dann lb; innerhalb einer Phase alle Knoten
parallel. Nach jeder Phase prüft der Controller: dasselbe Rezept als Plan muss jeden Schritt als erledigt melden.
Scheitert ein Knoten, werden die Läufe der Phase auf den anderen Knoten zurückgerollt (`--no-rollback` behält sie),
frühere Phasen bleiben, apply endet mit FAIL.

## Zustand

Das Controller-Journal verzeichnet Phase, Knoten, Lauf und Ergebnis (Geheimnisse maskiert); nach apply liegt es auf
jedem Knoten unter `/var/lib/exp-install/cluster/<name>/journal.jsonl`. Je Knoten eine Zeile in der Tabelle
`exp_cluster_state` der Cluster-Datenbank auf dem Primary (MariaDB/MySQL), für die Cluster-Ansicht im Admin.

## Adopt

`cluster adopt <name>` liest auf einer Maschine mit festgelegtem Host-Schlüssel, was dort läuft, und ihre private
Adresse in die Cluster-Datei. Auf der Maschine ändert sich nichts.

## In CI belegt

Vier Container (systemd, sshd) vom Runner gesteuert: Host-Schlüssel aus Fingerabdrücken festgelegt (ein falscher
abgelehnt), Schlüssel mit Einmal-Passwort hinterlegt, ein apply (WireGuard-Mesh, MariaDB Primary und Replica darüber,
Valkey, PHP, HAProxy), eine Zeile vom Primary auf der Replica gelesen, der Web-Knoten erreicht die Datenbank über das
Mesh, ein zweites apply, das Journal ohne Geheimnis auf jedem Knoten, die Zustandstabelle, adopt.

## Noch nicht

Exponential selbst auf mehreren Web-Knoten (gemeinsamer Speicher, DFS, `cluster join`), Galera und Patroni, TLS für
den Cluster (14.11), der age-Export, Rezepte für storage, search, queue, mail und monitor.
