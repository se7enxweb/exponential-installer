<?php
/**
 * Install and upgrade runs: what every install path reports to POST /api/v1/telemetry ("run", schema 2 of
 * schema/telemetry.schema.json) and how the runs are counted. Plain PHP; the database side is expInstallerRunStore.
 *
 * A run report (JSON, at most 4 KB):
 *   kind "run", schema 2
 *   run_id        32 hex characters, random, made for one run (never the same for two runs)
 *   type          install (default) or upgrade; an upgrade has upgrade_from and is never counted as an installation
 *   channel       the install path: wizard (the setup wizard in a browser), kickstart (the wizard driven by
 *                 kickstart.ini), cli (the kickstarter), installer (the Exponential Installer), basic (the Exponential
 *                 Basic installer), xne, cjw (the CJW multisite installer)
 *   internal      true: our own automation (EXP_TELEMETRY_CHANNEL_INTERNAL=1 where it runs): its own line, never in
 *                 the public figures; never decided by address
 *   exponential   the version (lib/version.php), after the upgrade for an upgrade; upgrade_from: the one before
 *   php           major.minor; db: the database type; reinstall: true for a re-installation
 *   via           server or browser (a beacon of the wizard's page)
 *   events        up to 24: start, view.<Step> (shown), done.<Step> (answered), auto.<Step> (passed without a page),
 *                 result.success, result.failure
 * Each install path reports a run twice (the wizard: its server and the browser; the command line and the installers:
 * their start and their result); every report lands on the same row, so a run counts once, in one channel. The
 * installer's own outcomes (schema 1, /api/v1/report) are recorded as runs of the channel installer (fromOutcome()).
 *
 * Each install run is put in one class:
 *   new, reinstall   it reached its end (an installation)
 *   failed           it reported a failure and never succeeded afterwards
 *   check            only the first steps (Welcome, SystemCheck, SystemFinetune): a requirements check
 *   incomplete       left somewhere after the checks
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

class expInstallerRuns
{
    /** The wizard's steps in their order (kernel/setup/steps/ezstep_data.php), number = bit + 1. */
    const STEPS = array(
        'Welcome' => 1, 'SystemCheck' => 2, 'SystemFinetune' => 3, 'EmailSettings' => 4, 'DatabaseChoice' => 5,
        'DatabaseInit' => 6, 'LanguageOptions' => 7, 'SiteTypes' => 8, 'SiteTemplates' => 9, 'SitePackages' => 10,
        'PackageLanguageOptions' => 11, 'SiteAccess' => 12, 'SiteDetails' => 13, 'SiteAdmin' => 14, 'Security' => 15,
        'Registration' => 16, 'CreateSites' => 17, 'Final' => 18,
    );
    /** The last step of a requirements check: a run that never went further is a check only. */
    const CHECK_LAST_STEP = 3;
    const DATABASES = array( 'mysqli', 'mysql', 'mariadb', 'postgresql', 'pgsql', 'sqlite', 'sqlite3', 'oracle', 'mongodb', 'mssql', 'duckdb', 'libsql', 'turso', 'other' );
    const CLASSES = array( 'new', 'reinstall', 'failed', 'check', 'incomplete' );
    /** The install paths, in the order the page shows them (owner, 2026-12-13). */
    const CHANNELS = array(
        'wizard' => 'Setup wizard in the browser',
        'kickstart' => 'Setup wizard with kickstart.ini',
        'cli' => 'Kickstarter on the command line',
        'installer' => 'Exponential Installer',
        'basic' => 'Exponential Basic installer',
        'xne' => 'xne (Exponential Network)',
        'cjw' => 'CJW multisite installer',
    );
    const MAX_EVENTS = 24;

    /**
     * Checks a "run" report (schema 2, schema/telemetry.schema.json) and returns it in canonical form, or null with
     * $error set. Every value is matched against a pattern or a list; a key the schema does not name is refused.
     *
     * @param array<string,mixed> $p the decoded JSON
     * @return array{run:string,version:string,php:string,db:string,kind:string,via:int,channel:string,internal:int,type:string,from:string,events:list<array{0:string,1:string}>}|null
     */
    public static function validate( array $p, ?string &$error = null ): ?array
    {
        $allowed = array( 'kind', 'schema', 'run_id', 'type', 'channel', 'internal', 'exponential', 'upgrade_from', 'php', 'db',
                          'reinstall', 'via', 'events' );
        if ( array_diff( array_keys( $p ), $allowed ) )
        {
            $error = 'unknown keys: ' . implode( ', ', array_diff( array_keys( $p ), $allowed ) );
            return null;
        }
        $str = function ( string $key ) use ( $p ): string {
            return isset( $p[$key] ) && is_string( $p[$key] ) && strlen( $p[$key] ) <= 64 ? $p[$key] : '';
        };
        if ( ( $p['kind'] ?? '' ) !== 'run' || ( $p['schema'] ?? 0 ) !== 2 )
        {
            $error = 'kind run, schema 2';
            return null;
        }
        $run = $str( 'run_id' );
        if ( preg_match( '/^[0-9a-f]{32}$/', $run ) !== 1 )
        {
            $error = 'run_id: 32 hex characters';
            return null;
        }
        $versionRe = '/^\d{1,2}\.\d{1,3}(\.\d{1,4}){0,2}([.+-]?[0-9A-Za-z]{1,16})?$/';
        $version = $str( 'exponential' );
        if ( preg_match( $versionRe, $version ) !== 1 )
        {
            $error = 'exponential: a version such as 6.0.15';
            return null;
        }
        $type = isset( $p['type'] ) ? $p['type'] : 'install';
        if ( !in_array( $type, array( 'install', 'upgrade' ), true ) )
        {
            $error = 'type: install or upgrade';
            return null;
        }
        $from = $str( 'upgrade_from' );
        if ( $type === 'upgrade' ? preg_match( $versionRe, $from ) !== 1 : isset( $p['upgrade_from'] ) )
        {
            $error = 'upgrade_from: the version before, only with type upgrade';
            return null;
        }
        $php = $str( 'php' );
        if ( $php !== '' && preg_match( '/^\d\.\d{1,2}$/', $php ) !== 1 )
        {
            $error = 'php: major.minor';
            return null;
        }
        $db = strtolower( $str( 'db' ) );
        if ( $db !== '' && !in_array( $db, self::DATABASES, true ) )
        {
            $error = 'db: one of ' . implode( ', ', self::DATABASES );
            return null;
        }
        if ( isset( $p['reinstall'] ) && !is_bool( $p['reinstall'] ) )
        {
            $error = 'reinstall: true or false';
            return null;
        }
        if ( isset( $p['internal'] ) && !is_bool( $p['internal'] ) )
        {
            $error = 'internal: true or false';
            return null;
        }
        $via = $str( 'via' );
        if ( !in_array( $via, array( 'server', 'browser' ), true ) )
        {
            $error = 'via: server or browser';
            return null;
        }
        $channel = $str( 'channel' );
        if ( !isset( self::CHANNELS[$channel] ) )
        {
            $error = 'channel: one of ' . implode( ', ', array_keys( self::CHANNELS ) );
            return null;
        }
        $events = array();
        $list = isset( $p['events'] ) && is_array( $p['events'] ) ? $p['events'] : array();
        if ( !$list || count( $list ) > self::MAX_EVENTS )
        {
            $error = 'events: 1 to ' . self::MAX_EVENTS;
            return null;
        }
        foreach ( $list as $item )
        {
            $item = is_string( $item ) ? $item : '';
            if ( $type === 'install' && preg_match( '/^(view|done|auto)\.([A-Za-z]{1,32})$/', $item, $m ) === 1 && isset( self::STEPS[$m[2]] ) )
            {
                $events[] = array( $m[1], $m[2] );
            }
            else if ( $item === 'start' )
            {
                $events[] = array( 'start', '' );
            }
            else if ( $item === 'result.success' || $item === 'result.failure' )
            {
                $events[] = array( 'result', substr( $item, 7 ) );
            }
            else
            {
                $error = 'events: start, view.<Step>, done.<Step>, auto.<Step>, result.success or result.failure';
                return null;
            }
        }
        return array( 'run' => $run, 'version' => $version, 'php' => $php, 'db' => $db,
                      'kind' => $type === 'install' && isset( $p['reinstall'] ) ? ( $p['reinstall'] ? 'reinstall' : 'new' ) : '',
                      'via' => $via === 'server' ? 1 : 2, 'channel' => $channel, 'internal' => !empty( $p['internal'] ) ? 1 : 0,
                      'type' => $type, 'from' => $type === 'upgrade' ? $from : '', 'events' => $events );
    }

    /**
     * An Exponential Installer outcome (schema 1, POST /api/v1/report) as the run it is, channel installer: the
     * installer's own reports land in the same store as every other install path. An outcome with upgrade_from is
     * an upgrade. Its run_id is the run's, so the kernel's report of the same run and the outcome count once.
     *
     * @param array $o a payload expInstallerReport::parse() accepted
     * @return array|null the canonical report, or null when it names no Exponential version
     */
    public static function fromOutcome( array $o ): ?array
    {
        $versionRe = '/^\d{1,2}\.\d{1,3}(\.\d{1,4}){0,2}([.+-]?[0-9A-Za-z]{1,16})?$/';
        $version = isset( $o['exponential'] ) ? (string) $o['exponential'] : '';
        if ( preg_match( $versionRe, $version ) !== 1 )
        {
            return null;
        }
        $from = isset( $o['upgrade_from'] ) ? (string) $o['upgrade_from'] : '';
        $upgrade = ( $o['mode'] ?? '' ) === 'upgrade' || preg_match( $versionRe, $from ) === 1;
        $php = preg_match( '/^(\d)\.(\d{1,2})/', (string) ( $o['php'] ?? '' ), $m ) ? $m[1] . '.' . $m[2] : '';
        $db = array( 'sqlite' => 'sqlite', 'mysql' => 'mysql', 'pgsql' => 'postgresql' )[$o['db'] ?? ''] ?? '';
        $events = array( array( 'start', '' ) );
        if ( !$upgrade )
        {
            // the installer's steps are its own, not the wizard's: an installation that worked passed every wizard step
            if ( !empty( $o['ok'] ) )
            {
                $events[] = array( 'auto', 'Final' );
            }
        }
        $events[] = array( 'result', !empty( $o['ok'] ) ? 'success' : 'failure' );
        // run_id: the one install run (the kernel's kickstarter reported it under the same id); an older installer sends
        // only install_id, which is the same for every install of one installer: each of its outcomes is a run of its own
        $run = isset( $o['run_id'] ) ? (string) $o['run_id'] : md5( (string) $o['install_id'] . ':' . uniqid( '', true ) . ':' . mt_rand() );
        return array( 'run' => $run, 'version' => $version, 'php' => $php, 'db' => $db, 'kind' => $upgrade ? '' : 'new',
                      'via' => 1, 'channel' => 'installer', 'internal' => 0, 'type' => $upgrade ? 'upgrade' : 'install',
                      'from' => $upgrade ? ( preg_match( $versionRe, $from ) === 1 ? $from : '' ) : '', 'events' => $events );
    }

    /**
     * What a report adds to its run: bits of the steps shown, answered and passed without a page, the furthest
     * step, the outcome.
     * @return array{viewed:int,done:int,auto:int,max_step:int,outcome:string}
     */
    public static function delta( array $report ): array
    {
        $out = array( 'viewed' => 0, 'done' => 0, 'auto' => 0, 'max_step' => 0, 'outcome' => '' );
        foreach ( $report['events'] as $e )
        {
            if ( $e[0] === 'result' )
            {
                // a success wins over a failure of the same report
                if ( $out['outcome'] !== 'success' )
                {
                    $out['outcome'] = $e[1];
                }
                continue;
            }
            if ( $e[0] === 'start' )
            {
                continue;
            }
            $n = self::STEPS[$e[1]];
            $out[$e[0] === 'view' ? 'viewed' : $e[0]] |= 1 << ( $n - 1 );
            $out['max_step'] = max( $out['max_step'], $n );
        }
        if ( $out['max_step'] === self::STEPS['Final'] && $out['outcome'] === '' )
        {
            // the last page is only shown when the installation is done
            $out['outcome'] = 'success';
        }
        return $out;
    }

    /** The class a run is counted in (see the class comment). */
    public static function classify( array $run ): string
    {
        $outcome = (string) ( $run['outcome'] ?? '' );
        if ( $outcome === 'success' )
        {
            return ( $run['kind'] ?? '' ) === 'reinstall' ? 'reinstall' : 'new';
        }
        if ( $outcome === 'failure' )
        {
            return 'failed';
        }
        $max = (int) ( $run['max_step'] ?? 0 );
        // no step at all (a command line run that only reported its start): left, not a requirements check
        return $max > 0 && $max <= self::CHECK_LAST_STEP ? 'check' : 'incomplete';
    }

    /**
     * Compact rows per day, version and class: the runs of $runs plus the kept $daily rows.
     * @param list<array> $runs  run rows (day, version, kind, max_step, outcome, via)
     * @param list<array> $daily rows day, version, class, runs (older runs, compacted)
     * @return list<array{day:string,version:string,channel:string,internal:int,class:string,runs:int,both:int}>
     */
    public static function counts( array $runs, array $daily = array() ): array
    {
        $out = array();
        foreach ( $daily as $d )
        {
            $ch = (string) ( $d['channel'] ?? 'wizard' );
            $int = (int) ( $d['internal'] ?? 0 );
            $key = $d['day'] . '|' . $d['version'] . '|' . $ch . '|' . $int . '|' . $d['class'];
            $out[$key] = array( 'day' => (string) $d['day'], 'version' => (string) $d['version'], 'channel' => $ch, 'internal' => $int, 'class' => (string) $d['class'],
                                'runs' => (int) $d['runs'], 'both' => (int) ( $d['both_'] ?? $d['both'] ?? 0 ) );
        }
        foreach ( $runs as $r )
        {
            $class = self::classify( $r );
            $ch = (string) ( $r['channel'] ?? 'wizard' );
            $ch = $ch === '' ? 'wizard' : $ch;
            $int = (int) ( $r['internal'] ?? 0 );
            $key = $r['day'] . '|' . $r['version'] . '|' . $ch . '|' . $int . '|' . $class;
            if ( !isset( $out[$key] ) )
            {
                $out[$key] = array( 'day' => (string) $r['day'], 'version' => (string) $r['version'], 'channel' => $ch, 'internal' => $int, 'class' => $class, 'runs' => 0, 'both' => 0 );
            }
            $out[$key]['runs']++;
            if ( (int) ( $r['via'] ?? 0 ) === 3 )
            {
                $out[$key]['both']++;
            }
        }
        ksort( $out );
        return array_values( $out );
    }

    /**
     * What the page and the JSON show, from the counts of counts().
     * @param list<array> $counts
     * @param string $today YYYY-MM-DD (UTC), the last day of the series
     */
    public static function build( array $counts, string $today, int $now, int $lastReport = 0, int $sparkWeeks = 12 ): array
    {
        $zero = array_fill_keys( self::CLASSES, 0 );
        $sum = function ( array $c ): array {
            $c['installs'] = $c['new'] + $c['reinstall'];
            $c['runs'] = $c['installs'] + $c['failed'] + $c['check'] + $c['incomplete'];
            return $c;
        };
        $total = $zero;
        $month = $zero;
        $prevMonth = $zero;
        $both = 0;
        $monthStart = self::addDays( $today, -29 );
        $prevStart = self::addDays( $today, -59 );
        $versions = array();
        $channels = array();
        $runsByDay = array();
        $installsByDay = array();
        $internal = $zero;
        $firstDay = '';
        foreach ( $counts as $c )
        {
            $n = (int) $c['runs'];
            if ( $n <= 0 || !in_array( $c['class'], self::CLASSES, true ) || $c['day'] > $today )
            {
                continue;
            }
            if ( !empty( $c['internal'] ) )
            {
                // our own automation: its own line, never in the public figures
                $internal[$c['class']] += $n;
                continue;
            }
            $firstDay = $firstDay === '' || $c['day'] < $firstDay ? $c['day'] : $firstDay;
            $total[$c['class']] += $n;
            $both += (int) $c['both'];
            $ch = (string) ( $c['channel'] ?? 'wizard' );
            if ( !isset( $channels[$ch] ) )
            {
                $channels[$ch] = $zero + array( 'channel' => $ch, 'label' => self::CHANNELS[$ch] ?? $ch, 'month_runs' => 0, 'month_installs' => 0 );
            }
            $channels[$ch][$c['class']] += $n;
            if ( $c['day'] >= $monthStart )
            {
                $channels[$ch]['month_runs'] += $n;
                $channels[$ch]['month_installs'] += ( $c['class'] === 'new' || $c['class'] === 'reinstall' ) ? $n : 0;
            }
            if ( $c['day'] >= $monthStart )
            {
                $month[$c['class']] += $n;
            }
            else if ( $c['day'] >= $prevStart )
            {
                $prevMonth[$c['class']] += $n;
            }
            $v = $c['version'];
            if ( !isset( $versions[$v] ) )
            {
                $versions[$v] = $zero + array( 'version' => $v, 'first_day' => $c['day'], 'last_day' => $c['day'], 'days' => array() );
            }
            $versions[$v][$c['class']] += $n;
            $versions[$v]['first_day'] = min( $versions[$v]['first_day'], $c['day'] );
            $versions[$v]['last_day'] = max( $versions[$v]['last_day'], $c['day'] );
            $versions[$v]['days'][$c['day']] = ( $versions[$v]['days'][$c['day']] ?? 0 ) + $n;
            $runsByDay[$c['day']] = ( $runsByDay[$c['day']] ?? 0 ) + $n;
            if ( $c['class'] === 'new' || $c['class'] === 'reinstall' )
            {
                $installsByDay[$c['day']] = ( $installsByDay[$c['day']] ?? 0 ) + $n;
            }
        }
        $rows = array();
        foreach ( $versions as $v )
        {
            $series = self::put( self::emptySeries(), $v['days'] );
            $weekly = self::weekly( $series, $today, $sparkWeeks );
            unset( $v['days'] );
            $v = $sum( $v );
            $v['spark'] = self::sparkline( $weekly );
            $rows[] = $v;
        }
        usort( $rows, function ( $a, $b ) {
            $c = version_compare( $b['version'], $a['version'] );
            return $c !== 0 ? $c : strcmp( $a['version'], $b['version'] );
        } );
        $series = function ( array $byDay ) use ( $firstDay, $today ): array {
            if ( $firstDay === '' )
            {
                return self::emptySeries();
            }
            // from the first report to today, days without runs as 0
            return self::put( self::emptySeries(), $byDay + array( $firstDay => 0, $today => 0 ) );
        };
        $total = $sum( $total );
        $channelRows = array();
        foreach ( array_keys( self::CHANNELS ) as $ch )
        {
            // every known channel, in a fixed order, zeros included: the page shows where installs did not come from
            $channelRows[] = $sum( $channels[$ch] ?? ( $zero + array( 'channel' => $ch, 'label' => self::CHANNELS[$ch], 'month_runs' => 0, 'month_installs' => 0 ) ) );
        }
        $wizardOnly = $channels['wizard'] ?? $zero;
        return array(
            'source' => 'runs',
            'built_at' => $now,
            'last_report' => $lastReport,
            'end' => $today,
            'first_day' => $firstDay,
            'available' => $total['runs'] > 0,
            'totals' => $total + array( 'confirmed_both' => $both ),
            'month' => $sum( $month ),
            'prev_month' => $sum( $prevMonth ),
            'versions' => $rows,
            'channels' => $channelRows,
            'wizard' => $sum( array_intersect_key( $wizardOnly, $zero ) ),
            'internal' => $sum( $internal ),
            'version_count' => count( $rows ),
            'series' => $series( $runsByDay ),
            'series_installs' => $series( $installsByDay ),
        );
    }

    /**
     * Upgrades per month, from and to version, public only: rows of the upgrade table (day, from_version,
     * to_version, channel, internal, outcome) plus kept monthly rows (month, from_version, to_version, channel,
     * internal, ok, failed). Newest month first, then the most upgrades.
     * @return array{rows:list<array>,total_ok:int,total_failed:int,internal_ok:int}
     */
    public static function upgrades( array $runs, array $monthly = array() ): array
    {
        $out = array();
        $internalOk = 0;
        $add = function ( string $month, string $from, string $to, string $ch, int $int, int $ok, int $failed ) use ( &$out, &$internalOk ) {
            if ( $int )
            {
                $internalOk += $ok;
                return;
            }
            $key = $month . '|' . $from . '|' . $to . '|' . $ch;
            if ( !isset( $out[$key] ) )
            {
                $out[$key] = array( 'month' => $month, 'from' => $from, 'to' => $to, 'channel' => $ch,
                                    'label' => self::CHANNELS[$ch] ?? $ch, 'ok' => 0, 'failed' => 0 );
            }
            $out[$key]['ok'] += $ok;
            $out[$key]['failed'] += $failed;
        };
        foreach ( $monthly as $m )
        {
            $add( (string) $m['month'], (string) $m['from_version'], (string) $m['to_version'], (string) $m['channel'], (int) $m['internal'], (int) $m['ok'], (int) $m['failed'] );
        }
        foreach ( $runs as $r )
        {
            $outcome = (string) ( $r['outcome'] ?? '' );
            if ( $outcome === '' )
            {
                // started, no result yet (or lost): not an upgrade until it says how it ended
                continue;
            }
            $add( substr( (string) $r['day'], 0, 7 ), (string) $r['from_version'], (string) $r['to_version'], (string) $r['channel'],
                  (int) ( $r['internal'] ?? 0 ), $outcome === 'success' ? 1 : 0, $outcome === 'failure' ? 1 : 0 );
        }
        $rows = array_values( $out );
        usort( $rows, function ( $a, $b ) {
            return strcmp( $b['month'], $a['month'] ) ?: ( $b['ok'] - $a['ok'] ) ?: strcmp( $a['from'] . $a['to'], $b['from'] . $b['to'] );
        } );
        return array( 'rows' => $rows, 'total_ok' => array_sum( array_column( $rows, 'ok' ) ),
                      'total_failed' => array_sum( array_column( $rows, 'failed' ) ), 'internal_ok' => $internalOk );
    }

    /** The public JSON of the view. */
    public static function forJson( array $view ): array
    {
        $totals = $view['totals'] ?? array();
        return array(
            'source' => 'runs',
            'updated' => !empty( $view['built_at'] ) ? gmdate( 'c', (int) $view['built_at'] ) : null,
            'last_report' => !empty( $view['last_report'] ) ? gmdate( 'c', (int) $view['last_report'] ) : null,
            'last_day' => $view['end'] ?? '',
            'classes' => array( 'new' => 'new installations', 'reinstall' => 're-installations',
                                'check' => 'requirements checks only (the first pages)', 'failed' => 'creating the site failed',
                                'incomplete' => 'left after the checks', 'runs' => 'every run, every channel' ),
            'channel_names' => self::CHANNELS,
            'channels' => $view['channels'] ?? array(),
            'setup_wizard' => $view['wizard'] ?? array(),
            'internal' => $view['internal'] ?? array(),
            'upgrades' => $view['upgrades'] ?? array(),
            'totals' => $totals,
            'last_30_days' => $view['month'] ?? array(),
            'versions' => $view['versions'] ?? array(),
            'daily' => $view['series'] ?? self::emptySeries(),
            'daily_installs' => $view['series_installs'] ?? self::emptySeries(),
            'privacy' => 'Anonymous: a random id per run, the install path, the version (and for an upgrade the version before), the steps, the outcome, PHP major.minor and the database type. Daily and monthly totals only; no per-run rows are published. No addresses or host names are stored.',
        );
    }

    /* ---------- daily series (as exppackagestats: start + one value per day) ---------- */

    /** @return array{start:string,d:list<int>} */
    public static function emptySeries(): array
    {
        return array( 'start' => '', 'd' => array() );
    }

    /** A day moved by $days (negative: back), as YYYY-MM-DD. */
    public static function addDays( string $day, int $days ): string
    {
        $date = new DateTimeImmutable( $day . ' 00:00:00', new DateTimeZone( 'UTC' ) );
        return $date->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' )->format( 'Y-m-d' );
    }

    /** Whole days from $from to $to ($to later: positive). */
    public static function daysBetween( string $from, string $to ): int
    {
        $a = new DateTimeImmutable( $from . ' 00:00:00', new DateTimeZone( 'UTC' ) );
        $b = new DateTimeImmutable( $to . ' 00:00:00', new DateTimeZone( 'UTC' ) );
        return (int) round( ( $b->getTimestamp() - $a->getTimestamp() ) / 86400 );
    }

    public static function isDay( $value ): bool
    {
        return is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) === 1;
    }

    /** The last day of a series, '' when empty. */
    public static function endDay( array $series ): string
    {
        if ( empty( $series['start'] ) || empty( $series['d'] ) )
        {
            return '';
        }
        return self::addDays( $series['start'], count( $series['d'] ) - 1 );
    }

    /**
     * Writes day values into a series (a newer answer replaces the stored value of the same day). Days between
     * the old end and a new day are filled with 0.
     * @param array<string,int> $values day => downloads
     */
    public static function put( array $series, array $values ): array
    {
        if ( !$values )
        {
            return $series;
        }
        ksort( $values );
        $days = array_keys( $values );
        $first = (string) $days[0];
        $last = (string) $days[count( $days ) - 1];
        if ( empty( $series['start'] ) || empty( $series['d'] ) )
        {
            $series = array( 'start' => $first, 'd' => array() );
        }
        elseif ( $first < $series['start'] )
        {
            $series['d'] = array_merge( array_fill( 0, self::daysBetween( $first, $series['start'] ), 0 ), $series['d'] );
            $series['start'] = $first;
        }
        $need = self::daysBetween( $series['start'], $last ) + 1;
        for ( $i = count( $series['d'] ); $i < $need; $i++ )
        {
            $series['d'][] = 0;
        }
        foreach ( $values as $day => $count )
        {
            $series['d'][self::daysBetween( $series['start'], (string) $day )] = max( 0, (int) $count );
        }
        return $series;
    }

    /** The series without the days after $day. */
    public static function trimAfter( array $series, string $day ): array
    {
        if ( empty( $series['start'] ) || empty( $series['d'] ) )
        {
            return $series;
        }
        if ( $day < $series['start'] )
        {
            return self::emptySeries();
        }
        $series['d'] = array_slice( $series['d'], 0, self::daysBetween( $series['start'], $day ) + 1 );
        return $series;
    }

    /** Sum of the $days days that end on $end (inclusive). Days outside the series count 0. */
    public static function sumWindow( array $series, string $end, int $days ): int
    {
        if ( empty( $series['start'] ) || empty( $series['d'] ) || $days <= 0 )
        {
            return 0;
        }
        $last = self::daysBetween( $series['start'], $end );
        $first = $last - $days + 1;
        $sum = 0;
        for ( $i = max( 0, $first ); $i <= $last && $i < count( $series['d'] ); $i++ )
        {
            $sum += $series['d'][$i];
        }
        return $sum;
    }

    public static function total( array $series ): int
    {
        return empty( $series['d'] ) ? 0 : (int) array_sum( $series['d'] );
    }

    /**
     * Day sums of several series, from the earliest start to $end (or the latest end).
     * @param list<array> $list
     */
    public static function combine( array $list, string $end = '' ): array
    {
        $start = '';
        $last = $end;
        foreach ( $list as $series )
        {
            if ( empty( $series['start'] ) || empty( $series['d'] ) )
            {
                continue;
            }
            if ( $start === '' || $series['start'] < $start )
            {
                $start = $series['start'];
            }
            if ( $end === '' && self::endDay( $series ) > $last )
            {
                $last = self::endDay( $series );
            }
        }
        if ( $start === '' || $last === '' || $last < $start )
        {
            return self::emptySeries();
        }
        $out = array_fill( 0, self::daysBetween( $start, $last ) + 1, 0 );
        foreach ( $list as $series )
        {
            if ( empty( $series['start'] ) || empty( $series['d'] ) )
            {
                continue;
            }
            $offset = self::daysBetween( $start, $series['start'] );
            foreach ( $series['d'] as $i => $count )
            {
                if ( isset( $out[$offset + $i] ) )
                {
                    $out[$offset + $i] += $count;
                }
            }
        }
        return array( 'start' => $start, 'd' => $out );
    }

    /**
     * Sums of the last $weeks whole 7-day blocks that end on $end, oldest first (for sparklines).
     * @return list<int>
     */
    public static function weekly( array $series, string $end, int $weeks ): array
    {
        $out = array();
        for ( $w = $weeks - 1; $w >= 0; $w-- )
        {
            $out[] = self::sumWindow( $series, self::addDays( $end, -7 * $w ), 7 );
        }
        return $out;
    }

    /**
     * The points of an SVG polyline in a $width x $height box (y grows down), values scaled to the largest one;
     * all zeros give a flat line on the baseline.
     * @param list<int> $values
     */
    public static function sparkline( array $values, int $width = 100, int $height = 24 ): string
    {
        $n = count( $values );
        if ( $n === 0 )
        {
            return '';
        }
        $max = max( $values );
        $pad = 2;
        $points = array();
        foreach ( $values as $i => $value )
        {
            $x = $n === 1 ? $width / 2 : $i * $width / ( $n - 1 );
            $y = $max > 0 ? $height - $pad - ( $value / $max ) * ( $height - 2 * $pad ) : $height - $pad;
            $points[] = round( $x, 1 ) . ',' . round( $y, 1 );
        }
        return implode( ' ', $points );
    }

    /**
     * Date ranges of at most $chunk days that cover $from to $to, oldest first (npm answers 18 months at most).
     * @return list<array{0:string,1:string}>
     */
    public static function chunks( string $from, string $to, int $chunk ): array
    {
        $out = array();
        $chunk = max( 1, $chunk );
        while ( $from <= $to )
        {
            $end = self::addDays( $from, $chunk - 1 );
            if ( $end > $to )
            {
                $end = $to;
            }
            $out[] = array( $from, $end );
            $from = self::addDays( $end, 1 );
        }
        return $out;
    }
}
