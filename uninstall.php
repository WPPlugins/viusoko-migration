<?php
/**
 * Uninstall handler.
 *
 * By default NOTHING is deleted, so a reinstall never loses backups or history.
 * Data is removed only when the administrator ticked "Delete all data when the
 * plugin is deleted" in Settings → Privacy.
 *
 * @package Viusoko\WPM
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$viusoko_wpm_settings = get_option( 'viusoko_wpm_settings', array() );
if ( empty( $viusoko_wpm_settings['delete_on_uninstall'] ) ) {
	wp_clear_scheduled_hook( 'viusoko_wpm_daily' );
	wp_clear_scheduled_hook( 'viusoko_wpm_resume' );
	return;
}

global $wpdb;
$viusoko_wpm_key = get_option( 'viusoko_wpm_storage_key' );
if ( is_string( $viusoko_wpm_key ) && preg_match( '/^[a-f0-9]{12}$/', $viusoko_wpm_key ) ) {
	$viusoko_wpm_root = rtrim( wp_normalize_path( WP_CONTENT_DIR ), '/' ) . '/viusoko-wpm-' . $viusoko_wpm_key;
	$viusoko_wpm_rm   = static function ( $dir ) use ( &$viusoko_wpm_rm ) {
		if ( is_link( $dir ) || is_file( $dir ) ) {
			wp_delete_file( $dir );
			return;
		}
		foreach ( (array) scandir( $dir ) as $viusoko_wpm_file ) {
			if ( '.' !== $viusoko_wpm_file && '..' !== $viusoko_wpm_file ) {
				$viusoko_wpm_rm( $dir . '/' . $viusoko_wpm_file );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Direct filesystem access is needed on the migration working folders.
	};
	if ( is_dir( $viusoko_wpm_root ) ) {
		$viusoko_wpm_rm( $viusoko_wpm_root );
	}
}
$viusoko_wpm_custom = isset( $viusoko_wpm_settings['backup_location'] ) ? (string) $viusoko_wpm_settings['backup_location'] : '';
if ( '' !== $viusoko_wpm_custom && is_dir( $viusoko_wpm_custom ) ) {
	foreach ( (array) glob( rtrim( $viusoko_wpm_custom, '/' ) . '/*.vwm*' ) as $viusoko_wpm_file ) {
		wp_delete_file( $viusoko_wpm_file );
	}
}
$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'viusoko_wpm_history`' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'viusoko\\_wpm\\_%' OR option_name LIKE '\\_transient\\_viusoko\\_wpm\\_%' OR option_name LIKE '\\_transient\\_timeout\\_viusoko\\_wpm\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'viusoko\\_wpm\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
wp_clear_scheduled_hook( 'viusoko_wpm_daily' );
wp_clear_scheduled_hook( 'viusoko_wpm_resume' );
