<?php
/**
 * GET routes of install.exponential.earth: script[/ps1|/bat], key, manifest[.minisig], channels, recipe/<name>, checksums,
 * download/<file>. Each counts its hit, then serves the signed files verbatim.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

require_once __DIR__ . '/../../classes/bootstrap.php';

$view = $Params['FunctionName'];
$name = isset( $Params['Name'] ) ? (string)$Params['Name'] : '';
// /dl/php/<file>: the download view takes a folder and a file
if ( isset( $Params['Sub'] ) && $Params['Sub'] !== '' && $Params['Sub'] !== null && $view === 'download' )
    $name .= '/' . (string)$Params['Sub'];
// Velocity answers paths that end in a static file type (.gz) itself: the vhost writes .tar.gz as ~targz
$name = str_replace( '~targz', '.tar.gz', $name );
$channel = expInstallerServer::channel();

switch ( $view )
{
    case 'script':
        // script: installer.sh; script/ps1: install.ps1 (Windows PowerShell); script/bat: installer.bat (the cmd
        // launcher). Each with a five-minute cache (the clean paths /installer.sh, /install.ps1, /installer.bat once
        // the vhost maps them). Any other name is 404: never another script under a name that was not asked for.
        $scripts = array(
            '' => array( 'installer.sh', 'text/x-shellscript; charset=utf-8', array() ),
            'ps1' => array( 'install.ps1', 'text/plain; charset=utf-8', array() ),
            'bat' => array( 'installer.bat', 'text/plain; charset=us-ascii', array( 'Content-Disposition' => 'attachment; filename="exp-installer.bat"' ) ),
        );
        if ( !isset( $scripts[$name] ) )
        {
            $hash = expInstallerServer::begin( 'other' );
            expInstallerServer::security()->record( 'not-found', $hash, 0, '', array( 'route' => 'script' ) );
            expInstallerServer::finish( 404, 'text/plain', "Not found\n" );
        }
        list( $file, $type, $headers ) = $scripts[$name];
        expInstallerServer::begin( $file );
        expInstallerServer::serveFile( $file, $type, 300, $headers );
        break;
    case 'key':
        expInstallerServer::begin( 'key' );
        expInstallerServer::serveFile( 'minisign.pub', 'text/plain; charset=utf-8', 86400 );
        break;
    case 'manifest':
        $sig = $name === 'minisig';
        $hash = expInstallerServer::begin( $sig ? 'manifest.sig' : 'manifest' );
        if ( !$sig && isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) && !is_file( expInstallerServer::filesDir() . "/manifest-$channel.json" ) )
            expInstallerServer::security()->record( 'stale-manifest', $hash, 0, '', array( 'channel' => $channel ) );
        expInstallerServer::serveFile( "manifest-$channel.json" . ( $sig ? '.minisig' : '' ), $sig ? 'text/plain' : 'application/json', 60 );
        break;
    case 'channels':
        expInstallerServer::begin( 'channels' );
        $out = array();
        foreach ( array( 'stable', 'beta', 'main' ) as $c )
        {
            $file = expInstallerServer::filesDir() . "/manifest-$c.json";
            if ( is_file( $file ) )
            {
                $m = json_decode( (string)file_get_contents( $file ), true );
                $out[] = array( 'channel' => $c, 'version' => isset( $m['version'] ) ? $m['version'] : '', 'issued' => isset( $m['issued'] ) ? $m['issued'] : '', 'expires' => isset( $m['expires'] ) ? $m['expires'] : '' );
            }
        }
        expInstallerServer::json( array( 'channels' => $out ) );
        break;
    case 'versions':
        expInstallerServer::begin( 'versions' );
        expInstallerServer::json( expInstallerServer::exponentialVersions(), 200, 300 );
        break;
    case 'recipe':
        if ( !preg_match( '/^[a-z][a-z0-9-]{0,63}$/', $name ) )
            expInstallerServer::finish( 404, 'text/plain', "Not found\n" );
        $hash = expInstallerServer::begin( 'recipe', array( 'recipe' => $name ) );
        if ( !is_file( expInstallerServer::filesDir() . "/recipes/$name.yaml" ) )
            expInstallerServer::security()->record( 'not-found', $hash, 0, '', array( 'route' => 'recipe' ) );
        expInstallerServer::serveFile( "recipes/$name.yaml", 'application/yaml; charset=utf-8', 300 );
        break;
    case 'checksums':
        expInstallerServer::begin( 'checksums' );
        $lines = array();
        foreach ( array( 'installer.sh', 'install.ps1', 'installer.bat', 'minisign.pub' ) as $f )
        {
            if ( is_file( expInstallerServer::filesDir() . "/$f" ) )
                $lines[] = hash_file( 'sha256', expInstallerServer::filesDir() . "/$f" ) . "  $f";
        }
        foreach ( glob( expInstallerServer::filesDir() . '/dl/*' ) ?: array() as $f )
        {
            if ( is_file( $f ) )
                $lines[] = hash_file( 'sha256', $f ) . '  dl/' . basename( $f );
        }
        expInstallerServer::finish( 200, 'text/plain; charset=utf-8', implode( "\n", $lines ) . "\n", array( 'Cache-Control' => 'public, max-age=300' ) );
        break;
    case 'download':
        if ( $name === 'count' )
        {
            // the front nginx sends /dl/ files itself (sendfile) and mirrors each request here: count it, send nothing
            $file = isset( $_GET['file'] ) ? (string)$_GET['file'] : '';
            if ( !preg_match( '#^[A-Za-z0-9._/-]{1,200}$#', $file ) || strpos( $file, '..' ) !== false )
                expInstallerServer::finish( 400, 'text/plain', "Bad file\n" );
            $route = expInstallerRequest::route( '/dl/' . $file );
            $version = preg_match( '/exp-install-([0-9A-Za-z.+-]+)\.phar$/', $file, $m ) ? $m[1] : '';
            $hash = expInstallerServer::begin( $route === 'other' ? 'other' : $route, array( 'version' => $version ) );
            if ( !is_file( expInstallerServer::filesDir() . '/dl/' . $file ) )
                expInstallerServer::security()->record( $route === 'launcher' ? 'unknown-version' : 'not-found', $hash, 0, '', array( 'route' => $route ) );
            expInstallerServer::finish( 204, 'text/plain', '' );
        }
        $route = expInstallerRequest::route( '/dl/' . $name );
        $version = preg_match( '/exp-install-([0-9A-Za-z.+-]+)\.phar$/', $name, $m ) ? $m[1] : '';
        $hash = expInstallerServer::begin( $route === 'other' ? 'other' : $route, array( 'version' => $version ) );
        if ( $route === 'launcher' && !is_file( expInstallerServer::filesDir() . '/dl/' . $name ) )
            expInstallerServer::security()->record( 'unknown-version', $hash, 0, '', array( 'version' => substr( $version, 0, 32 ) ) );
        expInstallerServer::serveFile( 'dl/' . $name, 'application/octet-stream', 31536000 );
        break;
}
expInstallerServer::finish( 404, 'text/plain', "Not found\n" );
