<?php
/**
 * Package and backup management.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists, deletes and prunes packages. The file system is the source of truth,
 * so the list survives database replacement.
 */
final class Backup_Manager {

	/**
	 * All finished packages, newest first.
	 *
	 * @return array[]
	 */
	public static function all() {
		$out = array();
		foreach ( (array) glob( Storage::packages_dir() . '/*.vwm' ) as $file ) {
			$id   = basename( $file, '.vwm' );
			$side = Util::read_json( $file . '.json' );
			$out[] = array(
				'id'         => $id,
				'file'       => basename( $file ),
				'size'       => (int) filesize( $file ),
				'created'    => (int) ( $side['created'] ?? filemtime( $file ) ),
				'purpose'    => $side['purpose'] ?? 'imported',
				'status'     => $side ? ( $side['status'] ?? 'ok' ) : 'unverified',
				'sha256'     => $side['sha256'] ?? '',
				'scope'      => $side['scope'] ?? '',
				'source_url' => $side['source_url'] ?? '',
				'wp_version' => $side['wp_version'] ?? '',
				'files'      => (int) ( $side['files'] ?? 0 ),
				'tables'     => (int) ( $side['tables'] ?? 0 ),
				'label'      => $side['label'] ?? '',
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['created'] <=> $a['created'];
			}
		);
		return $out;
	}

	/**
	 * One package.
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		foreach ( self::all() as $p ) {
			if ( $p['id'] === $id ) {
				return $p;
			}
		}
		return null;
	}

	/**
	 * Delete a package.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function delete( $id ) {
		$path = Storage::package_path( $id );
		if ( ! $path ) {
			return false;
		}
		wp_delete_file( $path . '.json' );
		wp_delete_file( $path );
		return ! file_exists( $path );
	}

	/**
	 * Delete every package (privacy action).
	 *
	 * @return int
	 */
	public static function delete_all() {
		$n = 0;
		foreach ( self::all() as $p ) {
			if ( self::delete( $p['id'] ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Apply retention. Never removes the last remaining backup or recovery point.
	 *
	 * @return int Removed count.
	 */
	public static function enforce_retention() {
		if ( ! Settings::get( 'backup_cleanup', 1 ) ) {
			return 0;
		}
		$keep    = max( 1, (int) Settings::get( 'retention_count', 5 ) );
		$all     = self::all();
		$backups = array_values( array_filter( $all, static function ( $p ) {
			return 'backup' === $p['purpose'];
		} ) );
		$removed = 0;
		foreach ( array_slice( $backups, $keep ) as $p ) {
			$left = count( array_filter( self::all(), static function ( $x ) {
				return in_array( $x['purpose'], array( 'backup', 'recovery' ), true ) && 'ok' === $x['status'];
			} ) );
			if ( $left <= 1 ) {
				break;
			}
			if ( self::delete( $p['id'] ) ) {
				++$removed;
			}
		}
		// Recovery points: keep the newest few (never fewer than one), however many imports ran.
		$recs = array_values( array_filter( self::all(), static function ( $p ) {
			return 'recovery' === $p['purpose'];
		} ) );
		foreach ( array_slice( $recs, max( 1, min( $keep, 3 ) ) ) as $p ) {
			if ( self::delete( $p['id'] ) ) {
				++$removed;
			}
		}
		// Recovery points: expire after 30 days, only when other recovery material exists.
		foreach ( self::all() as $p ) {
			if ( 'recovery' === $p['purpose'] && time() - $p['created'] > 30 * DAY_IN_SECONDS_COMPAT ) {
				$others = array_filter( self::all(), static function ( $x ) use ( $p ) {
					return $x['id'] !== $p['id'] && in_array( $x['purpose'], array( 'backup', 'recovery' ), true ) && 'ok' === $x['status'] && $x['created'] > $p['created'];
				} );
				if ( $others && self::delete( $p['id'] ) ) {
					++$removed;
				}
			}
		}
		return $removed;
	}

	/**
	 * Latest successful backup.
	 *
	 * @return array|null
	 */
	public static function latest_backup() {
		foreach ( self::all() as $p ) {
			if ( 'backup' === $p['purpose'] && 'ok' === $p['status'] ) {
				return $p;
			}
		}
		return null;
	}
}

if ( ! defined( 'Viusoko\WPM\DAY_IN_SECONDS_COMPAT' ) ) {
	define( 'Viusoko\WPM\DAY_IN_SECONDS_COMPAT', 86400 );
}
