<?php
/**
 * Database helpers.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper around the wpdb mysqli handle plus table inventory helpers.
 */
final class Db {

	/**
	 * Raw mysqli handle.
	 *
	 * @return \mysqli
	 */
	public static function link() {
		global $wpdb;
		if ( ! $wpdb->dbh instanceof \mysqli ) {
			throw new Package_Exception( 'The database connection is not available.' );
		}
		return $wpdb->dbh;
	}

	/**
	 * Run a query, throwing on error.
	 *
	 * @param string $sql SQL.
	 * @return \mysqli_result|bool
	 */
	public static function q( $sql ) {
		$l = self::link();
		try {
			$r = $l->query( $sql );
		} catch ( \mysqli_sql_exception $e ) {
			throw new Package_Exception( 'Database error: ' . $e->getMessage() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
		}
		if ( false === $r ) {
			throw new Package_Exception( 'Database error: ' . $l->error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
		}
		return $r;
	}

	/**
	 * Escape a string.
	 *
	 * @param string $s Value.
	 * @return string
	 */
	public static function esc( $s ) {
		return self::link()->real_escape_string( (string) $s );
	}

	/**
	 * Session settings that make bulk import reliable.
	 *
	 * @return void
	 */
	public static function import_session() {
		self::q( "SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'" );
		self::q( 'SET SESSION foreign_key_checks=0' );
		self::q( 'SET SESSION unique_checks=0' );
		self::link()->set_charset( 'utf8mb4' );
	}

	/**
	 * All base tables with estimates.
	 *
	 * @return array[] name, rows, bytes.
	 */
	public static function tables() {
		$out = array();
		$r   = self::q( "SELECT TABLE_NAME AS n, TABLE_ROWS AS r, DATA_LENGTH AS d, INDEX_LENGTH AS i FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME" );
		while ( $row = $r->fetch_assoc() ) {
			$out[] = array(
				'name'  => $row['n'],
				'rows'  => (int) $row['r'],
				'bytes' => (int) $row['d'] + (int) $row['i'],
				'data'  => (int) $row['d'],
			);
		}
		$r->free();
		return $out;
	}

	/**
	 * Total size of tables sharing the site prefix.
	 *
	 * @return int
	 */
	public static function site_size() {
		global $wpdb;
		$total = 0;
		foreach ( self::tables() as $t ) {
			if ( 0 === strpos( $t['name'], $wpdb->prefix ) ) {
				$total += $t['bytes'];
			}
		}
		return $total;
	}

	/**
	 * Primary key columns of a table in order.
	 *
	 * @param string $table Table.
	 * @return string[]
	 */
	public static function primary_key( $table ) {
		$cols = array();
		$r    = self::q( 'SHOW KEYS FROM ' . Util::ident( $table ) . " WHERE Key_name = 'PRIMARY'" );
		while ( $row = $r->fetch_assoc() ) {
			$cols[ (int) $row['Seq_in_index'] ] = $row['Column_name'];
		}
		$r->free();
		ksort( $cols );
		return array_values( $cols );
	}

	/**
	 * Is this one of the plugin's own tables?
	 *
	 * @param string $name Table.
	 * @return bool
	 */
	public static function is_own_table( $name ) {
		return false !== strpos( $name, 'viusoko_wpm_' );
	}

	/**
	 * Which table names may be exported given options.
	 *
	 * @param array $o Export options.
	 * @return array[] Table descriptors.
	 */
	public static function select_tables( array $o ) {
		global $wpdb;
		$all     = self::tables();
		$prefix  = $wpdb->base_prefix;
		$exclude = array_merge( Settings::lines( 'excluded_tables' ), (array) ( $o['exclude_tables'] ?? array() ) );
		$picked  = isset( $o['tables'] ) && is_array( $o['tables'] ) && $o['tables'] ? array_flip( $o['tables'] ) : null;
		$out     = array();
		foreach ( $all as $t ) {
			if ( self::is_own_table( $t['name'] ) ) {
				continue;
			}
			if ( null !== $picked ) {
				if ( ! isset( $picked[ $t['name'] ] ) ) {
					continue;
				}
			} else {
				if ( 0 !== strpos( $t['name'], $prefix ) && empty( $o['include_other_tables'] ) ) {
					continue;
				}
				$short = 0 === strpos( $t['name'], $prefix ) ? substr( $t['name'], strlen( $prefix ) ) : $t['name'];
				if ( Util::match_any( $t['name'], $exclude ) || Util::match_any( $short, $exclude ) ) {
					continue;
				}
			}
			$out[] = $t;
		}
		return $out;
	}
}
