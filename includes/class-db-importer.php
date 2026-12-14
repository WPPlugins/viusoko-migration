<?php
/**
 * Safe, resumable SQL import.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Imports the per-table dump files into temporary tables. Only three statement
 * shapes are accepted (DROP TABLE IF EXISTS / CREATE TABLE / INSERT INTO) and
 * each must target the table the package manifest says the file belongs to.
 * Anything else aborts the import, so a hostile package cannot run arbitrary SQL.
 */
final class Db_Importer {

	/** @var Job */
	private $job;
	/** @var array|null */
	private $collations = null;
	/** @var array|null */
	private $charsets = null;
	/** @var array|null */
	private $engines = null;

	/**
	 * Constructor.
	 *
	 * @param Job $job Job.
	 */
	public function __construct( Job $job ) {
		$this->job = $job;
	}

	/**
	 * Continue importing.
	 *
	 * @param array  $ps       State: idx, off.
	 * @param array  $tables   Plan entries: src, tmp, file, size.
	 * @param string $dir      Directory with dump files.
	 * @param float  $deadline Deadline.
	 * @return bool True when finished.
	 */
	public function run( array &$ps, array $tables, $dir, $deadline ) {
		Db::import_session();
		$total = max( 1, array_sum( array_column( $tables, 'size' ) ) );
		while ( $ps['idx'] < count( $tables ) ) {
			$t    = $tables[ $ps['idx'] ];
			$path = $dir . '/' . $t['file'];
			$fh   = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			if ( ! $fh ) {
				throw new Package_Exception( 'A database file from the package is missing: ' . $t['src'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
			}
			fseek( $fh, (int) $ps['off'] );
			while ( false !== ( $line = fgets( $fh ) ) ) {
				$line = rtrim( $line, "\r\n" );
				if ( '' === $line ) {
					continue;
				}
				$sql = $this->translate( $line, $t );
				Db::q( $sql );
				$ps['off']    = ftell( $fh );
				$done         = $ps['done_bytes'] + $ps['off'];
				$this->job->s['counters']['bytes_done'] = $done;
				$this->job->progress( $done, $total, $t['src'] );
				$this->job->checkpoint();
				if ( microtime( true ) >= $deadline ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
					return false;
				}
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$ps['done_bytes'] += (int) $t['size'];
			$ps['off']         = 0;
			++$ps['idx'];
			$this->job->s['counters']['tables_done'] = $ps['idx'];
			$this->job->log( 'Imported table ' . $t['src'] . ' as ' . $t['dest'] . '.' );
			$this->job->save( true );
			if ( microtime( true ) >= $deadline && $ps['idx'] < count( $tables ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate one dump line and rewrite its table name to the temporary table.
	 *
	 * @param string $line Statement.
	 * @param array  $t    Plan entry.
	 * @return string
	 */
	public function translate( $line, array $t ) {
		if ( ! preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `((?:[^`]|``)+)`/', $line, $m ) ) {
			throw new Package_Exception( 'The package contains an unexpected SQL statement and was rejected.', 'Only import packages created by Viusoko Migration.' );
		}
		if ( str_replace( '``', '`', $m[2] ) !== $t['src'] ) {
			throw new Package_Exception( 'A database statement targets a table that is not listed in the package manifest.', 'The package may have been tampered with.' );
		}
		$ident = Util::ident( $t['tmp'] );
		$rest  = substr( $line, strlen( $m[0] ) );
		switch ( $m[1] ) {
			case 'DROP TABLE IF EXISTS':
				if ( ';' !== trim( $rest ) ) {
					throw new Package_Exception( 'Malformed DROP statement in package.' );
				}
				return 'DROP TABLE IF EXISTS ' . $ident;
			case 'CREATE TABLE':
				if ( 0 !== strpos( ltrim( $rest ), '(' ) ) {
					throw new Package_Exception( 'Malformed CREATE statement in package.' );
				}
				return $this->fix_create( 'CREATE TABLE ' . $ident . $rest );
			default:
				if ( 0 !== strpos( $rest, ' VALUES (' ) || ';' !== substr( $line, -1 ) ) {
					throw new Package_Exception( 'Malformed INSERT statement in package.' );
				}
				return 'INSERT INTO ' . $ident . $rest;
		}
	}

	/**
	 * Make a CREATE TABLE portable between MySQL and MariaDB versions.
	 *
	 * @param string $sql Statement.
	 * @return string
	 */
	private function fix_create( $sql ) {
		$this->load_caps();
		// Foreign keys reference source table names; WordPress does not use them.
		$sql = preg_replace( '/,\s*CONSTRAINT `[^`]+` FOREIGN KEY \([^)]*\) REFERENCES `[^`]+` \([^)]*\)(?: ON (?:DELETE|UPDATE) (?:CASCADE|SET NULL|SET DEFAULT|RESTRICT|NO ACTION))*/i', '', $sql );
		$sql = preg_replace_callback(
			'/(COLLATE\s*=?\s*)([A-Za-z0-9_]+)/i',
			function ( $m ) {
				return $m[1] . $this->map_collation( $m[2] );
			},
			$sql
		);
		$sql = preg_replace_callback(
			'/((?:DEFAULT\s+)?(?:CHARSET|CHARACTER SET)\s*=?\s*)([A-Za-z0-9_]+)/i',
			function ( $m ) {
				$cs = strtolower( $m[2] );
				return $m[1] . ( isset( $this->charsets[ $cs ] ) ? $m[2] : 'utf8mb4' );
			},
			$sql
		);
		$sql = preg_replace_callback(
			'/ENGINE\s*=\s*([A-Za-z0-9_]+)/i',
			function ( $m ) {
				return isset( $this->engines[ strtolower( $m[1] ) ] ) ? $m[0] : 'ENGINE=InnoDB';
			},
			$sql
		);
		return $sql;
	}

	/**
	 * Map unsupported collations to the closest supported one.
	 *
	 * @param string $c Collation.
	 * @return string
	 */
	private function map_collation( $c ) {
		$l = strtolower( $c );
		if ( isset( $this->collations[ $l ] ) ) {
			return $c;
		}
		$cs = explode( '_', $l )[0];
		if ( ! isset( $this->charsets[ $cs ] ) ) {
			$cs = 'utf8mb4';
		}
		foreach ( array( $cs . '_unicode_520_ci', $cs . '_unicode_ci', $cs . '_general_ci' ) as $cand ) {
			if ( isset( $this->collations[ $cand ] ) ) {
				return $cand;
			}
		}
		return 'utf8mb4_general_ci';
	}

	/**
	 * Load server capabilities once.
	 *
	 * @return void
	 */
	private function load_caps() {
		if ( null !== $this->collations ) {
			return;
		}
		$this->collations = array();
		$this->charsets   = array();
		$this->engines    = array();
		$r = Db::q( 'SHOW COLLATION' );
		while ( $row = $r->fetch_assoc() ) {
			$this->collations[ strtolower( $row['Collation'] ) ] = true;
			$this->charsets[ strtolower( $row['Charset'] ) ]     = true;
		}
		$r->free();
		$r = Db::q( 'SHOW ENGINES' );
		while ( $row = $r->fetch_assoc() ) {
			if ( in_array( $row['Support'], array( 'YES', 'DEFAULT' ), true ) ) {
				$this->engines[ strtolower( $row['Engine'] ) ] = true;
			}
		}
		$r->free();
	}

	/**
	 * Check CREATE/INSERT/ALTER/DROP/RENAME rights with a throwaway table.
	 *
	 * @return string Empty string when OK, otherwise a plain-English problem.
	 */
	public static function test_privileges() {
		$a = 'vwm_probe_' . Util::rand_hex( 3 );
		$b = $a . '_r';
		try {
			Db::q( 'CREATE TABLE ' . Util::ident( $a ) . ' (id INT NOT NULL PRIMARY KEY, v VARCHAR(20)) ENGINE=InnoDB' );
			Db::q( 'INSERT INTO ' . Util::ident( $a ) . " VALUES (1,'x')" );
			Db::q( 'UPDATE ' . Util::ident( $a ) . " SET v='y' WHERE id=1" );
			Db::q( 'RENAME TABLE ' . Util::ident( $a ) . ' TO ' . Util::ident( $b ) );
			Db::q( 'DELETE FROM ' . Util::ident( $b ) . ' WHERE id=1' );
			Db::q( 'DROP TABLE ' . Util::ident( $b ) );
			return '';
		} catch ( \Throwable $e ) {
			try {
				Db::q( 'DROP TABLE IF EXISTS ' . Util::ident( $a ) );
				Db::q( 'DROP TABLE IF EXISTS ' . Util::ident( $b ) );
			} catch ( \Throwable $e2 ) {
			}
			return 'The database user does not have permission to create, alter and rename tables (' . $e->getMessage() . ').';
		}
	}
}
