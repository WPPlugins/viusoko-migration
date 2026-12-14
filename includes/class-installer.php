<?php
/**
 * Activation, deactivation and upgrades.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lifecycle handling. Nothing here ever deletes user data; settings, history
 * and backups survive deactivation and plugin updates.
 */
final class Installer {

	const DB_OPTION = 'viusoko_wpm_db_version';

	/**
	 * Activation.
	 *
	 * @param bool $network Network-wide activation.
	 * @return void
	 */
	public static function activate( $network = false ) {
		global $wp_version;
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			deactivate_plugins( VIUSOKO_WPM_BASENAME );
			wp_die(
				esc_html( sprintf( /* translators: %s: PHP version */ __( 'Viusoko Migration requires PHP 8.1 or newer. Your server runs PHP %s.', 'viusoko-migration' ), PHP_VERSION ) ),
				esc_html__( 'Plugin activation failed', 'viusoko-migration' ),
				array( 'back_link' => true )
			);
		}
		if ( version_compare( $wp_version, '6.2', '<' ) ) {
			deactivate_plugins( VIUSOKO_WPM_BASENAME );
			wp_die( esc_html__( 'Viusoko Migration requires WordPress 6.2 or newer.', 'viusoko-migration' ), '', array( 'back_link' => true ) );
		}
		self::install();
		if ( ! wp_next_scheduled( 'viusoko_wpm_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'viusoko_wpm_daily' );
		}
		set_transient( 'viusoko_wpm_activated', 1, 60 );
	}

	/**
	 * Create tables, folders and defaults. Safe to run repeatedly.
	 *
	 * @return void
	 */
	public static function install() {
		History::install();
		add_option( Settings::OPTION, Settings::defaults(), '', false );
		Storage::ensure();
		update_option( self::DB_OPTION, VIUSOKO_WPM_DB_VERSION, false );
		update_option( 'viusoko_wpm_version', VIUSOKO_WPM_VERSION, false );
	}

	/**
	 * Deactivation: stop background events, keep all data.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'viusoko_wpm_daily' );
		wp_clear_scheduled_hook( 'viusoko_wpm_resume' );
	}

	/**
	 * Upgrade routine, run on every load when the stored version is older.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_OPTION ) !== VIUSOKO_WPM_DB_VERSION || get_option( 'viusoko_wpm_version' ) !== VIUSOKO_WPM_VERSION ) {
			self::install();
			do_action( 'viusoko_wpm_upgraded', VIUSOKO_WPM_VERSION );
		}
	}
}
