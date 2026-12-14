<?php
/**
 * Job runner.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Executes a job for a bounded time ("tick"). Safe to call from several drivers
 * (the browser or WP-Cron) because a file lock admits one at a time.
 */
final class Runner {

	/**
	 * Per-type phase list.
	 *
	 * @param string $type Job type.
	 * @param array  $o    Options.
	 * @return array
	 */
	public static function phases_for( $type, array $o ) {
		if ( in_array( $type, array( 'import', 'restore' ), true ) ) {
			return Import_Pipeline::phases( $o );
		}
		return Export_Pipeline::phases( $o );
	}

	/**
	 * Run one tick.
	 *
	 * @param string $id       Job id.
	 * @param float  $budget   Seconds of work.
	 * @param bool   $client   Request originates from a browser poll.
	 * @return array Snapshot plus flags.
	 */
	public static function tick( $id, $budget = 6.0, $client = true ) {
		$job = Job::load( $id );
		if ( ! $job ) {
			return array( 'error' => 'not_found' );
		}
		if ( ! in_array( $job->s['status'], Job::ACTIVE, true ) ) {
			return $job->snapshot() + array( 'finished' => true );
		}
		$lh = fopen( $job->dir . '/.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( ! $lh || ! flock( $lh, LOCK_EX | LOCK_NB ) ) {
			$fresh = Job::load( $id );
			return ( $fresh ? $fresh->snapshot() : array() ) + array( 'busy' => true );
		}
		$job = Job::load( $id ); // Reload under the lock.
		ignore_user_abort( true );
		$max_exec = (int) ini_get( 'max_execution_time' );
		if ( $max_exec > 0 ) {
			$budget = min( $budget, max( 3, 0.6 * $max_exec ) );
		}
		@set_time_limit( (int) ( $budget + 45 ) ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long migration steps need extra run time.
		$t0       = microtime( true );
		$deadline = $t0 + $budget;
		if ( $client ) {
			$job->s['last_client'] = time();
		}
		try {
			if ( 'pending' === $job->s['status'] ) {
				$job->s['status']  = 'processing';
				$job->s['started'] = time();
				History::upsert( $job->s );
			}
			self::loop( $job, $deadline );
		} catch ( Package_Exception $e ) {
			$job->fail( $e->getMessage(), $e->hint );
		} catch ( \Throwable $e ) {
			$job->fail( 'An unexpected error occurred: ' . $e->getMessage(), 'Open the job log for details. You can retry, and the job resumes from its last checkpoint.', 'exception' );
			$job->log( basename( $e->getFile() ) . ':' . $e->getLine(), 'error' );
		}
		$job->s['active_f']       = ( $job->s['active_f'] ?? 0 ) + ( microtime( true ) - $t0 );
		$job->s['active_seconds'] = (int) round( $job->s['active_f'] );
		$job->save( true );
		if ( in_array( $job->s['status'], array( 'completed', 'failed', 'cancelled' ), true ) ) {
			self::finish( $job );
		}
		$active = in_array( $job->s['status'], Job::ACTIVE, true );
		flock( $lh, LOCK_UN );
		fclose( $lh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		// Keep going without a browser: hand over to WP-Cron.
		if ( $active && ( time() - (int) $job->s['last_client'] ) > 8 && ! wp_next_scheduled( 'viusoko_wpm_resume', array( $job->s['id'] ) ) ) {
			wp_schedule_single_event( time() + 5, 'viusoko_wpm_resume', array( $job->s['id'] ) );
		}
		return $job->snapshot() + array( 'finished' => ! $active );
	}

	/**
	 * Phase loop.
	 *
	 * @param Job   $job      Job.
	 * @param float $deadline Deadline.
	 * @return void
	 */
	private static function loop( Job $job, $deadline ) {
		$pipe = in_array( $job->s['type'], array( 'import', 'restore' ), true ) ? new Import_Pipeline( $job ) : new Export_Pipeline( $job );
		while ( 'processing' === $job->s['status'] ) {
			if ( $job->cancel_requested() ) {
				if ( $job->s['critical'] ) {
					$job->log( 'Cancellation ignored: the job is in a critical stage.', 'warn' );
					wp_delete_file( $job->dir . '/cancel.flag' );
				} else {
					self::cancel( $job, $pipe );
					return;
				}
			}
			$key = $job->s['phase'];
			if ( '' === $key ) {
				$job->s['status']   = 'completed';
				$job->s['finished'] = time();
				$job->s['frac']     = 1.0;
				return;
			}
			$i = $job->phase_index( $key );
			if ( 'pending' === $job->s['phases'][ $i ]['status'] ) {
				$job->begin_phase( $key );
			}
			$r = $pipe->run_phase( $key, $deadline );
			if ( 'more' === $r ) {
				$job->save( true );
				return;
			}
			$next = $job->end_phase( 'skip' === $r );
			if ( null === $next ) {
				$job->s['status']   = 'completed';
				$job->s['finished'] = time();
				$job->log( 'Job completed.' );
				return;
			}
			if ( microtime( true ) >= $deadline ) {
				return;
			}
		}
	}

	/**
	 * Cancel and clean up.
	 *
	 * @param Job    $job  Job.
	 * @param object $pipe Pipeline.
	 * @return void
	 */
	private static function cancel( Job $job, $pipe ) {
		$job->log( 'Cancelled by user. Cleaning up.' );
		if ( method_exists( $pipe, 'cleanup_after_cancel' ) ) {
			try {
				$pipe->cleanup_after_cancel();
			} catch ( \Throwable $e ) {
				$job->log( 'Cleanup warning: ' . $e->getMessage(), 'warn' );
			}
		}
		$part = $job->s['phase_state']['export']['pkg']['part'] ?? '';
		if ( $part && is_file( $part ) ) {
			wp_delete_file( $part );
		}
		Util::rrmdir( $job->s['work_dir'] );
		$job->s['status']   = 'cancelled';
		$job->s['finished'] = time();
	}

	/**
	 * Abandon a failed (or paused) job: drop its temporary tables and files.
	 *
	 * @param Job $job Job.
	 * @return bool
	 */
	public static function discard( Job $job ) {
		if ( $job->s['critical'] && in_array( $job->s['status'], Job::ACTIVE, true ) ) {
			return false;
		}
		$pipe = in_array( $job->s['type'], array( 'import', 'restore' ), true ) ? new Import_Pipeline( $job ) : new Export_Pipeline( $job );
		self::cancel( $job, $pipe );
		$job->save( true );
		self::finish( $job );
		return true;
	}

	/**
	 * Post-completion housekeeping.
	 *
	 * @param Job $job Job.
	 * @return void
	 */
	private static function finish( Job $job ) {
		if ( ! empty( $job->s['done_hooks'] ) ) {
			return;
		}
		$job->s['done_hooks'] = true;
		$job->save( true );
		History::upsert( $job->s );
		$logs = Storage::logs_dir();
		if ( is_dir( $logs ) ) {
			@copy( $job->dir . '/job.log', $logs . '/' . $job->s['id'] . '.log' );
		}
		if ( 'completed' === $job->s['status'] ) {
			Backup_Manager::enforce_retention();
			if ( Settings::get( 'auto_cleanup', 1 ) ) {
				Util::rrmdir( $job->s['work_dir'] );
			}
		}
		$q   = get_option( 'viusoko_wpm_notify_queue', array() );
		$q   = is_array( $q ) ? $q : array();
		$q[] = $job->s['id'];
		update_option( 'viusoko_wpm_notify_queue', array_slice( $q, -10 ), false );
		update_option( 'viusoko_wpm_last_job', array( 'id' => $job->s['id'], 'status' => $job->s['status'], 'type' => $job->s['type'], 'time' => time() ), false );
	}

	/**
	 * Authorise a request to the job endpoint. Validates client credentials.
	 *
	 * @param string $id     Job id.
	 * @param string $token  Browser token.
	 * @return Job|null
	 */
	public static function authorise( $id, $token ) {
		if ( ! Storage::valid_job_id( $id ) ) {
			return null;
		}
		$job = Job::load( $id );
		if ( ! $job ) {
			return null;
		}
		if ( $token && $job->token_ok( (string) $token ) ) {
			return $job;
		}
		return null;
	}
}
