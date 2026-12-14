<?php
/**
 * Streaming tar parser with serialisable state.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Incremental tar parser. All state lives in an array so a parse can be
 * suspended after any block and resumed in a later request.
 *
 * Supported: regular files and directories (ustar, PAX path/size/mtime,
 * GNU base-256 sizes). Links, devices and anything else are rejected.
 */
final class Tar_Parser {

	/**
	 * Fresh parser state.
	 *
	 * @return array
	 */
	public static function new_state() {
		return array(
			'mode'  => 'h', // h = header, d = data, p = padding, x = pax data, s = skip data, e = end.
			'carry' => '',
			'remain' => 0,
			'pad'    => 0,
			'zero'   => 0,
			'pax'    => array(),
			'xbuf'   => '',
			'skip_pad' => 0,
			'entries' => 0,
		);
	}

	/**
	 * Feed uncompressed bytes.
	 *
	 * @param array  $st      State (by reference).
	 * @param string $data    Bytes.
	 * @param object $handler Object with entry_start( array ), entry_data( string ), entry_end().
	 * @return void
	 */
	public static function feed( array &$st, $data, $handler ) {
		$buf = ( '' !== $st['carry'] ? hex2bin( $st['carry'] ) : '' ) . $data;
		$st['carry'] = '';
		$pos = 0;
		$len = strlen( $buf );

		while ( $pos < $len ) {
			switch ( $st['mode'] ) {
				case 'e':
					return;

				case 'h':
					if ( $len - $pos < 512 ) {
						break 2;
					}
					$h    = substr( $buf, $pos, 512 );
					$pos += 512;
					if ( "\0" === $h[0] && '' === trim( $h, "\0" ) ) {
						++$st['zero'];
						if ( $st['zero'] >= 2 ) {
							$st['mode'] = 'e';
							return;
						}
						break;
					}
					$st['zero'] = 0;
					self::on_header( $st, $h, $handler );
					break;

				case 'x':
					$take = min( $st['remain'], $len - $pos );
					$st['xbuf']   .= substr( $buf, $pos, $take );
					$pos           += $take;
					$st['remain']  -= $take;
					if ( 0 === $st['remain'] ) {
						self::parse_pax( $st );
						$st['mode'] = 'p';
					}
					break;

				case 'd':
					$take = min( $st['remain'], $len - $pos );
					if ( $take > 0 ) {
						$handler->entry_data( substr( $buf, $pos, $take ) );
					}
					$pos          += $take;
					$st['remain'] -= $take;
					if ( 0 === $st['remain'] ) {
						$handler->entry_end();
						$st['mode'] = 'p';
					}
					break;

				case 's':
					$take          = min( $st['remain'], $len - $pos );
					$pos          += $take;
					$st['remain'] -= $take;
					if ( 0 === $st['remain'] ) {
						$st['mode'] = 'p';
					}
					break;

				case 'p':
					$take        = min( $st['pad'], $len - $pos );
					$pos        += $take;
					$st['pad']  -= $take;
					if ( 0 === $st['pad'] ) {
						$st['mode'] = 'h';
					}
					break;
			}
		}
		if ( $pos < $len ) {
			$st['carry'] = bin2hex( substr( $buf, $pos ) );
		}
	}

	/**
	 * Handle a 512-byte header.
	 *
	 * @param array  $st      State.
	 * @param string $h       Header.
	 * @param object $handler Handler.
	 * @return void
	 */
	private static function on_header( array &$st, $h, $handler ) {
		// Verify checksum.
		$stored = octdec( trim( substr( $h, 148, 8 ), "\0 " ) );
		$sum    = 0;
		$tmp    = substr( $h, 0, 148 ) . '        ' . substr( $h, 156 );
		for ( $i = 0; $i < 512; $i++ ) {
			$sum += ord( $tmp[ $i ] );
		}
		if ( $stored !== $sum ) {
			throw new Package_Exception( 'The package is corrupt (an archive header failed its checksum).', 'Download or export the package again.' );
		}
		$type = $h[156];
		$f    = substr( $h, 124, 12 );
		if ( ord( $f[0] ) & 0x80 ) {
			$u    = unpack( 'J', substr( $f, 4, 8 ) );
			$size = (int) $u[1];
		} else {
			$size = (int) octdec( trim( $f, "\0 " ) );
		}
		$name   = rtrim( substr( $h, 0, 100 ), "\0" );
		$prefix = rtrim( substr( $h, 345, 155 ), "\0" );
		if ( '' !== $prefix ) {
			$name = $prefix . '/' . $name;
		}
		$mtime = (int) octdec( trim( substr( $h, 136, 12 ), "\0 " ) );
		$st['pad'] = ( 512 - ( $size % 512 ) ) % 512;

		if ( 'x' === $type ) {
			if ( $size > 65536 ) {
				throw new Package_Exception( 'The package contains an oversized extended header.' );
			}
			$st['xbuf']   = '';
			$st['remain'] = $size;
			$st['mode']   = $size > 0 ? 'x' : 'p';
			return;
		}
		if ( 'g' === $type ) {
			$st['remain'] = $size;
			$st['mode']   = $size > 0 ? 's' : 'p';
			return;
		}
		if ( '5' === $type ) {
			$st['pax']    = array();
			$st['remain'] = $size;
			$st['mode']   = $size > 0 ? 's' : 'p';
			return;
		}
		if ( '0' !== $type && "\0" !== $type ) {
			throw new Package_Exception( 'The package contains an unsupported entry type (links and special files are not allowed).', 'Only import packages created by Viusoko Migration.' );
		}
		if ( isset( $st['pax']['path'] ) ) {
			$name = $st['pax']['path'];
		}
		if ( isset( $st['pax']['size'] ) ) {
			$size      = (int) $st['pax']['size'];
			$st['pad'] = ( 512 - ( $size % 512 ) ) % 512;
		}
		if ( isset( $st['pax']['mtime'] ) ) {
			$mtime = (int) $st['pax']['mtime'];
		}
		$st['pax'] = array();
		++$st['entries'];

		$handler->entry_start(
			array(
				'path'  => $name,
				'size'  => $size,
				'mtime' => $mtime,
			)
		);
		$st['remain'] = $size;
		if ( 0 === $size ) {
			$handler->entry_end();
			$st['mode'] = 'h';
			$st['pad']  = 0;
		} else {
			$st['mode'] = 'd';
		}
	}

	/**
	 * Parse buffered PAX records.
	 *
	 * @param array $st State.
	 * @return void
	 */
	private static function parse_pax( array &$st ) {
		$data = $st['xbuf'];
		$pos  = 0;
		$out  = array();
		while ( $pos < strlen( $data ) ) {
			$sp = strpos( $data, ' ', $pos );
			if ( false === $sp ) {
				break;
			}
			$len = (int) substr( $data, $pos, $sp - $pos );
			if ( $len <= 0 || $pos + $len > strlen( $data ) ) {
				break;
			}
			$rec = substr( $data, $sp + 1, $len - ( $sp - $pos ) - 2 );
			$eq  = strpos( $rec, '=' );
			if ( false !== $eq ) {
				$out[ substr( $rec, 0, $eq ) ] = substr( $rec, $eq + 1 );
			}
			$pos += $len;
		}
		$st['pax']  = $out;
		$st['xbuf'] = '';
	}
}
