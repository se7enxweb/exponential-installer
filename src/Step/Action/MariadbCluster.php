<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

use Exponential\Installer\Step\Check;
use Exponential\Installer\Step\Context;
use Exponential\Installer\Step\Outcome;
use Exponential\Installer\Step\StepFailed;
use Exponential\Installer\Telemetry\ErrorClass;
use Symfony\Component\Process\Process;

/**
 * A MariaDB node of a cluster: on the primary the database, its user and the replication user, reachable from the
 * cluster's private network only; on a replica the replication from the primary (GTID, slave_pos). SQL goes to the
 * local server as root over its socket, through stdin, so no password is on a command line.
 */
final class MariadbCluster extends BaseAction
{
    public function name(): string
    {
        return 'mariadb.cluster';
    }

    public function schema(): array
    {
        return self::object([
            'role' => ['enum' => ['primary', 'replica']],
            'database' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_]{1,64}$'],
            'user' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_]{1,32}$'],
            'password' => ['type' => 'string', 'minLength' => 8],
            'replication_password' => ['type' => 'string', 'minLength' => 8],
            'network' => ['type' => 'string', 'pattern' => '^(\d{1,3}\.){3}\d{1,3}/\d{1,2}$'],
            'primary' => ['type' => 'string'],
        ], ['role', 'database', 'user', 'password', 'replication_password', 'network']);
    }

    public function describe(array $with): string
    {
        return $with['role'] === 'primary'
            ? "database {$with['database']} and its users, from {$with['network']} only"
            : "replication from {$with['primary']}";
    }

    /** 10.88.0.0/24 as MariaDB's host pattern 10.88.0.0/255.255.255.0 */
    public static function hostPattern(string $cidr): string
    {
        [$ip, $bits] = explode('/', $cidr);
        $mask = long2ip(-1 << (32 - (int) $bits) & 0xFFFFFFFF);
        return long2ip(ip2long($ip) & ip2long((string) $mask)) . '/' . $mask;
    }

    public static function quote(string $s): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $s) . "'";
    }

    /** @return array{ok:bool,out:string,err:string} */
    private function sql(string $sql): array
    {
        $p = new Process(['mysql', '-N', '-B'], null, null, $sql, 120);
        $p->run();
        return ['ok' => $p->isSuccessful(), 'out' => $p->getOutput(), 'err' => trim($p->getErrorOutput())];
    }

    /** @return array<string,string> */
    private function replicaStatus(): array
    {
        $p = new Process(['mysql', '-B', '-e', 'SHOW SLAVE STATUS'], null, null, null, 60);
        $p->run();
        $lines = preg_split('/\R/', trim($p->getOutput())) ?: [];
        if (count($lines) < 2) {
            return [];
        }
        $keys = explode("\t", $lines[0]);
        return array_combine($keys, array_slice(array_pad(explode("\t", $lines[1]), count($keys), ''), 0, count($keys)));
    }

    public function check(array $with, Context $context): Check
    {
        if ($with['role'] === 'replica') {
            $s = $this->replicaStatus();
            return ($s['Master_Host'] ?? '') === $with['primary'] && ($s['Slave_IO_Running'] ?? '') === 'Yes' && ($s['Slave_SQL_Running'] ?? '') === 'Yes'
                ? Check::done('replicating from ' . $with['primary']) : Check::needed();
        }
        $host = self::quote(self::hostPattern($with['network']));
        $r = $this->sql("SELECT COUNT(*) FROM mysql.user WHERE User IN (" . self::quote($with['user']) . ", 'exp_repl') AND Host = $host;\nSELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = " . self::quote($with['database']) . ";\n");
        return $r['ok'] && preg_split('/\s+/', trim($r['out'])) === ['2', '1'] ? Check::done('database and users in place') : Check::needed();
    }

    public function apply(array $with, Context $context): Outcome
    {
        $context->journal->secret($with['password']);
        $context->journal->secret($with['replication_password']);
        if ($with['role'] === 'primary') {
            $db = '`' . $with['database'] . '`';
            $host = self::quote(self::hostPattern($with['network']));
            $user = self::quote($with['user']) . '@' . $host;
            $repl = "'exp_repl'@$host";
            $r = $this->sql("CREATE DATABASE IF NOT EXISTS $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
                . "CREATE USER IF NOT EXISTS $user IDENTIFIED BY " . self::quote($with['password']) . ";\nALTER USER $user IDENTIFIED BY " . self::quote($with['password']) . ";\n"
                . "GRANT ALL PRIVILEGES ON $db.* TO $user;\n"
                . "CREATE USER IF NOT EXISTS $repl IDENTIFIED BY " . self::quote($with['replication_password']) . ";\nALTER USER $repl IDENTIFIED BY " . self::quote($with['replication_password']) . ";\n"
                . "GRANT REPLICATION SLAVE ON *.* TO $repl;\nFLUSH PRIVILEGES;\n");
            if (!$r['ok']) {
                throw new StepFailed('MariaDB refused the setup: ' . $r['err'], ErrorClass::DATABASE);
            }
            $context->journal->log('created', ['kind' => 'commands', 'what' => "the database {$with['database']} and its users", 'undo' => [['mysql', '-e', "DROP USER IF EXISTS $user; DROP USER IF EXISTS $repl; DROP DATABASE IF EXISTS $db"]]]);
            return new Outcome("database {$with['database']}, users {$with['user']} and exp_repl from {$with['network']}");
        }
        $r = $this->sql("STOP SLAVE;\nCHANGE MASTER TO MASTER_HOST=" . self::quote($with['primary']) . ", MASTER_USER='exp_repl', MASTER_PASSWORD=" . self::quote($with['replication_password'])
            . ", MASTER_CONNECT_RETRY=5, MASTER_USE_GTID=slave_pos;\nSTART SLAVE;\n");
        if (!$r['ok']) {
            throw new StepFailed('MariaDB refused the replication: ' . $r['err'], ErrorClass::DATABASE);
        }
        // the primary is set up in the same phase: wait until the replica is connected and applying
        $s = [];
        for ($i = 0; $i < 90; $i++) {
            $s = $this->replicaStatus();
            if (($s['Slave_IO_Running'] ?? '') === 'Yes' && ($s['Slave_SQL_Running'] ?? '') === 'Yes') {
                $context->journal->log('created', ['kind' => 'commands', 'what' => 'the replication from ' . $with['primary'], 'undo' => [['mysql', '-e', 'STOP SLAVE; RESET SLAVE ALL']]]);
                return new Outcome('replicating from ' . $with['primary']);
            }
            \Exponential\Installer\Support\Heartbeat::sleep(1.0);
        }
        throw new StepFailed('The replica does not replicate: ' . ($s['Last_IO_Error'] ?? '') . ' ' . ($s['Last_SQL_Error'] ?? ''), ErrorClass::DATABASE);
    }
}
