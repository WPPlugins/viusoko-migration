<?php
/**
 * Engine bootstrap: constants and autoloader.
 *
 * Defines the plugin constants and registers the class autoloader.
 *
 * @package Viusoko\WPM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'VIUSOKO_WPM_VERSION' ) ) {
	define( 'VIUSOKO_WPM_VERSION', '1.0.3' );
}
if ( ! defined( 'VIUSOKO_WPM_DB_VERSION' ) ) {
	define( 'VIUSOKO_WPM_DB_VERSION', '1.0.0' );
}
if ( ! defined( 'VIUSOKO_WPM_SLUG' ) ) {
	define( 'VIUSOKO_WPM_SLUG', 'viusoko-migration' );
}
/** Package container format version understood by this plugin. */
if ( ! defined( 'VIUSOKO_WPM_PACKAGE_VERSION' ) ) {
	define( 'VIUSOKO_WPM_PACKAGE_VERSION', 1 );
}

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'Viusoko\\WPM\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$rel = substr( $class, strlen( $prefix ) );
		$dir = 'includes/';
		if ( 0 === strpos( $rel, 'Admin\\' ) ) {
			$rel = substr( $rel, 6 );
			$dir = 'admin/';
		}
		$file = VIUSOKO_WPM_DIR . $dir . 'class-' . strtolower( str_replace( '_', '-', $rel ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);
