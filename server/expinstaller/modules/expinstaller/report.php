<?php
/**
 * POST /api/v1/report: an opt-in install outcome, or a verification failure (always sent by clients, minimal).
 * Anything else is refused with 400 and nothing is stored.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

require_once __DIR__ . '/../../classes/bootstrap.php';

if ( $_SERVER['REQUEST_METHOD'] !== 'POST' )
    expInstallerServer::finish( 404, 'text/plain', "Not found\n" );
$body = (string)file_get_contents( 'php://input', false, null, 0, expInstallerReport::MAX_BYTES + 1 );
if ( strlen( $body ) > expInstallerReport::MAX_BYTES )
    expInstallerServer::finish( 413, 'text/plain', "Too large\n" );
$hash = expInstallerServer::begin( 'report' );
$payload = expInstallerReport::parse( $body );
if ( $payload === null )
    expInstallerServer::finish( 400, 'text/plain', "Not a report of the documented schema\n" );
if ( $payload['kind'] === 'verify-failure' )
{
    expInstallerServer::security()->record( 'verify-failure', $hash, 0, '', array(
        'check' => $payload['check'], 'object' => $payload['object'], 'mirror' => $payload['mirror'],
        'expected' => $payload['expected'], 'received' => isset( $payload['received'] ) ? $payload['received'] : '', 'installer' => $payload['installer'] ) );
}
else
{
    expInstallerServer::stats()->recordReport( $payload );
    // the same outcome as a run of the channel installer: every install path lands in one store
    // (expInstallerRunStore); the outcome's install_id is the run id, so its start and its outcome count once
    $run = expInstallerRuns::fromOutcome( $payload );
    if ( $run !== null )
    {
        try
        {
            $runs = expInstallerServer::runs();
            if ( $runs->limited( $run, time() ) === '' )
                $runs->record( $run, time() );
        }
        catch ( Throwable $e )
        {
            eZDebug::writeError( 'run not stored: ' . $e->getMessage(), 'expinstaller/report' );
        }
    }
}
expInstallerServer::finish( 204, 'text/plain', '' );
