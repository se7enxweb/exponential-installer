<?php
/**
 * The install and upgrade runs of every install path, in the installation's database (expInstallerDb): one row per
 * run, de-duplicated by its random id, so the two reports of a run (the wizard's server and browser, or a start and
 * a result) count once. Runs older than [Runs] KeepRunDays (3 years by default, up to 12) are folded into daily
 * (installs) and monthly (upgrades) totals and deleted; the totals stay.
 *
 *   expinstaller_run            run_id, day, created, updated, version, php, db, kind, viewed, done, auto, max_step,
 *                               outcome, channel, internal, via (1 server, 2 browser, 3 both), events
 *   expinstaller_run_day        day, version, channel, internal, class, runs, both_
 *   expinstaller_upgrade        run_id, day, created, updated, from_version, to_version, php, db, channel, internal,
 *                               outcome, via, events
 *   expinstaller_upgrade_month  month, from_version, to_version, channel, internal, ok, failed
 *
 * Nothing about the sender is stored. Every write is atomic (insert-if-missing, then an update with bitwise OR and
 * CASE), on MySQL/MariaDB, PostgreSQL and SQLite. The view (expInstallerRuns::build()) is kept in ezsite_data
 * (expinstaller_runs_view, a documented key the statistics page reads) and in tests in memory.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

class expInstallerRunStore
{
    const VIEW = 'expinstaller_runs_view';
    const STATE = 'expinstaller_runs_state';
    const KEEP_RUN_DAYS = 1095;

    /** @var expInstallerDb */
    private $db;
    /** @var string mysql, postgresql or sqlite */
    private $engine;
    /** @var array */
    private $settings;
    /** @var callable|null fn( string $name, ?array $value ): ?array, the view storage (null: ezsite_data) */
    private $kv;

    public function __construct( expInstallerDb $db, string $engine, array $settings = array(), ?callable $kv = null )
    {
        $this->db = $db;
        $this->engine = $engine;
        $this->settings = $settings + array( 'KeepRunDays' => self::KEEP_RUN_DAYS, 'NewRunsPerMinute' => 60, 'ReportsPerMinute' => 600,
                                             'MaxEventsPerRun' => 400, 'RebuildSeconds' => 30, 'SparkWeeks' => 12 );
        $this->kv = $kv;
    }

    /** The limits: a new run per minute and reports per minute, counted from the rows; '' when within. */
    public function limited( array $report, int $now ): string
    {
        $table = $report['type'] === 'upgrade' ? 'expinstaller_upgrade' : 'expinstaller_run';
        $has = $this->db->rows( "SELECT events FROM $table WHERE run_id = :id", array( ':id' => $report['run'] ) );
        if ( $has )
        {
            if ( (int) $has[0]['events'] >= (int) $this->settings['MaxEventsPerRun'] )
            {
                return 'run';
            }
        }
        else
        {
            $n = $this->db->rows( "SELECT COUNT(*) AS n FROM $table WHERE created >= :t", array( ':t' => $now - 60 ) );
            if ( (int) ( $n[0]['n'] ?? 0 ) >= (int) $this->settings['NewRunsPerMinute'] )
            {
                return 'new runs';
            }
        }
        $n = $this->db->rows( "SELECT SUM(events) AS n FROM $table WHERE updated >= :t", array( ':t' => $now - 60 ) );
        return (int) ( $n[0]['n'] ?? 0 ) >= (int) $this->settings['ReportsPerMinute'] ? 'reports' : '';
    }

    /** Writes a validated report into its row (made when missing). */
    public function record( array $report, int $now ): void
    {
        if ( $report['type'] === 'upgrade' )
        {
            $this->recordUpgrade( $report, $now );
            return;
        }
        $d = expInstallerRuns::delta( $report );
        $this->db->run( $this->insertIgnore( 'expinstaller_run',
            '(run_id, day, created, updated, version, php, db, kind, channel, internal)', '(:id, :day, :now, :now, :v, :php, :db, :kind, :ch, :int)' ),
            array( ':id' => $report['run'], ':day' => gmdate( 'Y-m-d', $now ), ':now' => $now, ':v' => $report['version'], ':php' => $report['php'],
                   ':db' => $report['db'], ':kind' => $report['kind'], ':ch' => $report['channel'], ':int' => (int) $report['internal'] ) );
        $set = array( 'updated = :now', 'viewed = viewed | :viewed', 'done = done | :done', 'auto = auto | :auto',
                      'max_step = CASE WHEN max_step < :max THEN :max ELSE max_step END', 'via = via | :via', 'events = events + 1' );
        $params = array( ':now' => $now, ':viewed' => $d['viewed'], ':done' => $d['done'], ':auto' => $d['auto'], ':max' => $d['max_step'],
                         ':via' => (int) $report['via'], ':id' => $report['run'] );
        if ( $d['outcome'] === 'success' )
        {
            $set[] = "outcome = 'success'";
        }
        else if ( $d['outcome'] === 'failure' )
        {
            $set[] = "outcome = CASE WHEN outcome = 'success' THEN outcome ELSE 'failure' END";
        }
        // what a later report knows better than the first: the database type, a re-installation, PHP
        if ( $report['db'] !== '' )
        {
            $set[] = 'db = :db';
            $params[':db'] = $report['db'];
        }
        if ( $report['php'] !== '' )
        {
            $set[] = 'php = :php';
            $params[':php'] = $report['php'];
        }
        if ( $report['kind'] === 'reinstall' )
        {
            $set[] = "kind = 'reinstall'";
        }
        else if ( $report['kind'] === 'new' )
        {
            $set[] = "kind = CASE WHEN kind = 'reinstall' THEN kind ELSE 'new' END";
        }
        if ( $report['internal'] )
        {
            $set[] = 'internal = 1';
        }
        $this->db->run( 'UPDATE expinstaller_run SET ' . implode( ', ', $set ) . ' WHERE run_id = :id', $params );
        $this->markDirty( $now );
    }

    /** An upgrade: one row per upgrade run (start, then its result naming the version reached). */
    public function recordUpgrade( array $report, int $now ): void
    {
        $outcome = '';
        foreach ( $report['events'] as $e )
        {
            if ( $e[0] === 'result' && $outcome !== 'success' )
            {
                $outcome = $e[1];
            }
        }
        $this->db->run( $this->insertIgnore( 'expinstaller_upgrade',
            '(run_id, day, created, updated, from_version, to_version, php, db, channel, internal)', '(:id, :day, :now, :now, :from, :to, :php, :db, :ch, :int)' ),
            array( ':id' => $report['run'], ':day' => gmdate( 'Y-m-d', $now ), ':now' => $now, ':from' => $report['from'], ':to' => $report['version'],
                   ':php' => $report['php'], ':db' => $report['db'], ':ch' => $report['channel'], ':int' => (int) $report['internal'] ) );
        $set = array( 'updated = :now', 'via = via | :via', 'events = events + 1' );
        $params = array( ':now' => $now, ':via' => (int) $report['via'], ':id' => $report['run'] );
        if ( $outcome !== '' )
        {
            $set[] = 'to_version = :to';
            $params[':to'] = $report['version'];
            $set[] = $outcome === 'success' ? "outcome = 'success'" : "outcome = CASE WHEN outcome = 'success' THEN outcome ELSE 'failure' END";
        }
        if ( $report['internal'] )
        {
            $set[] = 'internal = 1';
        }
        $this->db->run( 'UPDATE expinstaller_upgrade SET ' . implode( ', ', $set ) . ' WHERE run_id = :id', $params );
        $this->markDirty( $now );
    }

    private function insertIgnore( string $table, string $columns, string $values ): string
    {
        if ( $this->engine === 'postgresql' )
        {
            return "INSERT INTO $table $columns VALUES $values ON CONFLICT (run_id) DO NOTHING";
        }
        return ( $this->engine === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE' ) . " INTO $table $columns VALUES $values";
    }

    /** The view of the page and the JSON (null: never built). */
    public function loadView(): ?array
    {
        return $this->get( self::VIEW );
    }

    /** Rebuilds the view from the rows and the kept totals. */
    public function rebuild( int $now ): array
    {
        $runs = $this->db->rows( 'SELECT day, version, kind, max_step, outcome, via, channel, internal FROM expinstaller_run' );
        $daily = $this->db->rows( 'SELECT day, version, channel, internal, class, runs, both_ FROM expinstaller_run_day' );
        $last = $this->db->rows( 'SELECT MAX(updated) AS t FROM expinstaller_run' );
        $view = expInstallerRuns::build( expInstallerRuns::counts( $runs, $daily ), gmdate( 'Y-m-d', $now ), $now, (int) ( $last[0]['t'] ?? 0 ),
                                         (int) $this->settings['SparkWeeks'] );
        $view['upgrades'] = expInstallerRuns::upgrades(
            $this->db->rows( 'SELECT day, from_version, to_version, channel, internal, outcome FROM expinstaller_upgrade' ),
            $this->db->rows( 'SELECT month, from_version, to_version, channel, internal, ok, failed FROM expinstaller_upgrade_month' ) );
        $this->put( self::VIEW, $view );
        $this->put( self::STATE, array( 'dirty' => 0, 'built_at' => $now ) );
        return $view;
    }

    /** Rebuilds when reports came in since the last build and that build is RebuildSeconds old. */
    public function rebuildIfDue( int $now ): bool
    {
        $state = $this->get( self::STATE ) ?? array( 'dirty' => 1, 'built_at' => 0 );
        if ( empty( $state['dirty'] ) || $now - (int) $state['built_at'] < (int) $this->settings['RebuildSeconds'] )
        {
            return false;
        }
        $this->rebuild( $now );
        return true;
    }

    /** Folds runs older than KeepRunDays into the kept totals and deletes them. @return int rows folded */
    public function compact( int $now ): int
    {
        $cut = gmdate( 'Y-m-d', $now - max( 2, (int) $this->settings['KeepRunDays'] ) * 86400 );
        $n = 0;
        $old = $this->db->rows( 'SELECT day, version, kind, max_step, outcome, via, channel, internal FROM expinstaller_run WHERE day < :cut', array( ':cut' => $cut ) );
        foreach ( expInstallerRuns::counts( $old ) as $c )
        {
            $key = array( ':day' => $c['day'], ':v' => $c['version'], ':ch' => $c['channel'], ':int' => (int) $c['internal'], ':class' => $c['class'] );
            $where = 'day = :day AND version = :v AND channel = :ch AND internal = :int AND class = :class';
            if ( $this->db->rows( "SELECT runs FROM expinstaller_run_day WHERE $where", $key ) )
            {
                $this->db->run( "UPDATE expinstaller_run_day SET runs = runs + :runs, both_ = both_ + :both WHERE $where", $key + array( ':runs' => $c['runs'], ':both' => $c['both'] ) );
            }
            else
            {
                $this->db->run( 'INSERT INTO expinstaller_run_day (day, version, channel, internal, class, runs, both_) VALUES (:day, :v, :ch, :int, :class, :runs, :both)',
                                $key + array( ':runs' => $c['runs'], ':both' => $c['both'] ) );
            }
        }
        if ( $old )
        {
            $this->db->run( 'DELETE FROM expinstaller_run WHERE day < :cut', array( ':cut' => $cut ) );
            $n += count( $old );
        }
        $up = $this->db->rows( 'SELECT day, from_version, to_version, channel, internal, outcome FROM expinstaller_upgrade WHERE day < :cut', array( ':cut' => $cut ) );
        $sum = array();
        foreach ( $up as $r )
        {
            if ( $r['outcome'] === '' )
            {
                continue;
            }
            $k = substr( $r['day'], 0, 7 ) . '|' . $r['from_version'] . '|' . $r['to_version'] . '|' . $r['channel'] . '|' . (int) $r['internal'];
            $sum[$k] = $sum[$k] ?? array( ':m' => substr( $r['day'], 0, 7 ), ':f' => $r['from_version'], ':t' => $r['to_version'], ':ch' => $r['channel'],
                                          ':int' => (int) $r['internal'], ':ok' => 0, ':failed' => 0 );
            $sum[$k][$r['outcome'] === 'success' ? ':ok' : ':failed']++;
        }
        foreach ( $sum as $m )
        {
            $key = array_intersect_key( $m, array( ':m' => 1, ':f' => 1, ':t' => 1, ':ch' => 1, ':int' => 1 ) );
            $where = 'month = :m AND from_version = :f AND to_version = :t AND channel = :ch AND internal = :int';
            if ( $this->db->rows( "SELECT ok FROM expinstaller_upgrade_month WHERE $where", $key ) )
            {
                $this->db->run( "UPDATE expinstaller_upgrade_month SET ok = ok + :ok, failed = failed + :failed WHERE $where", $m );
            }
            else
            {
                $this->db->run( 'INSERT INTO expinstaller_upgrade_month (month, from_version, to_version, channel, internal, ok, failed) VALUES (:m, :f, :t, :ch, :int, :ok, :failed)', $m );
            }
        }
        if ( $up )
        {
            $this->db->run( 'DELETE FROM expinstaller_upgrade WHERE day < :cut', array( ':cut' => $cut ) );
            $n += count( $up );
        }
        return $n;
    }

    private function markDirty( int $now ): void
    {
        $state = $this->get( self::STATE ) ?? array( 'built_at' => 0 );
        if ( empty( $state['dirty'] ) )
        {
            $state['dirty'] = $now;
            $this->put( self::STATE, $state );
        }
    }

    private function get( string $name ): ?array
    {
        if ( $this->kv )
        {
            return ( $this->kv )( $name, null );
        }
        $row = eZSiteData::fetchByName( $name );
        $data = $row instanceof eZSiteData ? json_decode( (string) $row->attribute( 'value' ), true ) : null;
        return is_array( $data ) ? $data : null;
    }

    private function put( string $name, array $value ): void
    {
        if ( $this->kv )
        {
            ( $this->kv )( $name, $value );
            return;
        }
        eZSiteData::createNew( $name, json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
    }
}
