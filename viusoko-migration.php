<?php
/**
 * Plugin Name:       Viusoko Migration
 * Description:       Free, unlimited migration and backup. Export your whole website, import it on another host or domain, create and restore backups, with real-time progress.
 * Version:           1.0.3
 * Requires at least: 6.2
 * Requires PHP:      8.1
 * Author:            Viusoko
 * Author URI:        https://viusoko.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       viusoko-migration
 * Domain Path:       /languages
 *
 * @package Viusoko\WPM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The earlier "Viusoko WordPress Migration" plugin uses the same code names. Never run both at once.
if ( defined( 'VIUSOKO_WPM_VERSION' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Viusoko Migration cannot start because another copy of the Viusoko migration plugin is already active. Deactivate the older copy first.', 'viusoko-migration' ) . '</p></div>';
		}
	);
	return;
}

define( 'VIUSOKO_WPM_FILE', __FILE__ );
define( 'VIUSOKO_WPM_DIR', plugin_dir_path( __FILE__ ) );
define( 'VIUSOKO_WPM_URL', plugin_dir_url( __FILE__ ) );
define( 'VIUSOKO_WPM_BASENAME', plugin_basename( __FILE__ ) );

require_once VIUSOKO_WPM_DIR . 'includes/bootstrap.php';

register_activation_hook( __FILE__, array( 'Viusoko\\WPM\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Viusoko\\WPM\\Installer', 'deactivate' ) );

\Viusoko\WPM\Plugin::instance()->boot();
