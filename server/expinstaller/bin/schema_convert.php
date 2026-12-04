<?php
/**
 * Writes sql/postgresql/schema.sql and sql/sqlite/schema.sql from sql/mysql/schema.sql (the one source):
 * KEY lines become CREATE INDEX statements, AUTO_INCREMENT becomes the engine's own form.
 *   php extension/expinstaller/bin/schema_convert.php
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */

$dir = dirname( __DIR__ ) . '/sql';
$mysql = file_get_contents( "$dir/mysql/schema.sql" );
foreach ( array( 'postgresql', 'sqlite' ) as $engine )
{
    $out = array();
    foreach ( preg_split( '/;\s*\n/', $mysql ) as $stmt )
    {
        $stmt = trim( $stmt );
        if ( $stmt === '' )
            continue;
        if ( !preg_match( '/CREATE TABLE IF NOT EXISTS (\w+)/', $stmt, $m ) )
        {
            $out[] = $stmt . ';';
            continue;
        }
        $table = $m[1];
        $lines = explode( "\n", $stmt );
        $cols = array();
        $indexes = array();
        foreach ( $lines as $line )
        {
            if ( preg_match( '/^\s*(UNIQUE )?KEY (\w+) \(([^)]+)\),?$/', $line, $k ) )
            {
                $indexes[] = 'CREATE ' . ( $k[1] ? 'UNIQUE ' : '' ) . "INDEX IF NOT EXISTS {$k[2]} ON $table ({$k[3]});";
                continue;
            }
            $cols[] = $line;
        }
        $sql = implode( "\n", $cols );
        $sql = preg_replace( '/\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4$/', ')', $sql );
        if ( $engine === 'postgresql' )
            $sql = str_replace( array( 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY', 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY' ), array( 'BIGSERIAL PRIMARY KEY', 'SERIAL PRIMARY KEY' ), $sql );
        else
            $sql = str_replace( array( 'BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY', 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY' ), 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql );
        $sql = preg_replace( '/,\s*\n\)$/', "\n)", $sql );
        $out[] = $sql . ';';
        foreach ( $indexes as $i )
            $out[] = $i;
    }
    file_put_contents( "$dir/$engine/schema.sql", "-- generated from sql/mysql/schema.sql by bin/schema_convert.php; do not edit\n" . implode( "\n\n", $out ) . "\n" );
    echo "PASS: $dir/$engine/schema.sql\n";
}
