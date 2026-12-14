<?php
/**
 * Table-wide URL replacement.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Walks imported (temporary) tables in primary-key order and rewrites text
 * columns via Search_Replace. GUIDs are preserved.
 */
final class Url_Replacer {

	/** @var Job */
	private $job;
	/** @var array */
	private $map;
	/** @var string[] */
	private $needles;

	/**
	 * Constructor.
	 *
	 * @param Job      $job     Job.
	 * @param array    $map     Replacement map.
	 * @param string[] $needles Cheap pre-filter substrings.
	 */
	public function __construct( Job $job, array $map, array $needles ) {
		$this->job     = $job;
		$this->map     = $map;
		$this->needles = array_values( array_unique( array_filter( $needles ) ) );
	}

	/**
	 * Run.
	 *
	 * @param array $ps       State: idx, t, changed, done_bytes.
	 * @param array $tables   Plan entries (tmp, dest, data).
	 * @param float $deadline Deadline.
	 * @return bool
	 */
	public function run( array &$ps, array $tables, $deadline ) {
		global $wpdb;
		Db::import_session();
		$batch = max( 50, (int) Settings::get( 'batch_size', 500 ) );
		$total = max( 1, array_sum( array_column( $tables, 'size' ) ) );
		while ( $ps['idx'] < count( $tables ) ) {
			$t    = $tables[ $ps['idx'] ];
			$tmp  = $t['tmp'];
			$cols = $this->text_columns( $tmp, $t['dest'] === $wpdb->posts );
			$pk   = Db::primary_key( $tmp );
			if ( ! $cols || $this->skip_table( $t['dest'] ) ) {
				$ps['done_bytes'] += (int) $t['size'];
				++$ps['idx'];
				$ps['t'] = array();
				continue;
			}
			if ( ! $pk ) {
				$this->job->log( 'URLs were not updated in table ' . $t['dest'] . ' because it has no primary key.', 'warn' );
				$ps['done_bytes'] += (int) $t['size'];
				++$ps['idx'];
				$ps['t'] = array();
				continue;
			}
			if ( empty( $ps['t'] ) ) {
				$ps['t'] = array( 'last' => null, 'rows' => 0 );
			}
			$filter = array();
			foreach ( $cols as $c ) {
				foreach ( $this->needles as $n ) {
					$filter[] = Util::ident( $c ) . " LIKE '%" . Db::esc( Util::like_escape( $n ) ) . "%'";
				}
			}
			$pkc   = implode( ',', array_map( array( Util::class, 'ident' ), $pk ) );
			$sel   = implode( ',', array_map( array( Util::class, 'ident' ), array_unique( array_merge( $pk, $cols ) ) ) );
			$est   = max( 1, (int) $t['rows'] );
			while ( true ) {
				$where = '(' . implode( ' OR ', $filter ) . ')';
				if ( null !== $ps['t']['last'] ) {
					$vals  = implode( ',', array_map( static function ( $v ) {
						return "'" . Db::esc( $v ) . "'";
					}, $ps['t']['last'] ) );
					$where = '(' . $pkc . ') > (' . $vals . ') AND ' . $where;
				}
				$res = Db::q( "SELECT {$sel} FROM " . Util::ident( $tmp ) . " WHERE {$where} ORDER BY {$pkc} LIMIT {$batch}" );
				$n   = $res->num_rows;
				if ( 0 === $n ) {
					$res->free();
					break;
				}
				$last = null;
				while ( $row = $res->fetch_assoc() ) {
					$sets = array();
					foreach ( $cols as $c ) {
						if ( null === $row[ $c ] ) {
							continue;
						}
						$new = Search_Replace::value( $row[ $c ], $this->map );
						if ( $new !== $row[ $c ] ) {
							$sets[] = Util::ident( $c ) . "='" . Db::esc( $new ) . "'";
						}
					}
					if ( $sets ) {
						$cond = array();
						foreach ( $pk as $p ) {
							$cond[] = Util::ident( $p ) . "='" . Db::esc( $row[ $p ] ) . "'";
						}
						Db::q( 'UPDATE ' . Util::ident( $tmp ) . ' SET ' . implode( ',', $sets ) . ' WHERE ' . implode( ' AND ', $cond ) );
						$ps['changed'] = ( $ps['changed'] ?? 0 ) + 1;
					}
					$last = array();
					foreach ( $pk as $p ) {
						$last[] = $row[ $p ];
					}
				}
				$res->free();
				$ps['t']['last']  = $last;
				$ps['t']['rows'] += $n;
				$done = $ps['done_bytes'] + $t['size'] * min( 0.95, $ps['t']['rows'] / $est );
				$this->job->progress( $done, $total, $t['dest'] );
				$this->job->checkpoint();
				if ( microtime( true ) >= $deadline ) {
					return false;
				}
				if ( $n < $batch ) {
					break;
				}
			}
			$ps['done_bytes'] += (int) $t['size'];
			$ps['t']           = array();
			++$ps['idx'];
			$this->job->save( true );
			if ( microtime( true ) >= $deadline && $ps['idx'] < count( $tables ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Tables with no meaningful URL data.
	 *
	 * @param string $dest Destination table name.
	 * @return bool
	 */
	private function skip_table( $dest ) {
		return false;
	}

	/**
	 * Text-like columns, excluding guid on the posts table.
	 *
	 * @param string $table    Table.
	 * @param bool   $is_posts Whether it is the posts table.
	 * @return string[]
	 */
	private function text_columns( $table, $is_posts ) {
		$out = array();
		$r   = Db::q( 'SHOW COLUMNS FROM ' . Util::ident( $table ) );
		while ( $row = $r->fetch_assoc() ) {
			if ( preg_match( '/^(?:var)?char|text|json/i', $row['Type'] ) ) {
				if ( $is_posts && 'guid' === $row['Field'] ) {
					continue;
				}
				$out[] = $row['Field'];
			}
		}
		$r->free();
		return $out;
	}
}
