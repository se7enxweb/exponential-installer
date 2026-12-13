<?php
/**
 * Validates POST /api/v1/report bodies against the installer's telemetry schema (the same rules as
 * schema/telemetry.schema.json of exp-install, written out here so the extension needs no schema library).
 * Anything that does not fit is refused, so nothing unexpected is ever stored.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

class expInstallerReport
{
    const MAX_BYTES = 4096;

    /** @return array|null the payload, or null when it is not one of the two allowed shapes */
    public static function parse( $body )
    {
        if ( !is_string( $body ) || strlen( $body ) > self::MAX_BYTES )
            return null;
        $p = json_decode( $body, true );
        if ( !is_array( $p ) || !isset( $p['kind'], $p['schema'] ) || $p['schema'] !== 1 )
            return null;
        if ( $p['kind'] === 'verify-failure' )
            return self::verifyFailure( $p );
        if ( $p['kind'] === 'outcome' )
            return self::outcome( $p );
        return null;
    }

    private static function only( array $p, array $allowed )
    {
        return array_diff( array_keys( $p ), $allowed ) === array();
    }

    private static function matches( $p, $key, $re, $required = true )
    {
        if ( !array_key_exists( $key, $p ) )
            return !$required;
        return is_string( $p[$key] ) && preg_match( $re, $p[$key] );
    }

    private static function verifyFailure( array $p )
    {
        if ( !self::only( $p, array( 'kind', 'schema', 'installer', 'check', 'object', 'mirror', 'expected', 'received' ) ) )
            return null;
        $ok = self::matches( $p, 'installer', '/^[0-9A-Za-z.+-]{1,32}$/' )
            && in_array( isset( $p['check'] ) ? $p['check'] : '', array( 'signature', 'checksum', 'expired', 'key' ), true )
            && in_array( isset( $p['object'] ) ? $p['object'] : '', array( 'manifest', 'launcher', 'php', 'recipe', 'composer', 'other' ), true )
            && self::matches( $p, 'mirror', '/^[a-z0-9.-]{1,253}$/' )
            && self::matches( $p, 'expected', '/^[0-9a-f]{0,64}$/' )
            && self::matches( $p, 'received', '/^[0-9a-f]{0,64}$/', false );
        return $ok ? $p : null;
    }

    private static function outcome( array $p )
    {
        $allowed = array( 'kind', 'schema', 'install_id', 'run_id', 'recipe', 'mode', 'ok', 'error_class', 'failed_step', 'seconds', 'installer', 'exponential',
                          'php', 'php_static', 'os', 'distro', 'distro_version', 'arch', 'db', 'engine', 'upgrade_from', 'steps', 'download_kbps' );
        if ( !self::only( $p, $allowed ) )
            return null;
        $ok = self::matches( $p, 'install_id', '/^[0-9a-f]{32}$/' )
            && self::matches( $p, 'run_id', '/^[0-9a-f]{32}$/', false )
            && self::matches( $p, 'recipe', '/^[a-z][a-z0-9-]*(\/[a-z][a-z0-9-]*)?$/' )
            && isset( $p['ok'] ) && is_bool( $p['ok'] )
            && self::matches( $p, 'installer', '/^[0-9A-Za-z.+-]{1,32}$/' )
            && self::matches( $p, 'php', '/^\d+\.\d+(\.\d+)?$/' )
            && in_array( isset( $p['os'] ) ? $p['os'] : '', array( 'linux', 'darwin', 'freebsd' ), true )
            && in_array( isset( $p['arch'] ) ? $p['arch'] : '', array( 'x86_64', 'aarch64', 'other' ), true )
            && self::matches( $p, 'error_class', '/^[a-z]+(\.[a-z-]+)?$/', false )
            && self::matches( $p, 'failed_step', '/^[a-z][a-z0-9-]*$/', false )
            && self::matches( $p, 'exponential', '/^[0-9A-Za-z.+-]{0,32}$/', false )
            && self::matches( $p, 'distro', '/^[a-z0-9-]{0,24}$/', false )
            && self::matches( $p, 'distro_version', '/^[0-9.]{0,12}$/', false )
            && ( !isset( $p['mode'] ) || in_array( $p['mode'], array( 'quickstart', 'custom', 'recipe', 'plan', 'upgrade' ), true ) )
            && ( !isset( $p['db'] ) || in_array( $p['db'], array( 'sqlite', 'mysql', 'pgsql', 'other' ), true ) )
            && ( !isset( $p['engine'] ) || in_array( $p['engine'], array( 'qbix', 'php', 'frankenphp', 'apache', 'nginx', 'none', 'other' ), true ) )
            && isset( $p['steps'] ) && is_array( $p['steps'] ) && count( $p['steps'] ) <= 64;
        if ( !$ok )
            return null;
        foreach ( $p['steps'] as $s )
        {
            if ( !is_array( $s ) || !self::only( $s, array( 'id', 'state', 'ms' ) ) || !self::matches( $s, 'id', '/^[a-z][a-z0-9-]*$/' )
                 || !in_array( isset( $s['state'] ) ? $s['state'] : '', array( 'ok', 'skip', 'fail', 'plan' ), true ) || !isset( $s['ms'] ) || !is_int( $s['ms'] ) || $s['ms'] < 0 )
                return null;
        }
        return $p;
    }
}
