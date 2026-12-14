<?php
/**
 * Resumable file scanner.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Breadth-first directory scanner whose state is two files and a few integers,
 * so a scan of millions of files can be paused and resumed at any directory.
 * It never loads the whole file list into memory.
 */
final class Scanner {

	/** @var string */
	private $queue;
	/** @var string */
	private $list;
	/** @var Export_Rules */
	private $rules;
	/** @var \Viusoko\WPM\Job|null */
	private $job;

	/**
	 * Constructor.
	 *
	 * @param string       $dir   Work dir.
	 * @param Export_Rules $rules Rules.
	 * @param Job|null     $job   Job for logging.
	 */
	public function __construct( $dir, Export_Rules $rules, $job = null ) {
		$this->queue = $dir . '/scan-queue.txt';
		$this->list  = $dir . '/files.lst';
		$this->rules = $rules;
		$this->job   = $job;
	}

	/**
	 * Path to the file list.
	 *
	 * @return string
	 */
	public function list_file() {
		return $this->list;
	}

	/**
	 * Initialise a scan.
	 *
	 * @param array $st State.
	 * @return void
	 */
	public function init( array &$st ) {
		$a = Components::abspath();
		$c = Components::content();
		file_put_contents( $this->queue, "{$a}\tfiles\n{$c}\tfiles/wp-content\n" );
		file_put_contents( $this->list, '' );
		$st = array(
			'q_off'    => 0,
			'q_size'   => (int) filesize( $this->queue ),
			'q_lines'  => 2,
			'l_size'   => 0,
			'files'    => 0,
			'bytes'    => 0,
			'dirs'     => 0,
			'skipped'  => 0,
			'links'    => 0,
			'done'     => false,
		);
	}

	/**
	 * Continue scanning until the deadline.
	 *
	 * @param array $st       State.
	 * @param float $deadline Deadline.
	 * @return bool True when complete.
	 */
	public function run( array &$st, $deadline ) {
		if ( ! empty( $st['done'] ) ) {
			return true;
		}
		// Roll back anything written after the last checkpoint.
		$qf = fopen( $this->queue, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		$lf = fopen( $this->list, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( ! $qf || ! $lf ) {
			throw new Package_Exception( 'The scan work files could not be opened.' );
		}
		ftruncate( $qf, $st['q_size'] );
		ftruncate( $lf, $st['l_size'] );
		fseek( $qf, $st['q_off'] );
		$content_disk = Components::content();
		$abs          = Components::abspath();

		while ( true ) {
			$line = fgets( $qf );
			if ( false === $line ) {
				$st['done'] = true;
				break;
			}
			$line = rtrim( $line, "\n" );
			$next = ftell( $qf );
			list( $disk, $arch ) = explode( "\t", $line, 2 );

			$out_files = '';
			$out_dirs  = '';
			$nfiles    = 0;
			$nbytes    = 0;
			$ndirs     = 0;
			$h         = @opendir( $disk );
			if ( ! $h ) {
				$this->warn( 'Cannot read directory: ' . $arch );
				++$st['skipped'];
			} else {
				while ( false !== ( $e = readdir( $h ) ) ) {
					if ( '.' === $e || '..' === $e ) {
						continue;
					}
					$d = $disk . '/' . $e;
					$a = $arch . '/' . $e;
					if ( false !== strpbrk( $e, "\t\n\r\0" ) ) {
						$this->warn( 'Skipped a file whose name contains control characters in: ' . $arch );
						++$st['skipped'];
						continue;
					}
					if ( is_link( $d ) ) {
						++$st['links'];
						continue;
					}
					if ( is_dir( $d ) ) {
						if ( $d === $content_disk && $disk === $abs ) {
							continue; // Scanned as its own root.
						}
						if ( $this->rules->include_dir( $a ) ) {
							$out_dirs .= $d . "\t" . $a . "\n";
							++$ndirs;
						}
					} elseif ( is_file( $d ) ) {
						if ( ! $this->rules->include_file( $a, $e ) ) {
							continue;
						}
						$size = @filesize( $d );
						if ( false === $size || ! is_readable( $d ) ) {
							$this->warn( 'Cannot read file: ' . $a );
							++$st['skipped'];
							continue;
						}
						$out_files .= $size . "\t" . (int) @filemtime( $d ) . "\t" . $a . "\t" . $d . "\n";
						++$nfiles;
						$nbytes += $size;
					}
				}
				closedir( $h );
			}
			if ( '' !== $out_files ) {
				fseek( $lf, 0, SEEK_END );
				fwrite( $lf, $out_files ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			}
			if ( '' !== $out_dirs ) {
				fseek( $qf, 0, SEEK_END );
				fwrite( $qf, $out_dirs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				fseek( $qf, $next );
			}
			$st['q_off']   = $next;
			$st['q_size']  = (int) fstat( $qf )['size'];
			$st['l_size']  = (int) fstat( $lf )['size'];
			$st['q_lines'] += $ndirs;
			$st['files']   += $nfiles;
			$st['bytes']   += $nbytes;
			++$st['dirs'];

			if ( $this->job ) {
				$this->job->s['counters']['files_total'] = $st['files'];
				$this->job->s['counters']['bytes_total'] = $st['bytes'];
				$this->job->progress( $st['dirs'], max( 1, $st['q_lines'] ), $arch );
				$this->job->checkpoint();
			}
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		fclose( $qf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		fclose( $lf ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		return ! empty( $st['done'] );
	}

	/**
	 * Log a warning.
	 *
	 * @param string $m Message.
	 * @return void
	 */
	private function warn( $m ) {
		if ( $this->job ) {
			$this->job->log( $m, 'warn' );
		}
	}
}
