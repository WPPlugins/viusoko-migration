<?php
/**
 * Website components and path mapping.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maps between archive paths ("files/wp-content/plugins/x/y.php") and disk paths,
 * and classifies archive paths into components that can be selected on import.
 */
final class Components {

	const CORE_FILES = array(
		'index.php', 'license.txt', 'readme.html', 'wp-activate.php', 'wp-blog-header.php', 'wp-comments-post.php',
		'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php', 'wp-load.php', 'wp-login.php', 'wp-mail.php',
		'wp-settings.php', 'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php',
	);

	/**
	 * Component keys.
	 *
	 * @return string[]
	 */
	public static function keys() {
		return array( 'core', 'root_other', 'content_other', 'uploads', 'mu_plugins', 'themes', 'plugins' );
	}

	/**
	 * Normalised ABSPATH without trailing slash.
	 *
	 * @return string
	 */
	public static function abspath() {
		return rtrim( wp_normalize_path( ABSPATH ), '/' );
	}

	/**
	 * Normalised content dir without trailing slash.
	 *
	 * @return string
	 */
	public static function content() {
		return rtrim( wp_normalize_path( WP_CONTENT_DIR ), '/' );
	}

	/**
	 * Component of an archive path (files/...).
	 *
	 * @param string $arch Archive path.
	 * @return string
	 */
	public static function of( $arch ) {
		if ( 0 !== strpos( $arch, 'files/' ) ) {
			return 'root_other';
		}
		$rel = substr( $arch, 6 );
		if ( 0 === strpos( $rel, 'wp-content/' ) ) {
			$seg = explode( '/', substr( $rel, 11 ), 2 )[0];
			switch ( $seg ) {
				case 'plugins':
					return 'plugins';
				case 'themes':
					return 'themes';
				case 'uploads':
					return 'uploads';
				case 'mu-plugins':
					return 'mu_plugins';
				default:
					return 'content_other';
			}
		}
		if ( 'wp-content' === $rel ) {
			return 'content_other';
		}
		$first = explode( '/', $rel, 2 );
		if ( 'wp-admin' === $first[0] || 'wp-includes' === $first[0] ) {
			return 'core';
		}
		if ( false === strpos( $rel, '/' ) && in_array( $rel, self::CORE_FILES, true ) ) {
			return 'core';
		}
		return 'root_other';
	}

	/**
	 * Convert an archive path to a disk path (no safety checks beyond mapping).
	 *
	 * @param string $arch Archive path starting with files/.
	 * @return string|null
	 */
	public static function to_disk( $arch ) {
		if ( 0 !== strpos( $arch, 'files/' ) ) {
			return null;
		}
		$rel = substr( $arch, 6 );
		if ( 'wp-content' === $rel ) {
			return self::content();
		}
		if ( 0 === strpos( $rel, 'wp-content/' ) ) {
			return self::content() . '/' . substr( $rel, 11 );
		}
		return self::abspath() . '/' . $rel;
	}

	/**
	 * Convert a disk path to an archive path.
	 *
	 * @param string $disk Disk path.
	 * @return string|null
	 */
	public static function to_arch( $disk ) {
		$disk = rtrim( wp_normalize_path( $disk ), '/' );
		$c    = self::content();
		$a    = self::abspath();
		if ( Util::is_within( $disk, $c ) ) {
			return 'files/wp-content' . substr( $disk, strlen( $c ) );
		}
		if ( Util::is_within( $disk, $a ) ) {
			return 'files' . substr( $disk, strlen( $a ) );
		}
		return null;
	}

	/**
	 * Default excluded directories (relative to ABSPATH, "wp-content/..." style).
	 *
	 * @return string[]
	 */
	public static function default_exclude_dirs() {
		return array(
			'wp-content/cache',
			'wp-content/upgrade',
			'wp-content/upgrade-temp-backup',
			'wp-content/ai1wm-backups',
			'wp-content/backups',
			'wp-content/backup',
			'wp-content/backup-db',
			'wp-content/updraft',
			'wp-content/uploads/cache',
			'wp-content/uploads/wc-logs',
			'wp-content/uploads/backupbuddy_backups',
			'wp-content/uploads/backwpup',
		);
	}

	/**
	 * Default excluded file name patterns.
	 *
	 * @return string[]
	 */
	public static function default_exclude_globs() {
		return array( 'debug.log', 'error_log', '*.log', '*.tmp', '*.swp', '.DS_Store', 'Thumbs.db', '*.wpress', '*.vwm', '*.vwm.json', '*.part' );
	}

	/**
	 * Convert "wp-content/x" style relative path to an archive path.
	 *
	 * @param string $rel Relative path.
	 * @return string
	 */
	public static function rel_to_arch( $rel ) {
		return 'files/' . trim( $rel, '/' );
	}
}
