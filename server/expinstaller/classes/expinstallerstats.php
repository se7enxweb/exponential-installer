<?php
/**
 * Counting without personal data: raw events for 30 days (with a daily-salted IP hash), aggregates forever.
 * Salts older than the retention are deleted, after which no hash can be linked to an address.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

class expInstallerStats
{
    const RETENTION_DAYS = 30;

    /** Aggregates: metric => the event columns it counts by. */
    public static $metrics = array(
        'route' => array( 'route' ),
        'route_status' => array( 'route', 'status' ),
        'channel' => array( 'route', 'channel' ),
        'installer_version' => array( 'installer_version' ),
        'os_arch' => array( 'os', 'arch' ),
        'php' => array( 'php' ),
        'country' => array( 'country' ),
        'client' => array( 'client' ),
        'recipe' => array( 'recipe' ),
        'launcher_version' => array( 'version' ),
        'ttfb' => array( 'route', 'ms_bucket' ),
        'hotlink' => array( 'route', 'referer_host' ),
    );

    private $db;

    /** @var list<string> addresses and networks of our own automation ([Stats] InternalSources[]) */
    private $internalSources;

    /** @param list<string> $internalSources addresses or CIDR networks whose requests are our own (never public) */
    public function __construct( expInstallerDb $db, array $internalSources = array() )
    {
        $this->db = $db;
        $this->internalSources = array_values( array_filter( array_map( 'trim', $internalSources ), 'strlen' ) );
    }

    /** The day's salt (binary), made on first use. */
    public function salt( $day )
    {
        $rows = $this->db->rows( 'SELECT salt FROM expinstaller_salt WHERE day = :day', array( ':day' => $day ) );
        if ( $rows )
            return hex2bin( $rows[0]['salt'] );
        $salt = random_bytes( 32 );
        try
        {
            $this->db->run( 'INSERT INTO expinstaller_salt (day, salt) VALUES (:day, :salt)', array( ':day' => $day, ':salt' => bin2hex( $salt ) ) );
        }
        catch ( \Exception $e )
        {
            // another request made it first
            $rows = $this->db->rows( 'SELECT salt FROM expinstaller_salt WHERE day = :day', array( ':day' => $day ) );
            return hex2bin( $rows[0]['salt'] );
        }
        return $salt;
    }

    /**
     * One request. $e: route, status, bytes, ms, user_agent, recipe, version, referer, ip (hashed here, then dropped),
     * country, asn, time, internal (true: the client said it is our own automation, X-Exp-Internal: 1). A request
     * from one of the internal sources is internal as well. Internal requests are stored but never counted in the
     * public figures.
     *
     * @return string the ip hash (for the abuse checks of the same request)
     */
    public function record( array $e )
    {
        $time = isset( $e['time'] ) ? (int)$e['time'] : time();
        $day = gmdate( 'Y-m-d', $time );
        $hash = expInstallerRequest::ipHash( isset( $e['ip'] ) ? $e['ip'] : '', $this->salt( $day ) );
        $ua = expInstallerRequest::parseUserAgent( isset( $e['user_agent'] ) ? $e['user_agent'] : '' );
        $refererHost = isset( $e['referer'] ) ? strtolower( (string)parse_url( (string)$e['referer'], PHP_URL_HOST ) ) : '';
        $internal = !empty( $e['internal'] ) || ( $this->internalSources && expInstallerRequest::inSources( isset( $e['ip'] ) ? $e['ip'] : '', $this->internalSources ) );
        $this->db->run(
            'INSERT INTO expinstaller_event (created, day, route, status, bytes, ms, ms_bucket, client, installer_version, os, arch, php, channel, recipe, version, country, asn, ip_hash, referer_host, internal) ' .
            'VALUES (:created, :day, :route, :status, :bytes, :ms, :bucket, :client, :iv, :os, :arch, :php, :channel, :recipe, :version, :country, :asn, :hash, :ref, :internal)',
            array(
                ':created' => $time, ':day' => $day, ':route' => substr( (string)$e['route'], 0, 24 ), ':status' => (int)( isset( $e['status'] ) ? $e['status'] : 200 ),
                ':bytes' => (int)( isset( $e['bytes'] ) ? $e['bytes'] : 0 ), ':ms' => (int)( isset( $e['ms'] ) ? $e['ms'] : 0 ),
                ':bucket' => expInstallerRequest::msBucket( isset( $e['ms'] ) ? (int)$e['ms'] : 0 ),
                ':client' => $ua['client'], ':iv' => $ua['installer_version'], ':os' => $ua['os'], ':arch' => $ua['arch'], ':php' => $ua['php'],
                ':channel' => $ua['channel'] !== '' ? $ua['channel'] : substr( preg_replace( '/[^a-z]/', '', isset( $e['channel'] ) ? (string)$e['channel'] : '' ), 0, 10 ),
                ':recipe' => substr( preg_replace( '/[^a-z0-9-]/', '', isset( $e['recipe'] ) ? (string)$e['recipe'] : '' ), 0, 64 ),
                ':version' => substr( preg_replace( '/[^0-9A-Za-z.+-]/', '', isset( $e['version'] ) ? (string)$e['version'] : '' ), 0, 32 ),
                ':country' => substr( preg_replace( '/[^A-Z]/', '', isset( $e['country'] ) ? (string)$e['country'] : '' ), 0, 2 ),
                ':asn' => (int)( isset( $e['asn'] ) ? $e['asn'] : 0 ), ':hash' => $hash,
                ':ref' => substr( preg_replace( '/[^a-z0-9.-]/', '', $refererHost ), 0, 253 ),
                ':internal' => $internal ? 1 : 0,
            )
        );
        return $hash;
    }

    /** An opt-in outcome report (already validated by expInstallerReport). */
    public function recordReport( array $p, $time = null )
    {
        $time = $time === null ? time() : (int)$time;
        $this->db->run(
            'INSERT INTO expinstaller_report (created, day, install_id, recipe, mode, ok, error_class, failed_step, seconds, installer, exponential, php, os, distro, arch, db, engine, steps) ' .
            'VALUES (:created, :day, :id, :recipe, :mode, :ok, :ec, :fs, :sec, :inst, :exp, :php, :os, :distro, :arch, :db, :engine, :steps)',
            array(
                ':created' => $time, ':day' => gmdate( 'Y-m-d', $time ), ':id' => $p['install_id'], ':recipe' => $p['recipe'],
                ':mode' => isset( $p['mode'] ) ? $p['mode'] : '', ':ok' => $p['ok'] ? 1 : 0,
                ':ec' => isset( $p['error_class'] ) ? $p['error_class'] : '', ':fs' => isset( $p['failed_step'] ) ? $p['failed_step'] : '',
                ':sec' => (int)round( isset( $p['seconds'] ) ? $p['seconds'] : 0 ), ':inst' => $p['installer'],
                ':exp' => isset( $p['exponential'] ) ? $p['exponential'] : '', ':php' => $p['php'], ':os' => $p['os'],
                ':distro' => isset( $p['distro'] ) ? $p['distro'] : '', ':arch' => $p['arch'], ':db' => isset( $p['db'] ) ? $p['db'] : '',
                ':engine' => isset( $p['engine'] ) ? $p['engine'] : '', ':steps' => json_encode( $p['steps'] ),
            )
        );
    }

    /** Rebuilds the aggregates of one day from its raw rows (idempotent). @return int rows written */
    public function aggregate( $day )
    {
        $this->db->run( 'DELETE FROM expinstaller_daily WHERE day = :day', array( ':day' => $day ) );
        $events = $this->db->rows( 'SELECT * FROM expinstaller_event WHERE day = :day', array( ':day' => $day ) );
        $buckets = array();
        foreach ( $events as $ev )
        {
            $internal = !empty( $ev['internal'] );
            if ( $internal )
            {
                // our own automation: its own admin line by route, never in a public metric or the funnel
                $this->add( $buckets, 'internal', array( 'route' => (string)$ev['route'] ), $ev['ip_hash'] );
            }
            foreach ( self::$metrics as $metric => $cols )
            {
                if ( $internal && in_array( $metric, self::PUBLIC_METRICS, true ) )
                    continue;
                if ( $metric === 'hotlink' && ( $ev['referer_host'] === '' || !in_array( $ev['route'], array( 'launcher', 'php', 'bundle' ), true ) ) )
                    continue;
                if ( $metric === 'recipe' && $ev['recipe'] === '' )
                    continue;
                $dims = array();
                foreach ( $cols as $c )
                    $dims[$c] = (string)$ev[$c];
                $this->add( $buckets, $metric, $dims, $ev['ip_hash'] );
            }
            $funnel = array( 'installer.sh' => '1-script', 'install.ps1' => '1-script', 'installer.bat' => '1-script', 'manifest' => '2-manifest', 'launcher' => '3-launcher' );
            if ( !$internal && isset( $funnel[$ev['route']] ) && (int)$ev['status'] < 400 )
                $this->add( $buckets, 'funnel', array( 'stage' => $funnel[$ev['route']] ), $ev['ip_hash'] );
        }
        foreach ( $this->db->rows( 'SELECT * FROM expinstaller_report WHERE day = :day', array( ':day' => $day ) ) as $r )
        {
            $this->add( $buckets, 'funnel', array( 'stage' => $r['ok'] ? '5-success' : '4-failed' ), $r['install_id'] );
            $this->add( $buckets, 'outcome', array( 'recipe' => $r['recipe'], 'os' => $r['os'], 'distro' => $r['distro'], 'ok' => (string)(int)$r['ok'] ), $r['install_id'] );
            if ( !$r['ok'] )
                $this->add( $buckets, 'error_class', array( 'recipe' => $r['recipe'], 'os' => $r['os'], 'error_class' => $r['error_class'], 'step' => $r['failed_step'] ), $r['install_id'] );
            if ( $r['exponential'] !== '' )
                $this->add( $buckets, 'exponential_version', array( 'version' => $r['exponential'] ), $r['install_id'] );
            if ( $r['mode'] === 'upgrade' )
                $this->add( $buckets, 'upgrade_path', array( 'to' => $r['exponential'] ), $r['install_id'] );
        }
        foreach ( $this->db->rows( 'SELECT type, severity, ip_hash FROM expinstaller_security WHERE day = :day', array( ':day' => $day ) ) as $s )
            $this->add( $buckets, 'security', array( 'type' => $s['type'], 'severity' => $s['severity'] ), $s['ip_hash'] );

        foreach ( $buckets as $b )
        {
            $this->db->run( 'INSERT INTO expinstaller_daily (day, metric, dims, dims_hash, hits, uniques) VALUES (:day, :metric, :dims, :hash, :hits, :uniques)',
                array( ':day' => $day, ':metric' => $b['metric'], ':dims' => $b['dims'], ':hash' => sha1( $b['metric'] . $b['dims'] ), ':hits' => $b['hits'], ':uniques' => count( $b['u'] ) ) );
        }
        return count( $buckets );
    }

    private function add( array &$buckets, $metric, array $dims, $unique )
    {
        ksort( $dims );
        $json = json_encode( $dims, JSON_UNESCAPED_SLASHES );
        $key = $metric . '|' . $json;
        if ( !isset( $buckets[$key] ) )
            $buckets[$key] = array( 'metric' => $metric, 'dims' => $json, 'hits' => 0, 'u' => array() );
        $buckets[$key]['hits']++;
        if ( $unique !== '' )
            $buckets[$key]['u'][$unique] = true;
    }

    /** Deletes raw rows and salts past the retention; aggregates stay. @return array counts per table */
    public function retention( $now = null, $days = self::RETENTION_DAYS )
    {
        $now = $now === null ? time() : (int)$now;
        $cut = gmdate( 'Y-m-d', $now - $days * 86400 );
        $out = array();
        foreach ( array( 'expinstaller_event', 'expinstaller_report', 'expinstaller_security', 'expinstaller_salt' ) as $table )
        {
            $n = $this->db->rows( "SELECT COUNT(*) AS n FROM $table WHERE day < :cut", array( ':cut' => $cut ) );
            $this->db->run( "DELETE FROM $table WHERE day < :cut", array( ':cut' => $cut ) );
            $out[$table] = (int)$n[0]['n'];
        }
        $this->db->run( 'DELETE FROM expinstaller_block WHERE expires < :now', array( ':now' => $now - 86400 ) );
        return $out;
    }

    /**
     * Aggregates for views and the API. Public metrics leave out security, abuse and hotlink rows.
     *
     * @return array[] day, metric, dims (array), hits, uniques
     */
    public function series( $metric, $from, $to )
    {
        $rows = $this->db->rows( 'SELECT day, metric, dims, hits, uniques FROM expinstaller_daily WHERE metric = :m AND day >= :from AND day <= :to ORDER BY day',
            array( ':m' => $metric, ':from' => $from, ':to' => $to ) );
        foreach ( $rows as $i => $r )
        {
            $rows[$i]['dims'] = json_decode( $r['dims'], true );
            $rows[$i]['hits'] = (int)$r['hits'];
            $rows[$i]['uniques'] = (int)$r['uniques'];
        }
        return $rows;
    }

    /** Median duration in seconds of successful opt-in reports of a recipe (raw rows: the last 30 days), or null. */
    public function medianSeconds( $recipe, $from, $to )
    {
        $rows = $this->db->rows( 'SELECT seconds FROM expinstaller_report WHERE recipe = :r AND ok = 1 AND day >= :f AND day <= :t ORDER BY seconds',
            array( ':r' => $recipe, ':f' => $from, ':t' => $to ) );
        $n = count( $rows );
        if ( $n === 0 )
            return null;
        $mid = intdiv( $n, 2 );
        return $n % 2 ? (int)$rows[$mid]['seconds'] : (int)round( ( $rows[$mid - 1]['seconds'] + $rows[$mid]['seconds'] ) / 2 );
    }

    /** Totals of a metric by one dimension over a period, largest first. */
    public function totals( $metric, $dim, $from, $to )
    {
        $out = array();
        foreach ( $this->series( $metric, $from, $to ) as $r )
        {
            $k = isset( $r['dims'][$dim] ) ? (string)$r['dims'][$dim] : '';
            if ( !isset( $out[$k] ) )
                $out[$k] = array( 'key' => $k, 'hits' => 0, 'uniques' => 0 );
            $out[$k]['hits'] += $r['hits'];
            $out[$k]['uniques'] += $r['uniques'];
        }
        usort( $out, function ( $a, $b ) { return $b['hits'] - $a['hits']; } );
        return array_values( $out );
    }

    const PUBLIC_METRICS = array( 'route', 'channel', 'installer_version', 'os_arch', 'php', 'country', 'recipe', 'launcher_version', 'funnel', 'outcome', 'exponential_version' );
}
