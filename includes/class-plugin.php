<?php
/**
 * Plugin bootstrap.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires everything to WordPress hooks.
 */
final class Plugin {

	/** @var Plugin|null */
	private static $instance = null;

	/**
	 * Singleton.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook everything up.
	 *
	 * @return void
	 */
	public function boot() {
		add_action( 'plugins_loaded', array( $this, 'load' ), 5 );
	}

	/**
	 * Load on plugins_loaded.
	 *
	 * @return void
	 */
	public function load() {
		$this->load_language();
		Installer::maybe_upgrade();
		Ajax::register();
		add_action( 'init', array( $this, 'on_init' ), 20 );
		add_action( 'viusoko_wpm_resume', array( $this, 'cron_resume' ) );
		add_action( 'viusoko_wpm_daily', array( $this, 'daily' ) );
		if ( is_admin() ) {
			Admin\Admin::init();
		}
	}

	/**
	 * Load the bundled translation for this plugin only.
	 *
	 * The language can be chosen in Settings, so the translation file is loaded
	 * directly instead of following the site language alone.
	 *
	 * @return void
	 */
	private function load_language() {
		$locale = (string) Settings::get( 'language', 'site' );
		if ( 'site' === $locale || ! preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?$/', $locale ) ) {
			$locale = determine_locale();
		}
		$file = VIUSOKO_WPM_DIR . 'languages/viusoko-migration-' . $locale . '.mo';
		if ( is_readable( $file ) ) {
			load_textdomain( 'viusoko-migration', $file, $locale );
		}
	}

	/**
	 * Post-import tasks and queued notifications.
	 *
	 * @return void
	 */
	public function on_init() {
		if ( get_option( 'viusoko_wpm_post_import' ) ) {
			delete_option( 'viusoko_wpm_post_import' );
			flush_rewrite_rules( true );
			wp_cache_flush();
			delete_transient( System_Info::SIZE_TRANSIENT );
			if ( ! wp_next_scheduled( 'viusoko_wpm_daily' ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'viusoko_wpm_daily' );
			}
		}
		$q = get_option( 'viusoko_wpm_notify_queue' );
		if ( is_array( $q ) && $q ) {
			delete_option( 'viusoko_wpm_notify_queue' );
			foreach ( $q as $job_id ) {
				$this->notify( (string) $job_id );
			}
		}
	}

	/**
	 * Send an e-mail summary and leave a dashboard notice.
	 *
	 * @param string $job_id Job id.
	 * @return void
	 */
	private function notify( $job_id ) {
		$job = Job::load( $job_id );
		if ( ! $job ) {
			return;
		}
		$s     = $job->s;
		$label = ucfirst( $s['type'] );
		if ( Settings::get( 'notify_dashboard', 1 ) ) {
			update_option( 'viusoko_wpm_notice', array( 'status' => $s['status'], 'type' => $s['type'], 'time' => time(), 'job' => $job_id ), false );
		}
		if ( Settings::get( 'notify_email', 1 ) ) {
			$to = Settings::get( 'notify_address', '' ) ?: get_option( 'admin_email' );
			/* translators: 1: operation 2: status */
			$subject = sprintf( __( '[%1$s] %2$s %3$s', 'viusoko-migration' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $label, $s['status'] );
			$body    = sprintf( "%s: %s\n%s: %s\n", __( 'Operation', 'viusoko-migration' ), $label, __( 'Status', 'viusoko-migration' ), $s['status'] );
			if ( ! empty( $s['error']['message'] ) ) {
				$body .= __( 'Problem', 'viusoko-migration' ) . ': ' . Util::mask( $s['error']['message'] ) . "\n";
			}
			$body .= "\n" . admin_url( 'admin.php?page=viusoko-wpm&view=history' ) . "\n";
			wp_mail( $to, $subject, $body );
		}
	}

	/**
	 * WP-Cron safety net: continue a job if nothing else is driving it.
	 *
	 * @param string $job_id Job id.
	 * @return void
	 */
	public function cron_resume( $job_id ) {
		$job = Job::load( (string) $job_id );
		if ( ! $job || ! in_array( $job->s['status'], Job::ACTIVE, true ) ) {
			return;
		}
		if ( time() - (int) $job->s['updated'] > 30 ) {
			Runner::tick( $job->s['id'], (float) Settings::get( 'max_time', 15 ), false );
		}
		$job = Job::load( (string) $job_id );
		if ( $job && in_array( $job->s['status'], Job::ACTIVE, true ) ) {
			wp_schedule_single_event( time() + 60, 'viusoko_wpm_resume', array( $job->s['id'] ) );
		}
	}

	/**
	 * Daily housekeeping.
	 *
	 * @return void
	 */
	public function daily() {
		if ( Settings::get( 'auto_cleanup', 1 ) ) {
			Storage::cleanup_temp( false );
		}
		Backup_Manager::enforce_retention();
	}
}
