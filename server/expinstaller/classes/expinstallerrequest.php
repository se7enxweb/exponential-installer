<?php
/**
 * What the counters may know about one request: parsed from the installer's own User-Agent and headers, the
 * country (GeoIP, country only), the ASN, and a daily-salted hash of the IP. The IP itself is never returned,
 * stored or logged.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

class expInstallerRequest
{
    /** exp-install/0.1.0 (linux; x86_64; php 8.3; phar; stable)  and  exp-install-sh/0.1.0 (...; sh; stable) */
    const UA_PATTERN = '#^exp-install(-sh)?/([0-9A-Za-z.+-]{1,32}) \(([a-z]{1,10}); ([a-z0-9_]{1,12}); php ([0-9.]{1,8}|none); (phar|sh); ([a-z]{1,10})\)#';

    /**
     * @param string $userAgent
     * @return array client (installer, installer-sh, curl, wget, browser, bot, other), installer_version, os, arch,
     *               php, channel
     */
    public static function parseUserAgent( $userAgent )
    {
        $ua = (string)$userAgent;
        $out = array( 'client' => 'other', 'installer_version' => '', 'os' => '', 'arch' => '', 'php' => '', 'channel' => '' );
        if ( preg_match( self::UA_PATTERN, $ua, $m ) )
        {
            $out['client'] = $m[1] === '-sh' ? 'installer-sh' : 'installer';
            $out['installer_version'] = $m[2];
            $out['os'] = in_array( $m[3], array( 'linux', 'darwin', 'freebsd' ), true ) ? $m[3] : 'other';
            $out['arch'] = in_array( $m[4], array( 'x86_64', 'aarch64' ), true ) ? $m[4] : 'other';
            $out['php'] = $m[5] === 'none' ? 'none' : preg_replace( '/^(\d+\.\d+).*/', '$1', $m[5] );
            $out['channel'] = in_array( $m[7], array( 'stable', 'beta', 'main' ), true ) ? $m[7] : 'other';
            return $out;
        }
        if ( preg_match( '#^curl/#i', $ua ) )
            $out['client'] = 'curl';
        elseif ( preg_match( '#^Wget/#i', $ua ) )
            $out['client'] = 'wget';
        elseif ( preg_match( '#bot|crawl|spider|slurp|scan|python-requests|go-http-client|zgrab|masscan|nikto|sqlmap#i', $ua ) )
            $out['client'] = 'bot';
        elseif ( preg_match( '#Mozilla/#', $ua ) )
            $out['client'] = 'browser';
        return $out;
    }

    /**
     * HMAC-SHA256 of the IP with the day's random salt; the salt is deleted after the retention period, so a hash
     * can no longer be linked to an address, not even by trying every IPv4 address.
     *
     * @param string $ip
     * @param string $salt binary
     * @return string 64 hex
     */
    public static function ipHash( $ip, $salt )
    {
        return hash_hmac( 'sha256', strtolower( trim( (string)$ip ) ), $salt );
    }

    /** The /24 (IPv4) or /48 (IPv6) network of an IP, hashed the same way: for blocks of a whole network. */
    public static function networkHash( $ip, $salt )
    {
        $ip = trim( (string)$ip );
        if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) )
            $net = implode( '.', array_slice( explode( '.', $ip ), 0, 3 ) ) . '.0/24';
        else
        {
            $bin = @inet_pton( $ip );
            $net = $bin === false ? $ip : bin2hex( substr( $bin, 0, 6 ) ) . '::/48';
        }
        return hash_hmac( 'sha256', $net, $salt );
    }

    /**
     * True when $ip is one of $sources: addresses or networks (CIDR, IPv4 or IPv6), as [Stats] InternalSources[]
     * lists the hosts of our own automation. Invalid entries never match.
     *
     * @param list<string> $sources
     */
    public static function inSources( $ip, array $sources )
    {
        $bin = @inet_pton( trim( (string)$ip ) );
        if ( $bin === false )
            return false;
        foreach ( $sources as $source )
        {
            $parts = explode( '/', trim( (string)$source ), 2 );
            $net = @inet_pton( $parts[0] );
            if ( $net === false || strlen( $net ) !== strlen( $bin ) )
                continue;
            $bits = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? (int)$parts[1] : strlen( $net ) * 8;
            if ( $bits > strlen( $net ) * 8 )
                continue;
            $bytes = intdiv( $bits, 8 );
            if ( substr( $bin, 0, $bytes ) !== substr( $net, 0, $bytes ) )
                continue;
            $rest = $bits % 8;
            if ( $rest === 0 )
                return true;
            $mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
            if ( ( ord( $bin[$bytes] ) & $mask ) === ( ord( $net[$bytes] ) & $mask ) )
                return true;
        }
        return false;
    }

    /** Country code from a MaxMind country database, '' when unknown. Needs the maxminddb reader or the extension. */
    public static function country( $ip, $database = '/usr/share/GeoIP/GeoLite2-Country.mmdb' )
    {
        if ( !is_file( $database ) )
            return '';
        try
        {
            if ( class_exists( 'MaxMind\\Db\\Reader' ) )
            {
                $reader = new \MaxMind\Db\Reader( $database );
                $rec = $reader->get( $ip );
                $reader->close();
                return isset( $rec['country']['iso_code'] ) ? (string)$rec['country']['iso_code'] : '';
            }
            if ( function_exists( 'geoip_country_code_by_name' ) )
                return (string)@geoip_country_code_by_name( $ip );
        }
        catch ( \Exception $e )
        {
        }
        return '';
    }

    /** The ASN of an IP from the GeoLite2 ASN database, 0 when unknown. */
    public static function asn( $ip, $database = '/usr/share/GeoIP/GeoLite2-ASN.mmdb' )
    {
        if ( !is_file( $database ) || !class_exists( 'MaxMind\\Db\\Reader' ) )
            return 0;
        try
        {
            $reader = new \MaxMind\Db\Reader( $database );
            $rec = $reader->get( $ip );
            $reader->close();
            return isset( $rec['autonomous_system_number'] ) ? (int)$rec['autonomous_system_number'] : 0;
        }
        catch ( \Exception $e )
        {
            return 0;
        }
    }

    /** The route a path counts as, or 'other'. */
    public static function route( $path )
    {
        $map = array(
            '#^/installer\.sh$#' => 'installer.sh',
            '#^/install\.ps1$#' => 'install.ps1',
            '#^/installer\.bat$#' => 'installer.bat',
            '#^/minisign\.pub$#' => 'key',
            '#^/api/v1/manifest\.minisig$#' => 'manifest.sig',
            '#^/api/v1/manifest$#' => 'manifest',
            '#^/api/v1/channels$#' => 'channels',
            '#^/api/v1/recipes/[a-z0-9-]+$#' => 'recipe',
            '#^/api/v1/checksums$#' => 'checksums',
            '#^/api/v1/report$#' => 'report',
            '#^/api/v1/telemetry$#' => 'telemetry',
            '#^/schema/[a-z-]+\.schema\.json$#' => 'schema',
            '#^/api/v1/stats(/[a-z-]+)?$#' => 'stats',
            '#^/dl/exp-install-[0-9A-Za-z.+-]+\.phar$#' => 'launcher',
            '#^/dl/php/[A-Za-z0-9._-]+$#' => 'php',
            '#^/dl/exponential-[A-Za-z0-9._-]+\.tar\.gz$#' => 'bundle',
        );
        foreach ( $map as $re => $route )
        {
            if ( preg_match( $re, (string)$path ) )
                return $route;
        }
        return 'other';
    }

    /** Paths only scanners ask for (never a link of ours). */
    public static function isScannerPath( $path )
    {
        return (bool)preg_match( '#(^|/)(\.env|\.git/|wp-login\.php|wp-admin|xmlrpc\.php|phpmyadmin|\.aws/|config\.php\.bak|server-status|actuator/|cgi-bin/|\.DS_Store|vendor/phpunit|boaform|HNAP1)#i', (string)$path );
    }

    /** Bucket of a duration in ms, for time-to-first-byte and download time charts. */
    public static function msBucket( $ms )
    {
        foreach ( array( 50, 100, 250, 500, 1000, 2500, 5000, 10000 ) as $b )
        {
            if ( $ms <= $b )
                return '<=' . $b;
        }
        return '>10000';
    }
}
