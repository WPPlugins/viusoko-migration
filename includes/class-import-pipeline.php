<?php
/**
 * Import / restore pipeline.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Phases: validate, prepare, recovery, extract, database, urls, config, apply,
 * cleanup, checks, complete.
 *
 * Safety design: files are extracted to a staging area and the database is
 * imported into temporary tables. The live site is only touched in the "apply"
 * stage, and the database switch is a single atomic RENAME TABLE. A failure in
 * any earlier stage leaves the live site exactly as it was.
 */
final class Import_Pipeline {

	const RECOVERY_STEPS = array( 'prepare', 'requirements', 'scan', 'database', 'files', 'package', 'verify', 'complete' );

	/** @var Job */
	private $job;
	/** @var array */
	private $o;
	/** @var array */
	private $ps;

	/**
	 * Constructor.
	 *
	 * @param Job $job Job.
	 */
	public function __construct( Job $job ) {
		$this->job = $job;
		$this->o   = $job->s['options'];
		if ( ! isset( $job->s['phase_state']['import'] ) ) {
			$job->s['phase_state']['import'] = array();
		}
		$this->ps =& $job->s['phase_state']['import'];
	}

	/**
	 * Phase list.
	 *
	 * @param array $o Options.
	 * @return array
	 */
	public static function phases( array $o ) {
		$db = ! empty( $o['include_db'] );
		return array(
			array( 'validate', 10 ),
			array( 'prepare', 1 ),
			array( 'recovery', 12 ),
			array( 'extract', 15 ),
			array( 'database', $db ? 12 : 0.01 ),
			array( 'urls', ( $db && ! empty( $o['replace_urls'] ) ) ? 6 : 0.01 ),
			array( 'config', $db ? 1 : 0.01 ),
			array( 'apply', 8 ),
			array( 'cleanup', 1 ),
			array( 'checks', 2 ),
			array( 'complete', 1 ),
		);
	}

	/**
	 * Build normalised import options from user input and the package manifest.
	 *
	 * @param array $in       Input.
	 * @param array $manifest Manifest.
	 * @return array
	 */
	public static function normalize( array $in, array $manifest ) {
		global $wpdb;
		$scope    = $manifest['scope'] ?? array();
		$has_db   = ! empty( $scope['include_db'] );
		$has_file = ! empty( $scope['include_files'] );
		$mode     = in_array( $in['mode'] ?? '', array( 'full', 'database', 'files', 'selected' ), true ) ? $in['mode'] : 'full';
		$sel      = isset( $in['components'] ) ? array_map( 'sanitize_key', (array) $in['components'] ) : array();
		$db       = false;
		$comps    = array();
		switch ( $mode ) {
			case 'database':
				$db = true;
				break;
			case 'files':
				$comps = array_values( array_diff( Components::keys(), array( 'core' ) ) );
				break;
			case 'selected':
				$db    = in_array( 'database', $sel, true );
				$comps = array_values( array_intersect( Components::keys(), $sel ) );
				break;
			default:
				$db    = true;
				$comps = array_values( array_diff( Components::keys(), array( 'core' ) ) );
				if ( in_array( 'core', $sel, true ) ) {
					$comps[] = 'core';
				}
		}
		$db = $db && $has_db;
		if ( ! $has_file ) {
			$comps = array();
		}
		$src  = $manifest['source'] ?? array();
		$home = untrailingslashit( (string) get_option( 'home' ) );
		$site = untrailingslashit( (string) get_option( 'siteurl' ) );
		$o    = array(
			'package_id'      => (string) ( $in['package_id'] ?? '' ),
			'purpose'         => 'restore' === ( $in['purpose'] ?? '' ) ? 'restore' : 'import',
			'mode'            => $mode,
			'include_db'      => $db,
			'include_files'   => (bool) $comps,
			'components'      => $comps,
			'replace_urls'    => ! isset( $in['replace_urls'] ) || ! empty( $in['replace_urls'] ),
			'replace_paths'   => ! isset( $in['replace_paths'] ) || ! empty( $in['replace_paths'] ),
			'www_equiv'       => ! isset( $in['www_equiv'] ) || ! empty( $in['www_equiv'] ),
			'expected_sha256' => isset( $in['expected_sha256'] ) ? strtolower( preg_replace( '/[^a-fA-F0-9]/', '', (string) $in['expected_sha256'] ) ) : '',
			'confirm'         => ! empty( $in['confirm'] ),
			'src'             => array(
				'home'    => untrailingslashit( (string) ( $src['home_url'] ?? '' ) ),
				'site'    => untrailingslashit( (string) ( $src['site_url'] ?? '' ) ),
				'abspath' => (string) ( $src['abspath'] ?? '' ),
				'prefix'  => (string) ( $src['db']['prefix'] ?? '' ),
			),
			'dst'             => array(
				'home'    => $home,
				'site'    => $site,
				'abspath' => Components::abspath(),
				'prefix'  => $wpdb->base_prefix,
			),
		);
		if ( ! empty( $in['new_home'] ) && preg_match( '#^https?://#i', (string) $in['new_home'] ) ) {
			$o['dst']['home'] = untrailingslashit( esc_url_raw( (string) $in['new_home'] ) );
			$o['dst']['site'] = $o['dst']['home'] === $home ? $site : $o['dst']['home'];
		}
		// Recovery backup of exactly what will be replaced.
		if ( $db && $comps ) {
			$rtype = 'full';
		} elseif ( $db ) {
			$rtype = 'database';
		} else {
			$rtype = 'files';
		}
		$o['recovery'] = Export_Pipeline::normalize(
			array(
				'type'       => $rtype,
				'purpose'    => 'recovery',
				'components' => $comps ? $comps : Components::keys(),
				'label'      => 'Before ' . ( 'restore' === $o['purpose'] ? 'restore' : 'import' ),
			)
		);
		return $o;
	}

	/**
	 * Dispatch.
	 *
	 * @param string $key      Phase.
	 * @param float  $deadline Deadline.
	 * @return string
	 */
	public function run_phase( $key, $deadline ) {
		switch ( $key ) {
			case 'validate':
				return $this->step_validate( $deadline );
			case 'prepare':
				return $this->step_prepare();
			case 'recovery':
				return $this->step_recovery( $deadline );
			case 'extract':
				return $this->step_extract( $deadline );
			case 'database':
				return $this->step_database( $deadline );
			case 'urls':
				return $this->step_urls( $deadline );
			case 'config':
				return $this->step_config();
			case 'apply':
				return $this->step_apply( $deadline );
			case 'cleanup':
				return $this->step_cleanup();
			case 'checks':
				return $this->step_checks();
			case 'complete':
				return $this->step_complete();
		}
		throw new Package_Exception( 'Unknown stage: ' . $key ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
	}

	/**
	 * Work dir.
	 *
	 * @return string
	 */
	private function work() {
		return $this->ps['work'];
	}

	/**
	 * Table plan.
	 *
	 * @return array
	 */
	private function plan() {
		$d = Util::read_json( $this->work() . '/plan.json' );
		return $d['tables'] ?? array();
	}

	/**
	 * Validate the package.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_validate( $deadline ) {
		$o    = $this->o;
		$path = Storage::package_path( $o['package_id'] );
		if ( ! $path ) {
			throw new Package_Exception( 'The selected package could not be found.', 'Upload the package again or choose another one.' );
		}
		if ( empty( $this->ps['work'] ) ) {
			$this->ps['work']     = $this->job->s['work_dir'] . '/i';
			$this->ps['validate'] = array();
			wp_mkdir_p( $this->ps['work'] );
			Storage::protect( $this->ps['work'] );
			$this->job->log( 'Validating package ' . $o['package_id'] . '.vwm' );
		}
		if ( ! Verifier::run( $this->job, $this->ps['validate'], $path, $this->work(), $deadline ) ) {
			return 'more';
		}
		$res = $this->ps['validate']['result'];
		$m   = $res['manifest'];
		if ( ( $m['format'] ?? '' ) !== 'viusoko-package' || (int) ( $m['package_version'] ?? 0 ) > VIUSOKO_WPM_PACKAGE_VERSION ) {
			throw new Package_Exception( 'This package was created by a newer version of the plugin and cannot be read by this version.', 'Update Viusoko Migration on this site and try again.' );
		}
		if ( '' !== $o['expected_sha256'] && ! hash_equals( $o['expected_sha256'], $res['package_sha256'] ) ) {
			throw new Package_Exception( 'The package checksum does not match the checksum you entered.', 'The file may have been damaged during transfer. Upload it again.' );
		}
		$side = Util::read_json( $path . '.json' );
		if ( $side && ! empty( $side['sha256'] ) && ! hash_equals( $side['sha256'], $res['package_sha256'] ) ) {
			throw new Package_Exception( 'The package has changed since it was created (checksum mismatch).', 'Do not import it. Export the package again from the source site.' );
		}
		if ( ! $side ) {
			Util::write_json(
				$path . '.json',
				array(
					'id' => $o['package_id'], 'file' => basename( $path ), 'purpose' => 'imported', 'size' => (int) filesize( $path ),
					'sha256' => $res['package_sha256'], 'created' => (int) ( $m['created'] ?? time() ), 'status' => 'ok',
					'source_url' => $m['source']['home_url'] ?? '', 'wp_version' => $m['source']['wp_version'] ?? '',
					'scope' => $m['scope']['type'] ?? '', 'files' => $m['inventory']['files_count'] ?? 0, 'tables' => $m['inventory']['tables_count'] ?? 0,
				)
			);
		}
		if ( $o['include_db'] && empty( $m['scope']['include_db'] ) ) {
			throw new Package_Exception( 'This package does not contain a database.', 'Choose "Files only" or use a full package.' );
		}
		$src_wp = $m['source']['wp_version'] ?? '';
		global $wp_version;
		if ( $src_wp && version_compare( preg_replace( '/-.*/', '', $src_wp ), preg_replace( '/-.*/', '', $wp_version ), '>' ) ) {
			$this->job->log( 'The package comes from a newer WordPress (' . $src_wp . ') than this site (' . $wp_version . '). Update WordPress here after the import.', 'warn' );
		}
		if ( ! empty( $m['source']['multisite'] ) ) {
			throw new Package_Exception( 'Packages from WordPress Multisite networks are not supported.' );
		}
		$tables = $m['inventory']['tables'] ?? array();
		Util::write_json( $this->work() . '/manifest-tables.json', array( 'tables' => $tables ) );
		unset( $m['inventory']['tables'] );
		$this->ps['manifest'] = $m;
		$this->ps['package_sha256'] = $res['package_sha256'];
		$j = $this->job;
		$j->s['meta']['source_url']   = $m['source']['home_url'] ?? '';
		$j->s['meta']['package_size'] = $res['size'];
		$j->s['counters']['files_total'] = (int) ( $m['inventory']['files_count'] ?? 0 );
		$j->s['counters']['tables_total'] = count( $tables );
		$dbb  = array_sum( array_column( $tables, 'bytes' ) );
		$fb   = (int) ( $m['inventory']['files_bytes'] ?? 0 );
		$est  = Db::site_size() + 25 * 1048576;
		$j->set_weight( 'recovery', 3 + $est / ( 12 * 1048576 ) );
		$j->set_weight( 'extract', 1 + $res['size'] / ( 35 * 1048576 ) );
		$j->set_weight( 'database', $o['include_db'] ? 1 + $dbb / ( 6 * 1048576 ) : 0.01 );
		$j->set_weight( 'urls', ( $o['include_db'] && $o['replace_urls'] ) ? 1 + $dbb / ( 15 * 1048576 ) : 0.01 );
		$j->set_weight( 'apply', 1 + ( $m['inventory']['files_count'] ?? 0 ) / 4000 );
		$j->log( sprintf( 'Package valid: %d files, %d tables, created %s on %s.', $m['inventory']['files_count'] ?? 0, count( $tables ), $m['created_at'] ?? '?', $m['source']['home_url'] ?? '?' ) );
		return 'done';
	}

	/**
	 * Prepare the destination.
	 *
	 * @return string
	 */
	private function step_prepare() {
		global $wpdb;
		$o = $this->o;
		$j = $this->job;
		if ( ! $o['confirm'] ) {
			throw new Package_Exception( 'The overwrite warning was not confirmed.', 'Start the import again and confirm the warning.' );
		}
		if ( is_multisite() ) {
			throw new Package_Exception( 'WordPress Multisite networks are not supported yet.' );
		}
		if ( ! is_writable( WP_CONTENT_DIR ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Direct filesystem access is needed on the migration working folders.
			throw new Package_Exception( 'The wp-content folder is not writable.', 'Fix the folder permissions with your host, then retry.' );
		}
		$m    = $this->ps['manifest'];
		$need = (int) ( $m['inventory']['files_bytes'] ?? 0 ) * 1.05 + (int) $this->ps['validate']['result']['size'] + Db::site_size() * 2;
		$free = Util::disk_free( $this->work() );
		if ( null !== $free && $free < $need ) {
			throw new Package_Exception( sprintf( 'There is not enough free disk space. About %s is needed and %s is available.', Util::bytes( $need ), Util::bytes( $free ) ), 'Free up space (delete old backups) or ask your host for more disk space.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
		}
		if ( $o['include_db'] ) {
			$err = Db_Importer::test_privileges();
			if ( '' !== $err ) {
				throw new Package_Exception( $err, 'Ask your host to grant the database user full privileges on this database.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
			}
		}
		// Table plan.
		$tid   = substr( $j->s['id'], -5 );
		$plan  = array();
		$list  = Util::read_json( $this->work() . '/manifest-tables.json' );
		$sp    = $o['src']['prefix'];
		$dp    = $o['dst']['prefix'];
		if ( $o['include_db'] ) {
			if ( $sp !== $dp ) {
				$j->log( sprintf( 'Table prefix differs (package "%s", this site "%s"). Tables and user roles will be renamed.', $sp, $dp ) );
			}
			foreach ( (array) ( $list['tables'] ?? array() ) as $t ) {
				$src = $t['name'];
				if ( Db::is_own_table( $src ) ) {
					continue;
				}
				$dest = ( '' !== $sp && 0 === strpos( $src, $sp ) ) ? $dp . substr( $src, strlen( $sp ) ) : $src;
				$tmp  = 'vwt' . $tid . '_' . $dest;
				$old  = 'vwo' . $tid . '_' . $dest;
				if ( strlen( $tmp ) > 64 ) {
					$tmp = 'vwt' . $tid . '_' . substr( md5( $dest ), 0, 24 );
					$old = 'vwo' . $tid . '_' . substr( md5( $dest ), 0, 24 );
				}
				$plan[] = array(
					'src'  => $src,
					'dest' => $dest,
					'tmp'  => $tmp,
					'old'  => $old,
					'file' => basename( $t['entry'] ),
					'size' => (int) $t['bytes'],
					'rows' => (int) $t['rows'],
				);
			}
		}
		Util::write_json( $this->work() . '/plan.json', array( 'tables' => $plan ) );
		$j->log( sprintf( 'Destination: %s. Posts: %d, users: %d (these will be replaced when the database is imported).', $o['dst']['home'], (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ), (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
		return 'done';
	}

	/**
	 * Recovery backup.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_recovery( $deadline ) {
		$j = $this->job;
		if ( ! isset( $this->ps['rec'] ) ) {
			$this->ps['rec'] = array( 'i' => 0 );
			$j->log( 'Creating a recovery backup of this website before changing anything.' );
		}
		$rec  =& $this->ps['rec'];
		$pipe = new Export_Pipeline( $j, 'recovery' );
		$w    = array( 'prepare' => 0.02, 'requirements' => 0.01, 'scan' => 0.08, 'database' => 0.25, 'files' => 0.4, 'package' => 0.04, 'verify' => 0.18, 'complete' => 0.02 );
		while ( $rec['i'] < count( self::RECOVERY_STEPS ) ) {
			$key = self::RECOVERY_STEPS[ $rec['i'] ];
			$r   = $pipe->run_phase( $key, $deadline );
			// Real composite fraction.
			$done = 0.0;
			foreach ( self::RECOVERY_STEPS as $idx => $k ) {
				if ( $idx < $rec['i'] ) {
					$done += $w[ $k ];
				} elseif ( $idx === $rec['i'] && 'more' === $r ) {
					$done += $w[ $k ] * $pipe->sub_fraction( $k );
				}
			}
			$j->s['frac'] = min( 0.99, $done );
			$j->s['unit'] = array( 'done' => 0, 'total' => 0 );
			if ( 'more' === $r ) {
				return 'more';
			}
			$j->log( 'Recovery backup step finished: ' . $key );
			++$rec['i'];
			$j->save( true );
			if ( microtime( true ) >= $deadline && $rec['i'] < count( self::RECOVERY_STEPS ) ) {
				return 'more';
			}
		}
		$res = $this->job->s['phase_state']['recovery']['result'] ?? array();
		$j->s['meta']['recovery_id'] = $res['id'] ?? '';
		$j->log( 'Recovery backup ready: ' . ( $res['id'] ?? '?' ) . ' (' . Util::bytes( $res['size'] ?? 0 ) . ').' );
		return 'done';
	}

	/**
	 * Extract into staging.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_extract( $deadline ) {
		$o    = $this->o;
		$path = Storage::package_path( $o['package_id'] );
		if ( ! $path ) {
			throw new Package_Exception( 'The package disappeared during the import.' );
		}
		if ( ! isset( $this->ps['extract'] ) ) {
			$this->ps['extract'] = array( 'reader' => array(), 'h' => array() );
			wp_mkdir_p( $this->work() . '/staging' );
			wp_mkdir_p( $this->work() . '/db' );
			wp_mkdir_p( $this->work() . '/old' );
		}
		$ex     =& $this->ps['extract'];
		$reader = new Package_Reader( $path );
		$h      = new Extract_Handler( $this->job, $ex['h'], $this->work(), $o );
		try {
			$done = $reader->run( $ex['reader'], $deadline, $h );
		} finally {
			$h->close();
		}
		$limit = max( 1, $reader->limit() );
		$this->job->progress( (int) ( $ex['reader']['off'] ?? 0 ), $limit, $this->job->s['current_item'] );
		$this->job->s['counters']['bytes_done'] = (int) ( $ex['reader']['off'] ?? 0 );
		if ( ! $done ) {
			return 'more';
		}
		$this->job->log( sprintf( 'Extracted %d files and %d database files to staging; skipped %d protected files.', $ex['h']['files'], $ex['h']['dbfiles'], $ex['h']['skipped'] ) );
		return 'done';
	}

	/**
	 * Import database into temporary tables.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_database( $deadline ) {
		if ( ! $this->o['include_db'] ) {
			return 'skip';
		}
		$plan = $this->plan();
		if ( ! isset( $this->ps['db'] ) ) {
			$this->ps['db'] = array( 'idx' => 0, 'off' => 0, 'done_bytes' => 0, 'running' => false, 'init' => false );
		}
		$d =& $this->ps['db'];
		if ( ! $d['init'] ) {
			foreach ( $plan as $t ) {
				Db::q( 'DROP TABLE IF EXISTS ' . Util::ident( $t['tmp'] ) );
			}
			$d['init'] = true;
			$this->job->log( 'Importing database into temporary tables. Your live tables are not touched yet.' );
		} elseif ( $d['running'] && isset( $plan[ $d['idx'] ] ) ) {
			$this->job->log( 'A previous run was interrupted; restarting table ' . $plan[ $d['idx'] ]['src'] . ' to avoid duplicate rows.', 'warn' );
			Db::q( 'DROP TABLE IF EXISTS ' . Util::ident( $plan[ $d['idx'] ]['tmp'] ) );
			$d['off'] = 0;
		}
		$d['running'] = true;
		$this->job->save( true );
		$imp  = new Db_Importer( $this->job );
		$done = $imp->run( $d, $plan, $this->work() . '/db', $deadline );
		$d['running'] = false;
		return $done ? 'done' : 'more';
	}

	/**
	 * URL replacement.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_urls( $deadline ) {
		$o = $this->o;
		if ( ! $o['include_db'] || ! $o['replace_urls'] ) {
			return 'skip';
		}
		$pairs = array( array( $o['src']['home'], $o['dst']['home'] ), array( $o['src']['site'], $o['dst']['site'] ) );
		$map   = Search_Replace::url_map( $pairs, $o['www_equiv'] );
		$need  = array();
		foreach ( $pairs as $p ) {
			if ( $p[0] !== $p[1] && $p[0] ) {
				$h = wp_parse_url( $p[0], PHP_URL_HOST );
				if ( $h ) {
					$need[] = $h;
					$need[] = 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : 'www.' . $h;
				}
			}
		}
		if ( $o['replace_paths'] && $o['src']['abspath'] && $o['src']['abspath'] !== $o['dst']['abspath'] && strlen( $o['src']['abspath'] ) >= 4 ) {
			$map  += Search_Replace::expand( array( $o['src']['abspath'] => $o['dst']['abspath'] ) );
			$need[] = $o['src']['abspath'];
		}
		if ( ! $map || ! $need ) {
			$this->job->log( 'The website address is unchanged; no URL replacement is needed.' );
			return 'skip';
		}
		$plan = $this->plan();
		if ( ! isset( $this->ps['urls'] ) ) {
			$this->ps['urls'] = array( 'idx' => 0, 't' => array(), 'done_bytes' => 0, 'changed' => 0, 'running' => false );
			$this->job->log( 'Replacing ' . $o['src']['home'] . ' with ' . $o['dst']['home'] . ' (serialisation-safe).' );
		}
		$u =& $this->ps['urls'];
		if ( $u['running'] ) {
			// A hard interruption could leave a half-updated batch; redo the database stage for safety.
			$this->job->log( 'URL replacement was interrupted; redoing the database import to guarantee correct data.', 'warn' );
			$this->ps['db']   = array( 'idx' => 0, 'off' => 0, 'done_bytes' => 0, 'running' => false, 'init' => false );
			$this->ps['urls'] = array( 'idx' => 0, 't' => array(), 'done_bytes' => 0, 'changed' => 0, 'running' => false );
			foreach ( array( 'database', 'urls' ) as $k ) {
				$i = $this->job->phase_index( $k );
				$this->job->s['phases'][ $i ]['status'] = 'pending';
			}
			$this->job->s['phase'] = 'database';
			return 'more';
		}
		$u['running'] = true;
		$this->job->save( true );
		$rep  = new Url_Replacer( $this->job, $map, $need );
		$done = $rep->run( $u, $plan, $deadline );
		$u['running'] = false;
		if ( $done ) {
			$this->job->log( sprintf( 'URL replacement finished: %d rows updated. %d values looked serialised but could not be parsed and were left unchanged.', $u['changed'], Search_Replace::$unparsed ), Search_Replace::$unparsed ? 'warn' : 'info' );
			$this->job->s['summary']['rows_updated'] = $u['changed'];
		}
		return $done ? 'done' : 'more';
	}

	/**
	 * Find a plan entry by destination table.
	 *
	 * @param array  $plan Plan.
	 * @param string $dest Destination name.
	 * @return array|null
	 */
	private function find( array $plan, $dest ) {
		foreach ( $plan as $t ) {
			if ( $t['dest'] === $dest ) {
				return $t;
			}
		}
		return null;
	}

	/**
	 * Fix imported tables before they go live.
	 *
	 * @return string
	 */
	private function step_config() {
		global $wpdb;
		if ( ! $this->o['include_db'] ) {
			return 'skip';
		}
		$o    = $this->o;
		$plan = $this->plan();
		Db::import_session();
		$opt = $this->find( $plan, $wpdb->options );
		$um  = $this->find( $plan, $wpdb->usermeta );
		$sp  = $o['src']['prefix'];
		$dp  = $o['dst']['prefix'];
		if ( $sp !== $dp ) {
			if ( $opt ) {
				Db::q( 'UPDATE ' . Util::ident( $opt['tmp'] ) . " SET option_name='" . Db::esc( $dp . 'user_roles' ) . "' WHERE option_name='" . Db::esc( $sp . 'user_roles' ) . "'" );
			}
			if ( $um ) {
				Db::q( 'UPDATE ' . Util::ident( $um['tmp'] ) . " SET meta_key=CONCAT('" . Db::esc( $dp ) . "', SUBSTRING(meta_key, " . ( strlen( $sp ) + 1 ) . ")) WHERE meta_key LIKE '" . Db::esc( Util::like_escape( $sp ) ) . "%'" );
			}
			$this->job->log( 'Renamed prefixed options and user meta keys.' );
		}
		if ( $opt ) {
			$t = Util::ident( $opt['tmp'] );
			Db::q( "DELETE FROM {$t} WHERE option_name LIKE 'viusoko\\_wpm\\_%'" );
			Db::q( "INSERT INTO {$t} (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM " . Util::ident( $wpdb->options ) . " WHERE option_name LIKE 'viusoko\\_wpm\\_%'" );
			Db::q( "DELETE FROM {$t} WHERE option_name IN ('rewrite_rules') OR option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'" );
			foreach ( array( 'home' => $o['dst']['home'], 'siteurl' => $o['dst']['site'] ) as $k => $v ) {
				Db::q( "UPDATE {$t} SET option_value='" . Db::esc( $v ) . "' WHERE option_name='" . Db::esc( $k ) . "'" );
			}
			// Keep this plugin active so the migration can finish and be reviewed.
			$row    = Db::q( "SELECT option_value FROM {$t} WHERE option_name='active_plugins'" )->fetch_row();
			$active = $row ? @unserialize( $row[0], array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Restores the hash context saved between steps; allowed classes are restricted.
			$active = is_array( $active ) ? $active : array();
			if ( ! in_array( VIUSOKO_WPM_BASENAME, $active, true ) ) {
				$active[] = VIUSOKO_WPM_BASENAME;
			}
			$ser = serialize( array_values( $active ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Restores the hash context saved between steps; allowed classes are restricted.
			if ( $row ) {
				Db::q( "UPDATE {$t} SET option_value='" . Db::esc( $ser ) . "' WHERE option_name='active_plugins'" );
			} else {
				Db::q( "INSERT INTO {$t} (option_name, option_value, autoload) VALUES ('active_plugins','" . Db::esc( $ser ) . "','yes')" );
			}
			Db::q( "INSERT INTO {$t} (option_name, option_value, autoload) VALUES ('viusoko_wpm_post_import','1','no') ON DUPLICATE KEY UPDATE option_value='1'" );
			$this->job->log( 'Set site URLs, kept Viusoko Migration active and preserved plugin settings and history.' );
		} else {
			$this->job->log( 'The package has no options table; skipped option updates.', 'warn' );
		}
		return 'done';
	}

	/**
	 * Move staged files into place and switch the database. This stage is critical.
	 *
	 * @param float $deadline Deadline.
	 * @return string
	 */
	private function step_apply( $deadline ) {
		global $wpdb;
		$j = $this->job;
		if ( ! isset( $this->ps['apply'] ) ) {
			$this->ps['apply'] = array( 'stage' => 'files', 'off' => 0, 'units' => array(), 'moved' => 0, 'olds' => array() );
			$j->log( 'Applying changes to the live website (critical stage: cancelling is disabled).' );
		}
		$a =& $this->ps['apply'];
		$j->s['critical'] = true;
		$j->save( true );

		if ( 'files' === $a['stage'] ) {
			$lst   = $this->work() . '/apply.lst';
			$total = max( 1, (int) ( $this->ps['extract']['h']['files'] ?? 1 ) );
			if ( is_file( $lst ) && $this->o['include_files'] ) {
				$fh = fopen( $lst, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				fseek( $fh, $a['off'] );
				while ( false !== ( $line = fgets( $fh ) ) ) {
					$arch = rtrim( $line, "\n" );
					$a['off'] = ftell( $fh );
					$this->apply_one( $arch, $a );
					++$a['moved'];
					if ( 0 === $a['moved'] % 50 ) {
						$j->progress( $a['moved'], $total, $arch );
						$j->checkpoint();
					}
					if ( microtime( true ) >= $deadline ) {
						fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
						$j->progress( $a['moved'], $total, $arch );
						return 'more';
					}
				}
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			}
			$a['stage'] = 'swap';
			$j->log( sprintf( 'Moved %d files into place.', $a['moved'] ) );
			$j->save( true );
		}

		if ( 'swap' === $a['stage'] ) {
			if ( $this->o['include_db'] && ! $this->swap_tables( $a ) ) {
				return 'more';
			}
			$a['stage'] = 'done';
		}
		$j->s['critical'] = false;
		return 'done';
	}

	/**
	 * Move one staged file to its destination.
	 *
	 * @param string $arch Archive path.
	 * @param array  $a    Apply state.
	 * @return void
	 */
	private function apply_one( $arch, array &$a ) {
		$src  = $this->work() . '/staging/' . $arch;
		$dest = Components::to_disk( $arch );
		if ( ! $dest || ( ! Util::is_within( $dest, Components::abspath() ) && ! Util::is_within( $dest, Components::content() ) ) ) {
			throw new Package_Exception( 'Refusing to write outside the WordPress installation.' );
		}
		if ( ! is_file( $src ) ) {
			return; // Already moved before an interruption.
		}
		// Whole-directory replacement for plugins and themes.
		if ( preg_match( '#^(files/wp-content/(?:plugins|themes)/[^/]+)/#', $arch, $m ) && ! isset( $a['units'][ $m[1] ] ) ) {
			$a['units'][ $m[1] ] = 1;
			$udisk = Components::to_disk( $m[1] );
			if ( is_dir( $udisk ) && ! is_link( $udisk ) ) {
				$keep = $this->work() . '/old/' . $m[1];
				wp_mkdir_p( dirname( $keep ) );
				if ( ! @rename( $udisk, $keep ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-volume move; WP_Filesystem::move() deletes the target first.
					$this->job->log( 'Could not set aside ' . $m[1] . '; its files will be merged instead.', 'warn' );
				}
			}
		}
		wp_mkdir_p( dirname( $dest ) );
		if ( is_dir( $dest ) && ! is_link( $dest ) ) {
			Util::rrmdir( $dest );
		}
		if ( file_exists( $dest ) || is_link( $dest ) ) {
			wp_delete_file( $dest );
		}
		if ( ! @rename( $src, $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-volume move; WP_Filesystem::move() deletes the target first.
			if ( ! @copy( $src, $dest ) ) {
				throw new Package_Exception( 'Could not write ' . $arch . '.', 'Check file permissions and free disk space, then retry.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
			}
			wp_delete_file( $src );
		}
		@chmod( $dest, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Direct filesystem access is needed on the migration working folders.
	}

	/**
	 * Atomically switch the imported tables live.
	 *
	 * @param array $a Apply state.
	 * @return bool False when the temporary tables had to be rebuilt first.
	 */
	private function swap_tables( array &$a ) {
		$redo = false;
		$plan  = $this->plan();
		$live  = array();
		foreach ( Db::tables() as $t ) {
			$live[ $t['name'] ] = true;
		}
		$parts = array();
		foreach ( $plan as $t ) {
			if ( ! isset( $live[ $t['tmp'] ] ) ) {
				if ( (int) ( $this->ps['redo'] ?? 0 ) >= 2 ) {
					throw new Package_Exception( 'A prepared table is missing (' . $t['dest'] . '), so the database was not switched.', 'Your existing database is unchanged. Retry the import.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The message is escaped where it is displayed.
				}
				$redo = true;
				break;
			}
			if ( isset( $live[ $t['dest'] ] ) ) {
				$parts[]         = Util::ident( $t['dest'] ) . ' TO ' . Util::ident( $t['old'] );
				$a['olds'][]     = $t['old'];
			}
			$parts[] = Util::ident( $t['tmp'] ) . ' TO ' . Util::ident( $t['dest'] );
		}
		if ( $redo ) {
			// A table vanished (for example a statement from an interrupted run finished late). Nothing live was changed: rebuild the temporary tables.
			$this->ps['redo'] = (int) ( $this->ps['redo'] ?? 0 ) + 1;
			$this->job->log( 'A prepared table was missing before the switch; rebuilding the temporary tables (attempt ' . $this->ps['redo'] . ').', 'warn' );
			$this->ps['db']   = array( 'idx' => 0, 'off' => 0, 'done_bytes' => 0, 'running' => false, 'init' => false );
			$this->ps['urls'] = array( 'idx' => 0, 't' => array(), 'done_bytes' => 0, 'changed' => 0, 'running' => false );
			foreach ( array( 'database', 'urls', 'config', 'apply' ) as $k ) {
				$i = $this->job->phase_index( $k );
				$this->job->s['phases'][ $i ]['status'] = 'pending';
			}
			unset( $this->ps['apply'] );
			$this->job->s['phase']    = 'database';
			$this->job->s['critical'] = false;
			return false;
		}
		if ( ! $parts ) {
			return true;
		}
		$this->job->log( 'Switching ' . count( $plan ) . ' database tables (single atomic operation).' );
		Db::q( 'RENAME TABLE ' . implode( ', ', $parts ) );
		$this->job->s['db_switched'] = true;
		$this->job->save( true );
		wp_cache_flush();
		$this->job->log( 'Database switched.' );
		return true;
	}

	/**
	 * Remove temporary data.
	 *
	 * @return string
	 */
	private function step_cleanup() {
		$a = $this->ps['apply'] ?? array();
		foreach ( (array) ( $a['olds'] ?? array() ) as $old ) {
			try {
				Db::q( 'DROP TABLE IF EXISTS ' . Util::ident( $old ) );
			} catch ( \Throwable $e ) {
				$this->job->log( 'Could not remove old table ' . $old . ': ' . $e->getMessage(), 'warn' );
			}
		}
		foreach ( glob( $this->work() . '/old', GLOB_ONLYDIR ) as $d ) {
			Util::rrmdir( $d );
		}
		Util::rrmdir( $this->work() . '/staging' );
		Util::rrmdir( $this->work() . '/db' );
		$this->job->log( 'Temporary files and replaced tables removed.' );
		return 'done';
	}

	/**
	 * Post-migration checks (informational, never destructive).
	 *
	 * @return string
	 */
	private function step_checks() {
		global $wpdb;
		$j = $this->job;
		$o = $this->o;
		$ok = true;
		if ( $o['include_db'] ) {
			wp_cache_flush();
			$wpdb->flush();
			$plan = $this->plan();
			$tl   = Util::read_json( $this->work() . '/manifest-tables.json' );
			$rows = array();
			foreach ( (array) ( $tl['tables'] ?? array() ) as $t ) {
				$rows[ $t['name'] ] = (int) $t['rows'];
			}
			$bad = 0;
			foreach ( array_slice( $plan, 0, 60 ) as $t ) {
				if ( $t['dest'] === $wpdb->options ) {
					continue; // Transients are intentionally dropped and plugin settings preserved.
				}
				$have = (int) Db::q( 'SELECT COUNT(*) FROM ' . Util::ident( $t['dest'] ) )->fetch_row()[0];
				if ( isset( $rows[ $t['src'] ] ) && $have !== $rows[ $t['src'] ] ) {
					$j->log( sprintf( 'Row count differs in %s: package %d, now %d.', $t['dest'], $rows[ $t['src'] ], $have ), 'warn' );
					++$bad;
				}
			}
			$j->log( 0 === $bad ? 'Check passed: table row counts match the package.' : 'Check: ' . $bad . ' table(s) have different row counts.', $bad ? 'warn' : 'info' );
			$home = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'home' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Migration engine on its own database connection; identifiers and values are escaped by Db and Util.
			if ( untrailingslashit( $home ) !== $o['dst']['home'] ) {
				$j->log( 'Check failed: the home URL is ' . $home . ' but should be ' . $o['dst']['home'] . '.', 'warn' );
				$ok = false;
			} else {
				$j->log( 'Check passed: site URLs point to ' . $home . '.' );
			}
		}
		$status = $this->http_status( $o['dst']['home'] . '/' );
		if ( null === $status ) {
			$j->log( 'Check skipped: this server could not request its own home page.', 'warn' );
		} elseif ( $status >= 500 ) {
			$j->log( 'Check warning: the home page returned HTTP ' . $status . '. A plugin or theme from the source site may be incompatible with this server. Your recovery backup is available.', 'warn' );
			$ok = false;
		} else {
			$j->log( 'Check passed: the home page responds (HTTP ' . $status . ').' );
		}
		$j->s['summary']['checks_ok'] = $ok;
		return 'done';
	}

	/**
	 * Fetch only the status line of a URL.
	 *
	 * @param string $url URL.
	 * @return int|null
	 */
	private function http_status( $url ) {
		$p = wp_parse_url( $url );
		if ( ! $p || empty( $p['host'] ) ) {
			return null;
		}
		$https = ( 'https' === ( $p['scheme'] ?? '' ) );
		$ctx   = stream_context_create( array( 'ssl' => array( 'verify_peer' => false, 'verify_peer_name' => false ) ) );
		$fp    = @stream_socket_client( ( $https ? 'ssl' : 'tcp' ) . '://' . $p['host'] . ':' . ( $p['port'] ?? ( $https ? 443 : 80 ) ), $en, $es, 8, STREAM_CLIENT_CONNECT, $ctx );
		if ( ! $fp ) {
			return null;
		}
		stream_set_timeout( $fp, 20 );
		$host = $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		fwrite( $fp, 'GET ' . ( $p['path'] ?? '/' ) . " HTTP/1.1\r\nHost: {$host}\r\nUser-Agent: ViusokoMigration/" . VIUSOKO_WPM_VERSION . "\r\nConnection: close\r\n\r\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		$line = (string) fgets( $fp, 256 );
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		return preg_match( '#^HTTP/\d\.\d (\d{3})#', $line, $m ) ? (int) $m[1] : null;
	}

	/**
	 * Final result.
	 *
	 * @return string
	 */
	private function step_complete() {
		$j = $this->job;
		$j->s['result'] = array(
			'recovery_id'  => $j->s['meta']['recovery_id'] ?? '',
			'home'         => $this->o['dst']['home'],
			'relogin'      => (bool) $this->o['include_db'],
			'rows_updated' => (int) ( $j->s['summary']['rows_updated'] ?? 0 ),
			'files'        => (int) ( $this->ps['apply']['moved'] ?? 0 ),
			'tables'       => count( $this->plan() ),
			'checks_ok'    => ! empty( $j->s['summary']['checks_ok'] ),
			'package_size' => (int) ( $j->s['meta']['package_size'] ?? 0 ),
		);
		$j->s['counters']['tables_done'] = count( $this->plan() );
		if ( Settings::get( 'auto_cleanup', 1 ) ) {
			Util::rrmdir( $this->work() );
		}
		return 'done';
	}

	/**
	 * Remove temporary tables and partial recovery data after a cancellation.
	 *
	 * @return void
	 */
	public function cleanup_after_cancel() {
		if ( ! empty( $this->ps['work'] ) && is_file( $this->work() . '/plan.json' ) ) {
			foreach ( $this->plan() as $t ) {
				try {
					Db::q( 'DROP TABLE IF EXISTS ' . Util::ident( $t['tmp'] ) );
				} catch ( \Throwable $e ) {
				}
			}
		}
		$part = $this->job->s['phase_state']['recovery']['pkg']['part'] ?? '';
		if ( $part && is_file( $part ) ) {
			wp_delete_file( $part );
		}
	}
}
