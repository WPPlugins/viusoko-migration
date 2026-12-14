<?php
/**
 * Package reader.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Random-access reader for Viusoko packages (gzip members with length extra field).
 */
final class Package_Reader {

	const MAX_BLOCK = 16777216;

	/** @var string */
	private $path;
	/** @var resource|null */
	private $fh;
	/** @var int */
	private $size = 0;
	/** @var int Offset where the trailer starts. */
	private $limit = 0;

	/**
	 * Constructor.
	 *
	 * @param string $path File path.
	 */
	public function __construct( $path ) {
		$this->path = $path;
	}

	/**
	 * Open the file.
	 *
	 * @return void
	 */
	public function open() {
		if ( $this->fh ) {
			return;
		}
		if ( ! is_readable( $this->path ) ) {
			throw new Package_Exception( 'The package file could not be read.', 'Check that the file exists and is readable.' );
		}
		$this->fh   = fopen( $this->path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		$this->size = (int) filesize( $this->path );
		if ( $this->size < Package_Writer::TRAILER_SIZE + 30 ) {
			throw new Package_Exception( 'This file is too small to be a Viusoko migration package.' );
		}
		$this->limit = $this->size - Package_Writer::TRAILER_SIZE;
	}

	/**
	 * Close.
	 *
	 * @return void
	 */
	public function close() {
		if ( $this->fh ) {
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$this->fh = null;
		}
	}

	/**
	 * File size.
	 *
	 * @return int
	 */
	public function size() {
		$this->open();
		return $this->size;
	}

	/**
	 * Offset where data blocks end.
	 *
	 * @return int
	 */
	public function limit() {
		$this->open();
		return $this->limit;
	}

	/**
	 * Read the trailer and return the manifest offset.
	 *
	 * @return array{manifest_off:int, header_off:int}
	 */
	public function trailer() {
		$this->open();
		fseek( $this->fh, $this->limit );
		$t = (string) fread( $this->fh, Package_Writer::TRAILER_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( strlen( $t ) !== Package_Writer::TRAILER_SIZE || "\x1f\x8b\x08\x04" !== substr( $t, 0, 4 ) ) {
			throw new Package_Exception( 'This is not a complete Viusoko migration package (the end of the file is missing).', 'The upload or export may have been interrupted. Try again.' );
		}
		$xlen = unpack( 'v', substr( $t, 10, 2 ) )[1];
		$ex   = substr( $t, 12, $xlen );
		if ( 'VW' !== substr( $ex, 0, 2 ) || 'VT' !== substr( $ex, 8, 2 ) || 16 !== unpack( 'v', substr( $ex, 10, 2 ) )[1] ) {
			throw new Package_Exception( 'This is not a Viusoko migration package.' );
		}
		return array(
			'manifest_off' => (int) unpack( 'P', substr( $ex, 12, 8 ) )[1],
			'header_off'   => (int) unpack( 'P', substr( $ex, 20, 8 ) )[1],
		);
	}

	/**
	 * Read and verify one block.
	 *
	 * @param int $off Offset.
	 * @return array{data:string, raw:string, next:int}
	 */
	public function block( $off ) {
		$this->open();
		if ( $off < 0 || $off >= $this->limit ) {
			throw new Package_Exception( 'Unexpected end of package data.' );
		}
		fseek( $this->fh, $off );
		$head = (string) fread( $this->fh, 12 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( strlen( $head ) < 12 || "\x1f\x8b\x08\x04" !== substr( $head, 0, 4 ) ) {
			throw new Package_Exception( 'The package is corrupt (invalid block header).', 'Download or export the package again.' );
		}
		$xlen  = unpack( 'v', substr( $head, 10, 2 ) )[1];
		$extra = (string) fread( $this->fh, $xlen ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( strlen( $extra ) !== $xlen || 'VW' !== substr( $extra, 0, 2 ) ) {
			throw new Package_Exception( 'The package is corrupt (block length missing).' );
		}
		$total = unpack( 'V', substr( $extra, 4, 4 ) )[1];
		$rest  = $total - 12 - $xlen;
		if ( $rest < 10 || $off + $total > $this->size || $total > self::MAX_BLOCK + 65536 ) {
			throw new Package_Exception( 'The package is corrupt (invalid block length).' );
		}
		$tail = (string) fread( $this->fh, $rest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( strlen( $tail ) !== $rest ) {
			throw new Package_Exception( 'The package is truncated.', 'The upload or export may have been interrupted. Try again.' );
		}
		$crc   = unpack( 'V', substr( $tail, -8, 4 ) )[1];
		$isize = unpack( 'V', substr( $tail, -4 ) )[1];
		if ( $isize > self::MAX_BLOCK ) {
			throw new Package_Exception( 'The package contains an oversized block and was rejected.' );
		}
		$data = gzinflate( substr( $tail, 0, -8 ), $isize + 1 );
		if ( false === $data || strlen( $data ) !== $isize || crc32( $data ) !== $crc ) {
			throw new Package_Exception( 'The package is corrupt (a data block failed its integrity check).', 'Download or export the package again.' );
		}
		return array(
			'data' => $data,
			'raw'  => $head . $extra . $tail,
			'next' => $off + $total,
		);
	}

	/**
	 * Process blocks from a saved offset until the deadline or the end.
	 *
	 * @param array         $st       Reader state: off (int), tar (array), done (bool).
	 * @param float         $deadline Deadline (microtime).
	 * @param object        $handler  Entry handler; may implement block_done( array $st ).
	 * @param callable|null $raw_cb   Receives each raw block (for whole-file hashing).
	 * @param int|null      $stop_off Stop when offset reaches this value.
	 * @return bool True when finished.
	 */
	public function run( array &$st, $deadline, $handler, $raw_cb = null, $stop_off = null ) {
		$this->open();
		if ( empty( $st['tar'] ) ) {
			$st['tar'] = Tar_Parser::new_state();
		}
		$st += array( 'off' => 0, 'done' => false );
		$end = null === $stop_off ? $this->limit : min( $stop_off, $this->limit );
		while ( $st['off'] < $end ) {
			$b = $this->block( (int) $st['off'] );
			if ( $raw_cb ) {
				$raw_cb( $b['raw'] );
			}
			Tar_Parser::feed( $st['tar'], $b['data'], $handler );
			$st['off'] = $b['next'];
			if ( method_exists( $handler, 'block_done' ) ) {
				$handler->block_done( $st );
			}
			if ( 'e' === $st['tar']['mode'] ) {
				break;
			}
			if ( microtime( true ) >= $deadline ) {
				return false;
			}
		}
		$st['done'] = true;
		return true;
	}

	/**
	 * Read the manifest and header information quickly (no full scan).
	 *
	 * @return array{header:array, manifest:array}
	 */
	public function quick_info() {
		$tr = $this->trailer();

		// Header entry: first entry in the file.
		$header   = $this->read_entry_at( 0, 'package.json' );
		$manifest = $this->read_entry_at( $tr['manifest_off'], 'manifest.json' );
		return array( 'header' => $header, 'manifest' => $manifest );
	}

	/**
	 * Read a small JSON entry that starts exactly at a block offset.
	 *
	 * @param int    $off      Block offset.
	 * @param string $expected Expected entry name.
	 * @return array
	 */
	private function read_entry_at( $off, $expected ) {
		$collector = new class() {
			/** @var string */
			public $name = '';
			/** @var string */
			public $buf = '';
			/** @var bool */
			public $done = false;
			/** @var bool */
			public $oversize = false;
			/**
			 * Entry start.
			 *
			 * @param array $e Entry.
			 * @return void
			 */
			public function entry_start( $e ) {
				if ( $this->done ) {
					return;
				}
				$this->name = $e['path'];
				if ( $e['size'] > 33554432 ) {
					$this->oversize = true;
				}
			}
			/**
			 * Entry data.
			 *
			 * @param string $d Data.
			 * @return void
			 */
			public function entry_data( $d ) {
				if ( ! $this->done && ! $this->oversize ) {
					$this->buf .= $d;
				}
			}
			/**
			 * Entry end.
			 *
			 * @return void
			 */
			public function entry_end() {
				if ( '' === $this->name ) {
					return;
				}
				$this->done = true;
			}
		};
		$st = array( 'off' => $off, 'tar' => Tar_Parser::new_state(), 'done' => false );
		while ( ! $collector->done && $st['off'] < $this->limit ) {
			$b = $this->block( (int) $st['off'] );
			Tar_Parser::feed( $st['tar'], $b['data'], $collector );
			$st['off'] = $b['next'];
		}
		if ( $collector->name !== $expected || $collector->oversize || ! $collector->done ) {
			throw new Package_Exception( 'This is not a valid Viusoko migration package (missing ' . $expected . ').' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
		}
		$data = json_decode( $collector->buf, true );
		if ( ! is_array( $data ) ) {
			throw new Package_Exception( 'The package ' . $expected . ' is not valid JSON.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
		}
		return $data;
	}
}
