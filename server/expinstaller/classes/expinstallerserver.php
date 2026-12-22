<?php
/**
 * The request side of install.exponential.earth: every route counts its hit (expInstallerStats), passes the abuse
 * check (expInstallerAbuse), and serves the signed files verbatim from var/expinstaller/ (written by the release
 * tool on the build host). Before the launch ([InstallerSettings] Public=disabled) anonymous requests get 404;
 * users with expinstaller/preview or expinstaller/admin see everything.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

class expInstallerServer
{
    public static function ini()
    {
        return eZINI::instance( 'expinstaller.ini' );
    }

    /** The folder with manifests, signatures, installer.sh, recipes and downloads. */
    public static function filesDir()
    {
        $dir = self::ini()->variable( 'InstallerSettings', 'FilesDir' );
        return $dir !== '' ? rtrim( $dir, '/' ) : eZSys::rootDir() . '/var/expinstaller';
    }

    public static function db()
    {
        return new expInstallerEzDb();
    }

    /** The counters; requests from [Stats] InternalSources[] (our own automation, private settings) are internal. */
    public static function stats()
    {
        $ini = self::ini();
        $sources = $ini->hasVariable( 'Stats', 'InternalSources' ) ? $ini->variable( 'Stats', 'InternalSources' ) : array();
        return new expInstallerStats( self::db(), is_array( $sources ) ? $sources : array() );
    }

    /** The install and upgrade runs of every install path ([Runs] of expinstaller.ini). */
    public static function runs()
    {
        $settings = array();
        $ini = self::ini();
        foreach ( array( 'KeepRunDays', 'NewRunsPerMinute', 'ReportsPerMinute', 'MaxEventsPerRun', 'RebuildSeconds', 'SparkWeeks' ) as $k )
        {
            if ( $ini->hasVariable( 'Runs', $k ) )
                $settings[$k] = (int)$ini->variable( 'Runs', $k );
        }
        $engine = eZDB::instance()->databaseName();
        return new expInstallerRunStore( self::db(), in_array( $engine, array( 'postgresql', 'sqlite' ), true ) ? $engine : 'mysql', $settings );
    }

    public static function security()
    {
        return new expInstallerSecurity( self::db(), eZSys::rootDir() . '/var/expinstaller/alert.state' );
    }

    public static function abuse()
    {
        $abuse = new expInstallerAbuse( self::db(), self::security() );
        $ini = self::ini();
        foreach ( array( 'PerMinute' => 'per_minute', 'PerHour' => 'per_hour', 'BurstBinary' => 'burst_binary', 'LoopPerHour' => 'loop_per_hour', 'AsnPerMinute' => 'asn_per_minute', 'BlockSeconds' => 'block_seconds' ) as $k => $l )
        {
            if ( $ini->hasVariable( 'Abuse', $k ) )
                $abuse->limits[$l] = (int)$ini->variable( 'Abuse', $k );
        }
        if ( $ini->hasVariable( 'Abuse', 'BadAsnList' ) )
            $abuse->badAsns = array_map( 'intval', (array)$ini->variable( 'Abuse', 'BadAsnList' ) );
        return $abuse;
    }

    /** Whether the current user may see the installer before the launch. */
    public static function visible()
    {
        if ( self::ini()->variable( 'InstallerSettings', 'Public' ) === 'enabled' )
            return true;
        $user = eZUser::currentUser();
        foreach ( array( 'preview', 'admin' ) as $f )
        {
            $access = $user->hasAccessTo( 'expinstaller', $f );
            if ( $access['accessWord'] !== 'no' )
                return true;
        }
        return false;
    }

    public static function clientIp()
    {
        // the load balancer sets X-Forwarded-For; the last hop it added is the client
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '';
        if ( self::ini()->variable( 'InstallerSettings', 'TrustForwardedFor' ) === 'enabled' && !empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) )
        {
            $parts = array_map( 'trim', explode( ',', $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
            $ip = end( $parts );
        }
        return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
    }

    /**
     * Counts the hit and checks abuse. Exits with 429 for a blocked source, 404 before the launch.
     *
     * @return string the ip hash
     */
    public static function begin( $route, array $extra = array() )
    {
        $ip = self::clientIp();
        $country = expInstallerRequest::country( $ip );
        $asn = expInstallerRequest::asn( $ip );
        $hash = '';
        try
        {
            $hash = self::stats()->record( array(
                'route' => $route, 'status' => 200, 'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : '',
                'referer' => isset( $_SERVER['HTTP_REFERER'] ) ? $_SERVER['HTTP_REFERER'] : '', 'ip' => $ip, 'country' => $country, 'asn' => $asn,
                'channel' => isset( $_GET['channel'] ) ? $_GET['channel'] : '',
                // our own automation says so (EXP_TELEMETRY_CHANNEL_INTERNAL=1 where it runs); it only ever takes a request out of the public figures
                'internal' => isset( $_SERVER['HTTP_X_EXP_INTERNAL'] ) && trim( (string)$_SERVER['HTTP_X_EXP_INTERNAL'] ) === '1',
            ) + $extra );
            $decision = self::abuse()->decide( $hash, $asn, $country, $route, strtolower( (string)parse_url( isset( $_SERVER['HTTP_REFERER'] ) ? $_SERVER['HTTP_REFERER'] : '', PHP_URL_HOST ) ) );
        }
        catch ( \Exception $e )
        {
            eZDebug::writeError( 'expinstaller: counting failed: ' . $e->getMessage(), __METHOD__ );
            $decision = null;
        }
        if ( $decision !== null )
            self::finish( $decision['status'], 'text/plain', "Too many requests. Try again in {$decision['retry_after']} seconds.\n", array( 'Retry-After' => (string)$decision['retry_after'] ) );
        if ( !self::visible() )
            self::finish( 404, 'text/plain', "Not found\n" );
        return $hash;
    }

    public static function finish( $status, $type, $body, array $headers = array() )
    {
        $texts = array( 200 => 'OK', 204 => 'No Content', 304 => 'Not Modified', 400 => 'Bad Request', 403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 413 => 'Payload Too Large', 429 => 'Too Many Requests', 503 => 'Service Unavailable' );
        header( 'HTTP/1.1 ' . $status . ' ' . ( isset( $texts[$status] ) ? $texts[$status] : '' ) );
        header( 'Content-Type: ' . $type );
        header( 'X-Content-Type-Options: nosniff' );
        foreach ( $headers as $k => $v )
            header( "$k: $v" );
        if ( $body !== '' )
        {
            header( 'Content-Length: ' . strlen( $body ) );
            echo $body;
        }
        eZExecution::cleanExit();
    }

    /** Serves a file of the files folder verbatim, with its sha256 and an ETag; 404 when it is missing. */
    public static function serveFile( $relative, $type, $maxAge, array $extraHeaders = array() )
    {
        $relative = ltrim( (string)$relative, '/' );
        if ( strpos( $relative, '..' ) !== false || !preg_match( '#^[A-Za-z0-9._/-]+$#', $relative ) )
            self::finish( 404, 'text/plain', "Not found\n" );
        $file = self::filesDir() . '/' . $relative;
        if ( !is_file( $file ) )
            self::finish( 404, 'text/plain', "Not found\n" );
        // the sha256 of a large file comes from its sidecar <file>.sha256 (written when it is published)
        $size = filesize( $file );
        $sidecar = $file . '.sha256';
        $sha = is_file( $sidecar ) ? substr( trim( (string)file_get_contents( $sidecar ) ), 0, 64 ) : hash_file( 'sha256', $file );
        $headers = array( 'ETag' => '"' . $sha . '"', 'X-Content-Sha256' => $sha, 'Cache-Control' => 'public, max-age=' . (int)$maxAge ) + $extraHeaders;
        if ( isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) && trim( $_SERVER['HTTP_IF_NONE_MATCH'], '"' ) === $sha )
            self::finish( 304, $type, '', array( 'ETag' => '"' . $sha . '"' ) );
        if ( $size <= 8 * 1048576 )
            self::finish( 200, $type, (string)file_get_contents( $file ), $headers );
        // large files: the front web server sends them itself when it offers an internal location for the files
        // folder ([InstallerSettings] AccelRedirectPrefix, nginx X-Accel-Redirect); the hit is counted already
        $accel = self::ini()->hasVariable( 'InstallerSettings', 'AccelRedirectPrefix' ) ? (string)self::ini()->variable( 'InstallerSettings', 'AccelRedirectPrefix' ) : '';
        if ( $accel !== '' )
            self::finish( 200, $type, '', $headers + array( 'X-Accel-Redirect' => rtrim( $accel, '/' ) . '/' . $relative ) );
        // streamed in chunks: bundles are hundreds of MB
        header( 'HTTP/1.1 200 OK' );
        header( 'Content-Type: ' . $type );
        header( 'Content-Length: ' . $size );
        header( 'X-Content-Type-Options: nosniff' );
        foreach ( $headers as $k => $v )
            header( "$k: $v" );
        while ( ob_get_level() > 0 )
            ob_end_flush();
        $fh = fopen( $file, 'rb' );
        while ( !feof( $fh ) )
        {
            echo fread( $fh, 1048576 );
            flush();
        }
        fclose( $fh );
        eZExecution::cleanExit();
    }

    /**
     * The Exponential versions the installer offers: dev-main and every stable tag from 6.0.0 on, live from Packagist
     * (cached one hour in var/expinstaller/versions-6.0.json). The default is the newest tag with exp:install (6.0.15
     * and later), else dev-main. A new kernel tag shows up here without a new installer release. Each version carries
     * how it installs and its proven PHP range (the same table as the launcher's ExponentialVersions::SUPPORT).
     */
    public static function exponentialVersions( $now = null )
    {
        $now = $now === null ? time() : (int)$now;
        $cache = self::filesDir() . '/versions-6.0.json';
        $tags = null;
        if ( is_file( $cache ) && filemtime( $cache ) > $now - 3600 )
            $tags = json_decode( (string)file_get_contents( $cache ), true );
        if ( !is_array( $tags ) )
        {
            $ctx = stream_context_create( array( 'http' => array( 'timeout' => 5, 'header' => "User-Agent: expinstaller\r\n" ) ) );
            $p2 = json_decode( (string)@file_get_contents( 'https://repo.packagist.org/p2/se7enxweb/exponential.json', false, $ctx ), true );
            $tags = array();
            foreach ( isset( $p2['packages']['se7enxweb/exponential'] ) ? $p2['packages']['se7enxweb/exponential'] : array() as $p )
            {
                $v = ltrim( isset( $p['version'] ) ? (string)$p['version'] : '', 'v' );
                if ( preg_match( '/^\d+\.\d+\.\d+(\.\d+)?$/', $v ) && version_compare( $v, '6.0.0', '>=' ) )
                    $tags[] = $v;
            }
            if ( $tags )
                @file_put_contents( $cache, json_encode( $tags ) );
            elseif ( is_file( $cache ) )
                $tags = (array)json_decode( (string)file_get_contents( $cache ), true );
        }
        $tags = array_values( array_unique( $tags ) );
        usort( $tags, function ( $a, $b ) { return version_compare( $b, $a ); } );
        $versions = array( array( 'version' => 'dev-main', 'kind' => 'branch', 'unattended' => true ) + self::versionSupport( 'dev-main' ) );
        $default = 'dev-main';
        foreach ( $tags as $t )
        {
            $unattended = version_compare( $t, '6.0.15', '>=' );
            $versions[] = array( 'version' => $t, 'kind' => 'tag', 'unattended' => $unattended ) + self::versionSupport( $t );
            if ( $unattended && $default === 'dev-main' )
                $default = $t;
        }
        return array( 'default' => $default, 'versions' => $versions );
    }

    /** How a version installs and its proven PHP range: [first version, php_min, php_max, install, notes], newest first. */
    const VERSION_SUPPORT = array(
        array( '6.0.15', '8.1', '8.5', 'exp:install', 'Velocity, Smarty, cronjob timers, every recipe' ),
        array( '6.0.10', '8.1', '8.5', 'setup wizard', "PHP's own server (no Velocity before 6.0.15); single-site recipes only" ),
        array( '6.0.0', '8.1', '8.5', 'setup wizard', "PHP's own server; single-site recipes only; site packages from the current package server" ),
    );

    public static function versionSupport( $version )
    {
        $v = strpos( $version, 'dev-' ) === 0 ? '9999' : ltrim( $version, 'v' );
        $row = self::VERSION_SUPPORT[count( self::VERSION_SUPPORT ) - 1];
        foreach ( self::VERSION_SUPPORT as $r )
        {
            if ( version_compare( $v, $r[0], '>=' ) )
            {
                $row = $r;
                break;
            }
        }
        $out = array( 'php_min' => $row[1], 'php_max' => $row[2], 'install' => $row[3], 'notes' => $row[4] );
        if ( $v === '6.0.0' )
            $out['notes'] .= '; no SQLite (MySQL/MariaDB); the plain site (no demo content)';
        return $out;
    }

    public static function channel()
    {
        $c = isset( $_GET['channel'] ) ? (string)$_GET['channel'] : 'stable';
        return in_array( $c, array( 'stable', 'beta', 'main' ), true ) ? $c : 'stable';
    }

    public static function json( $data, $status = 200, $maxAge = 60 )
    {
        self::finish( $status, 'application/json', json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n", array( 'Cache-Control' => 'public, max-age=' . (int)$maxAge ) );
    }
}
