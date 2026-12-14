<?php
/**
 * Plugin settings.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings accessor, defaults and sanitiser.
 */
final class Settings {

	const OPTION = 'viusoko_wpm_settings';

	/** @var array|null */
	private static $cache = null;

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			// General.
			'language'           => 'site',
			'theme'              => 'light',
			'reduce_motion'      => 0,
			'date_format'        => 'site',
			'time_format'        => 'site',
			'notify_email'       => 1,
			'notify_address'     => '',
			'notify_dashboard'   => 1,
			// Migration.
			'batch_size'         => 500,
			'max_time'           => 15,
			'temp_dir'           => '',
			'archive_format'     => 'gzip',
			'compression_level'  => 6,
			'file_chunk_kb'      => 1024,
			'auto_cleanup'       => 1,
			'temp_ttl_hours'     => 24,
			'excluded_dirs'      => '',
			'excluded_tables'    => '',
			// Backup.
			'retention_count'    => 5,
			'backup_default'     => 'full',
			'backup_location'    => '',
			'backup_cleanup'     => 1,
			// Updates.
			// Privacy.
			'delete_on_uninstall' => 0,
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$saved       = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		}
		return self::$cache;
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Forget the in-memory cache.
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Persist settings.
	 *
	 * @param array $values Already sanitised values.
	 * @return void
	 */
	public static function save( array $values ) {
		update_option( self::OPTION, array_merge( self::defaults(), $values ), false );
		self::flush();
	}

	/**
	 * Reset to defaults.
	 *
	 * @return void
	 */
	public static function reset() {
		update_option( self::OPTION, self::defaults(), false );
		self::flush();
	}

	/**
	 * Sanitise raw input (Settings API callback and AJAX).
	 *
	 * @param mixed $in Raw input.
	 * @return array
	 */
	public static function sanitize( $in ) {
		$in  = is_array( $in ) ? $in : array();
		$def = self::defaults();
		$cur = self::all();
		$out = array();

		$choice = static function ( $key, array $allowed ) use ( $in, $def, $cur ) {
			$v = isset( $in[ $key ] ) ? sanitize_text_field( (string) $in[ $key ] ) : ( $cur[ $key ] ?? $def[ $key ] );
			return in_array( $v, $allowed, true ) ? $v : $def[ $key ];
		};
		$int    = static function ( $key, $min, $max ) use ( $in, $def, $cur ) {
			$v = isset( $in[ $key ] ) ? (int) $in[ $key ] : (int) ( $cur[ $key ] ?? $def[ $key ] );
			return max( $min, min( $max, $v ) );
		};
		$bool   = static function ( $key ) use ( $in ) {
			return empty( $in[ $key ] ) ? 0 : 1;
		};

		$out['language']          = $choice( 'language', array( 'site', 'en_US', 'sw_KE' ) );
		$out['theme']             = $choice( 'theme', array( 'light', 'dark', 'auto' ) );
		$out['reduce_motion']     = $bool( 'reduce_motion' );
		$out['date_format']       = $choice( 'date_format', array( 'site', 'Y-m-d', 'd/m/Y', 'm/d/Y', 'j F Y' ) );
		$out['time_format']       = $choice( 'time_format', array( 'site', 'H:i', 'g:i a' ) );
		$out['notify_email']      = $bool( 'notify_email' );
		$addr                     = isset( $in['notify_address'] ) ? sanitize_email( (string) $in['notify_address'] ) : '';
		$out['notify_address']    = is_email( $addr ) ? $addr : '';
		$out['notify_dashboard']  = $bool( 'notify_dashboard' );

		$out['batch_size']        = $int( 'batch_size', 50, 5000 );
		$out['max_time']          = $int( 'max_time', 5, 120 );
		$out['archive_format']    = $choice( 'archive_format', array( 'gzip', 'store' ) );
		$out['compression_level'] = $int( 'compression_level', 1, 9 );
		$out['file_chunk_kb']     = $int( 'file_chunk_kb', 128, 8192 );
		$out['auto_cleanup']      = $bool( 'auto_cleanup' );
		$out['temp_ttl_hours']    = $int( 'temp_ttl_hours', 1, 720 );
		$out['temp_dir']          = self::sanitize_dir( $in['temp_dir'] ?? '' );
		$out['excluded_dirs']     = self::sanitize_lines( $in['excluded_dirs'] ?? '', true );
		$out['excluded_tables']   = self::sanitize_lines( $in['excluded_tables'] ?? '', false );

		$out['retention_count']   = $int( 'retention_count', 1, 100 );
		$out['backup_default']    = $choice( 'backup_default', array( 'full', 'database', 'files' ) );
		$out['backup_location']   = self::sanitize_dir( $in['backup_location'] ?? '' );
		$out['backup_cleanup']    = $bool( 'backup_cleanup' );

		$out['delete_on_uninstall'] = $bool( 'delete_on_uninstall' );

		self::flush();
		return $out;
	}

	/**
	 * Validate a writable absolute directory path (empty keeps the default).
	 *
	 * @param mixed $raw Raw value.
	 * @return string
	 */
	private static function sanitize_dir( $raw ) {
		$raw = trim( wp_normalize_path( sanitize_text_field( (string) $raw ) ) );
		if ( '' === $raw || false !== strpos( $raw, '..' ) ) {
			return '';
		}
		$raw = untrailingslashit( $raw );
		if ( '/' !== $raw[0] && ! preg_match( '#^[A-Za-z]:/#', $raw ) ) {
			return '';
		}
		if ( ! is_dir( $raw ) ) {
			if ( ! wp_mkdir_p( $raw ) ) {
				return '';
			}
		}
		return is_writable( $raw ) ? $raw : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Direct filesystem access is needed on the migration working folders.
	}

	/**
	 * Normalise a textarea of one entry per line.
	 *
	 * @param mixed $raw   Raw.
	 * @param bool  $paths Treat as paths.
	 * @return string
	 */
	private static function sanitize_lines( $raw, $paths ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
		$out   = array();
		foreach ( (array) $lines as $l ) {
			$l = trim( sanitize_text_field( $l ) );
			if ( '' === $l ) {
				continue;
			}
			if ( $paths ) {
				$l = trim( str_replace( '\\', '/', $l ), '/' );
				if ( false !== strpos( $l, '..' ) || '' === $l ) {
					continue;
				}
			} elseif ( ! preg_match( '/^[A-Za-z0-9_$*?-]+$/', $l ) ) {
				continue;
			}
			$out[] = $l;
		}
		return implode( "\n", array_slice( array_unique( $out ), 0, 200 ) );
	}

	/**
	 * Lines of a multi-line setting as an array.
	 *
	 * @param string $key Setting key.
	 * @return string[]
	 */
	public static function lines( $key ) {
		$v = (string) self::get( $key, '' );
		return '' === $v ? array() : array_values( array_filter( array_map( 'trim', explode( "\n", $v ) ) ) );
	}
}
