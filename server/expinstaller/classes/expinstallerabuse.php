<?php
/**
 * Network-abuse limits keyed by the salted IP hash and the ASN: request rate, bursts of the same binary, download
 * loops, hotlinking and known-bad networks. Over a limit the source is throttled (429) until its block expires.
 * Blocks are listed and lifted in the admin view.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

class expInstallerAbuse
{
    public $limits = array(
        'per_minute' => 60,        // requests of one source per minute
        'per_hour' => 600,
        'burst_binary' => 10,      // downloads of the same binary route in 60 s
        'loop_per_hour' => 30,     // launcher downloads of one source per hour
        'asn_per_minute' => 1200,
        'block_seconds' => 900,
    );
    /** @var int[] ASNs with a record of abuse (expinstaller.ini [Abuse] BadAsnList[]) */
    public $badAsns = array();
    /** @var string[] own hosts: referers that are not hotlinks */
    public $ownHosts = array( 'install.exponential.earth', 'exponential.earth', 'www.exponential.earth' );

    private $db;
    private $security;

    public function __construct( expInstallerDb $db, expInstallerSecurity $security )
    {
        $this->db = $db;
        $this->security = $security;
    }

    /** An active block of the hash or the ASN, or null. */
    public function activeBlock( $ipHash, $asn, $now = null )
    {
        $now = $now === null ? time() : (int)$now;
        $rows = $this->db->rows( "SELECT * FROM expinstaller_block WHERE expires > :now AND ((source_kind = 'hash' AND source = :h) OR (source_kind = 'asn' AND source = :a)) ORDER BY expires DESC",
            array( ':now' => $now, ':h' => (string)$ipHash, ':a' => (string)(int)$asn ) );
        if ( !$rows )
            return null;
        $this->db->run( 'UPDATE expinstaller_block SET hits = hits + 1 WHERE id = :id', array( ':id' => (int)$rows[0]['id'] ) );
        return $rows[0];
    }

    public function block( $kind, $source, $reason, $seconds, $now = null )
    {
        $now = $now === null ? time() : (int)$now;
        $this->db->run( 'INSERT INTO expinstaller_block (source_kind, source, reason, created, expires, hits) VALUES (:k, :s, :r, :c, :e, 0)',
            array( ':k' => $kind, ':s' => (string)$source, ':r' => substr( (string)$reason, 0, 64 ), ':c' => $now, ':e' => $now + (int)$seconds ) );
    }

    public function lift( $id )
    {
        $this->db->run( 'UPDATE expinstaller_block SET expires = :now WHERE id = :id', array( ':now' => time(), ':id' => (int)$id ) );
    }

    /**
     * Decides about a request that was just recorded. @return array|null ['status' => 429|403, 'retry_after' => s,
     * 'reason' => ...] when the request must be refused
     */
    public function decide( $ipHash, $asn, $country, $route, $refererHost, $now = null )
    {
        $now = $now === null ? time() : (int)$now;
        if ( $b = $this->activeBlock( $ipHash, $asn, $now ) )
            return array( 'status' => 429, 'retry_after' => max( 1, (int)$b['expires'] - $now ), 'reason' => $b['reason'] );

        if ( $asn && in_array( (int)$asn, $this->badAsns, true ) && in_array( $route, array( 'launcher', 'php', 'bundle' ), true ) )
            $this->security->record( 'bad-network', $ipHash, $asn, $country, array( 'route' => $route ), $now );

        if ( $refererHost !== '' && !in_array( $refererHost, $this->ownHosts, true ) && in_array( $route, array( 'launcher', 'php', 'bundle' ), true ) )
            $this->security->record( 'hotlink', $ipHash, $asn, $country, array( 'route' => $route, 'referer' => $refererHost ), $now );

        $count = function ( $since, $extra = '', array $p = array() ) use ( $ipHash ) {
            $r = $this->db->rows( "SELECT COUNT(*) AS n FROM expinstaller_event WHERE ip_hash = :h AND created >= :t $extra", array( ':h' => $ipHash, ':t' => $since ) + $p );
            return (int)$r[0]['n'];
        };
        $checks = array(
            array( 'rate', $count( $now - 60 ) > $this->limits['per_minute'] || $count( $now - 3600 ) > $this->limits['per_hour'] ),
            array( 'burst', in_array( $route, array( 'launcher', 'php', 'bundle' ), true ) && $count( $now - 60, 'AND route = :r', array( ':r' => $route ) ) > $this->limits['burst_binary'] ),
            array( 'loop', $route === 'launcher' && $count( $now - 3600, 'AND route = :r', array( ':r' => 'launcher' ) ) > $this->limits['loop_per_hour'] ),
        );
        foreach ( $checks as $c )
        {
            if ( $c[1] )
            {
                $this->block( 'hash', $ipHash, $c[0], $this->limits['block_seconds'], $now );
                $this->security->record( $c[0], $ipHash, $asn, $country, array( 'route' => $route ), $now );
                return array( 'status' => 429, 'retry_after' => $this->limits['block_seconds'], 'reason' => $c[0] );
            }
        }
        if ( $asn )
        {
            $r = $this->db->rows( 'SELECT COUNT(*) AS n FROM expinstaller_event WHERE asn = :a AND created >= :t', array( ':a' => (int)$asn, ':t' => $now - 60 ) );
            if ( (int)$r[0]['n'] > $this->limits['asn_per_minute'] )
            {
                $this->block( 'asn', (string)(int)$asn, 'asn-rate', $this->limits['block_seconds'], $now );
                $this->security->record( 'rate', $ipHash, $asn, $country, array( 'scope' => 'asn' ), $now );
                return array( 'status' => 429, 'retry_after' => $this->limits['block_seconds'], 'reason' => 'asn-rate' );
            }
        }
        return null;
    }

    /** @return array[] active and recently expired blocks for the admin view */
    public function blocks( $now = null )
    {
        $now = $now === null ? time() : (int)$now;
        return $this->db->rows( 'SELECT * FROM expinstaller_block WHERE expires > :t ORDER BY expires DESC', array( ':t' => $now - 86400 ) );
    }
}
