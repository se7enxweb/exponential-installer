<?php
/**
 * Creates the statistics tables of the extension (idempotent: CREATE ... IF NOT EXISTS) for the installation's
 * database engine, then adds the columns that came later to tables made by an older version (ADD COLUMN when
 * missing: expinstaller_event.internal). Run through the kernel's bootstrap:
 *   php bin/php/ezexec.php extension/expinstaller/bin/expinstaller_tables.php
 * EXPI_DRY=1 prints the statements only.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */

$db = eZDB::instance();
$engine = $db->databaseName();
$map = array( 'mysql' => 'mysql', 'postgresql' => 'postgresql', 'sqlite' => 'sqlite' );
$folder = isset( $map[$engine] ) ? $map[$engine] : 'mysql';
$sql = file_get_contents( __DIR__ . "/../sql/$folder/schema.sql" );
$dry = getenv( 'EXPI_DRY' ) === '1';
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
// columns added after the first release: table => column => definition (the same on every engine)
$added = array( 'expinstaller_event' => array( 'internal' => 'SMALLINT NOT NULL DEFAULT 0' ) );
foreach ( $added as $table => $columns )
{
    foreach ( $columns as $column => $definition )
    {
        $db->setErrorHandling( eZDB::ERROR_HANDLING_EXCEPTIONS );
        try
        {
            $db->arrayQuery( "SELECT $column FROM $table WHERE 1 = 0" );
            $has = true;
        }
        catch ( Exception $e )
        {
            $has = false;
        }
        $db->setErrorHandling( eZDB::ERROR_HANDLING_STANDARD );
        if ( $has )
            continue;
        $stmt = "ALTER TABLE $table ADD COLUMN $column $definition";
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
}
echo ( $dry ? 'PASS (dry run): ' : 'PASS: ' ) . "$n statements for $engine\n";
