<?php
/**
 * Small, dependency-free helpers shared by the engine.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Utility helpers. Only uses PHP and SHORTINIT-safe WordPress functions.
 */
final class Util {

	/**
	 * Random hexadecimal string.
	 *
	 * @param int $bytes Number of random bytes.
	 * @return string
	 */
	public static function rand_hex( $bytes = 12 ) {
		return bin2hex( random_bytes( max( 1, (int) $bytes ) ) );
	}

	/**
	 * Atomically write an array as JSON.
	 *
	 * @param string $file File path.
	 * @param array  $data Data.
	 * @return bool
	 */
	public static function write_json( $file, array $data ) {
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		if ( false === $json ) {
			return false;
		}
		$tmp = $file . '.' . getmypid() . '.tmp';
		if ( false === file_put_contents( $tmp, $json, LOCK_EX ) ) {
			return false;
		}
		if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-volume move; WP_Filesystem::move() deletes the target first.
			wp_delete_file( $file );
			if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-volume move; WP_Filesystem::move() deletes the target first.
				wp_delete_file( $tmp );
				return false;
			}
		}
		return true;
	}

	/**
	 * Read a JSON file into an array.
	 *
	 * @param string $file File path.
	 * @return array|null
	 */
	public static function read_json( $file ) {
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$raw = file_get_contents( $file );
		if ( false === $raw || '' === $raw ) {
			return null;
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Recursively delete a directory without following symlinks.
	 *
	 * @param string $dir Directory.
	 * @return void
	 */
	public static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			if ( is_link( $dir ) ) {
				wp_delete_file( $dir );
			}
			return;
		}
		$items = @scandir( $dir );
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_dir( $path ) && ! is_link( $path ) ) {
					self::rrmdir( $path );
				} else {
					wp_delete_file( $path );
				}
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Direct filesystem access is needed on the migration working folders.
	}

	/**
	 * Human readable bytes.
	 *
	 * @param float|int $bytes Bytes.
	 * @param int       $dec   Decimals.
	 * @return string
	 */
	public static function bytes( $bytes, $dec = 1 ) {
		$bytes = (float) $bytes;
		$units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
		$i     = 0;
		while ( $bytes >= 1024 && $i < 4 ) {
			$bytes /= 1024;
			++$i;
		}
		return ( 0 === $i ? number_format( $bytes, 0 ) : number_format( $bytes, $dec ) ) . ' ' . $units[ $i ];
	}

	/**
	 * Convert php.ini shorthand sizes to bytes.
	 *
	 * @param string|int $val Value.
	 * @return int
	 */
	public static function ini_bytes( $val ) {
		$val = trim( (string) $val );
		if ( '' === $val || '-1' === $val ) {
			return -1;
		}
		$num  = (float) $val;
		$last = strtolower( substr( $val, -1 ) );
		switch ( $last ) {
			case 'g':
				$num *= 1024;
				// no break.
			case 'm':
				$num *= 1024;
				// no break.
			case 'k':
				$num *= 1024;
		}
		return (int) $num;
	}

	/**
	 * Free disk space for a path, or null when it cannot be determined.
	 *
	 * @param string $path Path.
	 * @return float|null
	 */
	public static function disk_free( $path ) {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$dis = (string) ini_get( 'disable_functions' );
		if ( false !== strpos( $dis, 'disk_free_space' ) ) {
			return null;
		}
		$v = @disk_free_space( $path );
		return ( false === $v ) ? null : (float) $v;
	}

	/**
	 * Is a (possibly not yet existing) path lexically inside a root?
	 *
	 * @param string $path Path.
	 * @param string $root Root.
	 * @return bool
	 */
	public static function is_within( $path, $root ) {
		$path = rtrim( str_replace( '\\', '/', $path ), '/' );
		$root = rtrim( str_replace( '\\', '/', $root ), '/' );
		return ( $path === $root ) || 0 === strpos( $path . '/', $root . '/' );
	}

	/**
	 * Validate an archive-relative path. Returns the normalised path or null.
	 * Rejects traversal, absolute paths, backslashes, control characters and drive letters.
	 *
	 * @param string $path Path from an untrusted archive.
	 * @return string|null
	 */
	public static function clean_archive_path( $path ) {
		if ( ! is_string( $path ) || '' === $path || strlen( $path ) > 1000 ) {
			return null;
		}
		if ( preg_match( '/[\x00-\x1f\x7f\\\\]/', $path ) ) {
			return null;
		}
		if ( '/' === $path[0] || preg_match( '/^[A-Za-z]:/', $path ) ) {
			return null;
		}
		$parts = explode( '/', $path );
		$out   = array();
		foreach ( $parts as $p ) {
			if ( '' === $p || '.' === $p ) {
				continue;
			}
			if ( '..' === $p || trim( $p ) !== $p ) {
				return null;
			}
			$out[] = $p;
		}
		if ( ! $out ) {
			return null;
		}
		return implode( '/', $out );
	}

	/**
	 * Match a basename against shell-style patterns.
	 *
	 * @param string   $name     Basename.
	 * @param string[] $patterns Patterns.
	 * @return bool
	 */
	public static function match_any( $name, array $patterns ) {
		foreach ( $patterns as $p ) {
			if ( '' !== $p && fnmatch( $p, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove sensitive values from text destined for logs or the UI.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function mask( $text ) {
		$text    = (string) $text;
		$secrets = array();
		foreach ( array( 'DB_PASSWORD' ) as $c ) {
			if ( defined( $c ) ) {
				$v = constant( $c );
				if ( is_string( $v ) && strlen( $v ) >= 6 ) {
					$secrets[] = $v;
				}
			}
		}
		if ( $secrets ) {
			$text = str_replace( $secrets, '[hidden]', $text );
		}
		$text = preg_replace( '/((?:password|passwd|pwd|secret|token|api[_-]?key)\s*[=:]\s*)[^\s,;]+/i', '$1[hidden]', $text );
		return (string) $text;
	}

	/**
	 * Sanitise a single filename component.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function slug( $name ) {
		$name = strtolower( (string) $name );
		$name = preg_replace( '/[^a-z0-9]+/', '-', $name );
		return trim( (string) $name, '-' );
	}

	/**
	 * Escape a value for a LIKE pattern in SQL.
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function like_escape( $s ) {
		return addcslashes( (string) $s, '_%\\' );
	}

	/**
	 * Current GMT timestamp with microseconds.
	 *
	 * @return float
	 */
	public static function now() {
		return microtime( true );
	}

	/**
	 * Quote a SQL identifier.
	 *
	 * @param string $name Identifier.
	 * @return string
	 */
	public static function ident( $name ) {
		return '`' . str_replace( '`', '``', (string) $name ) . '`';
	}

	/**
	 * Append a line to a file; creates it if needed.
	 *
	 * @param string $file File.
	 * @param string $line Line (newline added).
	 * @return void
	 */
	public static function append_line( $file, $line ) {
		file_put_contents( $file, $line . "\n", FILE_APPEND | LOCK_EX );
	}

	/**
	 * Count of lines in a file (cheap streaming).
	 *
	 * @param string $file File.
	 * @return int
	 */
	public static function count_lines( $file ) {
		if ( ! is_readable( $file ) ) {
			return 0;
		}
		$n  = 0;
		$fh = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( ! $fh ) {
			return 0;
		}
		while ( ! feof( $fh ) ) {
			$buf = fread( $fh, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			if ( false === $buf ) {
				break;
			}
			$n += substr_count( $buf, "\n" );
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		return $n;
	}
}
