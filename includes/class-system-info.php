<?php
/**
 * System information and compatibility report.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects environment facts and turns them into a plain-language report.
 */
final class System_Info {

	const SIZE_TRANSIENT = 'viusoko_wpm_sizes';

	/**
	 * Run the compatibility checks.
	 *
	 * @return array[] Each: id, label, status (pass|warn|fail|info), value, hint.
	 */
	public static function report() {
		global $wpdb, $wp_version;
		$c    = array();
		$add  = static function ( $id, $label, $status, $value, $hint = '' ) use ( &$c ) {
			$c[] = compact( 'id', 'label', 'status', 'value', 'hint' );
		};
		$root = Storage::root();
		Storage::ensure();

		$add( 'php', __( 'PHP version', 'viusoko-migration' ), version_compare( PHP_VERSION, '8.1', '>=' ) ? 'pass' : 'fail', PHP_VERSION, __( 'PHP 8.1 or newer is required.', 'viusoko-migration' ) );
		$add( 'wp', __( 'WordPress version', 'viusoko-migration' ), version_compare( $wp_version, '6.0', '>=' ) ? 'pass' : 'fail', $wp_version );
		$add( 'multisite', __( 'Single-site installation', 'viusoko-migration' ), is_multisite() ? 'fail' : 'pass', is_multisite() ? __( 'Multisite network', 'viusoko-migration' ) : __( 'Yes', 'viusoko-migration' ), __( 'WordPress Multisite networks are not supported yet.', 'viusoko-migration' ) );

		foreach ( array(
			'zlib'   => array( __( 'Compression (zlib)', 'viusoko-migration' ), true ),
			'mysqli' => array( __( 'Database driver (mysqli)', 'viusoko-migration' ), true ),
			'hash'   => array( __( 'Checksums (hash)', 'viusoko-migration' ), true ),
			'json'   => array( 'JSON', true ),
			'mbstring' => array( 'mbstring', false ),
			'openssl'  => array( 'OpenSSL', false ),
			'zip'      => array( __( 'ZipArchive (used by WordPress updates)', 'viusoko-migration' ), false ),
			'sodium'   => array( __( 'Sodium (update signatures)', 'viusoko-migration' ), false ),
		) as $ext => $info ) {
			$has = extension_loaded( $ext );
			$add( 'ext_' . $ext, $info[0], $has ? 'pass' : ( $info[1] ? 'fail' : 'warn' ), $has ? __( 'Available', 'viusoko-migration' ) : __( 'Missing', 'viusoko-migration' ), $info[1] ? __( 'Ask your host to enable this PHP extension.', 'viusoko-migration' ) : '' );
		}

		$mem = Util::ini_bytes( ini_get( 'memory_limit' ) );
		$add( 'memory', __( 'PHP memory limit', 'viusoko-migration' ), ( -1 === $mem || $mem >= 128 * 1048576 ) ? 'pass' : ( $mem >= 64 * 1048576 ? 'warn' : 'fail' ), -1 === $mem ? __( 'Unlimited', 'viusoko-migration' ) : Util::bytes( $mem ), __( 'Migrations use small batches, so low limits only make them slower.', 'viusoko-migration' ) );
		$met = (int) ini_get( 'max_execution_time' );
		$add( 'time', __( 'PHP execution time', 'viusoko-migration' ), ( 0 === $met || $met >= 30 ) ? 'pass' : 'warn', 0 === $met ? __( 'Unlimited', 'viusoko-migration' ) : $met . 's', __( 'Work is split into short steps, so a low limit does not stop a migration.', 'viusoko-migration' ) );
		$up = Util::ini_bytes( ini_get( 'upload_max_filesize' ) );
		$po = Util::ini_bytes( ini_get( 'post_max_size' ) );
		$add( 'upload', __( 'Maximum upload size', 'viusoko-migration' ), 'info', Util::bytes( max( 0, $up ) ) . ' / ' . Util::bytes( max( 0, $po ) ), __( 'Not a limit: packages are uploaded in small pieces.', 'viusoko-migration' ) );

		$writable = is_dir( $root ) && is_writable( $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Direct filesystem access is needed on the migration working folders.
		$add( 'storage', __( 'Working folder writable', 'viusoko-migration' ), $writable ? 'pass' : 'fail', $writable ? __( 'Yes', 'viusoko-migration' ) : __( 'No', 'viusoko-migration' ), __( 'Make wp-content writable for the web server user.', 'viusoko-migration' ) );
		$free = Util::disk_free( $writable ? $root : WP_CONTENT_DIR );
		if ( null === $free ) {
			$add( 'disk', __( 'Free disk space', 'viusoko-migration' ), 'info', __( 'Not reported by your host', 'viusoko-migration' ) );
		} else {
			$add( 'disk', __( 'Free disk space', 'viusoko-migration' ), $free > 512 * 1048576 ? 'pass' : ( $free > 100 * 1048576 ? 'warn' : 'fail' ), Util::bytes( $free ), __( 'A migration needs room for the package plus temporary files.', 'viusoko-migration' ) );
		}

		$perm = '';
		try {
			$perm = Db_Importer::test_privileges();
		} catch ( \Throwable $e ) {
			$perm = $e->getMessage();
		}
		$add( 'dbperm', __( 'Database permissions', 'viusoko-migration' ), '' === $perm ? 'pass' : 'fail', '' === $perm ? __( 'Create, alter and rename tables allowed', 'viusoko-migration' ) : __( 'Limited', 'viusoko-migration' ), $perm );
		$add( 'dbver', __( 'Database server', 'viusoko-migration' ), 'info', $wpdb->db_version() . ' (' . ( $wpdb->charset ?: 'utf8mb4' ) . ')' );

		$prot = self::storage_protected();
		$add( 'protect', __( 'Backups are not publicly reachable', 'viusoko-migration' ), true === $prot ? 'pass' : ( false === $prot ? 'fail' : 'info' ), true === $prot ? __( 'Protected', 'viusoko-migration' ) : ( false === $prot ? __( 'Exposed', 'viusoko-migration' ) : __( 'Could not test', 'viusoko-migration' ) ), false === $prot ? __( 'Your server serves files from a backup or working folder, so exports and imports are blocked. Set a Backup location (and Temporary folder) outside the web root in Settings, or add a server rule that denies access to these folders.', 'viusoko-migration' ) : __( 'Downloads always go through an authenticated WordPress request.', 'viusoko-migration' ) );

		$host = self::detect_host();
		if ( $host ) {
			$add( 'host', __( 'Hosting environment', 'viusoko-migration' ), 'info', $host );
		}
		return $c;
	}

	/**
	 * Are the plugin's storage folders reachable from the web?
	 *
	 * Checks every folder actually in use: the working folder, the backup location
	 * (default or custom) and the custom temporary folder.
	 *
	 * @param bool $fresh Ignore the short-lived cached result.
	 * @return bool|null true = protected, false = exposed, null = could not test.
	 */
	public static function storage_protected( $fresh = false ) {
		$dirs = array_values( array_unique( array_filter( array(
			Storage::root(),
			Storage::packages_dir(),
			(string) Settings::get( 'temp_dir', '' ),
		) ) ) );
		$ck   = 'viusoko_wpm_exposure_' . md5( implode( '|', $dirs ) );
		if ( ! $fresh ) {
			$cached = get_transient( $ck );
			if ( is_array( $cached ) && array_key_exists( 'r', $cached ) ) {
				return $cached['r'];
			}
		}
		$result = true;
		foreach ( $dirs as $dir ) {
			$r = Storage::probe_dir( $dir );
			if ( false === $r ) {
				$result = false;
				break;
			}
			if ( null === $r ) {
				$result = null;
			}
		}
		set_transient( $ck, array( 'r' => $result ), 10 * MINUTE_IN_SECONDS );
		return $result;
	}

	/**
	 * Best-effort hosting provider hint (informational only).
	 *
	 * @return string
	 */
	public static function detect_host() {
		$sw = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$hints = array(
			'SG_CACHE'         => 'SiteGround',
			'KINSTA_CACHE_ZONE' => 'Kinsta',
			'WPE_APIKEY'       => 'WP Engine',
			'CLOUDWAYS'        => 'Cloudways',
		);
		foreach ( $hints as $const => $name ) {
			if ( defined( $const ) ) {
				return $name . ( $sw ? ' (' . $sw . ')' : '' );
			}
		}
		if ( getenv( 'CLOUDWAYS_APP' ) ) {
			return 'Cloudways';
		}
		return $sw;
	}

	/**
	 * Does the report contain failures?
	 *
	 * @param array $report Report.
	 * @return bool
	 */
	public static function has_failures( array $report ) {
		foreach ( $report as $r ) {
			if ( 'fail' === $r['status'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Cached sizes or defaults.
	 *
	 * @return array
	 */
	public static function sizes() {
		$s = get_transient( self::SIZE_TRANSIENT );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Resumable measurement of install and uploads size (run in short AJAX slices).
	 *
	 * @param bool $reset Start over.
	 * @return array State plus 'done'.
	 */
	public static function measure_step( $reset = false ) {
		$key = 'viusoko_wpm_measure_state';
		$st  = get_transient( $key );
		if ( $reset || ! is_array( $st ) ) {
			$st = array(
				'queue'   => array( array( Components::abspath(), 'all' ), array( Components::content(), 'all' ) ),
				'total'   => 0,
				'uploads' => 0,
				'files'   => 0,
				'seen'    => array(),
			);
		}
		$up       = Components::content() . '/uploads';
		$deadline = microtime( true ) + 2.5;
		$content  = Components::content();
		$abs      = Components::abspath();
		while ( $st['queue'] && microtime( true ) < $deadline ) {
			list( $dir ) = array_pop( $st['queue'] );
			$h = @opendir( $dir );
			if ( ! $h ) {
				continue;
			}
			while ( false !== ( $e = readdir( $h ) ) ) {
				if ( '.' === $e || '..' === $e ) {
					continue;
				}
				$p = $dir . '/' . $e;
				if ( is_link( $p ) ) {
					continue;
				}
				if ( is_dir( $p ) ) {
					if ( $p === $content && $dir === $abs ) {
						continue;
					}
					if ( 0 === strpos( $e, 'viusoko-wpm-' ) ) {
						continue;
					}
					$st['queue'][] = array( $p, 'all' );
				} else {
					$sz = (int) @filesize( $p );
					$st['total'] += $sz;
					++$st['files'];
					if ( 0 === strpos( $p, $up . '/' ) ) {
						$st['uploads'] += $sz;
					}
				}
			}
			closedir( $h );
		}
		$done = ! $st['queue'];
		if ( $done ) {
			$out = array(
				'install' => $st['total'],
				'uploads' => $st['uploads'],
				'files'   => $st['files'],
				'db'      => Db::site_size(),
				'time'    => time(),
			);
			set_transient( self::SIZE_TRANSIENT, $out, 6 * HOUR_IN_SECONDS );
			delete_transient( $key );
			return $out + array( 'done' => true );
		}
		set_transient( $key, $st, HOUR_IN_SECONDS );
		return array( 'done' => false, 'scanned' => $st['files'], 'pending' => count( $st['queue'] ) );
	}
}
