<?php
/**
 * GET /schema/<name>.schema.json: the published JSON schemas of the call-in API (doc/schema/, kept equal to the
 * repository's schema/ by the tests). Only the listed names; anything else is 404.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

require_once __DIR__ . '/../../classes/bootstrap.php';

$name = preg_replace( '/\.schema\.json$/', '', isset( $Params['Name'] ) ? (string)$Params['Name'] : '' );
$file = __DIR__ . '/../../doc/schema/' . $name . '.schema.json';
if ( !in_array( $name, array( 'telemetry' ), true ) || !is_file( $file ) )
    expInstallerServer::finish( 404, 'text/plain', "Not found\n" );
expInstallerServer::finish( 200, 'application/schema+json', (string)file_get_contents( $file ),
                            array( 'Cache-Control' => 'public, max-age=3600', 'Access-Control-Allow-Origin' => '*' ) );
