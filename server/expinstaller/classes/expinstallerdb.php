<?php
/**
 * The few database calls the statistics need, behind one small interface: eZDB in the installation
 * (expInstallerEzDb), PDO in the DB-less tests (expInstallerPdoDb). Values are bound or escaped, never pasted.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

interface expInstallerDb
{
    /** @return array[] rows */
    public function rows( $sql, array $params = array() );

    /** @return bool */
    public function run( $sql, array $params = array() );
}

/** PDO (SQLite in tests, any PDO driver elsewhere). */
class expInstallerPdoDb implements expInstallerDb
{
    public $pdo;

    public function __construct( \PDO $pdo )
    {
        $this->pdo = $pdo;
        $this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
    }

    public function rows( $sql, array $params = array() )
    {
        $st = $this->pdo->prepare( $sql );
        $st->execute( $params );
        return $st->fetchAll( \PDO::FETCH_ASSOC );
    }

    public function run( $sql, array $params = array() )
    {
        $st = $this->pdo->prepare( $sql );
        return $st->execute( $params );
    }
}

/** eZDB: named parameters (:name) are replaced by escaped literals; ints stay ints. */
class expInstallerEzDb implements expInstallerDb
{
    private $db;

    public function __construct( $db = null )
    {
        $this->db = $db ?: eZDB::instance();
    }

    private function bind( $sql, array $params )
    {
        $db = $this->db;
        uksort( $params, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
        foreach ( $params as $name => $value )
        {
            if ( is_int( $value ) || is_float( $value ) )
                $literal = (string)$value;
            elseif ( $value === null )
                $literal = 'NULL';
            else
                $literal = "'" . $db->escapeString( (string)$value ) . "'";
            $sql = str_replace( ':' . ltrim( $name, ':' ), $literal, $sql );
        }
        return $sql;
    }

    public function rows( $sql, array $params = array() )
    {
        $rows = $this->db->arrayQuery( $this->bind( $sql, $params ) );
        return is_array( $rows ) ? $rows : array();
    }

    public function run( $sql, array $params = array() )
    {
        return $this->db->query( $this->bind( $sql, $params ) ) !== false;
    }
}
