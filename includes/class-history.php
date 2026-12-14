<?php
/**
 * Migration history table.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persistent log of every export, import, backup and restore.
 */
final class History {

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'viusoko_wpm_history';
	}

	/**
	 * Create or upgrade the table (full WordPress context only).
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id varchar(64) NOT NULL,
			type varchar(20) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'pending',
			source_url text NULL,
			dest_url text NULL,
			package_id varchar(190) NOT NULL DEFAULT '',
			package_size bigint(20) unsigned NOT NULL DEFAULT 0,
			started_at datetime NULL,
			finished_at datetime NULL,
			duration int(10) unsigned NOT NULL DEFAULT 0,
			files_processed bigint(20) unsigned NOT NULL DEFAULT 0,
			tables_processed int(10) unsigned NOT NULL DEFAULT 0,
			error_message text NULL,
			summary longtext NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY job_id (job_id),
			KEY status (status),
			KEY started_at (started_at)
		) {$charset};";
		dbDelta( $sql );
	}

	/**
	 * Drop the table.
	 *
	 * @return void
	 */
	public static function uninstall() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
	}

	/**
	 * Insert or update the row for a job.
	 *
	 * @param array $job Job state array.
	 * @return void
	 */
	public static function upsert( array $job ) {
		try {
			self::do_upsert( $job );
		} catch ( \Throwable $e ) {
			// History must never break a running job.
		}
	}

	/**
	 * Does the table exist?
	 *
	 * @return bool
	 */
	public static function exists() {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
	}

	/**
	 * Insert or update.
	 *
	 * @param array $job Job state.
	 * @return void
	 */
	private static function do_upsert( array $job ) {
		global $wpdb;
		static $checked = false;
		if ( ! $checked ) {
			$checked = true;
			if ( ! self::exists() ) {
				self::install();
			}
		}
		$table = self::table();
		$c     = $job['counters'] ?? array();
		$ps    = $job['result'] ?? array();
		$row   = array(
			'job_id'           => $job['id'],
			'type'             => $job['type'],
			'status'           => Job::display_status( $job ),
			'source_url'       => $job['meta']['source_url'] ?? '',
			'dest_url'         => $job['meta']['dest_url'] ?? '',
			'package_id'       => $job['meta']['package_id'] ?? '',
			'package_size'     => (int) ( $ps['package_size'] ?? $job['meta']['package_size'] ?? 0 ),
			'started_at'       => gmdate( 'Y-m-d H:i:s', (int) ( $job['created'] ?? time() ) ),
			'finished_at'      => ! empty( $job['finished'] ) ? gmdate( 'Y-m-d H:i:s', (int) $job['finished'] ) : null,
			'duration'         => (int) ( $job['active_seconds'] ?? 0 ),
			'files_processed'  => (int) ( $c['files_done'] ?? 0 ),
			'tables_processed' => (int) ( $c['tables_done'] ?? 0 ),
			'error_message'    => ! empty( $job['error']['message'] ) ? Util::mask( $job['error']['message'] ) : null,
			'summary'          => wp_json_encode( $job['summary'] ?? new \stdClass() ),
			'created_by'       => (int) ( $job['meta']['user_id'] ?? 0 ),
		);
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE job_id = %s', $table, $job['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
		if ( $exists ) {
			unset( $row['job_id'] );
			$wpdb->update( $table, $row, array( 'id' => (int) $exists ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
		} else {
			$wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
		}
	}

	/**
	 * Query rows.
	 *
	 * @param array $args status, type, limit, offset.
	 * @return array
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$status = isset( $args['status'] ) ? (string) $args['status'] : '';
		$type   = isset( $args['type'] ) ? (string) $args['type'] : '';
		$limit  = max( 1, min( 200, (int) ( $args['limit'] ?? 25 ) ) );
		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
			$wpdb->prepare(
				"SELECT * FROM %i WHERE ( %s = '' OR status = %s ) AND ( %s = '' OR type = %s ) ORDER BY id DESC LIMIT %d OFFSET %d",
				self::table(),
				$status,
				$status,
				$type,
				$type,
				$limit,
				$offset
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Row count.
	 *
	 * @param string $status Optional status filter.
	 * @return int
	 */
	public static function count( $status = '' ) {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ( %s = '' OR status = %s )", self::table(), (string) $status, (string) $status )
		);
	}

	/**
	 * Most recent row of a given status (and optionally type list).
	 *
	 * @param string $status Status.
	 * @param array  $types  Types.
	 * @return array|null
	 */
	public static function latest( $status, array $types = array() ) {
		foreach ( self::query( array( 'status' => (string) $status, 'limit' => 200 ) ) as $row ) {
			if ( ! $types || in_array( $row['type'], $types, true ) ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Delete all finished entries (keeps running jobs).
	 *
	 * @return int Deleted rows.
	 */
	public static function clear() {
		global $wpdb;
		$n = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status NOT IN ('pending','preparing','processing')", self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
		return (int) $n;
	}
}
