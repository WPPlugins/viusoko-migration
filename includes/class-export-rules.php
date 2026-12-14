<?php
/**
 * Export inclusion/exclusion rules.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decides which directories and files go into a package.
 */
final class Export_Rules {

	/** @var string[] Component keys to include. */
	private $components;
	/** @var string[] Selected archive folders (custom mode). */
	private $folders = array();
	/** @var bool */
	private $custom = false;
	/** @var string[] Excluded archive path prefixes. */
	private $ex_dirs = array();
	/** @var string[] Excluded name globs. */
	private $ex_globs;
	/** @var string */
	private $content_arch = 'files/wp-content';

	/**
	 * Constructor.
	 *
	 * @param array $o Normalised export options.
	 */
	public function __construct( array $o ) {
		$this->components = isset( $o['components'] ) ? (array) $o['components'] : Components::keys();
		$this->custom     = ( 'custom' === ( $o['type'] ?? '' ) );
		foreach ( (array) ( $o['folders'] ?? array() ) as $f ) {
			$f = Util::clean_archive_path( (string) $f );
			if ( $f ) {
				$this->folders[] = 'files/' . $f;
			}
		}
		$dirs           = array_merge( Components::default_exclude_dirs(), Settings::lines( 'excluded_dirs' ), (array) ( $o['exclude_dirs'] ?? array() ) );
		foreach ( $dirs as $d ) {
			$d = Util::clean_archive_path( (string) $d );
			if ( $d ) {
				$this->ex_dirs[] = 'files/' . $d;
			}
		}
		// Never package our own storage or the configured backup folder.
		$storage = Components::to_arch( Storage::root() );
		if ( $storage ) {
			$this->ex_dirs[] = $storage;
		}
		$pk = Components::to_arch( Storage::packages_dir() );
		if ( $pk ) {
			$this->ex_dirs[] = $pk;
		}
		$tmp = (string) Settings::get( 'temp_dir', '' );
		if ( '' !== $tmp && ( $t = Components::to_arch( $tmp ) ) ) {
			$this->ex_dirs[] = $t;
		}
		$this->ex_globs = Components::default_exclude_globs();
	}

	/**
	 * Is this archive directory excluded outright?
	 *
	 * @param string $arch Archive path.
	 * @return bool
	 */
	private function excluded_dir( $arch ) {
		foreach ( $this->ex_dirs as $p ) {
			if ( $arch === $p || 0 === strpos( $arch, $p . '/' ) ) {
				return true;
			}
		}
		$base = basename( $arch );
		if ( 0 === strpos( $base, 'viusoko-wpm-' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Is a path inside, or an ancestor of, a selected folder?
	 *
	 * @param string $arch Archive path.
	 * @return array [within, ancestor]
	 */
	private function relation( $arch ) {
		$within   = false;
		$ancestor = false;
		foreach ( $this->folders as $f ) {
			if ( $arch === $f || 0 === strpos( $arch, $f . '/' ) ) {
				$within = true;
			}
			if ( 0 === strpos( $f . '/', $arch . '/' ) ) {
				$ancestor = true;
			}
		}
		return array( $within, $ancestor );
	}

	/**
	 * Should the scanner descend into this directory?
	 *
	 * @param string $arch Archive path of the directory.
	 * @return bool
	 */
	public function include_dir( $arch ) {
		if ( 'files' === $arch ) {
			return true;
		}
		if ( $this->excluded_dir( $arch ) ) {
			return false;
		}
		if ( $this->custom ) {
			list( $within, $ancestor ) = $this->relation( $arch );
			return $within || $ancestor;
		}
		if ( $arch === $this->content_arch ) {
			return true;
		}
		return in_array( Components::of( $arch ), $this->components, true );
	}

	/**
	 * Should this file be packaged?
	 *
	 * @param string $arch Archive path of the file.
	 * @param string $base Basename.
	 * @return bool
	 */
	public function include_file( $arch, $base ) {
		if ( Util::match_any( $base, $this->ex_globs ) ) {
			return false;
		}
		// Never package wp-config.php: it holds the database password and the authentication keys and salts.
		if ( 'files/wp-config.php' === $arch || 'wp-config.php' === $base ) {
			return false;
		}
		if ( $this->custom ) {
			list( $within ) = $this->relation( $arch );
			return $within;
		}
		return in_array( Components::of( $arch ), $this->components, true );
	}
}
