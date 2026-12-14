<?php
/**
 * Package extraction into a staging area.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes selected package entries below the job's staging directory. Nothing is
 * ever written to the live site here, nothing is executed, symlinks cannot be
 * created, and every path is validated against traversal first.
 */
final class Extract_Handler {

	/** @var Job */
	private $job;
	/** @var array */
	private $hs;
	/** @var string */
	private $work;
	/** @var array */
	private $o;
	/** @var resource|null */
	private $out;
	/** @var resource */
	private $lst;

	/**
	 * Constructor.
	 *
	 * @param Job    $job  Job.
	 * @param array  $hs   Handler state.
	 * @param string $work Work dir.
	 * @param array  $o    Import options.
	 */
	public function __construct( Job $job, array &$hs, $work, array $o ) {
		$this->job  = $job;
		$this->hs   =& $hs;
		$this->work = $work;
		$this->o    = $o;
		$hs        += array( 'cur' => null, 'ap_size' => 0, 'files' => 0, 'skipped' => 0, 'bytes' => 0, 'dbfiles' => 0 );
		$lf         = $work . '/apply.lst';
		if ( ! file_exists( $lf ) ) {
			file_put_contents( $lf, '' );
		}
		$this->lst = fopen( $lf, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		ftruncate( $this->lst, $hs['ap_size'] );
		fseek( $this->lst, 0, SEEK_END );
		if ( $hs['cur'] && ! empty( $hs['cur']['target'] ) ) {
			$this->out = fopen( $hs['cur']['target'], 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			if ( $this->out ) {
				$hs['cur']['got'] = $hs['cur']['got_ckpt'];
				ftruncate( $this->out, $hs['cur']['got'] );
				fseek( $this->out, 0, SEEK_END );
			}
		}
	}

	/**
	 * Files that are never taken from a package.
	 *
	 * @param string $arch Archive path.
	 * @return string Reason, or empty when allowed.
	 */
	public static function blocked( $arch ) {
		if ( in_array( $arch, array( 'files/wp-config.php', 'files/.htaccess', 'files/.user.ini' ), true ) ) {
			return 'server configuration';
		}
		if ( 0 === strpos( $arch, 'files/wp-content/plugins/' . VIUSOKO_WPM_SLUG . '/' ) ) {
			return 'this plugin';
		}
		if ( preg_match( '#^files/wp-content/(?:object-cache|advanced-cache|db)\.php$#', $arch ) ) {
			return 'caching/database drop-in';
		}
		if ( preg_match( '#(?:^|/)viusoko-wpm-[^/]+(?:/|$)#', $arch ) ) {
			return 'migration storage';
		}
		return '';
	}

	/**
	 * Entry start.
	 *
	 * @param array $e Entry.
	 * @return void
	 */
	public function entry_start( $e ) {
		$p   = $e['path'];
		$cur = array( 'path' => $p, 'size' => $e['size'], 'got' => 0, 'got_ckpt' => 0, 'mode' => 'skip', 'target' => '', 'mtime' => $e['mtime'] );
		$this->out = null;
		if ( 0 === strpos( $p, 'files/' ) && $this->o['include_files'] ) {
			$clean = Util::clean_archive_path( $p );
			if ( $clean !== $p ) {
				throw new Package_Exception( 'The package contains an unsafe file path and was rejected.', 'Only import packages created by Viusoko Migration.' );
			}
			$why = self::blocked( $p );
			if ( '' !== $why ) {
				++$this->hs['skipped'];
				$this->job->log( 'Skipped (' . $why . '): ' . $p );
			} elseif ( in_array( Components::of( $p ), $this->o['components'], true ) ) {
				$target = $this->work . '/staging/' . $p;
				if ( ! Util::is_within( $target, $this->work . '/staging' ) ) {
					throw new Package_Exception( 'The package contains an unsafe file path and was rejected.' );
				}
				wp_mkdir_p( dirname( $target ) );
				$cur['mode']   = 'file';
				$cur['target'] = $target;
			}
		} elseif ( 0 === strpos( $p, 'database/' ) && $this->o['include_db'] ) {
			if ( ! preg_match( '#^database/([A-Za-z0-9_.-]+\.sql)$#', $p, $m ) ) {
				throw new Package_Exception( 'The package contains an unsafe database file name.' );
			}
			$cur['mode']   = 'db';
			$cur['target'] = $this->work . '/db/' . $m[1];
			wp_mkdir_p( $this->work . '/db' );
		}
		if ( 'skip' !== $cur['mode'] ) {
			$this->out = fopen( $cur['target'], 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			if ( ! $this->out ) {
				throw new Package_Exception( 'Could not write to the temporary extraction folder.', 'Check free disk space and permissions.' );
			}
		}
		$this->hs['cur'] = $cur;
		$this->job->s['current_item'] = Util::mask( $p );
	}

	/**
	 * Entry data.
	 *
	 * @param string $d Data.
	 * @return void
	 */
	public function entry_data( $d ) {
		$this->hs['cur']['got'] += strlen( $d );
		if ( $this->out ) {
			if ( false === fwrite( $this->out, $d ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				throw new Package_Exception( 'Writing extracted data failed. The disk may be full.', 'Free up disk space and retry.' );
			}
		}
	}

	/**
	 * Entry end.
	 *
	 * @return void
	 */
	public function entry_end() {
		$c = $this->hs['cur'];
		if ( $this->out ) {
			fclose( $this->out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$this->out = null;
			if ( 'file' === $c['mode'] ) {
				@touch( $c['target'], (int) $c['mtime'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- Direct filesystem access is needed on the migration working folders.
				fwrite( $this->lst, $c['path'] . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				++$this->hs['files'];
				$this->job->s['counters']['files_done'] = $this->hs['files'];
			} else {
				++$this->hs['dbfiles'];
			}
			$this->hs['bytes'] += $c['size'];
		}
		$this->hs['cur'] = null;
	}

	/**
	 * Per-block checkpoint.
	 *
	 * @param array $st Reader state.
	 * @return void
	 */
	public function block_done( array &$st ) {
		fflush( $this->lst );
		$this->hs['ap_size'] = (int) fstat( $this->lst )['size'];
		if ( $this->hs['cur'] ) {
			if ( $this->out ) {
				fflush( $this->out );
			}
			$this->hs['cur']['got_ckpt'] = $this->hs['cur']['got'];
		}
		$this->job->checkpoint();
	}

	/**
	 * Close handles.
	 *
	 * @return void
	 */
	public function close() {
		if ( $this->out ) {
			fclose( $this->out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		}
		fclose( $this->lst ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
	}
}
