<?php
/**
 * Cronjob part expinstaller: rebuilds today's and yesterday's aggregates, then applies the retention (raw rows and
 * daily salts older than [Stats] RetentionDays are deleted; aggregates stay).
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

require_once __DIR__ . '/../classes/bootstrap.php';

$stats = expInstallerServer::stats();
$now = time();
foreach ( array( gmdate( 'Y-m-d', $now - 86400 ), gmdate( 'Y-m-d', $now ) ) as $day )
{
    $n = $stats->aggregate( $day );
    $cli->output( "expinstaller: $day aggregated, $n rows" );
}
$days = (int)expInstallerServer::ini()->variable( 'Stats', 'RetentionDays' );
$deleted = $stats->retention( $now, $days > 0 ? $days : expInstallerStats::RETENTION_DAYS );
$cli->output( 'expinstaller: retention ' . json_encode( $deleted ) );

// the install and upgrade runs: fold the old ones into their totals, rebuild the view the statistics page reads
$runs = expInstallerServer::runs();
$folded = $runs->compact( $now );
$runs->rebuild( $now );
$cli->output( "expinstaller: runs view rebuilt, $folded old rows folded into the totals" );
