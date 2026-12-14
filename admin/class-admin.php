<?php
/**
 * Admin screens.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM\Admin;

use Viusoko\WPM\Job;
use Viusoko\WPM\Settings;
use Viusoko\WPM\Storage;
use Viusoko\WPM\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Menu, assets, notices and view rendering. All markup, CSS and JS are scoped
 * to the .vwpm root element and only loaded on this plugin's own screen.
 */
final class Admin {

	const SLUG = 'viusoko-wpm';

	/**
	 * Hook the admin.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
	}

	/**
	 * Available views.
	 *
	 * @return array slug => [label, icon].
	 */
	public static function views() {
		return array(
			'dashboard' => array( __( 'Dashboard', 'viusoko-migration' ), 'dashboard' ),
			'export'    => array( __( 'Export Website', 'viusoko-migration' ), 'export' ),
			'import'    => array( __( 'Import Website', 'viusoko-migration' ), 'import' ),
			'backups'   => array( __( 'Backups', 'viusoko-migration' ), 'database' ),
			'history'   => array( __( 'Migration History', 'viusoko-migration' ), 'history' ),
			'settings'  => array( __( 'Settings', 'viusoko-migration' ), 'settings' ),
		);
	}

	/**
	 * Current view slug.
	 *
	 * @return string
	 */
	public static function current_view() {
		$v = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorised by Security::guard() or the per-job token; read-only display value.
		return isset( self::views()[ $v ] ) ? $v : 'dashboard';
	}

	/**
	 * URL of a view.
	 *
	 * @param string $view View.
	 * @param array  $args Extra query args.
	 * @return string
	 */
	public static function url( $view = 'dashboard', array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'view' => $view ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Menu.
	 *
	 * @return void
	 */
	public static function menu() {
		$icon = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#a7aaad" d="M3 4h3.2L10 12.6 13.8 4H17l-5.4 12h-3.2z"/></svg>' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress menu icons require a base64 data URI.
		add_menu_page( __( 'Viusoko Migration', 'viusoko-migration' ), __( 'Viusoko Migration', 'viusoko-migration' ), 'manage_options', self::SLUG, array( __CLASS__, 'render' ), $icon, 58 );
	}

	/**
	 * Is this our screen?
	 *
	 * @return bool
	 */
	public static function is_our_screen() {
		return isset( $_GET['page'] ) && self::SLUG === sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorised by Security::guard() or the per-job token; read-only display value.
	}

	/**
	 * Body class so the stylesheet can neutralise WP's default page background on our screen only.
	 *
	 * @param string $classes Classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		return self::is_our_screen() ? $classes . ' vwpm-screen' : $classes;
	}

	/**
	 * Assets, only on our screen.
	 *
	 * @param string $hook Hook suffix.
	 * @return void
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::SLUG ) ) {
			// Light-weight job banner JS for other admin pages is not needed; the notice links here.
			return;
		}
		wp_enqueue_style( 'viusoko-wpm-admin', VIUSOKO_WPM_URL . 'assets/css/admin.css', array(), VIUSOKO_WPM_VERSION );
		wp_enqueue_script( 'viusoko-wpm-admin', VIUSOKO_WPM_URL . 'assets/js/admin.js', array(), VIUSOKO_WPM_VERSION, true );
		wp_localize_script( 'viusoko-wpm-admin', 'VWPM', self::js_data() );
	}

	/**
	 * Data and strings for the script.
	 *
	 * @return array
	 */
	private static function js_data() {
		$s = Settings::all();
		return array(
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'viusoko_wpm_ajax' ),
			'view'     => self::current_view(),
			'theme'    => $s['theme'],
			'motion'   => empty( $s['reduce_motion'] ),
			'maxTime'  => (int) $s['max_time'],
			'urls'     => array(
				'history'  => self::url( 'history' ),
				'backups'  => self::url( 'backups' ),
				'export'   => self::url( 'export' ),
				'import'   => self::url( 'import' ),
				'login'    => wp_login_url(),
				'home'     => home_url( '/' ),
			),
			'sizes'    => \Viusoko\WPM\System_Info::sizes(),
			'i18n'     => self::strings(),
		);
	}

	/**
	 * Translatable strings used by JavaScript.
	 *
	 * @return array
	 */
	private static function strings() {
		return array(
			'stage' => array(
				'prepare'      => __( 'Preparing website', 'viusoko-migration' ),
				'requirements' => __( 'Checking system requirements', 'viusoko-migration' ),
				'scan'         => __( 'Scanning website files', 'viusoko-migration' ),
				'database'     => __( 'Exporting database', 'viusoko-migration' ),
				'files'        => __( 'Compressing website files', 'viusoko-migration' ),
				'package'      => __( 'Creating migration package', 'viusoko-migration' ),
				'verify'       => __( 'Verifying package integrity', 'viusoko-migration' ),
				'complete'     => __( 'Completing migration', 'viusoko-migration' ),
			),
			'stageImport' => array(
				'validate'     => __( 'Validating package', 'viusoko-migration' ),
				'prepare'      => __( 'Preparing destination', 'viusoko-migration' ),
				'recovery'     => __( 'Creating recovery backup', 'viusoko-migration' ),
				'extract'      => __( 'Extracting files', 'viusoko-migration' ),
				'database'     => __( 'Importing database', 'viusoko-migration' ),
				'urls'         => __( 'Updating website URLs', 'viusoko-migration' ),
				'config'       => __( 'Rebuilding WordPress configuration', 'viusoko-migration' ),
				'apply'        => __( 'Applying changes to your website', 'viusoko-migration' ),
				'cleanup'      => __( 'Cleaning temporary files', 'viusoko-migration' ),
				'checks'       => __( 'Running migration checks', 'viusoko-migration' ),
				'complete'     => __( 'Completing migration', 'viusoko-migration' ),
			),
			'op' => array(
				'export'  => __( 'Exporting your website', 'viusoko-migration' ),
				'backup'  => __( 'Creating a backup', 'viusoko-migration' ),
				'import'  => __( 'Importing a website', 'viusoko-migration' ),
				'restore' => __( 'Restoring a backup', 'viusoko-migration' ),
			),
			'status' => array(
				'pending'    => __( 'Pending', 'viusoko-migration' ),
				'preparing'  => __( 'Preparing', 'viusoko-migration' ),
				'processing' => __( 'Processing', 'viusoko-migration' ),
				'completed'  => __( 'Completed', 'viusoko-migration' ),
				'failed'     => __( 'Failed', 'viusoko-migration' ),
				'cancelled'  => __( 'Cancelled', 'viusoko-migration' ),
			),
			'files'        => __( 'Files', 'viusoko-migration' ),
			'data'         => __( 'Data processed', 'viusoko-migration' ),
			'speed'        => __( 'Speed', 'viusoko-migration' ),
			'timeLeft'     => __( 'Time left in this stage', 'viusoko-migration' ),
			'elapsed'      => __( 'Time elapsed', 'viusoko-migration' ),
			'tables'       => __( 'Tables', 'viusoko-migration' ),
			'calculating'  => __( 'Calculating…', 'viusoko-migration' ),
			'minutes'      => __( 'min', 'viusoko-migration' ),
			'seconds'      => __( 'sec', 'viusoko-migration' ),
			'hours'        => __( 'h', 'viusoko-migration' ),
			'cancel'       => __( 'Cancel', 'viusoko-migration' ),
			'cancelling'   => __( 'Cancelling…', 'viusoko-migration' ),
			'cancelLocked' => __( 'Cancel is disabled while your website is being switched over.', 'viusoko-migration' ),
			'background'   => __( 'Hide', 'viusoko-migration' ),
			'backgroundNote' => __( 'Hiding this screen does not stop the work. Come back any time.', 'viusoko-migration' ),
			'critical'     => __( 'Critical step: please do not close this page or restart the server.', 'viusoko-migration' ),
			'working'      => __( 'Working…', 'viusoko-migration' ),
			'stages'       => __( 'Progress', 'viusoko-migration' ),
			'warnings'     => /* translators: %s: number of notices */ __( 'Notices were recorded during this job: %s. Open the log for details.', 'viusoko-migration' ),
			'okTitle'      => __( 'All done!', 'viusoko-migration' ),
			'failTitle'    => __( 'Something went wrong', 'viusoko-migration' ),
			'cancelTitle'  => __( 'Cancelled', 'viusoko-migration' ),
			'retry'        => __( 'Retry from checkpoint', 'viusoko-migration' ),
			'discard'      => __( 'Discard and clean up', 'viusoko-migration' ),
			'downloadPkg'  => __( 'Download package', 'viusoko-migration' ),
			'downloadLog'  => __( 'Download log', 'viusoko-migration' ),
			'viewHistory'  => __( 'View history', 'viusoko-migration' ),
			'close'        => __( 'Close', 'viusoko-migration' ),
			'openSite'     => __( 'Open the website', 'viusoko-migration' ),
			'loginNew'     => __( 'Log in to the imported website', 'viusoko-migration' ),
			'reloginNote'  => __( 'The imported website replaced your users, so you may need to log in again with the username and password from the source website.', 'viusoko-migration' ),
			'recoveryNote' => __( 'A recovery backup of your previous website was saved in Backups. You can restore it at any time.', 'viusoko-migration' ),
			'failDone'     => __( 'Completed before the problem', 'viusoko-migration' ),
			'failNotDone'  => __( 'Not completed', 'viusoko-migration' ),
			'failSafe'     => __( 'Your live website was not changed.', 'viusoko-migration' ),
			'failUnsafe'   => __( 'The failure happened while your website was being switched. Restore the recovery backup from the Backups page if anything looks wrong.', 'viusoko-migration' ),
			'connLost'     => __( 'Connection to the server was interrupted. The job keeps running on the server; reconnecting…', 'viusoko-migration' ),
			'confirm'      => __( 'Confirm', 'viusoko-migration' ),
			'yes'          => __( 'Yes, continue', 'viusoko-migration' ),
			'no'           => __( 'Keep it', 'viusoko-migration' ),
			'typeToConfirm' => /* translators: %s: the word the person must type */ __( 'Type %s to confirm', 'viusoko-migration' ),
			'error'        => __( 'Something went wrong. Please try again.', 'viusoko-migration' ),
			'copied'       => __( 'Copied', 'viusoko-migration' ),
			'uploading'    => __( 'Uploading', 'viusoko-migration' ),
			'uploadDone'   => __( 'Upload complete', 'viusoko-migration' ),
			'checking'     => __( 'Checking…', 'viusoko-migration' ),
			'selectFile'   => __( 'Choose a .vwm package file first.', 'viusoko-migration' ),
			'wrongFile'    => __( 'Only Viusoko migration packages (.vwm) are accepted.', 'viusoko-migration' ),
			'noItems'      => __( 'Nothing selected.', 'viusoko-migration' ),
			'delPkg'       => __( 'Delete this package?', 'viusoko-migration' ),
			'delPkgBody'   => __( 'The file is removed permanently from this server.', 'viusoko-migration' ),
			'delete'       => __( 'Delete', 'viusoko-migration' ),
			'restoreTitle' => __( 'Restore this backup?', 'viusoko-migration' ),
			'restoreBody'  => __( 'Your current website will be replaced with this backup. A recovery checkpoint of the current state is created first, so you can undo this.', 'viusoko-migration' ),
			'restore'      => __( 'Restore', 'viusoko-migration' ),
			'importTitle'  => __( 'Replace your website?', 'viusoko-migration' ),
			'importBody'   => __( 'The selected parts of this website will be overwritten with the package contents. A full recovery backup is created first.', 'viusoko-migration' ),
			'replaceWord'  => 'REPLACE',
			'saved'        => __( 'Settings saved.', 'viusoko-migration' ),
			'busy'         => __( 'A migration is already running.', 'viusoko-migration' ),
			'viewProgress' => __( 'View progress', 'viusoko-migration' ),
			'pass'         => __( 'OK', 'viusoko-migration' ),
			'warn'         => __( 'Notice', 'viusoko-migration' ),
			'fail'         => __( 'Problem', 'viusoko-migration' ),
			'info'         => __( 'Info', 'viusoko-migration' ),
			'saving'       => __( 'Saving…', 'viusoko-migration' ),
			'deleting'     => __( 'Deleting…', 'viusoko-migration' ),
			'deletedOk'    => __( 'Deleted successfully.', 'viusoko-migration' ),
			'startedJob'   => __( 'Started', 'viusoko-migration' ),
			'folders'      => __( 'Folders', 'viusoko-migration' ),
			'dbTables'     => __( 'Database tables', 'viusoko-migration' ),
			'sizeFiles'    => __( 'Files', 'viusoko-migration' ),
			'sizeUploads'  => __( 'Media', 'viusoko-migration' ),
			'sizeDb'       => __( 'Database', 'viusoko-migration' ),
		);
	}

	/**
	 * Site-wide notice when a job runs, plus a one-time result notice.
	 *
	 * @return void
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Our own pages show status themselves.
		if ( self::is_our_screen() ) {
			delete_option( 'viusoko_wpm_notice' );
			return;
		}
		// Elsewhere, only on the main Dashboard and Plugins screens.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) ) {
			return;
		}
		$job = Job::find_active();
		if ( $job ) {
			echo '<div class="notice notice-info"><p><strong>' . esc_html__( 'Viusoko Migration:', 'viusoko-migration' ) . '</strong> ' . esc_html__( 'a migration is running.', 'viusoko-migration' ) . ' <a href="' . esc_url( self::url( 'dashboard' ) ) . '">' . esc_html__( 'View progress', 'viusoko-migration' ) . '</a></p></div>';
		}
		$n = get_option( 'viusoko_wpm_notice' );
		if ( is_array( $n ) && ! $job ) {
			delete_option( 'viusoko_wpm_notice' );
			$ok = 'completed' === ( $n['status'] ?? '' );
			echo '<div class="notice ' . ( $ok ? 'notice-success' : 'notice-warning' ) . ' is-dismissible"><p><strong>' . esc_html__( 'Viusoko Migration:', 'viusoko-migration' ) . '</strong> ' . esc_html( ucfirst( (string) $n['type'] ) . ' ' . (string) $n['status'] ) . '. <a href="' . esc_url( self::url( 'history' ) ) . '">' . esc_html__( 'View history', 'viusoko-migration' ) . '</a></p></div>';
		}
	}

	/**
	 * Settings API registration.
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting(
			'viusoko_wpm_group',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( Settings::class, 'sanitize' ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'viusoko-migration' ) );
		}
		$view = self::current_view();
		include VIUSOKO_WPM_DIR . 'admin/views/layout.php';
	}

	/* ------------------------------------------------------------ view helpers */

	/**
	 * Inline icon.
	 *
	 * @param string $name  Icon.
	 * @param string $class Extra class.
	 * @return string
	 */
	public static function icon( $name, $class = '' ) {
		return '<svg class="vwpm-i ' . esc_attr( $class ) . '" aria-hidden="true" focusable="false"><use href="#vi-' . esc_attr( $name ) . '"></use></svg>';
	}

	/**
	 * Format a timestamp with the user's chosen date/time format.
	 *
	 * @param int $ts Timestamp.
	 * @return string
	 */
	public static function date( $ts ) {
		if ( ! $ts ) {
			return '—';
		}
		$d = Settings::get( 'date_format', 'site' );
		$t = Settings::get( 'time_format', 'site' );
		$d = 'site' === $d ? get_option( 'date_format' ) : $d;
		$t = 'site' === $t ? get_option( 'time_format' ) : $t;
		return wp_date( $d . ' ' . $t, (int) $ts );
	}

	/**
	 * Human duration.
	 *
	 * @param int $s Seconds.
	 * @return string
	 */
	public static function duration( $s ) {
		$s = (int) $s;
		if ( $s < 60 ) {
			return $s . 's';
		}
		if ( $s < 3600 ) {
			return floor( $s / 60 ) . 'm ' . ( $s % 60 ) . 's';
		}
		return floor( $s / 3600 ) . 'h ' . floor( ( $s % 3600 ) / 60 ) . 'm';
	}

	/**
	 * Status chip.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function chip( $status ) {
		$labels = array(
			'pending'    => __( 'Pending', 'viusoko-migration' ),
			'preparing'  => __( 'Preparing', 'viusoko-migration' ),
			'processing' => __( 'Processing', 'viusoko-migration' ),
			'completed'  => __( 'Completed', 'viusoko-migration' ),
			'failed'     => __( 'Failed', 'viusoko-migration' ),
			'cancelled'  => __( 'Cancelled', 'viusoko-migration' ),
			'ok'         => __( 'Verified', 'viusoko-migration' ),
			'unverified' => __( 'Not verified yet', 'viusoko-migration' ),
		);
		return '<span class="vwpm-chip vwpm-chip--' . esc_attr( $status ) . '">' . esc_html( $labels[ $status ] ?? ucfirst( $status ) ) . '</span>';
	}

	/**
	 * Operation label.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function op_label( $type ) {
		$l = array(
			'export'  => __( 'Export', 'viusoko-migration' ),
			'backup'  => __( 'Backup', 'viusoko-migration' ),
			'import'  => __( 'Import', 'viusoko-migration' ),
			'restore' => __( 'Restore', 'viusoko-migration' ),
		);
		return $l[ $type ] ?? ucfirst( (string) $type );
	}

	/**
	 * Authenticated download link for a package.
	 *
	 * @param string $id Package id.
	 * @return string
	 */
	public static function package_url( $id ) {
		return add_query_arg(
			array(
				'action'   => 'viusoko_wpm_download',
				'id'       => $id,
				'_wpnonce' => wp_create_nonce( 'viusoko_wpm_dl_' . $id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Authenticated download link for a job log.
	 *
	 * @param string $job Job id.
	 * @return string
	 */
	public static function log_url( $job ) {
		return add_query_arg(
			array(
				'action'   => 'viusoko_wpm_log',
				'job'      => $job,
				'_wpnonce' => wp_create_nonce( 'viusoko_wpm_log_' . $job ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Tooltip markup.
	 *
	 * @param string $text Tooltip text.
	 * @return string
	 */
	public static function tip( $text ) {
		return '<span class="vwpm-tip" tabindex="0" data-tip="' . esc_attr( $text ) . '" aria-label="' . esc_attr( $text ) . '">' . self::icon( 'info' ) . '</span>';
	}

	/**
	 * HTML tags and attributes allowed in the plugin's own icon, chip and tooltip markup.
	 *
	 * @return array
	 */
	public static function allowed_html() {
		return array(
			'svg'  => array(
				'class'       => true,
				'aria-hidden' => true,
				'focusable'   => true,
			),
			'use'  => array( 'href' => true ),
			'span' => array(
				'class'      => true,
				'tabindex'   => true,
				'data-tip'   => true,
				'aria-label' => true,
			),
		);
	}

	/**
	 * Print markup built by this class, filtered to the allowed tags.
	 *
	 * @param string $html Markup from icon(), chip(), tip() or a fixed span.
	 * @return void
	 */
	public static function html( $html ) {
		echo wp_kses( (string) $html, self::allowed_html() );
	}
}
