<?php
/**
 * Security helpers.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Capability checks, nonces and rate limiting for every request the plugin serves.
 */
final class Security {

	const CAP   = 'manage_options';
	const NONCE = 'viusoko_wpm_ajax';

	/**
	 * Guard an authenticated AJAX handler. Dies with JSON on failure.
	 *
	 * @param string $bucket  Rate-limit bucket.
	 * @param int    $per_min Allowed calls per minute per user.
	 * @return void
	 */
	public static function guard( $bucket, $per_min = 120 ) {
		if ( ! is_user_logged_in() || ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'viusoko-migration' ), 'code' => 'forbidden' ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE, '_wpnonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Please reload the page and try again.', 'viusoko-migration' ), 'code' => 'bad_nonce' ), 403 );
		}
		if ( ! self::rate_ok( $bucket . ':u' . get_current_user_id(), $per_min ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests. Please wait a moment.', 'viusoko-migration' ), 'code' => 'rate_limited' ), 429 );
		}
	}

	/**
	 * Fixed-window rate limiter (per minute) backed by transients.
	 *
	 * @param string $key     Identifier.
	 * @param int    $per_min Limit.
	 * @return bool
	 */
	public static function rate_ok( $key, $per_min ) {
		$k = 'viusoko_wpm_rl_' . md5( $key . '|' . floor( time() / 60 ) );
		$n = (int) get_transient( $k );
		if ( $n >= $per_min ) {
			return false;
		}
		set_transient( $k, $n + 1, 90 );
		return true;
	}

	/**
	 * Client IP for rate limiting only (never trusted for authorisation).
	 *
	 * @return string
	 */
	public static function ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
	}

	/**
	 * Sanitise a package id from a request.
	 *
	 * @param mixed $v Raw.
	 * @return string
	 */
	public static function package_id( $v ) {
		$v = is_string( $v ) ? strtolower( preg_replace( '/[^a-z0-9._-]/i', '', $v ) ) : '';
		return Storage::valid_package_id( $v ) ? $v : '';
	}
}
