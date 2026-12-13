<?php
/**
 * POST /api/v1/telemetry: the one call-in address of every install and upgrade report (schema/telemetry.schema.json).
 *   kind "run", schema 2           an install or upgrade run of any install path: the setup wizard (its server and
 *                                  a beacon of its browser), kickstart.ini, the kickstarter, the Exponential
 *                                  Installer, the Basic installer, xne, the CJW multisite installer
 *   kind "outcome" / "verify-failure", schema 1   the installer's reports, as at /api/v1/report
 * The body is JSON (application/json, or text/plain from a browser beacon), at most 4 KB. Answers 204 stored, 400
 * not of the schema, 413 too large, 429 over a limit (Retry-After), 503 not stored. Nothing about the sender is kept
 * beyond the host's daily-salted request count (expInstallerServer::begin(), salts deleted after 30 days).
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

require_once __DIR__ . '/../../classes/bootstrap.php';

$cors = array( 'Access-Control-Allow-Origin' => '*', 'Access-Control-Allow-Methods' => 'POST, OPTIONS',
               'Access-Control-Allow-Headers' => 'Content-Type', 'Access-Control-Max-Age' => '86400', 'Cache-Control' => 'no-store' );
if ( $_SERVER['REQUEST_METHOD'] === 'OPTIONS' )
    expInstallerServer::finish( 204, 'text/plain', '', $cors );
if ( $_SERVER['REQUEST_METHOD'] !== 'POST' )
    expInstallerServer::finish( 405, 'text/plain', "POST a report of https://install.exponential.earth/schema/telemetry.schema.json\n", $cors + array( 'Allow' => 'POST, OPTIONS' ) );
$body = (string)file_get_contents( 'php://input', false, null, 0, expInstallerReport::MAX_BYTES + 1 );
if ( strlen( $body ) > expInstallerReport::MAX_BYTES )
    expInstallerServer::finish( 413, 'text/plain', "Too large\n", $cors );
$hash = expInstallerServer::begin( 'telemetry' );
$p = json_decode( $body, true );
if ( !is_array( $p ) || !isset( $p['kind'] ) )
    expInstallerServer::finish( 400, 'text/plain', "Not a report of the documented schema\n", $cors );

if ( $p['kind'] !== 'run' )
{
    // the installer's schema 1 reports, the same as POST /api/v1/report
    $payload = expInstallerReport::parse( $body );
    if ( $payload === null )
        expInstallerServer::finish( 400, 'text/plain', "Not a report of the documented schema\n", $cors );
    if ( $payload['kind'] === 'verify-failure' )
    {
        expInstallerServer::security()->record( 'verify-failure', $hash, 0, '', array(
            'check' => $payload['check'], 'object' => $payload['object'], 'mirror' => $payload['mirror'],
            'expected' => $payload['expected'], 'received' => isset( $payload['received'] ) ? $payload['received'] : '', 'installer' => $payload['installer'] ) );
        expInstallerServer::finish( 204, 'text/plain', '', $cors );
    }
    expInstallerServer::stats()->recordReport( $payload );
    $report = expInstallerRuns::fromOutcome( $payload );
}
else
{
    $error = null;
    $report = expInstallerRuns::validate( $p, $error );
    if ( $report === null )
        expInstallerServer::finish( 400, 'text/plain', 'Not a run of the documented schema: ' . $error . "\n", $cors );
}

$status = 204;
$text = '';
$extra = array();
if ( $report !== null )
{
    try
    {
        $runs = expInstallerServer::runs();
        $now = time();
        $limit = $runs->limited( $report, $now );
        if ( $limit !== '' )
        {
            $status = 429;
            $text = 'Too many reports (' . $limit . "), try again later\n";
            $extra = array( 'Retry-After' => '60' );
        }
        else
        {
            $runs->record( $report, $now );
            $runs->rebuildIfDue( $now );
        }
    }
    catch ( Throwable $e )
    {
        eZDebug::writeError( 'telemetry not stored: ' . $e->getMessage(), 'expinstaller/telemetry' );
        $status = 503;
        $text = "Not stored\n";
    }
}
expInstallerServer::finish( $status, 'text/plain', $text, $cors + $extra );
