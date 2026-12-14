<?php
/**
 * Resumable job state.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A job is a persisted, resumable unit of work (export, import, backup, restore).
 * State lives in a JSON file inside a randomly named directory so it survives
 * request timeouts, restarts and even the replacement of the WordPress database.
 */
final class Job {

	const ACTIVE = array( 'pending', 'preparing', 'processing' );

	/** @var array State. */
	public $s = array();

	/** @var string Job directory. */
	public $dir = '';

	/** @var float Last save time. */
	private $last_save = 0.0;

	/**
	 * Resolve the directory of a job id.
	 *
	 * @param string $id Job id.
	 * @return string|null
	 */
	public static function dir_for( $id ) {
		if ( ! Storage::valid_job_id( $id ) ) {
			return null;
		}
		return Storage::jobs_dir( substr( $id, 0, 12 ) ) . '/' . substr( $id, 13 );
	}

	/**
	 * Create a new job.
	 *
	 * @param string $type    export|backup|import|restore.
	 * @param array  $options Options.
	 * @param array  $phases  List of [key, weight].
	 * @param array  $meta    Metadata (source_url, dest_url, user_id...).
	 * @return array [Job, raw token]
	 */
	public static function create( $type, array $options, array $phases, array $meta = array() ) {
		$id    = Storage::key() . '-' . Util::rand_hex( 12 );
		$job   = new self();
		$job->dir = self::dir_for( $id );
		if ( ! wp_mkdir_p( $job->dir ) ) {
			throw new \RuntimeException( 'Could not create the job directory. Check that wp-content is writable.' );
		}
		Storage::protect( $job->dir );
		$token = Util::rand_hex( 32 );
		$list  = array();
		foreach ( $phases as $p ) {
			$list[] = array(
				'key'    => $p[0],
				'weight' => (float) $p[1],
				'status' => 'pending',
			);
		}
		$job->s = array(
			'id'             => $id,
			'token_hash'     => hash( 'sha256', $token ),
			'token'          => $token,
			'type'           => $type,
			'status'         => 'pending',
			'options'        => $options,
			'meta'           => $meta,
			'phases'         => $list,
			'phase'          => $list ? $list[0]['key'] : '',
			'frac'           => 0.0,
			'pct_max'        => 0.0,
			'phase_state'    => array(),
			'counters'       => array(
				'files_done'  => 0,
				'files_total' => 0,
				'bytes_done'  => 0,
				'bytes_total' => 0,
				'tables_done' => 0,
				'tables_total' => 0,
			),
			'unit'           => array(
				'done'  => 0,
				'total' => 0,
			),
			'samples'        => array(),
			'phase_started'  => 0,
			'current_item'   => '',
			'created'        => time(),
			'started'        => 0,
			'updated'        => time(),
			'finished'       => 0,
			'active_seconds' => 0,
			'critical'       => false,
			'cancel'         => false,
			'last_client'    => time(),
			'error'          => null,
			'result'         => null,
			'summary'        => array(),
			'warnings'       => 0,
			'work_dir'       => Storage::work_dir( $id ),
			'v'              => VIUSOKO_WPM_VERSION,
		);
		wp_mkdir_p( $job->s['work_dir'] );
		Storage::protect( $job->s['work_dir'] );
		$job->save( true );
		$job->log( sprintf( 'Job created (%s). Plugin version %s, PHP %s.', $type, VIUSOKO_WPM_VERSION, PHP_VERSION ) );
		History::upsert( $job->s );
		return array( $job, $token );
	}

	/**
	 * Load a job.
	 *
	 * @param string $id Job id.
	 * @return Job|null
	 */
	public static function load( $id ) {
		$dir = self::dir_for( $id );
		if ( ! $dir || ! is_dir( $dir ) ) {
			return null;
		}
		$s = Util::read_json( $dir . '/state.json' );
		if ( ! $s || ( $s['id'] ?? '' ) !== $id ) {
			return null;
		}
		$job      = new self();
		$job->dir = $dir;
		$job->s   = $s;
		return $job;
	}

	/**
	 * The newest active job, if any.
	 *
	 * @return Job|null
	 */
	public static function find_active() {
		$best = null;
		foreach ( (array) glob( Storage::jobs_dir() . '/*', GLOB_ONLYDIR ) as $dir ) {
			$s = Util::read_json( $dir . '/state.json' );
			if ( $s && in_array( $s['status'] ?? '', self::ACTIVE, true ) ) {
				if ( ! $best || ( $s['created'] ?? 0 ) > ( $best['created'] ?? 0 ) ) {
					$best = $s;
				}
			}
		}
		return $best ? self::load( $best['id'] ) : null;
	}

	/**
	 * Is there another active job of any type?
	 *
	 * @return bool
	 */
	public static function any_active() {
		return null !== self::find_active();
	}

	/**
	 * Verify a presented token.
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	public function token_ok( $token ) {
		return is_string( $token ) && '' !== $token && hash_equals( (string) $this->s['token_hash'], hash( 'sha256', $token ) );
	}

	/**
	 * Ask the job to stop. A separate flag file avoids racing the running tick.
	 *
	 * @return void
	 */
	public function request_cancel() {
		@file_put_contents( $this->dir . '/cancel.flag', (string) time() );
	}

	/**
	 * Was cancellation requested?
	 *
	 * @return bool
	 */
	public function cancel_requested() {
		return is_file( $this->dir . '/cancel.flag' );
	}

	/**
	 * Persist state.
	 *
	 * @param bool $force Ignore throttling.
	 * @return bool
	 */
	public function save( $force = true ) {
		$now = microtime( true );
		if ( ! $force && ( $now - $this->last_save ) < 1.0 ) {
			return true;
		}
		$this->last_save  = $now;
		$this->s['updated'] = time();
		return Util::write_json( $this->dir . '/state.json', $this->s );
	}

	/**
	 * Throttled checkpoint, used inside long loops.
	 *
	 * @return void
	 */
	public function checkpoint() {
		$this->save( false );
	}

	/**
	 * Append to the job log (secrets are masked).
	 *
	 * @param string $msg   Message.
	 * @param string $level info|warn|error.
	 * @return void
	 */
	public function log( $msg, $level = 'info' ) {
		$file = $this->dir . '/job.log';
		if ( is_file( $file ) && filesize( $file ) > 5 * 1048576 ) {
			return;
		}
		if ( 'warn' === $level ) {
			++$this->s['warnings'];
		}
		$line = '[' . gmdate( 'Y-m-d H:i:s' ) . ' UTC] [' . strtoupper( $level ) . '] ' . Util::mask( $msg ) . "\n";
		@file_put_contents( $file, $line, FILE_APPEND | LOCK_EX );
	}

	/**
	 * Last n log lines.
	 *
	 * @param int $n Lines.
	 * @return string[]
	 */
	public function log_tail( $n = 8 ) {
		$file = $this->dir . '/job.log';
		if ( ! is_readable( $file ) ) {
			return array();
		}
		$size = filesize( $file );
		$fh   = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( ! $fh ) {
			return array();
		}
		fseek( $fh, max( 0, $size - 8192 ) );
		$buf = (string) fread( $fh, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		$lines = array_values( array_filter( explode( "\n", $buf ) ) );
		return array_slice( $lines, -$n );
	}

	/**
	 * Index of a phase.
	 *
	 * @param string $key Phase key.
	 * @return int
	 */
	public function phase_index( $key ) {
		foreach ( $this->s['phases'] as $i => $p ) {
			if ( $p['key'] === $key ) {
				return $i;
			}
		}
		return -1;
	}

	/**
	 * Mark a phase as the active one.
	 *
	 * @param string $key Phase key.
	 * @return void
	 */
	public function begin_phase( $key ) {
		$this->s['phase']         = $key;
		$this->s['frac']          = 0.0;
		$this->s['samples']       = array();
		$this->s['unit']          = array( 'done' => 0, 'total' => 0 );
		$this->s['phase_started'] = time();
		$this->s['current_item']  = '';
		$i = $this->phase_index( $key );
		if ( $i >= 0 ) {
			$this->s['phases'][ $i ]['status'] = 'active';
		}
		$this->log( 'Stage started: ' . $key );
	}

	/**
	 * Complete the current phase and move on.
	 *
	 * @param bool $skipped Whether the phase was skipped.
	 * @return string|null Next phase key or null.
	 */
	public function end_phase( $skipped = false ) {
		$key = $this->s['phase'];
		$i   = $this->phase_index( $key );
		if ( $i >= 0 ) {
			$this->s['phases'][ $i ]['status'] = $skipped ? 'skipped' : 'done';
		}
		$this->s['frac'] = 1.0;
		$next            = $this->s['phases'][ $i + 1 ]['key'] ?? null;
		$this->s['phase'] = $next ?? '';
		$this->s['frac']  = 0.0;
		$this->log( 'Stage ' . ( $skipped ? 'skipped: ' : 'finished: ' ) . $key );
		$this->save( true );
		if ( in_array( $key, array( 'validate', 'prepare', 'requirements' ), true ) ) {
			History::upsert( $this->s );
		}
		return $next;
	}

	/**
	 * Update weight of a phase when real totals become known.
	 *
	 * @param string $key    Phase key.
	 * @param float  $weight New weight.
	 * @return void
	 */
	public function set_weight( $key, $weight ) {
		$i = $this->phase_index( $key );
		if ( $i >= 0 ) {
			$this->s['phases'][ $i ]['weight'] = max( 0.01, (float) $weight );
		}
	}

	/**
	 * Report real progress of the active phase in work units (bytes or counts).
	 *
	 * @param float  $done  Units done.
	 * @param float  $total Units total.
	 * @param string $item  Current item label.
	 * @return void
	 */
	public function progress( $done, $total, $item = '' ) {
		$this->s['unit'] = array( 'done' => $done, 'total' => $total );
		$this->s['frac'] = $total > 0 ? max( 0.0, min( 0.999, $done / $total ) ) : 0.0;
		if ( '' !== $item ) {
			$this->s['current_item'] = Util::mask( $item );
		}
		$now = microtime( true );
		$smp = $this->s['samples'];
		if ( ! $smp || ( $now - end( $smp )[0] ) >= 1.0 ) {
			$smp[] = array( $now, $done );
			$this->s['samples'] = array_slice( $smp, -8 );
		}
	}

	/**
	 * Overall percentage, monotonic and derived from real completed work.
	 *
	 * @return float
	 */
	public function percent() {
		if ( 'completed' === $this->s['status'] ) {
			return 100.0;
		}
		$total = 0.0;
		$acc   = 0.0;
		foreach ( $this->s['phases'] as $p ) {
			$w      = max( 0.0001, (float) $p['weight'] );
			$total += $w;
			if ( in_array( $p['status'], array( 'done', 'skipped' ), true ) ) {
				$acc += $w;
			} elseif ( $p['key'] === $this->s['phase'] ) {
				$acc += $w * max( 0.0, min( 1.0, (float) $this->s['frac'] ) );
			}
		}
		$pct = $total > 0 ? 100.0 * $acc / $total : 0.0;
		$pct = min( 99.9, $pct );
		if ( $pct > (float) $this->s['pct_max'] ) {
			$this->s['pct_max'] = $pct;
		}
		return (float) $this->s['pct_max'];
	}

	/**
	 * Current processing speed in units per second for the active phase (or null).
	 *
	 * @return float|null
	 */
	public function speed() {
		$smp = $this->s['samples'];
		if ( count( $smp ) < 3 ) {
			return null;
		}
		$first = $smp[0];
		$last  = end( $smp );
		$dt    = $last[0] - $first[0];
		if ( $dt < 3 ) {
			return null;
		}
		$v = ( $last[1] - $first[1] ) / $dt;
		return $v > 0 ? $v : null;
	}

	/**
	 * Remaining seconds for the active stage, only when the estimate is reliable.
	 *
	 * @return int|null
	 */
	public function eta() {
		$u = $this->s['unit'];
		if ( empty( $u['total'] ) || 'processing' !== $this->s['status'] ) {
			return null;
		}
		if ( $this->s['frac'] < 0.05 || ( time() - (int) $this->s['phase_started'] ) < 10 ) {
			return null;
		}
		$sp = $this->speed();
		if ( ! $sp ) {
			return null;
		}
		$left = max( 0, $u['total'] - $u['done'] );
		return (int) min( 86400 * 3, ceil( $left / $sp ) );
	}

	/**
	 * Fail the job.
	 *
	 * @param string $message Plain message.
	 * @param string $hint    What the user can do.
	 * @param string $code    Machine code.
	 * @return void
	 */
	public function fail( $message, $hint = '', $code = 'failed' ) {
		$this->s['status'] = 'failed';
		$this->s['error']  = array(
			'message' => Util::mask( $message ),
			'hint'    => $hint,
			'code'    => $code,
			'phase'   => $this->s['phase'],
		);
		$this->s['finished'] = time();
		$this->log( 'FAILED in stage "' . $this->s['phase'] . '": ' . $message, 'error' );
		$this->save( true );
		History::upsert( $this->s );
	}

	/**
	 * Status label shown to users: early stages count as "preparing".
	 *
	 * @param array $s Job state.
	 * @return string
	 */
	public static function display_status( array $s ) {
		if ( 'processing' === $s['status'] && in_array( $s['phase'], array( 'validate', 'prepare', 'requirements' ), true ) ) {
			return 'preparing';
		}
		return $s['status'];
	}

	/**
	 * Client-safe snapshot of the job.
	 *
	 * @return array
	 */
	public function snapshot() {
		$s      = $this->s;
		$phases = array();
		foreach ( $s['phases'] as $p ) {
			$phases[] = array( 'key' => $p['key'], 'status' => $p['status'] );
		}
		$elapsed = (int) $s['active_seconds'];
		return array(
			'id'           => $s['id'],
			'type'         => $s['type'],
			'status'       => self::display_status( $s ),
			'phase'        => $s['phase'],
			'phases'       => $phases,
			'percent'      => round( $this->percent(), 1 ),
			'stage_pct'    => round( 100 * (float) $s['frac'], 1 ),
			'counters'     => $s['counters'],
			'unit'         => $s['unit'],
			'item'         => $s['current_item'],
			'speed'        => $this->speed(),
			'eta'          => $this->eta(),
			'elapsed'      => $elapsed,
			'critical'     => (bool) $s['critical'],
			'can_cancel'   => ! $s['critical'] && in_array( $s['status'], self::ACTIVE, true ),
			'cancel_asked' => $this->cancel_requested(),
			'error'        => $s['error'],
			'result'       => $s['result'],
			'warnings'     => (int) $s['warnings'],
			'meta'         => array(
				'source_url'   => $s['meta']['source_url'] ?? '',
				'dest_url'     => $s['meta']['dest_url'] ?? '',
				'package_name' => $s['meta']['package_name'] ?? '',
				'purpose'      => $s['meta']['purpose'] ?? '',
			),
			'log'          => $this->log_tail( 6 ),
			'server_time'  => time(),
		);
	}
}
