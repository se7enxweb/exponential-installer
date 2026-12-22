<?php
/**
 * GET /api/v1/stats/<metric>?from=&to=: aggregates as JSON. installer/stats sees the public metrics; installer/admin
 * also sees security, hotlink, route_status, client, ttfb, error classes and internal (the requests of our own automation by route).
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

require_once __DIR__ . '/../../classes/bootstrap.php';

$metric = isset( $Params['Metric'] ) && $Params['Metric'] !== '' ? (string)$Params['Metric'] : 'summary';
$admin = eZUser::currentUser()->hasAccessTo( 'expinstaller', 'admin' );
$isAdmin = $admin['accessWord'] !== 'no';
$to = isset( $_GET['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ) ? $_GET['to'] : gmdate( 'Y-m-d' );
$from = isset( $_GET['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ) ? $_GET['from'] : gmdate( 'Y-m-d', strtotime( $to ) - 29 * 86400 );
$stats = expInstallerServer::stats();

if ( $metric === 'runs' )
{
    // install and upgrade runs of every install path (POST /api/v1/telemetry): daily and monthly aggregates only,
    // never a run; our own automation on its own line
    $runs = expInstallerServer::runs();
    $runs->rebuildIfDue( time() );
    $view = $runs->loadView() ?: expInstallerRuns::build( array(), gmdate( 'Y-m-d' ), 0 );
    expInstallerServer::json( expInstallerRuns::forJson( $view ), 200, 300 );
}

if ( $metric === 'summary' )
{
    $funnel = $stats->totals( 'funnel', 'stage', $from, $to );
    $outcomes = $stats->totals( 'outcome', 'ok', $from, $to );
    $ok = 0;
    $all = 0;
    foreach ( $outcomes as $o )
    {
        $all += $o['hits'];
        if ( $o['key'] === '1' )
            $ok += $o['hits'];
    }
    $byStage = array();
    foreach ( $funnel as $f )
        $byStage[$f['key']] = $f;
    $php = $stats->totals( 'php', 'php', $from, $to );
    $os = $stats->totals( 'os_arch', 'os', $from, $to );
    $top = function ( array $rows ) {
        foreach ( $rows as $r )
        {
            if ( $r['key'] !== '' && $r['key'] !== 'none' && $r['key'] !== 'other' )
                return $r['key'];
        }
        return null;
    };
    expInstallerServer::json( array(
        'from' => $from, 'to' => $to,
        // the landing page's strip: installs = launcher downloads (an install started), the rest from aggregates
        'strip' => array(
            'installs_30d' => isset( $byStage['3-launcher'] ) ? $byStage['3-launcher']['hits'] : 0,
            'success_rate' => $all > 0 ? round( $ok / $all, 4 ) : null,
            'median_time' => $stats->medianSeconds( 'quickstart', $from, $to ),
            'top_php' => $top( $php ),
            'top_os' => $top( $os ),
        ),
        'funnel' => $funnel,
        'success_rate' => $all > 0 ? round( $ok / $all, 4 ) : null,
        'success_rate_note' => 'from opt-in install reports only',
        'versions' => $stats->totals( 'installer_version', 'installer_version', $from, $to ),
        'os' => $stats->totals( 'os_arch', 'os', $from, $to ),
    ), 200, 300 );
}
$public = in_array( $metric, expInstallerStats::PUBLIC_METRICS, true );
if ( !$public && !$isAdmin )
    expInstallerServer::finish( 403, 'application/json', json_encode( array( 'error' => 'expinstaller/admin needed for this metric' ) ) . "\n" );
if ( !$public && !in_array( $metric, array( 'security', 'hotlink', 'route_status', 'client', 'ttfb', 'error_class', 'upgrade_path', 'internal' ), true ) )
    expInstallerServer::finish( 404, 'application/json', json_encode( array( 'error' => 'unknown metric' ) ) . "\n" );
expInstallerServer::json( array( 'metric' => $metric, 'from' => $from, 'to' => $to, 'rows' => $stats->series( $metric, $from, $to ) ), 200, 300 );
