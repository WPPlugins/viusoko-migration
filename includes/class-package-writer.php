<?php
/**
 * Resumable package writer.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes a tar stream into a sequence of self-describing gzip members
 * ("blocks", each with an extra field holding its own length). The result is a
 * valid .tar.gz that any standard tool can read, but because every block can be
 * located without decompressing its predecessors, writing and reading can be
 * resumed across PHP requests with nothing but a byte offset.
 */
final class Package_Writer {

	const BLOCK        = 1048576;
	const TRAILER_SIZE = 50;

	/** @var resource|null */
	private $fh;
	/** @var string */
	private $buf = '';
	/** @var int */
	private $level;
	/** @var int Compressed bytes in the file after the last flushed block. */
	private $csize = 0;

	/**
	 * Constructor.
	 *
	 * @param string $path  Output path.
	 * @param int    $level 0 stores, 1-9 compresses.
	 */
	public function __construct( private string $path, int $level = 6 ) {
		$this->level = max( 0, min( 9, $level ) );
	}

	/**
	 * Open the file, truncating it to a previously checkpointed size.
	 *
	 * @param int $resume_size Size to resume at (0 starts a new file).
	 * @return void
	 */
	public function open( $resume_size = 0 ) {
		if ( $resume_size > 0 ) {
			$this->fh = fopen( $this->path, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			if ( ! $this->fh ) {
				throw new Package_Exception( 'The partially written package could not be reopened.', 'Start the export again.' );
			}
			if ( filesize( $this->path ) < $resume_size ) {
				throw new Package_Exception( 'The partially written package is shorter than its checkpoint.', 'Start the export again.' );
			}
			ftruncate( $this->fh, $resume_size );
			fseek( $this->fh, $resume_size );
			$this->csize = $resume_size;
		} else {
			$this->fh = fopen( $this->path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			if ( ! $this->fh ) {
				throw new Package_Exception( 'The package file could not be created. Check that the backup folder is writable.', 'Check folder permissions and free disk space.' );
			}
			$this->csize = 0;
		}
		$this->buf = '';
	}

	/**
	 * Size of the file as of the last flushed block.
	 *
	 * @return int
	 */
	public function csize() {
		return $this->csize;
	}

	/**
	 * Append bytes to the tar stream.
	 *
	 * @param string $data Data.
	 * @return void
	 */
	public function write( $data ) {
		$this->buf .= $data;
		while ( strlen( $this->buf ) >= self::BLOCK ) {
			$this->emit( substr( $this->buf, 0, self::BLOCK ) );
			$this->buf = (string) substr( $this->buf, self::BLOCK );
		}
	}

	/**
	 * Flush buffered bytes into a block so the file offset is a safe checkpoint.
	 *
	 * @return int File size after the flush.
	 */
	public function flush() {
		if ( '' !== $this->buf ) {
			$this->emit( $this->buf );
			$this->buf = '';
		}
		fflush( $this->fh );
		return $this->csize;
	}

	/**
	 * Force the next entry to start in a fresh block (used for the manifest).
	 *
	 * @return int Offset where the next block starts.
	 */
	public function align() {
		return $this->flush();
	}

	/**
	 * Write one gzip member.
	 *
	 * @param string $data Uncompressed data.
	 * @return void
	 */
	private function emit( $data ) {
		$comp  = gzdeflate( $data, $this->level );
		if ( false === $comp ) {
			throw new Package_Exception( 'Compression failed. The PHP zlib extension may be unavailable.' );
		}
		$total = 10 + 2 + 8 + strlen( $comp ) + 8;
		$out   = "\x1f\x8b\x08\x04\x00\x00\x00\x00\x00\xff" . pack( 'v', 8 ) . 'VW' . pack( 'v', 4 ) . pack( 'V', $total )
			. $comp . pack( 'V', crc32( $data ) ) . pack( 'V', strlen( $data ) & 0xffffffff );
		$len   = strlen( $out );
		$w     = fwrite( $this->fh, $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( $w !== $len ) {
			throw new Package_Exception( 'Writing the package failed. The disk may be full.', 'Free up disk space and retry.' );
		}
		$this->csize += $len;
	}

	/**
	 * Build a ustar header (and a PAX header when needed) for an entry.
	 *
	 * @param string $name  Path in the archive.
	 * @param int    $size  Content size.
	 * @param int    $mtime Modification time.
	 * @param string $type  Tar type flag.
	 * @return string
	 */
	public static function header( $name, $size, $mtime = 0, $type = '0' ) {
		$pax = '';
		$tn  = $name;
		if ( strlen( $name ) > 100 ) {
			$rec = ' path=' . $name . "\n";
			$len = strlen( $rec ) + 1;
			while ( strlen( (string) $len ) + strlen( $rec ) !== $len ) {
				$len = strlen( (string) $len ) + strlen( $rec );
			}
			$rec = $len . $rec;
			$pax = self::raw_header( 'PaxHeaders/' . substr( md5( $name ), 0, 12 ), strlen( $rec ), $mtime, 'x' )
				. $rec . str_repeat( "\0", ( 512 - strlen( $rec ) % 512 ) % 512 );
			$tn  = substr( $name, 0, 100 );
		}
		return $pax . self::raw_header( $tn, $size, $mtime, $type );
	}

	/**
	 * A single 512-byte ustar header.
	 *
	 * @param string $name  Name (max 100 bytes).
	 * @param int    $size  Size.
	 * @param int    $mtime Mtime.
	 * @param string $type  Type.
	 * @return string
	 */
	private static function raw_header( $name, $size, $mtime, $type ) {
		if ( $size < 8589934592 ) {
			$size_f = sprintf( '%011o', $size ) . "\0";
		} else {
			$size_f = "\x80\x00\x00\x00" . pack( 'J', $size );
		}
		$h  = str_pad( substr( $name, 0, 100 ), 100, "\0" );
		$h .= sprintf( '%07o', 0644 ) . "\0";
		$h .= sprintf( '%07o', 0 ) . "\0" . sprintf( '%07o', 0 ) . "\0";
		$h .= $size_f;
		$h .= sprintf( '%011o', max( 0, (int) $mtime ) ) . "\0";
		$h .= '        ';
		$h .= $type;
		$h .= str_repeat( "\0", 100 );
		$h .= "ustar\0" . '00';
		$h .= str_pad( 'viusoko', 32, "\0" ) . str_pad( 'viusoko', 32, "\0" );
		$h .= str_repeat( "\0", 16 );
		$h .= str_repeat( "\0", 155 );
		$h  = str_pad( $h, 512, "\0" );
		$sum = 0;
		for ( $i = 0; $i < 512; $i++ ) {
			$sum += ord( $h[ $i ] );
		}
		return substr( $h, 0, 148 ) . sprintf( '%06o', $sum ) . "\0 " . substr( $h, 156 );
	}

	/**
	 * Padding needed after an entry's data.
	 *
	 * @param int $size Entry size.
	 * @return string
	 */
	public static function padding( $size ) {
		$r = $size % 512;
		return 0 === $r ? '' : str_repeat( "\0", 512 - $r );
	}

	/**
	 * Write the end-of-archive blocks and the trailer member, then close.
	 *
	 * @param int $manifest_off Offset of the block where the manifest entry starts.
	 * @param int $header_off   Offset of the first block (always 0).
	 * @return int Final file size.
	 */
	public function finish( $manifest_off, $header_off = 0 ) {
		$this->write( str_repeat( "\0", 1024 ) );
		$this->flush();
		$extra   = 'VW' . pack( 'v', 4 ) . pack( 'V', self::TRAILER_SIZE ) . 'VT' . pack( 'v', 16 ) . pack( 'P', $manifest_off ) . pack( 'P', $header_off );
		$trailer = "\x1f\x8b\x08\x04\x00\x00\x00\x00\x00\xff" . pack( 'v', strlen( $extra ) ) . $extra . "\x03\x00" . pack( 'V', 0 ) . pack( 'V', 0 );
		if ( strlen( $trailer ) !== self::TRAILER_SIZE ) {
			throw new Package_Exception( 'Internal error: unexpected trailer size.' );
		}
		fwrite( $this->fh, $trailer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		$this->csize += strlen( $trailer );
		fflush( $this->fh );
		fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		$this->fh = null;
		return $this->csize;
	}

	/**
	 * Close without finishing.
	 *
	 * @return void
	 */
	public function close() {
		if ( $this->fh ) {
			fflush( $this->fh );
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$this->fh = null;
		}
	}
}
