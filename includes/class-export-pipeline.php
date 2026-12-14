<?php
/**
 * Export / backup pipeline.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Phases: prepare, requirements, scan, database, files, package, verify, complete.
 * Every phase is resumable: it reads its state from the job, does work until the
 * deadline, and saves a consistent checkpoint.
 */
final class Export_Pipeline {

	/** @var Job */
	private $job;
	/** @var string export|recovery */
	private $ctx;
	/** @var array */
	private $o;
	/** @var array */
	private $ps;
	/** @var \HashContext|null */
	private $hctx = null;
	/** @var float */
	private $last_ckpt = 0.0;

	/**
	 * Constructor.
	 *
	 * @param Job    $job Job.
	 * @param string $ctx Context key.
	 */
	public function __construct( Job $job, $ctx = 'export' ) {
		$this->job = $job;
		$this->ctx = $ctx;
		$this->o   = 'export' === $ctx ? $job->s['options'] : $job->s['options']['recovery'];
		if ( ! isset( $job->s['phase_state'][ $ctx ] ) ) {
			$job->s['phase_state'][ $ctx ] = array();
		}
		$this->ps =& $job->s['phase_state'][ $ctx ];
	}

	/**
	 * Normalise user input into export options.
	 *
	 * @param array $in Raw input.
	 * @return array
	 */
	public static function normalize( array $in ) {
		$type = isset( $in['type'] ) && in_array( $in['type'], array( 'full', 'database', 'files', 'custom' ), true ) ? $in['type'] : 'full';
		$o    = array(
			'type'             => $type,
			'purpose'          => in_array( $in['purpose'] ?? '', array( 'export', 'backup', 'recovery' ), true ) ? $in['purpose'] : 'export',
			'components'       => Components::keys(),
			'folders'          => array(),
			'tables'           => null,
			'include_other_tables' => ! empty( $in['include_other_tables'] ),
			'exclude_dirs'     => array(),
			'exclude_tables'   => array(),
			'label'            => isset( $in['label'] ) ? sanitize_text_field( (string) $in['label'] ) : '',
		);
		if ( isset( $in['components'] ) && is_array( $in['components'] ) ) {
			$o['components'] = array_values( array_intersect( Components::keys(), $in['components'] ) );
		}
		if ( isset( $in['include_core'] ) && ! $in['include_core'] ) {
			$o['components'] = array_values( array_diff( $o['components'], array( 'core' ) ) );
		}
		foreach ( array( 'exclude_dirs', 'exclude_tables' ) as $k ) {
			if ( ! empty( $in[ $k ] ) ) {
				$list = is_array( $in[ $k ] ) ? $in[ $k ] : preg_split( '/\r\n|\r|\n/', (string) $in[ $k ] );
				foreach ( $list as $l ) {
					$l = trim( sanitize_text_field( (string) $l ) );
					if ( '' !== $l ) {
						$o[ $k ][] = $l;
					}
				}
			}
		}
		switch ( $type ) {
			case 'full':
				$o['include_db']    = true;
				$o['include_files'] = true;
				break;
			case 'database':
				$o['include_db']    = true;
				$o['include_files'] = false;
				break;
			case 'files':
				$o['include_db']    = false;
				$o['include_files'] = true;
				break;
			default:
				$folders = array();
				foreach ( (array) ( $in['folders'] ?? array() ) as $f ) {
					$c = Util::clean_archive_path( (string) $f );
					if ( $c ) {
						$folders[] = $c;
					}
				}
				$tables = array();
				foreach ( (array) ( $in['tables'] ?? array() ) as $t ) {
					if ( is_string( $t ) && preg_match( '/^[A-Za-z0-9_$]{1,64}$/', $t ) ) {
						$tables[] = $t;
					}
				}
				$o['folders']       = $folders;
				$o['tables']        = $tables;
				$o['include_db']    = (bool) $tables;
				$o['include_files'] = (bool) $folders;
		}
		return $o;
	}

	/**
	 * Phase list for options.
	 *
	 * @param array $o Normalised options.
	 * @return array[]
	 */
	public static function phases( array $o ) {
		return array(
			array( 'prepare', 1 ),
			array( 'requirements', 1 ),
			array( 'scan', $o['include_files'] ? 6 : 0.01 ),
			array( 'database', $o['include_db'] ? 10 : 0.01 ),
			array( 'files', $o['include_files'] ? 40 : 0.01 ),
			array( 'package', 6 ),
			array( 'verify', 12 ),
			array( 'complete', 1 ),
		);
	}

	/**
	 * Dispatch a phase.
	 *
	 * @param string $key      Phase key.
	 * @param float  $deadline Deadline.
	 * @return string done|more|skip
	 */
	public function run_phase( $key, $deadline ) {
		switch ( $key ) {
			case 'prepare':
				return $this->step_prepare();
			case 'requirements':
				return $this->step_requirements();
			case 'scan':
				return $this->step_scan( $deadline );
			case 'database':
				return $this->step_database( $deadline );
			case 'files':
				return $this->step_files( $deadline );
			case 'package':
				return $this->step_package( $deadline );
			case 'verify':
				return $this->step_verify( $deadline );
			case 'complete':
				return $this->step_complete();
		}
		throw new Package_Exception( 'Unknown stage: ' . $key ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
	}

	/**
	 * Package info (final path etc.).
	 *
	 * @return array
	 */
	public function pkg() {
		return $this->ps['pkg'] ?? array();
	}

	/**
	 * Estimated bytes for the files / db parts (known after scan/prepare).
	 *
	 * @return array
	 */
	public function totals() {
		return array(
			'files_bytes' => (int) ( $this->ps['scan']['bytes'] ?? 0 ),
			'files_count' => (int) ( $this->ps['scan']['files'] ?? 0 ),
			'db_bytes'    => (int) ( $this->ps['db_total'] ?? 0 ),
		);
	}

	/**
	 * Real completion fraction (0-1) of one step, from its own counters.
	 *
	 * @param string $key Step key.
	 * @return float
	 */
	public function sub_fraction( $key ) {
		$ps = $this->ps;
		switch ( $key ) {
			case 'scan':
				return isset( $ps['scan']['q_lines'] ) ? min( 1, $ps['scan']['dirs'] / max( 1, $ps['scan']['q_lines'] ) ) : 0;
			case 'database':
				return isset( $ps['db'] ) ? min( 1, ( $ps['db']['done_bytes'] ?? 0 ) / max( 1, $ps['db_total'] ) ) : 0;
			case 'files':
				return isset( $ps['files'] ) ? min( 1, $ps['files']['bytes'] / max( 1, (int) ( $ps['scan']['bytes'] ?? 1 ) ) ) : 0;
			case 'package':
				return isset( $ps['pk'] ) ? ( 'db' === $ps['pk']['stage'] ? 0.3 : 0.8 ) : 0;
			case 'verify':
				$f = $ps['pkg']['final'] ?? '';
				return ( $f && is_file( $f ) && isset( $ps['verify']['reader']['off'] ) ) ? min( 1, $ps['verify']['reader']['off'] / max( 1, filesize( $f ) ) ) : 0;
		}
		return 0;
	}

	/**
	 * Report progress: main jobs use the job meter, recovery just labels the item.
	 *
	 * @param float  $done  Done.
	 * @param float  $total Total.
	 * @param string $item  Item.
	 * @return void
	 */
	private function report( $done, $total, $item = '' ) {
		if ( 'export' === $this->ctx ) {
			$this->job->progress( $done, $total, $item );
		} else {
			$this->job->s['current_item'] = Util::mask( $item );
		}
	}

	/**
	 * Work directory.
	 *
	 * @return string
	 */
	private function work() {
		return $this->ps['work'];
	}

	/**
	 * Prepare.
	 *
	 * @return string
	 */
	private function step_prepare() {
		$job = $this->job;
		$o   = $this->o;
		if ( is_multisite() ) {
			throw new Package_Exception( 'WordPress Multisite networks are not supported yet.', 'Use a single-site WordPress installation.' );
		}
		Storage::ensure();
		$work = $job->s['work_dir'] . ( 'export' === $this->ctx ? '/x' : '/rec' );
		wp_mkdir_p( $work . '/db' );
		Storage::protect( $work );
		$host = (string) wp_parse_url_safe( (string) get_option( 'home' ), 'host' );
		$name = 'viusoko-' . $o['purpose'] . '-' . ( Util::slug( $host ) ?: 'site' ) . '-' . gmdate( 'Ymd-His' ) . '-' . Util::rand_hex( 3 );
		$dir  = Storage::packages_dir();
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		Storage::protect( $dir );
		$this->ps['work'] = $work;
		$this->ps['pkg']  = array(
			'name'  => $name,
			'part'  => $dir . '/' . $name . '.vwm.part',
			'final' => $dir . '/' . $name . '.vwm',
		);
		$this->ps['w']   = 0;
		$this->ps['inv'] = 0;
		$this->ps['hdr'] = false;
		$this->ps['db_total'] = 0;
		$tables = array();
		if ( $o['include_db'] ) {
			$tables = Db::select_tables( $o );
			if ( ! $tables ) {
				throw new Package_Exception( 'No database tables matched your selection.', 'Choose at least one table or a different export type.' );
			}
			$this->ps['db_total'] = array_sum( array_column( $tables, 'bytes' ) );
		}
		Util::write_json( $work . '/tables.json', array( 'tables' => $tables ) );
		$this->ps['ntables'] = count( $tables );
		if ( 'export' === $this->ctx ) {
			$job->s['counters']['tables_total'] = count( $tables );
			$job->s['meta']['package_id']       = $name;
			$job->s['meta']['package_name']     = $name . '.vwm';
		}
		$job->log( sprintf( 'Export type "%s": %d database tables selected.', $o['type'], count( $tables ) ) );
		return 'done';
	}

	/**
	 * Requirements.
	 *
	 * @return string
	 */
	private function step_requirements() {
		if ( ! function_exists( 'gzdeflate' ) || ! function_exists( 'hash_init' ) ) {
			throw new Package_Exception( 'The PHP zlib or hash extension is missing.', 'Ask your host to enable the zlib extension.' );
		}
		$dir  = dirname( $this->ps['pkg']['part'] );
		if ( ! is_writable( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Direct filesystem access is needed on the migration working folders.
			throw new Package_Exception( 'The backup folder is not writable: ' . basename( $dir ), 'Change the folder permissions or choose another Backup location in Settings.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
		}
		$free = Util::disk_free( $dir );
		if ( null !== $free && $free < 25 * 1048576 ) {
			throw new Package_Exception( 'There is not enough free disk space (' . Util::bytes( $free ) . ' available).', 'Free up disk space or delete old backups, then retry.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
		}
		$lim = Util::ini_bytes( ini_get( 'memory_limit' ) );
		if ( $lim > 0 && $lim < 64 * 1048576 ) {
			$this->job->log( 'PHP memory_limit is low (' . Util::bytes( $lim ) . '). Processing will use small batches.', 'warn' );
		}
		return 'done';
	}

	/**
	 * Scan files.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_scan( $deadline ) {
		if ( ! $this->o['include_files'] ) {
			return 'skip';
		}
		$scan = new Scanner( $this->work(), new Export_Rules( $this->o ), 'export' === $this->ctx ? $this->job : null );
		if ( empty( $this->ps['scan'] ) ) {
			$this->ps['scan'] = array();
			$scan->init( $this->ps['scan'] );
			$this->job->log( 'Scanning website files.' );
		}
		$done = $scan->run( $this->ps['scan'], $deadline );
		if ( $done ) {
			$s = $this->ps['scan'];
			$this->job->log( sprintf( 'Scan complete: %d files, %s.', $s['files'], Util::bytes( $s['bytes'] ) ) );
			if ( $s['skipped'] || $s['links'] ) {
				$this->job->log( sprintf( 'Skipped %d unreadable items and %d symbolic links.', $s['skipped'], $s['links'] ), 'warn' );
			}
			if ( 'export' === $this->ctx ) {
				$this->job->s['counters']['files_total'] = $s['files'];
				$this->job->s['counters']['bytes_total'] = $s['bytes'] + $this->ps['db_total'];
				$this->reweight();
			}
			return 'done';
		}
		return 'more';
	}

	/**
	 * Reweight stages according to the real workload.
	 *
	 * @return void
	 */
	private function reweight() {
		$fb = (float) ( $this->ps['scan']['bytes'] ?? 0 );
		$db = (float) $this->ps['db_total'];
		$job = $this->job;
		$job->set_weight( 'scan', 2 + ( $this->ps['scan']['files'] ?? 0 ) / 20000 );
		$job->set_weight( 'database', 1 + $db / ( 8 * 1048576 ) );
		$job->set_weight( 'files', 1 + $fb / ( 12 * 1048576 ) );
		$job->set_weight( 'package', 2 + $db / ( 40 * 1048576 ) );
		$job->set_weight( 'verify', 1 + ( $fb * 0.7 + $db ) / ( 40 * 1048576 ) );
	}

	/**
	 * Table list.
	 *
	 * @return array
	 */
	private function tables() {
		$d = Util::read_json( $this->work() . '/tables.json' );
		return $d['tables'] ?? array();
	}

	/**
	 * Export database.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_database( $deadline ) {
		if ( ! $this->o['include_db'] ) {
			return 'skip';
		}
		$tables = $this->tables();
		if ( empty( $this->ps['db'] ) ) {
			$this->ps['db'] = array( 'idx' => 0, 't' => array(), 'done_bytes' => 0, 'rows_done' => 0, 'sizes' => array(), 'rowcounts' => array() );
			if ( 'export' === $this->ctx ) {
				$this->reweight();
			}
		}
		$exp  = new Db_Exporter( $this->job, $this->work() . '/db' );
		$done = $exp->run( $this->ps['db'], $tables, $deadline );
		return $done ? 'done' : 'more';
	}

	/**
	 * Open the package writer, writing the header entry first when needed.
	 *
	 * @return Package_Writer
	 */
	private function open_writer() {
		$level = 'store' === Settings::get( 'archive_format', 'gzip' ) ? 0 : (int) Settings::get( 'compression_level', 6 );
		$w     = new Package_Writer( $this->ps['pkg']['part'], $level );
		$w->open( (int) $this->ps['w'] );
		if ( ! $this->ps['hdr'] ) {
			$hdr = wp_json_encode(
				array(
					'format'          => 'viusoko-package',
					'package_version' => VIUSOKO_WPM_PACKAGE_VERSION,
					'plugin_version'  => VIUSOKO_WPM_VERSION,
					'created_at'      => gmdate( 'c' ),
					'purpose'         => $this->o['purpose'],
					'source_url'      => get_option( 'home' ),
					'site_name'       => get_option( 'blogname' ),
					'wp_version'      => $GLOBALS['wp_version'] ?? '',
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			$w->write( Package_Writer::header( 'package.json', strlen( $hdr ), time() ) . $hdr . Package_Writer::padding( strlen( $hdr ) ) );
			$this->ps['w']   = $w->flush();
			$this->ps['hdr'] = true;
			$this->job->save( true );
		}
		return $w;
	}

	/**
	 * Checkpoint writer, inventory and state.
	 *
	 * @param Package_Writer $w   Writer.
	 * @param array|null     $cur Current entry.
	 * @param bool           $force Force.
	 * @return void
	 */
	private function ckpt( Package_Writer $w, &$cur, $force = false ) {
		$now = microtime( true );
		if ( ! $force && $now - $this->last_ckpt < 2.0 ) {
			return;
		}
		$this->last_ckpt = $now;
		$this->ps['w']   = $w->flush();
		clearstatcache( true, $this->work() . '/inventory.tsv' );
		$this->ps['inv'] = is_file( $this->work() . '/inventory.tsv' ) ? (int) filesize( $this->work() . '/inventory.tsv' ) : 0;
		if ( is_array( $cur ) && $this->hctx ) {
			$cur['ctx_s'] = bin2hex( serialize( $this->hctx ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Restores the hash context saved between steps; allowed classes are restricted.
		}
		$this->job->save( true );
	}

	/**
	 * Copy one file into the package, resumably.
	 *
	 * @param Package_Writer $w        Writer.
	 * @param array          $cur      Entry state.
	 * @param float          $deadline Deadline.
	 * @param callable|null  $on_bytes Called with bytes copied.
	 * @return bool True when the entry is complete.
	 */
	private function copy_entry( Package_Writer $w, array &$cur, $deadline, $on_bytes = null ) {
		if ( empty( $cur['started'] ) ) {
			$w->write( Package_Writer::header( $cur['arch'], $cur['size'], $cur['mtime'] ) );
			$cur['started'] = true;
			$cur['read']    = 0;
			$this->hctx     = hash_init( 'sha256' );
		} elseif ( null === $this->hctx ) {
			$this->hctx = unserialize( hex2bin( $cur['ctx_s'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Restores the hash context saved between steps; allowed classes are restricted.
		}
		$fh    = @fopen( $cur['disk'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		$chunk = max( 65536, (int) Settings::get( 'file_chunk_kb', 1024 ) * 1024 );
		if ( $fh && $cur['read'] > 0 ) {
			fseek( $fh, $cur['read'] );
		}
		if ( ! $fh && empty( $cur['warned'] ) && $cur['size'] > 0 ) {
			$this->job->log( 'File became unreadable during export and was padded: ' . $cur['arch'], 'warn' );
			$cur['warned'] = true;
		}
		while ( $cur['read'] < $cur['size'] ) {
			$want = min( $chunk, $cur['size'] - $cur['read'] );
			$d    = $fh ? fread( $fh, $want ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			if ( false === $d || '' === $d ) {
				if ( empty( $cur['warned'] ) ) {
					$this->job->log( 'File changed while it was being exported: ' . $cur['arch'], 'warn' );
					$cur['warned'] = true;
				}
				$d = str_repeat( "\0", $want );
			}
			hash_update( $this->hctx, $d );
			$w->write( $d );
			$n = strlen( $d );
			$cur['read'] += $n;
			if ( $on_bytes ) {
				$on_bytes( $n );
			}
			$this->ckpt( $w, $cur );
			if ( microtime( true ) >= $deadline && $cur['read'] < $cur['size'] ) {
				if ( $fh ) {
					fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				}
				$this->ckpt( $w, $cur, true );
				return false;
			}
		}
		if ( $fh ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		}
		$w->write( Package_Writer::padding( $cur['size'] ) );
		$cur['sha'] = hash_final( $this->hctx );
		$this->hctx = null;
		return true;
	}

	/**
	 * Compress files into the package.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_files( $deadline ) {
		if ( ! $this->o['include_files'] ) {
			return 'skip';
		}
		$ps =& $this->ps;
		if ( empty( $ps['files'] ) ) {
			$ps['files'] = array( 'off' => 0, 'cur' => null, 'bytes' => 0, 'n' => 0 );
		}
		$f   =& $ps['files'];
		$w   = $this->open_writer();
		$inv = $this->work() . '/inventory.tsv';
		if ( ! file_exists( $inv ) ) {
			file_put_contents( $inv, '' );
		}
		$ih = fopen( $inv, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		ftruncate( $ih, (int) $ps['inv'] );
		fseek( $ih, 0, SEEK_END );
		$lst = fopen( $this->work() . '/files.lst', 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		fseek( $lst, $f['off'] );
		$total = max( 1, (int) $ps['scan']['bytes'] );
		$main  = ( 'export' === $this->ctx );
		$on    = function ( $n ) use ( &$f, $total, $main ) {
			$f['bytes'] += $n;
			if ( $main ) {
				$this->job->s['counters']['bytes_done'] = $f['bytes'] + (int) $this->ps['db_total'];
			}
			$this->report( $f['bytes'], $total, $f['cur']['arch'] ?? '' );
		};
		$result = 'done';
		while ( true ) {
			if ( null === $f['cur'] ) {
				$line = fgets( $lst );
				if ( false === $line ) {
					break;
				}
				$f['off'] = ftell( $lst );
				$p        = explode( "\t", rtrim( $line, "\n" ), 4 );
				if ( count( $p ) < 4 ) {
					continue;
				}
				clearstatcache( true, $p[3] );
				if ( ! is_file( $p[3] ) || ! is_readable( $p[3] ) ) {
					$this->job->log( 'File disappeared before it could be exported: ' . $p[2], 'warn' );
					continue;
				}
				$f['cur'] = array(
					'arch'  => $p[2],
					'disk'  => $p[3],
					'size'  => (int) filesize( $p[3] ),
					'mtime' => (int) $p[1],
				);
			}
			if ( ! $this->copy_entry( $w, $f['cur'], $deadline, $on ) ) {
				$result = 'more';
				break;
			}
			fwrite( $ih, $f['cur']['arch'] . "\t" . $f['cur']['size'] . "\t" . $f['cur']['sha'] . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			fflush( $ih );
			$f['cur'] = null;
			++$f['n'];
			if ( $main ) {
				$this->job->s['counters']['files_done'] = $f['n'];
			}
			$this->ckpt( $w, $f['cur'] );
			if ( microtime( true ) >= $deadline ) {
				$result = 'more';
				break;
			}
		}
		fclose( $ih ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		fclose( $lst ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		$this->ckpt( $w, $f['cur'], true );
		$w->close();
		if ( 'done' === $result ) {
			$this->job->log( sprintf( 'Compressed %d files.', $f['n'] ) );
		}
		return $result;
	}

	/**
	 * Add database dumps, inventory and manifest; finish the archive.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_package( $deadline ) {
		$ps =& $this->ps;
		if ( empty( $ps['pk'] ) ) {
			$ps['pk'] = array( 'stage' => 'db', 'idx' => 0, 'cur' => null );
		}
		$p   =& $ps['pk'];
		$w   = $this->open_writer();
		$inv = $this->work() . '/inventory.tsv';
		if ( ! file_exists( $inv ) ) {
			file_put_contents( $inv, '' );
		}
		$ih = fopen( $inv, 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		ftruncate( $ih, (int) $ps['inv'] );
		fseek( $ih, 0, SEEK_END );
		$tables = $this->tables();
		$sizes  = $ps['db']['sizes'] ?? array();
		$dbtot  = max( 1, (int) array_sum( $sizes ) );
		$copied = (int) ( $p['copied'] ?? 0 );

		if ( 'db' === $p['stage'] ) {
			while ( $p['idx'] < count( $tables ) ) {
				if ( null === $p['cur'] ) {
					$fn   = Db_Exporter::file_name( $p['idx'], $tables[ $p['idx'] ]['name'] );
					$disk = $this->work() . '/db/' . $fn;
					$p['cur'] = array( 'arch' => 'database/' . $fn, 'disk' => $disk, 'size' => (int) filesize( $disk ), 'mtime' => time() );
				}
				$on = function ( $n ) use ( &$p, $dbtot ) {
					$p['copied'] = ( $p['copied'] ?? 0 ) + $n;
					$this->report( $p['copied'], $dbtot, $p['cur']['arch'] ?? '' );
				};
				if ( ! $this->copy_entry( $w, $p['cur'], $deadline, $on ) ) {
					fclose( $ih ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
					$w->close();
					return 'more';
				}
				fwrite( $ih, $p['cur']['arch'] . "\t" . $p['cur']['size'] . "\t" . $p['cur']['sha'] . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				fflush( $ih );
				$p['cur'] = null;
				++$p['idx'];
				$this->ckpt( $w, $p['cur'], true );
				if ( microtime( true ) >= $deadline && $p['idx'] < count( $tables ) ) {
					fclose( $ih ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
					$w->close();
					return 'more';
				}
			}
			$p['stage'] = 'inv';
			$p['cur']   = null;
		}
		fclose( $ih ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.

		if ( 'inv' === $p['stage'] ) {
			if ( null === $p['cur'] ) {
				$p['cur'] = array( 'arch' => 'inventory/files.tsv', 'disk' => $inv, 'size' => (int) filesize( $inv ), 'mtime' => time() );
			}
			if ( ! $this->copy_entry( $w, $p['cur'], $deadline ) ) {
				$w->close();
				return 'more';
			}
			$p['inv_sha'] = $p['cur']['sha'];
			$p['cur']     = null;
			$p['stage']   = 'manifest';
			$this->ckpt( $w, $p['cur'], true );
		}

		if ( 'manifest' === $p['stage'] ) {
			$manifest = $this->build_manifest( $p['inv_sha'] );
			$json     = wp_json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
			$moff     = $w->align();
			$w->write( Package_Writer::header( 'manifest.json', strlen( $json ), time() ) . $json . Package_Writer::padding( strlen( $json ) ) );
			$size = $w->finish( $moff, 0 );
			if ( ! @rename( $ps['pkg']['part'], $ps['pkg']['final'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-volume move; WP_Filesystem::move() deletes the target first.
				throw new Package_Exception( 'The finished package could not be moved into place.', 'Check folder permissions.' );
			}
			$ps['pkg']['size'] = $size;
			$ps['manifest']    = array(
				'files'  => $manifest['inventory']['files_count'],
				'tables' => $manifest['inventory']['tables_count'],
				'bytes'  => $manifest['inventory']['files_bytes'],
				'source' => $manifest['source'],
				'scope'  => $manifest['scope'],
			);
			$p['stage'] = 'done';
			$this->job->log( 'Package written: ' . $ps['pkg']['name'] . '.vwm (' . Util::bytes( $size ) . ').' );
			return 'done';
		}
		$w->close();
		return 'done';
	}

	/**
	 * Build the manifest.
	 *
	 * @param string $inv_sha Inventory checksum.
	 * @return array
	 */
	private function build_manifest( $inv_sha ) {
		global $wpdb, $wp_version;
		$tables = array();
		foreach ( $this->tables() as $i => $t ) {
			$tables[] = array(
				'name'  => $t['name'],
				'entry' => 'database/' . Db_Exporter::file_name( $i, $t['name'] ),
				'rows'  => (int) ( $this->ps['db']['rowcounts'][ $i ] ?? 0 ),
				'bytes' => (int) ( $this->ps['db']['sizes'][ $i ] ?? 0 ),
			);
		}
		$o = $this->o;
		return array(
			'format'          => 'viusoko-package',
			'package_version' => VIUSOKO_WPM_PACKAGE_VERSION,
			'plugin_version'  => VIUSOKO_WPM_VERSION,
			'created_at'      => gmdate( 'c' ),
			'created'         => time(),
			'purpose'         => $o['purpose'],
			'label'           => $o['label'],
			'source'          => array(
				'home_url'     => untrailingslashit( (string) get_option( 'home' ) ),
				'site_url'     => untrailingslashit( (string) get_option( 'siteurl' ) ),
				'site_name'    => (string) get_option( 'blogname' ),
				'abspath'      => Components::abspath(),
				'content_dir'  => Components::content(),
				'wp_version'   => $wp_version,
				'php_version'  => PHP_VERSION,
				'locale'       => (string) get_option( 'WPLANG', 'en_US' ),
				'multisite'    => false,
				'db'           => array(
					'prefix'    => $wpdb->base_prefix,
					'charset'   => $wpdb->charset,
					'collation' => $wpdb->collate,
					'server'    => $wpdb->db_version(),
					'name'      => DB_NAME,
				),
			),
			'scope'           => array(
				'type'          => $o['type'],
				'include_db'    => $o['include_db'],
				'include_files' => $o['include_files'],
				'components'    => $o['include_files'] ? ( 'custom' === $o['type'] ? array() : $o['components'] ) : array(),
				'folders'       => $o['folders'],
				'wp_config'     => false,
				'exclusions'    => array(
					'dirs'  => array_merge( Components::default_exclude_dirs(), Settings::lines( 'excluded_dirs' ), $o['exclude_dirs'] ),
					'globs' => Components::default_exclude_globs(),
				),
			),
			'inventory'       => array(
				'files_count'   => (int) ( $this->ps['files']['n'] ?? 0 ),
				'files_bytes'   => (int) ( $this->ps['files']['bytes'] ?? 0 ),
				'tables_count'  => count( $tables ),
				'tables'        => $tables,
			),
			'checksums'       => array(
				'algorithm'        => 'sha256',
				'inventory_sha256' => $inv_sha,
			),
		);
	}

	/**
	 * Verify the written package.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_verify( $deadline ) {
		if ( empty( $this->ps['verify'] ) ) {
			$this->ps['verify'] = array();
		}
		$done = Verifier::run( $this->job, $this->ps['verify'], $this->ps['pkg']['final'], $this->work(), $deadline );
		if ( 'export' !== $this->ctx ) {
			$this->job->s['current_item'] = '';
		}
		return $done ? 'done' : 'more';
	}

	/**
	 * Finish: sidecar file, result, cleanup.
	 *
	 * @return string
	 */
	private function step_complete() {
		$ps  = $this->ps;
		$res = $ps['verify']['result'] ?? null;
		if ( ! $res ) {
			throw new Package_Exception( 'Package verification did not complete.' );
		}
		$final   = $ps['pkg']['final'];
		$man     = $res['manifest'];
		$sidecar = array(
			'id'         => $ps['pkg']['name'],
			'file'       => basename( $final ),
			'purpose'    => $this->o['purpose'],
			'size'       => (int) filesize( $final ),
			'sha256'     => $res['package_sha256'],
			'created'    => (int) ( $man['created'] ?? time() ),
			'label'      => $this->o['label'],
			'status'     => 'ok',
			'source_url' => $man['source']['home_url'] ?? '',
			'wp_version' => $man['source']['wp_version'] ?? '',
			'scope'      => $man['scope']['type'] ?? '',
			'files'      => $man['inventory']['files_count'] ?? 0,
			'tables'     => $man['inventory']['tables_count'] ?? 0,
			'bytes'      => $man['inventory']['files_bytes'] ?? 0,
		);
		Util::write_json( $final . '.json', $sidecar );
		$this->ps['result'] = $sidecar;
		if ( Settings::get( 'auto_cleanup', 1 ) || 'recovery' === $this->ctx ) {
			Util::rrmdir( $this->work() );
		}
		if ( 'export' === $this->ctx ) {
			$this->job->s['result'] = array(
				'package_id'   => $sidecar['id'],
				'package_size' => $sidecar['size'],
				'sha256'       => $sidecar['sha256'],
				'files'        => $sidecar['files'],
				'tables'       => $sidecar['tables'],
				'purpose'      => $sidecar['purpose'],
			);
			$this->job->s['meta']['package_size'] = $sidecar['size'];
			$this->job->s['meta']['source_url']   = $sidecar['source_url'];
			$this->job->s['meta']['dest_url']     = $sidecar['source_url'];
		}
		return 'done';
	}
}

/**
 * parse_url wrapper that exists in SHORTINIT.
 *
 * @param string $url URL.
 * @param string $key Component.
 * @return mixed
 */
function wp_parse_url_safe( $url, $key ) {
	$p = wp_parse_url( $url );
	return is_array( $p ) && isset( $p[ $key ] ) ? $p[ $key ] : '';
}
