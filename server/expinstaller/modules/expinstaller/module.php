<?php
/**
 * Module installer: the routes of install.exponential.earth (mapped to clean paths by the vhost) and the admin view.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

$Module = array( 'name' => 'Exponential Installer', 'variable_params' => true );

$ViewList = array();
foreach ( array( 'script', 'key', 'manifest', 'channels', 'versions', 'recipe', 'checksums', 'download' ) as $view )
    $ViewList[$view] = array( 'script' => 'api.php', 'params' => array( 'Name', 'Sub' ), 'default_navigation_part' => 'ezsetupnavigationpart' );
$ViewList['report'] = array( 'script' => 'report.php', 'params' => array() );
$ViewList['stats'] = array( 'script' => 'stats.php', 'params' => array( 'Metric' ), 'functions' => array( 'stats' ) );
$ViewList['admin'] = array( 'script' => 'admin.php', 'params' => array( 'Tab' ), 'functions' => array( 'admin' ),
                            'default_navigation_part' => 'ezsetupnavigationpart', 'unordered_params' => array( 'from' => 'From', 'to' => 'To', 'format' => 'Format' ) );

$FunctionList = array(
    'stats' => array(),      // public aggregates (given to Anonymous at the launch)
    'admin' => array(),      // everything: security, abuse, blocks, retention, export
    'preview' => array(),    // the routes before the launch
);
