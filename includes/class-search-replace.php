<?php
/**
 * Serialisation-aware search and replace.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Replaces strings inside PHP-serialised data by *parsing* it and recomputing
 * every string length, never by naive SQL REPLACE(). The parser works on the
 * serialised text itself and does not call unserialize(), so hostile payloads
 * can never instantiate objects. Nested serialised strings are handled
 * recursively, and JSON (for example Elementor data) is covered by also
 * replacing the JSON-escaped and URL-encoded forms of each search string.
 */
final class Search_Replace {

	const MAX_DEPTH = 64;

	/** @var int Count of values left alone because they looked serialised but could not be parsed. */
	public static $unparsed = 0;

	/**
	 * Build the strtr() map for a list of [old => new] URL pairs.
	 *
	 * @param array $pairs     List of [old, new] URLs.
	 * @param bool  $www_equiv Treat www and non-www as the same site.
	 * @return array old => new, including variants.
	 */
	public static function url_map( array $pairs, $www_equiv = true ) {
		$map = array();
		foreach ( $pairs as $pair ) {
			list( $old, $new ) = $pair;
			$old = rtrim( (string) $old, '/' );
			$new = rtrim( (string) $new, '/' );
			if ( '' === $old || '' === $new || $old === $new ) {
				continue;
			}
			$po = wp_parse_url( $old );
			$pn = wp_parse_url( $new );
			if ( empty( $po['host'] ) || empty( $pn['host'] ) ) {
				$map[ $old ] = $new;
				continue;
			}
			$o_host = $po['host'] . ( isset( $po['port'] ) ? ':' . $po['port'] : '' );
			$n_host = $pn['host'] . ( isset( $pn['port'] ) ? ':' . $pn['port'] : '' );
			$o_path = $po['path'] ?? '';
			$n_path = $pn['path'] ?? '';
			$n_sch  = $pn['scheme'] ?? 'http';
			$hosts  = array( $o_host );
			if ( $www_equiv ) {
				$hosts[] = 0 === strpos( $o_host, 'www.' ) ? substr( $o_host, 4 ) : 'www.' . $o_host;
			}
			foreach ( array_unique( $hosts ) as $h ) {
				foreach ( array( 'http', 'https' ) as $sch ) {
					$map[ $sch . '://' . $h . $o_path ] = $n_sch . '://' . $n_host . $n_path;
				}
				$map[ '//' . $h . $o_path ] = '//' . $n_host . $n_path;
			}
		}
		return self::expand( $map );
	}

	/**
	 * Add JSON-escaped and URL-encoded variants.
	 *
	 * @param array $map Map.
	 * @return array
	 */
	public static function expand( array $map ) {
		$out = $map;
		foreach ( $map as $k => $v ) {
			$out[ str_replace( '/', '\\/', $k ) ] = str_replace( '/', '\\/', $v );
			$out[ rawurlencode( $k ) ]            = rawurlencode( $v );
		}
		// Longest keys first is handled by strtr, but keep order stable for tests.
		return $out;
	}

	/**
	 * Replace within an arbitrary stored value.
	 *
	 * @param string $v   Value.
	 * @param array  $map Map.
	 * @return string
	 */
	public static function value( $v, array $map ) {
		return self::value_depth( (string) $v, $map, 0 );
	}

	/**
	 * Depth-limited replacement.
	 *
	 * @param string $v     Value.
	 * @param array  $map   Map.
	 * @param int    $depth Depth.
	 * @return string
	 */
	private static function value_depth( $v, array $map, $depth ) {
		if ( strlen( $v ) < 4 || $depth > self::MAX_DEPTH ) {
			return $v;
		}
		if ( strtr( $v, $map ) === $v ) {
			return $v; // Nothing to do (also cheap for large values).
		}
		if ( preg_match( '/^(?:a|O|s|i|d|b|C|E):\d*[:;]/', $v ) || 'N;' === $v ) {
			$i   = 0;
			$out = self::walk( $v, $i, $map, $depth );
			if ( null !== $out && $i === strlen( $v ) ) {
				return $out;
			}
			if ( preg_match( '/^(?:a|O|C):\d+:/', $v ) ) {
				++self::$unparsed;
				return $v; // Looks serialised but is not parseable: leave untouched rather than corrupt.
			}
		}
		return strtr( $v, $map );
	}

	/**
	 * Parse one serialised value starting at $i and return its rewritten text.
	 *
	 * @param string $s     Serialised text.
	 * @param int    $i     Position (by reference).
	 * @param array  $map   Map.
	 * @param int    $depth Depth.
	 * @return string|null
	 */
	private static function walk( $s, &$i, array $map, $depth ) {
		if ( $depth > self::MAX_DEPTH || $i >= strlen( $s ) ) {
			return null;
		}
		$c = $s[ $i ];
		switch ( $c ) {
			case 'N':
				if ( ';' !== ( $s[ $i + 1 ] ?? '' ) ) {
					return null;
				}
				$i += 2;
				return 'N;';

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$e = strpos( $s, ';', $i );
				if ( false === $e || ':' !== ( $s[ $i + 1 ] ?? '' ) ) {
					return null;
				}
				$t  = substr( $s, $i, $e - $i + 1 );
				$i  = $e + 1;
				return $t;

			case 's':
				$raw = self::read_string( $s, $i );
				if ( null === $raw ) {
					return null;
				}
				if ( ';' !== ( $s[ $i ] ?? '' ) ) {
					return null;
				}
				++$i;
				$new = self::value_depth( $raw, $map, $depth + 1 );
				return 's:' . strlen( $new ) . ':"' . $new . '";';

			case 'E':
				$raw = self::read_string( $s, $i );
				if ( null === $raw || ';' !== ( $s[ $i ] ?? '' ) ) {
					return null;
				}
				++$i;
				return 'E:' . strlen( $raw ) . ':"' . $raw . '";';

			case 'a':
				$p = strpos( $s, ':', $i + 2 );
				if ( false === $p || ':' !== ( $s[ $i + 1 ] ?? '' ) ) {
					return null;
				}
				$n = (int) substr( $s, $i + 2, $p - $i - 2 );
				if ( '{' !== ( $s[ $p + 1 ] ?? '' ) ) {
					return null;
				}
				$i   = $p + 2;
				$out = 'a:' . $n . ':{';
				for ( $k = 0; $k < $n * 2; $k++ ) {
					$part = self::walk( $s, $i, $map, $depth + 1 );
					if ( null === $part ) {
						return null;
					}
					$out .= $part;
				}
				if ( '}' !== ( $s[ $i ] ?? '' ) ) {
					return null;
				}
				++$i;
				return $out . '}';

			case 'O':
				$cls = self::read_string( $s, $i );
				if ( null === $cls || ':' !== ( $s[ $i ] ?? '' ) ) {
					return null;
				}
				++$i;
				$p = strpos( $s, ':', $i );
				if ( false === $p ) {
					return null;
				}
				$n = (int) substr( $s, $i, $p - $i );
				if ( '{' !== ( $s[ $p + 1 ] ?? '' ) ) {
					return null;
				}
				$i   = $p + 2;
				$out = 'O:' . strlen( $cls ) . ':"' . $cls . '":' . $n . ':{';
				for ( $k = 0; $k < $n; $k++ ) {
					// Property names are copied verbatim.
					$key = self::read_string( $s, $i );
					if ( null === $key || ';' !== ( $s[ $i ] ?? '' ) ) {
						// Property names may also be integers.
						return null;
					}
					++$i;
					$val = self::walk( $s, $i, $map, $depth + 1 );
					if ( null === $val ) {
						return null;
					}
					$out .= 's:' . strlen( $key ) . ':"' . $key . '";' . $val;
				}
				if ( '}' !== ( $s[ $i ] ?? '' ) ) {
					return null;
				}
				++$i;
				return $out . '}';

			case 'C':
				$cls = self::read_string( $s, $i );
				if ( null === $cls || ':' !== ( $s[ $i ] ?? '' ) ) {
					return null;
				}
				++$i;
				$p = strpos( $s, ':', $i );
				if ( false === $p || '{' !== ( $s[ $p + 1 ] ?? '' ) ) {
					return null;
				}
				$dl = (int) substr( $s, $i, $p - $i );
				$st = $p + 2;
				if ( '}' !== ( $s[ $st + $dl ] ?? '' ) ) {
					return null;
				}
				$text = 'C:' . strlen( $cls ) . ':"' . $cls . '":' . $dl . ':{' . substr( $s, $st, $dl ) . '}';
				$i    = $st + $dl + 1;
				return $text;
		}
		return null;
	}

	/**
	 * Read a length-prefixed string token "X:LEN:"...""; leaves $i after the closing quote.
	 *
	 * @param string $s Text.
	 * @param int    $i Position at the type letter (by reference).
	 * @return string|null
	 */
	private static function read_string( $s, &$i ) {
		if ( ':' !== ( $s[ $i + 1 ] ?? '' ) ) {
			return null;
		}
		$p = strpos( $s, ':', $i + 2 );
		if ( false === $p ) {
			return null;
		}
		$len = (int) substr( $s, $i + 2, $p - $i - 2 );
		if ( '"' !== ( $s[ $p + 1 ] ?? '' ) ) {
			return null;
		}
		$start = $p + 2;
		if ( '"' !== ( $s[ $start + $len ] ?? '' ) || $start + $len >= strlen( $s ) ) {
			return null;
		}
		$i = $start + $len + 1;
		return substr( $s, $start, $len );
	}
}
