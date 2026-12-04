<?php
/**
 * installer/admin/<tab>: the admin view of install.exponential.earth. Tabs: overview (funnel, downloads over time),
 * failures (by recipe and OS, error classes), security (events timeline), abuse (sources and blocks with expiry,
 * lift), mirrors, retention (settings, row counts, run now), export (CSV or JSON of any metric).
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

require_once __DIR__ . '/../../classes/bootstrap.php';

$Module = $Params['Module'];
$http = eZHTTPTool::instance();
$tabs = array( 'overview', 'failures', 'security', 'abuse', 'mirrors', 'retention', 'export' );
$tab = in_array( $Params['Tab'], $tabs, true ) ? $Params['Tab'] : 'overview';
$to = isset( $Params['UserParameters']['to'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $Params['UserParameters']['to'] ) ? $Params['UserParameters']['to'] : gmdate( 'Y-m-d' );
$from = isset( $Params['UserParameters']['from'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $Params['UserParameters']['from'] ) ? $Params['UserParameters']['from'] : gmdate( 'Y-m-d', strtotime( $to ) - 29 * 86400 );
$stats = expInstallerServer::stats();
$db = expInstallerServer::db();
$abuse = expInstallerServer::abuse();
$notice = '';

// actions: POST with the form token (ezformtoken checks it)
if ( $http->hasPostVariable( 'LiftBlockID' ) )
{
    $abuse->lift( (int)$http->postVariable( 'LiftBlockID' ) );
    $notice = 'lifted';
}
if ( $http->hasPostVariable( 'RunRetention' ) )
{
    $days = (int)expInstallerServer::ini()->variable( 'Stats', 'RetentionDays' );
    $notice = json_encode( $stats->retention( null, $days > 0 ? $days : expInstallerStats::RETENTION_DAYS ) );
}
if ( $http->hasPostVariable( 'Aggregate' ) )
{
    $n = $stats->aggregate( gmdate( 'Y-m-d' ) );
    $notice = "aggregated: $n";
}

/** Rows with a bar percentage (0..100, whole numbers) for the shared .a4-meter. */
function expInstallerBars( array $rows, $field = 'hits' )
{
    $max = 1;
    foreach ( $rows as $r )
        $max = max( $max, (int)$r[$field] );
    foreach ( $rows as $i => $r )
        $rows[$i]['pct'] = (int)round( 100 * (int)$r[$field] / $max );
    return $rows;
}

/** Hits per day of one metric filtered by a dimension value, for the column chart. */
function expInstallerDaily( $stats, $metric, $dim, $value, $from, $to )
{
    $days = array();
    for ( $t = strtotime( $from ); $t <= strtotime( $to ); $t += 86400 )
        $days[gmdate( 'Y-m-d', $t )] = array( 'day' => gmdate( 'Y-m-d', $t ), 'hits' => 0 );
    foreach ( $stats->series( $metric, $from, $to ) as $r )
    {
        if ( $dim === null || ( isset( $r['dims'][$dim] ) && $r['dims'][$dim] === $value ) )
            $days[$r['day']]['hits'] += $r['hits'];
    }
    return expInstallerBars( array_values( $days ) );
}

if ( $tab === 'export' && isset( $Params['UserParameters']['format'] ) )
{
    $metric = $http->hasGetVariable( 'metric' ) ? preg_replace( '/[^a-z_]/', '', $http->getVariable( 'metric' ) ) : 'route';
    $rows = $stats->series( $metric, $from, $to );
    if ( $Params['UserParameters']['format'] === 'json' )
        expInstallerServer::finish( 200, 'application/json', json_encode( array( 'metric' => $metric, 'from' => $from, 'to' => $to, 'rows' => $rows ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n",
            array( 'Content-Disposition' => "attachment; filename=\"installer-$metric-$from-$to.json\"" ) );
    $csv = fopen( 'php://temp', 'w+' );
    fputcsv( $csv, array( 'day', 'metric', 'dims', 'hits', 'uniques' ) );
    foreach ( $rows as $r )
        fputcsv( $csv, array( $r['day'], $metric, json_encode( $r['dims'], JSON_UNESCAPED_SLASHES ), $r['hits'], $r['uniques'] ) );
    rewind( $csv );
    expInstallerServer::finish( 200, 'text/csv; charset=utf-8', stream_get_contents( $csv ), array( 'Content-Disposition' => "attachment; filename=\"installer-$metric-$from-$to.csv\"" ) );
}

$tpl = eZTemplate::factory();
$data = array( 'from' => $from, 'to' => $to );
switch ( $tab )
{
    case 'overview':
        $data['funnel'] = expInstallerBars( $stats->totals( 'funnel', 'stage', $from, $to ) );
        $data['downloads'] = expInstallerDaily( $stats, 'route', 'route', 'installer.sh', $from, $to );
        $data['versions'] = expInstallerBars( array_slice( $stats->totals( 'installer_version', 'installer_version', $from, $to ), 0, 10 ) );
        $data['os'] = expInstallerBars( $stats->totals( 'os_arch', 'os', $from, $to ) );
        $data['countries'] = expInstallerBars( array_slice( $stats->totals( 'country', 'country', $from, $to ), 0, 12 ) );
        $data['ttfb'] = expInstallerBars( $stats->totals( 'ttfb', 'ms_bucket', $from, $to ) );
        break;
    case 'failures':
        $data['outcomes'] = expInstallerBars( $stats->totals( 'outcome', 'recipe', $from, $to ) );
        $rows = array();
        foreach ( $stats->series( 'error_class', $from, $to ) as $r )
        {
            $k = $r['dims']['recipe'] . '|' . $r['dims']['os'] . '|' . $r['dims']['error_class'] . '|' . $r['dims']['step'];
            if ( !isset( $rows[$k] ) )
                $rows[$k] = $r['dims'] + array( 'hits' => 0 );
            $rows[$k]['hits'] += $r['hits'];
        }
        usort( $rows, function ( $a, $b ) { return $b['hits'] - $a['hits']; } );
        $data['errors'] = expInstallerBars( array_values( $rows ) );
        break;
    case 'security':
        $data['types'] = expInstallerBars( $stats->totals( 'security', 'type', $from, $to ) );
        $data['timeline'] = expInstallerDaily( $stats, 'security', null, null, $from, $to );
        $events = $db->rows( 'SELECT created, type, severity, asn, country, detail FROM expinstaller_security ORDER BY created DESC LIMIT 100' );
        foreach ( $events as $i => $e )
            $events[$i]['detail'] = (array)json_decode( $e['detail'], true );
        $data['events'] = $events;
        break;
    case 'abuse':
        $data['blocks'] = $abuse->blocks();
        $data['sources'] = $db->rows( 'SELECT asn, country, COUNT(*) AS hits, COUNT(DISTINCT ip_hash) AS sources FROM expinstaller_event WHERE created >= :t GROUP BY asn, country ORDER BY hits DESC LIMIT 25', array( ':t' => time() - 86400 ) );
        $data['sources'] = expInstallerBars( $data['sources'] );
        $data['limits'] = $abuse->limits;
        break;
    case 'mirrors':
        $data['mirrors'] = $db->rows( 'SELECT mirror, status, ms, sha256, created FROM expinstaller_mirror ORDER BY created DESC LIMIT 50' );
        break;
    case 'retention':
        $counts = array();
        foreach ( array( 'expinstaller_event', 'expinstaller_report', 'expinstaller_security', 'expinstaller_salt', 'expinstaller_daily', 'expinstaller_block' ) as $t )
        {
            $n = $db->rows( $t === 'expinstaller_block' ? "SELECT COUNT(*) AS n FROM $t" : "SELECT COUNT(*) AS n, MIN(day) AS first FROM $t" );
            $counts[] = array( 'table' => $t, 'rows' => (int)$n[0]['n'], 'first' => isset( $n[0]['first'] ) ? $n[0]['first'] : '' );
        }
        $data['counts'] = $counts;
        $data['retention_days'] = (int)expInstallerServer::ini()->variable( 'Stats', 'RetentionDays' );
        break;
    case 'export':
        $data['metrics'] = array_merge( expInstallerStats::PUBLIC_METRICS, array( 'security', 'hotlink', 'route_status', 'client', 'ttfb', 'error_class', 'upgrade_path' ) );
        break;
}
$tpl->setVariable( 'tab', $tab );
$tpl->setVariable( 'tabs', $tabs );
$tpl->setVariable( 'data', $data );
$tpl->setVariable( 'notice', $notice );
$tpl->setVariable( 'public', expInstallerServer::ini()->variable( 'InstallerSettings', 'Public' ) === 'enabled' );

$Result = array();
$Result['content'] = $tpl->fetch( 'design:expinstaller/admin.tpl' );
$Result['path'] = array( array( 'url' => 'expinstaller/admin', 'text' => 'Exponential Installer' ), array( 'url' => false, 'text' => ucfirst( $tab ) ) );
