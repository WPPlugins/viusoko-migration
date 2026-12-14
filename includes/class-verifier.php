<?php
/**
 * Package integrity verifier.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handler that hashes every entry while the reader walks the package.
 */
final class Verify_Handler {

	/** @var array */
	private $hs;
	/** @var string */
	private $work;
	/** @var Job */
	private $job;
	/** @var resource|null */
	private $cap;
	/** @var resource */
	private $tsv;
	/** @var \HashContext|null */
	private $ctx;

	const CAPTURE = array(
		'package.json'        => 'package.json',
		'manifest.json'       => 'manifest.json',
		'inventory/files.tsv' => 'inventory.tsv',
	);

	/**
	 * Constructor.
	 *
	 * @param Job    $job  Job.
	 * @param array  $hs   Handler state (by reference).
	 * @param string $work Work dir.
	 */
	public function __construct( Job $job, array &$hs, $work ) {
		$this->job  = $job;
		$this->hs   =& $hs;
		$this->work = $work;
		$hs        += array( 'cur' => null, 'vsize' => 0, 'entries' => 0, 'bytes' => 0, 'cap_size' => 0 );
		$tsvf       = $work . '/verify.tsv';
		if ( ! file_exists( $tsvf ) ) {
			file_put_contents( $tsvf, '' );
		}
		$this->tsv = fopen( $tsvf, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		ftruncate( $this->tsv, $hs['vsize'] );
		fseek( $this->tsv, 0, SEEK_END );
		wp_mkdir_p( $work . '/captured' );
		if ( $hs['cur'] ) {
			$this->ctx = unserialize( hex2bin( $hs['cur']['ctx_s'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Restores the hash context saved between steps; allowed classes are restricted.
			if ( $hs['cur']['cap'] ) {
				$this->cap = fopen( $work . '/captured/' . $hs['cur']['cap'], 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				if ( $this->cap ) {
					ftruncate( $this->cap, $hs['cap_size'] );
					fseek( $this->cap, 0, SEEK_END );
				}
			}
		}
	}

	/**
	 * Entry start.
	 *
	 * @param array $e Entry.
	 * @return void
	 */
	public function entry_start( $e ) {
		$p = $e['path'];
		if ( ! isset( self::CAPTURE[ $p ] ) ) {
			$clean = Util::clean_archive_path( $p );
			$ok    = $clean === $p && ( 0 === strpos( $p, 'files/' ) || (bool) preg_match( '#^database/[A-Za-z0-9_.-]+\.sql$#', $p ) );
			if ( ! $ok ) {
				throw new Package_Exception( 'The package contains an unsafe or unexpected path and was rejected.', 'Only import packages created by Viusoko Migration.' );
			}
		}
		$cap = self::CAPTURE[ $p ] ?? null;
		$this->ctx = hash_init( 'sha256' );
		$this->hs['cur'] = array(
			'path' => $p,
			'size' => $e['size'],
			'got'  => 0,
			'cap'  => $cap,
			'ctx_s' => '',
		);
		$this->cap = null;
		if ( $cap ) {
			$this->cap = fopen( $this->work . '/captured/' . $cap, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$this->hs['cap_size'] = 0;
		}
	}

	/**
	 * Entry data.
	 *
	 * @param string $d Data.
	 * @return void
	 */
	public function entry_data( $d ) {
		hash_update( $this->ctx, $d );
		$this->hs['cur']['got'] += strlen( $d );
		if ( $this->cap ) {
			fwrite( $this->cap, $d ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		}
	}

	/**
	 * Entry end.
	 *
	 * @return void
	 */
	public function entry_end() {
		$c = $this->hs['cur'];
		if ( $c['got'] !== $c['size'] ) {
			throw new Package_Exception( 'The package is corrupt (an entry has the wrong size).' );
		}
		$sha = hash_final( $this->ctx );
		fwrite( $this->tsv, $c['path'] . "\t" . $c['size'] . "\t" . $sha . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( $this->cap ) {
			fclose( $this->cap ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$this->cap = null;
		}
		++$this->hs['entries'];
		$this->hs['bytes'] += $c['size'];
		$this->hs['cur']    = null;
		$this->ctx          = null;
	}

	/**
	 * Called by the reader after every block.
	 *
	 * @param array $st Reader state.
	 * @return void
	 */
	public function block_done( array &$st ) {
		fflush( $this->tsv );
		$this->hs['vsize'] = (int) fstat( $this->tsv )['size'];
		if ( $this->hs['cur'] ) {
			$this->hs['cur']['ctx_s'] = bin2hex( serialize( $this->ctx ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Restores the hash context saved between steps; allowed classes are restricted.
			if ( $this->cap ) {
				fflush( $this->cap );
				$this->hs['cap_size'] = (int) fstat( $this->cap )['size'];
			}
		}
		$this->job->checkpoint();
	}

	/**
	 * Release file handles.
	 *
	 * @return void
	 */
	public function close() {
		if ( $this->tsv ) {
			fclose( $this->tsv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		}
		if ( $this->cap ) {
			fclose( $this->cap ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		}
	}
}

/**
 * Verifies every block CRC, every entry hash and the manifest inventory.
 */
final class Verifier {

	/**
	 * Run (or resume) verification.
	 *
	 * @param Job    $job      Job.
	 * @param array  $vs       Verifier state (by reference).
	 * @param string $file     Package path.
	 * @param string $work     Work dir.
	 * @param float  $deadline Deadline.
	 * @return bool True when complete (result in $vs['result']).
	 */
	public static function run( Job $job, array &$vs, $file, $work, $deadline ) {
		$vs += array( 'stage' => 'scan', 'reader' => array(), 'h' => array(), 'pkg_ctx' => '', 'cmp' => array( 'a' => 0, 'b' => 0, 'n' => 0 ) );
		$reader = new Package_Reader( $file );
		$total  = $reader->size();

		if ( 'scan' === $vs['stage'] ) {
			$ctx = '' === $vs['pkg_ctx'] ? hash_init( 'sha256' ) : unserialize( hex2bin( $vs['pkg_ctx'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Restores the hash context saved between steps; allowed classes are restricted.
			// Make sure the trailer is sane before walking.
			$reader->trailer();
			$handler = new Verify_Handler( $job, $vs['h'], $work );
			$raw_cb  = static function ( $raw ) use ( &$ctx ) {
				hash_update( $ctx, $raw );
			};
			// Persist the whole-file hash context with each checkpoint through a wrapper.
			$wrap = new class( $handler, $vs, $ctx ) {
				/** @var Verify_Handler */
				private $h;
				/** @var array */
				private $vs;
				/** @var \HashContext */
				private $ctx;
				/**
				 * Constructor.
				 *
				 * @param Verify_Handler $h   Handler.
				 * @param array          $vs  State.
				 * @param \HashContext   $ctx Context.
				 */
				public function __construct( $h, array &$vs, $ctx ) {
					$this->h   = $h;
					$this->vs  =& $vs;
					$this->ctx = $ctx;
				}
				/**
				 * Delegate.
				 *
				 * @param array $e Entry.
				 * @return void
				 */
				public function entry_start( $e ) {
					$this->h->entry_start( $e );
				}
				/**
				 * Delegate.
				 *
				 * @param string $d Data.
				 * @return void
				 */
				public function entry_data( $d ) {
					$this->h->entry_data( $d );
				}
				/**
				 * Delegate.
				 *
				 * @return void
				 */
				public function entry_end() {
					$this->h->entry_end();
				}
				/**
				 * Block done: save pkg hash context too.
				 *
				 * @param array $st Reader state.
				 * @return void
				 */
				public function block_done( array &$st ) {
					$this->vs['pkg_ctx'] = bin2hex( serialize( $this->ctx ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Restores the hash context saved between steps; allowed classes are restricted.
					$this->h->block_done( $st );
					$job_ref = null; // Progress is reported by the caller loop below.
				}
			};
			$finished = false;
			try {
				$finished = $reader->run( $vs['reader'], $deadline, $wrap, $raw_cb );
			} finally {
				$handler->close();
			}
			$off = (int) ( $vs['reader']['off'] ?? 0 );
			$job->progress( $off, max( 1, $reader->limit() ), '' );
			$job->s['counters']['bytes_done'] = $off;
			if ( ! $finished ) {
				return false;
			}
			// Include everything after the last data block (padding and the package trailer) so this
			// is the SHA-256 of the complete file.
			$fh = fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			if ( ! $fh ) {
				throw new Package_Exception( 'The package could not be read.' );
			}
			fseek( $fh, $off );
			while ( ! feof( $fh ) ) {
				$chunk = fread( $fh, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				if ( false === $chunk || '' === $chunk ) {
					break;
				}
				hash_update( $ctx, $chunk );
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$vs['package_sha256'] = hash_final( $ctx );
			$vs['stage']          = 'compare';
		}

		if ( 'compare' === $vs['stage'] ) {
			$inv_f = $work . '/captured/inventory.tsv';
			$ver_f = $work . '/verify.tsv';
			$man_f = $work . '/captured/manifest.json';
			if ( ! is_file( $inv_f ) || ! is_file( $man_f ) ) {
				throw new Package_Exception( 'The package is missing its manifest or file inventory.', 'The package is incomplete or was not created by Viusoko Migration.' );
			}
			$manifest = json_decode( (string) file_get_contents( $man_f ), true );
			if ( ! is_array( $manifest ) ) {
				throw new Package_Exception( 'The package manifest is not valid.' );
			}
			$a = fopen( $inv_f, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$b = fopen( $ver_f, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$skip = array_keys( Verify_Handler::CAPTURE );
			$n = 0;
			$inv_sha = '';
			while ( false !== ( $la = fgets( $a ) ) ) {
				$la = rtrim( $la, "\n" );
				do {
					$lb = fgets( $b );
					if ( false === $lb ) {
						throw new Package_Exception( 'The package is missing a file listed in its inventory: ' . strtok( $la, "\t" ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
					}
					$lb = rtrim( $lb, "\n" );
					$pb = strtok( $lb, "\t" );
				} while ( in_array( $pb, $skip, true ) );
				if ( $la !== $lb ) {
					throw new Package_Exception( 'Checksum mismatch: ' . strtok( $la, "\t" ) . ' does not match the package inventory.', 'The package is corrupt. Download or export it again.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
				}
				++$n;
			}
			// Any extra entries in the package that the inventory does not list?
			while ( false !== ( $lb = fgets( $b ) ) ) {
				if ( ! in_array( strtok( rtrim( $lb, "\n" ), "\t" ), $skip, true ) ) {
					throw new Package_Exception( 'The package contains data that is not in its inventory: ' . strtok( $lb, "\t" ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
				}
			}
			rewind( $b );
			while ( false !== ( $lb = fgets( $b ) ) ) {
				$parts = explode( "\t", rtrim( $lb, "\n" ) );
				if ( 'inventory/files.tsv' === $parts[0] ) {
					$inv_sha = $parts[2];
				}
			}
			fclose( $a ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			fclose( $b ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$expect = $manifest['checksums']['inventory_sha256'] ?? '';
			if ( '' === $expect || ! hash_equals( $expect, $inv_sha ) ) {
				throw new Package_Exception( 'The package inventory checksum does not match its manifest.', 'The package is corrupt. Download or export it again.' );
			}
			$vs['result'] = array(
				'package_sha256' => $vs['package_sha256'],
				'entries'        => $n,
				'size'           => $total,
				'manifest'       => $manifest,
			);
			$vs['stage'] = 'done';
		}
		return true;
	}
}
