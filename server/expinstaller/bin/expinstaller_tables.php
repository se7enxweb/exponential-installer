<?php
/**
 * Creates the statistics tables of the extension (idempotent: CREATE ... IF NOT EXISTS) for the installation's
 * database engine. Run through the kernel's bootstrap:
 *   php bin/php/ezexec.php extension/expinstaller/bin/expinstaller_tables.php
 * --dry-run prints the statements only.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */

$db = eZDB::instance();
$engine = $db->databaseName();
$map = array( 'mysql' => 'mysql', 'postgresql' => 'postgresql', 'sqlite' => 'sqlite' );
$folder = isset( $map[$engine] ) ? $map[$engine] : 'mysql';
$sql = file_get_contents( __DIR__ . "/../sql/$folder/schema.sql" );
$dry = in_array( '--dry-run', $GLOBALS['argv'], true );
$n = 0;
foreach ( preg_split( '/;\s*\n/', $sql ) as $stmt )
{
    $stmt = trim( preg_replace( '/^--.*$/m', '', $stmt ) );
    if ( $stmt === '' )
        continue;
    $n++;
    if ( $dry )
    {
        echo $stmt, ";\n";
        continue;
    }
    if ( $db->query( $stmt ) === false )
    {
        echo "FAIL: $stmt\n";
        exit( 1 );
    }
}
echo ( $dry ? 'PASS (dry run): ' : 'PASS: ' ) . "$n statements for $engine\n";
