<?php
/**
 * Protected storage directories.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves and protects the plugin's working directories.
 *
 * The root directory name contains a random key so it is not guessable, and
 * every directory is protected with index.php / .htaccess / web.config. Package
 * downloads only ever happen through authenticated PHP endpoints.
 */
final class Storage {

	const KEY_OPTION = 'viusoko_wpm_storage_key';

	/**
	 * Random storage key (12 hex chars), created on first use.
	 *
	 * @return string
	 */
	public static function key() {
		$key = get_option( self::KEY_OPTION );
		if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{12}$/', $key ) ) {
			$key = Util::rand_hex( 6 );
			update_option( self::KEY_OPTION, $key, false );
		}
		return $key;
	}

	/**
	 * Storage root for a key.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function root_for_key( $key ) {
		return wp_normalize_path( WP_CONTENT_DIR ) . '/viusoko-wpm-' . $key;
	}

	/**
	 * Storage root.
	 *
	 * @return string
	 */
	public static function root() {
		return self::root_for_key( self::key() );
	}

	/**
	 * Create all directories and protection files.
	 *
	 * @return bool True when the root exists and is writable.
	 */
	public static function ensure() {
		$root = self::root();
		foreach ( array( '', '/jobs', '/logs', '/uploads', '/packages', '/tmp' ) as $sub ) {
			if ( ! is_dir( $root . $sub ) ) {
				wp_mkdir_p( $root . $sub );
			}
			if ( is_dir( $root . $sub ) ) {
				self::protect( $root . $sub );
			}
		}
		$custom = (string) Settings::get( 'backup_location', '' );
		if ( '' !== $custom && is_dir( $custom ) ) {
			self::protect( $custom );
		}
		return is_dir( $root ) && is_writable( $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Direct filesystem access is needed on the migration working folders.
	}

	/**
	 * Write protection files into a directory.
	 *
	 * @param string $dir Directory.
	 * @return void
	 */
	public static function protect( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents(
				$dir . '/.htaccess',
				"# Viusoko Migration: deny direct access.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\nOptions -Indexes\n"
			);
		}
		if ( ! file_exists( $dir . '/web.config' ) ) {
			@file_put_contents(
				$dir . '/web.config',
				"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n"
			);
		}
	}

	/**
	 * Public URL of a directory, or null when it is outside the WordPress web root.
	 *
	 * @param string $dir Directory.
	 * @return string|null
	 */
	public static function url_for_dir( $dir ) {
		$dir     = untrailingslashit( wp_normalize_path( $dir ) );
		$content = untrailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
		if ( Util::is_within( $dir, $content ) ) {
			return content_url( ltrim( substr( $dir, strlen( $content ) ), '/' ) );
		}
		$abs = untrailingslashit( wp_normalize_path( ABSPATH ) );
		if ( Util::is_within( $dir, $abs ) ) {
			return site_url( ltrim( substr( $dir, strlen( $abs ) ), '/' ) );
		}
		return null;
	}

	/**
	 * Test whether files in a directory can be downloaded directly over HTTP.
	 *
	 * @param string $dir Directory.
	 * @return bool|null true = protected, false = exposed, null = could not test.
	 */
	public static function probe_dir( $dir ) {
		if ( '' === (string) $dir || ! is_dir( $dir ) ) {
			return true;
		}
		$url = self::url_for_dir( $dir );
		if ( null === $url ) {
			return true; // Outside the web root.
		}
		self::protect( $dir );
		$name  = 'vwpm-probe-' . Util::rand_hex( 8 ) . '.txt';
		$token = 'viusoko-probe-' . Util::rand_hex( 8 );
		$file  = untrailingslashit( $dir ) . '/' . $name;
		if ( false === @file_put_contents( $file, $token ) ) {
			return null;
		}
		$r = wp_remote_get( trailingslashit( $url ) . $name, array( 'timeout' => 5, 'sslverify' => false, 'redirection' => 0 ) );
		wp_delete_file( $file );
		if ( is_wp_error( $r ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 200 === $code && false !== strpos( (string) wp_remote_retrieve_body( $r ), $token ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Jobs directory for the active key.
	 *
	 * @param string|null $key Key override.
	 * @return string
	 */
	public static function jobs_dir( $key = null ) {
		return ( null === $key ? self::root() : self::root_for_key( $key ) ) . '/jobs';
	}

	/**
	 * Persistent log directory.
	 *
	 * @return string
	 */
	public static function logs_dir() {
		return self::root() . '/logs';
	}

	/**
	 * Resumable-upload scratch directory.
	 *
	 * @return string
	 */
	public static function upload_dir() {
		return self::root() . '/uploads';
	}

	/**
	 * Directory where finished packages and backups live.
	 *
	 * @return string
	 */
	public static function packages_dir() {
		$custom = (string) Settings::get( 'backup_location', '' );
		if ( '' !== $custom && is_dir( $custom ) && is_writable( $custom ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Direct filesystem access is needed on the migration working folders.
			return untrailingslashit( $custom );
		}
		return self::root() . '/packages';
	}

	/**
	 * Base directory for temporary job data (staging, dumps).
	 *
	 * @param string $job_id Job id.
	 * @return string
	 */
	public static function work_dir( $job_id ) {
		$custom = (string) Settings::get( 'temp_dir', '' );
		if ( '' !== $custom && is_dir( $custom ) && is_writable( $custom ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Direct filesystem access is needed on the migration working folders.
			return untrailingslashit( $custom ) . '/viusoko-wpm-work-' . substr( $job_id, -24 );
		}
		return self::jobs_dir( substr( $job_id, 0, 12 ) ) . '/' . substr( $job_id, 13 ) . '/work';
	}

	/**
	 * Is the string a syntactically valid job id?
	 *
	 * @param mixed $id Candidate.
	 * @return bool
	 */
	public static function valid_job_id( $id ) {
		return is_string( $id ) && (bool) preg_match( '/^[a-f0-9]{12}-[a-f0-9]{24}$/', $id );
	}

	/**
	 * Is the string a valid package id (file basename without extension)?
	 *
	 * @param mixed $id Candidate.
	 * @return bool
	 */
	public static function valid_package_id( $id ) {
		return is_string( $id ) && (bool) preg_match( '/^[a-z0-9][a-z0-9._-]{6,120}$/', $id ) && false === strpos( $id, '..' );
	}

	/**
	 * Absolute path of a package by id.
	 *
	 * @param string $id Package id.
	 * @return string|null
	 */
	public static function package_path( $id ) {
		if ( ! self::valid_package_id( $id ) ) {
			return null;
		}
		$p = self::packages_dir() . '/' . $id . '.vwm';
		return is_file( $p ) ? $p : null;
	}

	/**
	 * Remove leftovers older than the configured TTL.
	 *
	 * @param bool $force Delete everything that is not an active job.
	 * @return array Counts.
	 */
	public static function cleanup_temp( $force = false ) {
		$removed = 0;
		$ttl     = (int) Settings::get( 'temp_ttl_hours', 24 ) * 3600;
		$root    = self::root();
		$now     = time();
		// Finished/abandoned jobs.
		foreach ( (array) glob( $root . '/jobs/*', GLOB_ONLYDIR ) as $dir ) {
			$state = Util::read_json( $dir . '/state.json' );
			$age   = $now - (int) @filemtime( $dir );
			$act   = $state && in_array( $state['status'] ?? '', array( 'pending', 'preparing', 'processing' ), true );
			if ( $act && ( $now - (int) ( $state['updated'] ?? 0 ) ) < 3600 ) {
				continue;
			}
			if ( $force || $age > $ttl ) {
				$log = $dir . '/job.log';
				if ( is_readable( $log ) && is_dir( $root . '/logs' ) ) {
					$dest = $root . '/logs/' . basename( $dir ) . '.log';
					if ( ! file_exists( $dest ) ) {
						@copy( $log, $dest );
					}
				}
				if ( is_array( $state ) && ! empty( $state['work_dir'] ) && is_dir( $state['work_dir'] ) && Util::is_within( $state['work_dir'], dirname( $state['work_dir'] ) ) ) {
					Util::rrmdir( $state['work_dir'] );
				}
				Util::rrmdir( $dir );
				++$removed;
			}
		}
		// Temporary import tables that belong to no running job.
		$active = array();
		foreach ( (array) glob( $root . '/jobs/*', GLOB_ONLYDIR ) as $dir ) {
			$st = Util::read_json( $dir . '/state.json' );
			if ( $st && in_array( $st['status'] ?? '', Job::ACTIVE, true ) ) {
				$active[] = substr( (string) $st['id'], -5 );
			}
		}
		try {
			foreach ( Db::tables() as $t ) {
				if ( preg_match( '/^vwt([a-f0-9]{5})_/', $t['name'], $m ) && ! in_array( $m[1], $active, true ) ) {
					Db::q( 'DROP TABLE IF EXISTS ' . Util::ident( $t['name'] ) );
					++$removed;
				}
			}
		} catch ( \Throwable $e ) {
		}
		// Stale chunked uploads.
		foreach ( (array) glob( $root . '/uploads/*', GLOB_ONLYDIR ) as $dir ) {
			if ( $force || $now - (int) @filemtime( $dir ) > $ttl ) {
				Util::rrmdir( $dir );
				++$removed;
			}
		}
		// Unfinished package parts.
		foreach ( (array) glob( self::packages_dir() . '/*.part' ) as $f ) {
			if ( $force || $now - (int) @filemtime( $f ) > $ttl ) {
				wp_delete_file( $f );
				++$removed;
			}
		}
		return array( 'removed' => $removed );
	}
}
