<?php
/**
 * Security events of install.exponential.earth: verification failures reported by clients, tampered or stale
 * manifest requests, unknown-version probes, scanner paths, downloads from known-bad networks, rate and abuse
 * blocks. Rows hold the salted IP hash, never the IP. A spike of verification failures (possible MITM or mirror
 * compromise) opens an alertdesk incident and notes it on gnubus, at most once an hour.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

class expInstallerSecurity
{
    const TYPES = array( 'verify-failure', 'tampered-manifest', 'stale-manifest', 'unknown-version', 'scanner', 'not-found', 'bad-network', 'rate', 'burst', 'hotlink', 'loop', 'blocked' );

    private $db;
    /** @var callable|null fn( string $subject, string $body ): void, for tests */
    public $alerter;
    public $stateFile;

    public function __construct( expInstallerDb $db, $stateFile = null )
    {
        $this->db = $db;
        $this->stateFile = $stateFile;
    }

    public static function severity( $type )
    {
        $map = array( 'verify-failure' => 'high', 'tampered-manifest' => 'high', 'bad-network' => 'medium', 'burst' => 'medium',
                      'rate' => 'medium', 'loop' => 'low', 'stale-manifest' => 'low', 'unknown-version' => 'low', 'scanner' => 'low',
                      'not-found' => 'info', 'hotlink' => 'info', 'blocked' => 'info' );
        return isset( $map[$type] ) ? $map[$type] : 'info';
    }

    /** @param array $detail no IPs, no free text from the request beyond short, filtered values */
    public function record( $type, $ipHash, $asn = 0, $country = '', array $detail = array(), $time = null )
    {
        if ( !in_array( $type, self::TYPES, true ) )
            $type = 'not-found';
        $time = $time === null ? time() : (int)$time;
        $this->db->run( 'INSERT INTO expinstaller_security (created, day, type, severity, ip_hash, asn, country, detail) VALUES (:c, :d, :t, :s, :h, :a, :co, :de)',
            array( ':c' => $time, ':d' => gmdate( 'Y-m-d', $time ), ':t' => $type, ':s' => self::severity( $type ), ':h' => (string)$ipHash,
                   ':a' => (int)$asn, ':co' => substr( (string)$country, 0, 2 ), ':de' => json_encode( $detail, JSON_UNESCAPED_SLASHES ) ) );
        if ( $type === 'verify-failure' )
            $this->checkSpike( $time );
    }

    /** Verification failures in the last hour above the limit, or three mirrors in ten minutes: alert once an hour. */
    public function checkSpike( $now = null, $perHour = 5, $mirrors = 3 )
    {
        $now = $now === null ? time() : (int)$now;
        $hour = $this->db->rows( "SELECT COUNT(*) AS n FROM expinstaller_security WHERE type = 'verify-failure' AND created >= :t", array( ':t' => $now - 3600 ) );
        $recent = $this->db->rows( "SELECT detail FROM expinstaller_security WHERE type = 'verify-failure' AND created >= :t", array( ':t' => $now - 600 ) );
        $hosts = array();
        foreach ( $recent as $r )
        {
            $d = json_decode( $r['detail'], true );
            if ( isset( $d['mirror'] ) )
                $hosts[$d['mirror']] = true;
        }
        $n = (int)$hour[0]['n'];
        if ( $n <= $perHour && count( $hosts ) < $mirrors )
            return false;
        if ( $this->stateFile && is_file( $this->stateFile ) && (int)file_get_contents( $this->stateFile ) > $now - 3600 )
            return false;
        if ( $this->stateFile )
            @file_put_contents( $this->stateFile, (string)$now );
        $subject = "[installer] $n signature/checksum failures in the last hour, " . count( $hosts ) . ' mirror(s): possible MITM or mirror compromise';
        $body = "install.exponential.earth clients report failed verification. Check the manifest signature and the mirrors:\n" .
                "xsh doc:show exponential-installer (section 9), admin view Installer > Security.";
        $this->alert( $subject, $body );
        return true;
    }

    private function alert( $subject, $body )
    {
        if ( is_callable( $this->alerter ) )
        {
            call_user_func( $this->alerter, $subject, $body );
            return;
        }
        // fixed argument lists, no shell: alertdesk incident and a gnubus note
        foreach ( array(
            array( '/usr/local/bin/xsh', 'alert:problem', '--source', 'expinstaller', '--key', 'verify-spike', '--subject', $subject, '--body', $body ),
            array( '/usr/local/bin/gnubus', 'send', '--to', 'all', '--subject', $subject, '--body', $body ),
        ) as $argv )
        {
            if ( !is_executable( $argv[0] ) )
                continue;
            $p = @proc_open( $argv, array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $pipes );
            if ( is_resource( $p ) )
                proc_close( $p );
        }
    }
}
