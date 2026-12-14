<?php
/**
 * Resumable database exporter.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dumps tables to one SQL file each: a DROP, a CREATE and batched INSERT
 * statements, one statement per line. Rows are read in key-ordered batches so
 * memory use is bounded by the batch size and an export can resume mid-table.
 */
final class Db_Exporter {

	/** @var Job */
	private $job;
	/** @var string */
	private $dir;

	/**
	 * Constructor.
	 *
	 * @param Job    $job Job.
	 * @param string $dir Directory for dumps.
	 */
	public function __construct( Job $job, $dir ) {
		$this->job = $job;
		$this->dir = $dir;
	}

	/**
	 * Dump file name for table index.
	 *
	 * @param int    $idx  Index.
	 * @param string $name Table.
	 * @return string
	 */
	public static function file_name( $idx, $name ) {
		return sprintf( '%04d_%s.sql', $idx, substr( preg_replace( '/[^A-Za-z0-9_]/', '_', $name ), 0, 60 ) );
	}

	/**
	 * Continue exporting.
	 *
	 * @param array $ps       Phase state (tables, idx, t).
	 * @param array $tables   Table descriptors.
	 * @param float $deadline Deadline.
	 * @return bool True when all tables are exported.
	 */
	public function run( array &$ps, array $tables, $deadline ) {
		global $wpdb;
		Db::import_session();
		$max_stmt = 900000;
		try {
			$mp = Db::q( 'SELECT @@max_allowed_packet' )->fetch_row();
			$max_stmt = (int) max( 65536, min( 900000, ( (int) $mp[0] ) / 2 ) );
		} catch ( \Throwable $e ) {
		}
		$batch = (int) ( $ps['batch'] ?? Settings::get( 'batch_size', 500 ) );
		$total = max( 1, array_sum( array_column( $tables, 'bytes' ) ) );

		while ( $ps['idx'] < count( $tables ) ) {
			$tbl  = $tables[ $ps['idx'] ];
			$name = $tbl['name'];
			$file = $this->dir . '/' . self::file_name( $ps['idx'], $name );
			$ts   =& $ps['t'];

			if ( empty( $ts ) ) {
				$fh = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				if ( ! $fh ) {
					throw new Package_Exception( 'Could not write the database dump file.', 'Check disk space and permissions.' );
				}
				$row    = Db::q( 'SHOW CREATE TABLE ' . Util::ident( $name ) )->fetch_row();
				$create = preg_replace( '/\s*\n\s*/', ' ', (string) $row[1] );
				$hdr    = 'DROP TABLE IF EXISTS ' . Util::ident( $name ) . ";\n" . $create . ";\n";
				fwrite( $fh, $hdr ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				$ts = array(
					'bytes' => strlen( $hdr ),
					'last'  => null,
					'off'   => 0,
					'rows'  => 0,
					'pk'    => Db::primary_key( $name ),
				);
			} else {
				$fh = fopen( $file, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				if ( ! $fh ) {
					throw new Package_Exception( 'Could not reopen the database dump file.' );
				}
				ftruncate( $fh, $ts['bytes'] );
				fseek( $fh, 0, SEEK_END );
			}

			$base_where = '';
			if ( $name === $wpdb->options ) {
				$base_where = "option_name NOT LIKE 'viusoko\\_wpm\\_%'";
			}
			$est = max( 1, $tbl['rows'] );

			while ( true ) {
				$where = $base_where;
				$order = '';
				$limit = ' LIMIT ' . (int) $batch;
				if ( $ts['pk'] ) {
					$cols  = implode( ',', array_map( array( Util::class, 'ident' ), $ts['pk'] ) );
					$order = ' ORDER BY ' . $cols;
					if ( null !== $ts['last'] ) {
						$vals  = implode( ',', array_map( static function ( $v ) {
							return "'" . Db::esc( $v ) . "'";
						}, $ts['last'] ) );
						$cond  = '(' . $cols . ') > (' . $vals . ')';
						$where = '' === $where ? $cond : $where . ' AND ' . $cond;
					}
				} else {
					$limit = ' LIMIT ' . (int) $ts['off'] . ',' . (int) $batch;
				}
				$sql = 'SELECT * FROM ' . Util::ident( $name ) . ( '' !== $where ? ' WHERE ' . $where : '' ) . $order . $limit;
				$res = Db::q( $sql );
				$n   = $res->num_rows;
				if ( 0 === $n ) {
					$res->free();
					break;
				}
				$fields = $res->fetch_fields();
				$kinds  = array();
				foreach ( $fields as $f ) {
					$kinds[] = self::kind( $f );
				}
				$pk_idx = array();
				foreach ( $ts['pk'] as $pc ) {
					foreach ( $fields as $i => $f ) {
						if ( $f->name === $pc ) {
							$pk_idx[] = $i;
						}
					}
				}
				$stmt = '';
				$last = null;
				while ( $r = $res->fetch_row() ) {
					$vals = array();
					foreach ( $r as $i => $v ) {
						if ( null === $v ) {
							$vals[] = 'NULL';
						} elseif ( 'n' === $kinds[ $i ] && is_numeric( $v ) ) {
							$vals[] = $v;
						} elseif ( 'b' === $kinds[ $i ] ) {
							$vals[] = '' === $v ? "''" : '0x' . bin2hex( $v );
						} else {
							$vals[] = "'" . Db::esc( $v ) . "'";
						}
					}
					$row_sql = '(' . implode( ',', $vals ) . ')';
					if ( '' !== $stmt && strlen( $stmt ) + strlen( $row_sql ) > $max_stmt ) {
						$w     = 'INSERT INTO ' . Util::ident( $name ) . ' VALUES ' . $stmt . ";\n";
						fwrite( $fh, $w ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
						$ts['bytes'] += strlen( $w );
						$stmt         = '';
					}
					$stmt .= ( '' === $stmt ? '' : ',' ) . $row_sql;
					if ( $pk_idx ) {
						$last = array();
						foreach ( $pk_idx as $pi ) {
							$last[] = $r[ $pi ];
						}
					}
				}
				$res->free();
				if ( '' !== $stmt ) {
					$w = 'INSERT INTO ' . Util::ident( $name ) . ' VALUES ' . $stmt . ";\n";
					fwrite( $fh, $w ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
					$ts['bytes'] += strlen( $w );
				}
				$ts['rows'] += $n;
				$ts['off']  += $n;
				if ( $ts['pk'] ) {
					$ts['last'] = $last;
				}
				// Adapt batch size to memory pressure.
				$lim = Util::ini_bytes( ini_get( 'memory_limit' ) );
				if ( $lim > 0 && memory_get_usage( true ) > 0.6 * $lim && $batch > 50 ) {
					$batch       = max( 50, (int) ( $batch / 2 ) );
					$ps['batch'] = $batch;
				}
				$done_bytes = $ps['done_bytes'] + $tbl['bytes'] * min( 0.99, $ts['rows'] / $est );
				$this->job->s['counters']['bytes_done'] = (int) $done_bytes;
				$this->job->progress( $done_bytes, $total, $name );
				$this->job->checkpoint();
				if ( $n < $batch && $ts['pk'] ) {
					break;
				}
				if ( microtime( true ) >= $deadline ) {
					fflush( $fh );
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
					return false;
				}
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$this->job->log( sprintf( 'Exported table %s (%d rows).', $name, $ts['rows'] ) );
			$ps['done_bytes'] += $tbl['bytes'];
			$ps['rows_done']  += $ts['rows'];
			$ps['sizes'][ $ps['idx'] ] = $ts['bytes'];
			$ps['rowcounts'][ $ps['idx'] ] = $ts['rows'];
			$ps['t'] = array();
			++$ps['idx'];
			$this->job->s['counters']['tables_done'] = $ps['idx'];
			$this->job->checkpoint();
			unset( $ts );
			if ( microtime( true ) >= $deadline && $ps['idx'] < count( $tables ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Column kind: n numeric, b binary, s string.
	 *
	 * @param object $f mysqli field.
	 * @return string
	 */
	private static function kind( $f ) {
		$numeric = array( 0, 1, 2, 3, 4, 5, 8, 9, 13, 246 );
		if ( in_array( $f->type, $numeric, true ) ) {
			return 'n';
		}
		$stringy = array( 16, 249, 250, 251, 252, 253, 254, 255 );
		if ( in_array( $f->type, $stringy, true ) && 63 === (int) $f->charsetnr ) {
			return 'b';
		}
		return 's';
	}
}
