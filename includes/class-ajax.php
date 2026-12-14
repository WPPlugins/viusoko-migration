<?php
/**
 * AJAX, download and upload endpoints.
 *
 * @package Viusoko\WPM
 */

namespace Viusoko\WPM;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every handler checks capability + nonce. The only exception is following an
 * import (tick/status) after its database switch, when the imported users table
 * has ended the administrator's login; that path needs the job's secret token.
 */
final class Ajax {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		$priv = array(
			'system', 'measure', 'lists', 'start_export', 'upload_init', 'upload_chunk', 'upload_status', 'upload_finish',
			'validate_package', 'start_import', 'active_job', 'delete_package', 'privacy', 'delete_upload', 'link',
		);
		foreach ( $priv as $a ) {
			add_action( 'wp_ajax_viusoko_wpm_' . $a, array( __CLASS__, $a ) );
		}
		foreach ( array( 'tick', 'status', 'cancel', 'retry' ) as $a ) {
			add_action( 'wp_ajax_viusoko_wpm_' . $a, array( __CLASS__, 'job_endpoint' ) );
		}
		// Logged-out access is limited to following an import after its database switch
		// (the imported users table ends the current login). See job_endpoint().
		foreach ( array( 'tick', 'status' ) as $a ) {
			add_action( 'wp_ajax_nopriv_viusoko_wpm_' . $a, array( __CLASS__, 'job_endpoint' ) );
		}
		add_action( 'admin_post_viusoko_wpm_download', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_viusoko_wpm_log', array( __CLASS__, 'download_log' ) );
	}

	/**
	 * Read a request value.
	 *
	 * @param string $k Key.
	 * @param mixed  $d Default.
	 * @return mixed
	 */
	private static function req( $k, $d = '' ) {
		return isset( $_REQUEST[ $k ] ) ? wp_unslash( $_REQUEST[ $k ] ) : $d; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authorised by Security::guard() or the per-job token; read-only display value.
	}

	/**
	 * Send an error.
	 *
	 * @param string $msg  Message.
	 * @param string $hint Hint.
	 * @param int    $code HTTP code.
	 * @param array  $more Extra data.
	 * @return void
	 */
	private static function fail( $msg, $hint = '', $code = 400, array $more = array() ) {
		wp_send_json_error( array_merge( array( 'message' => $msg, 'hint' => $hint ), $more ), $code );
	}

	/* ---------------------------------------------------------------- reports */

	/**
	 * System report.
	 *
	 * @return void
	 */
	public static function system() {
		Security::guard( 'system', 30 );
		$r = System_Info::report();
		wp_send_json_success( array( 'checks' => $r, 'has_failures' => System_Info::has_failures( $r ), 'sizes' => System_Info::sizes() ) );
	}

	/**
	 * Resumable size measurement.
	 *
	 * @return void
	 */
	public static function measure() {
		Security::guard( 'measure', 240 );
		wp_send_json_success( System_Info::measure_step( ! empty( self::req( 'reset' ) ) ) );
	}

	/**
	 * Tables and folders for the "custom export" pickers.
	 *
	 * @return void
	 */
	public static function lists() {
		Security::guard( 'lists', 30 );
		global $wpdb;
		$tables = array();
		foreach ( Db::tables() as $t ) {
			if ( Db::is_own_table( $t['name'] ) ) {
				continue;
			}
			$tables[] = array(
				'name'     => $t['name'],
				'rows'     => $t['rows'],
				'bytes'    => $t['bytes'],
				'size'     => Util::bytes( $t['bytes'] ),
				'prefixed' => 0 === strpos( $t['name'], $wpdb->base_prefix ),
			);
		}
		$folders = array();
		$abs     = Components::abspath();
		$cnt     = Components::content();
		$add     = static function ( $dir, $rel_prefix, $label_prefix ) use ( &$folders ) {
			foreach ( (array) glob( $dir . '/*', GLOB_ONLYDIR | GLOB_NOSORT ) as $d ) {
				$n = basename( $d );
				if ( 0 === strpos( $n, 'viusoko-wpm-' ) || is_link( $d ) ) {
					continue;
				}
				$folders[] = array( 'path' => $rel_prefix . $n, 'label' => $label_prefix . $n );
			}
		};
		foreach ( (array) glob( $abs . '/*', GLOB_ONLYDIR | GLOB_NOSORT ) as $d ) {
			$n = basename( $d );
			if ( $d === $cnt || is_link( $d ) ) {
				continue;
			}
			$folders[] = array( 'path' => $n, 'label' => $n );
		}
		$folders[] = array( 'path' => 'wp-content', 'label' => 'wp-content (everything)' );
		foreach ( array( 'plugins', 'themes', 'uploads', 'mu-plugins', 'languages' ) as $sub ) {
			if ( is_dir( $cnt . '/' . $sub ) ) {
				$folders[] = array( 'path' => 'wp-content/' . $sub, 'label' => 'wp-content/' . $sub );
			}
		}
		foreach ( array( 'plugins', 'themes' ) as $sub ) {
			$add( $cnt . '/' . $sub, 'wp-content/' . $sub . '/', 'wp-content/' . $sub . '/' );
		}
		usort( $folders, static function ( $a, $b ) {
			return strcmp( $a['path'], $b['path'] );
		} );
		wp_send_json_success( array( 'tables' => $tables, 'folders' => $folders, 'prefix' => $wpdb->base_prefix ) );
	}

	/* ------------------------------------------------------------------ start */

	/**
	 * Create and register a job.
	 *
	 * @param string $type    Job type.
	 * @param array  $o       Options.
	 * @param array  $meta    Meta.
	 * @return array
	 */
	private static function begin( $type, array $o, array $meta ) {
		$active = Job::find_active();
		if ( $active ) {
			self::fail( __( 'Another migration is already running. Wait for it to finish or open it to see its progress.', 'viusoko-migration' ), '', 409, array( 'active_job' => $active->s['id'] ) );
		}
		if ( ! Storage::ensure() ) {
			self::fail( __( 'The working folder inside wp-content could not be created or is not writable.', 'viusoko-migration' ), __( 'Make wp-content writable for the web server, then try again.', 'viusoko-migration' ), 500 );
		}
		if ( false === System_Info::storage_protected( true ) ) {
			self::fail( __( 'Your server lets anyone download files from the backup or working folder, so this was stopped to keep your data private.', 'viusoko-migration' ), __( 'In Settings, set a Backup location (and Temporary folder) outside the web root, or add a server rule that denies access to these folders. Then try again.', 'viusoko-migration' ), 403 );
		}
		$meta += array(
			'source_url' => untrailingslashit( (string) get_option( 'home' ) ),
			'dest_url'   => untrailingslashit( (string) get_option( 'home' ) ),
			'user_id'    => get_current_user_id(),
		);
		try {
			list( $job, $token ) = Job::create( $type, $o, Runner::phases_for( $type, $o ), $meta );
		} catch ( \Throwable $e ) {
			self::fail( $e->getMessage(), '', 500 );
		}
		wp_schedule_single_event( time() + 60, 'viusoko_wpm_resume', array( $job->s['id'] ) );
		return array( 'job' => $job->s['id'], 'token' => $token, 'snapshot' => $job->snapshot() );
	}

	/**
	 * Start an export or backup.
	 *
	 * @return void
	 */
	public static function start_export() {
		Security::guard( 'start', 20 );
		$in = array(
			'type'           => sanitize_key( (string) self::req( 'type', 'full' ) ),
			'purpose'        => 'backup' === self::req( 'purpose' ) ? 'backup' : 'export',
			'folders'        => (array) self::req( 'folders', array() ),
			'tables'         => (array) self::req( 'tables', array() ),
			'include_core'   => ! isset( $_POST['include_core'] ) || ! empty( $_POST['include_core'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authorised by Security::guard() or the per-job token; read-only display value.
			'include_other_tables' => ! empty( $_POST['include_other_tables'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authorised by Security::guard() or the per-job token; read-only display value.
			'exclude_dirs'   => (string) self::req( 'exclude_dirs' ),
			'exclude_tables' => (string) self::req( 'exclude_tables' ),
			'label'          => (string) self::req( 'label' ),
		);
		$o = Export_Pipeline::normalize( $in );
		if ( ! $o['include_db'] && ! $o['include_files'] ) {
			self::fail( __( 'Choose at least one folder or database table to export.', 'viusoko-migration' ) );
		}
		$report = System_Info::report();
		foreach ( $report as $r ) {
			if ( 'fail' === $r['status'] && in_array( $r['id'], array( 'php', 'multisite', 'ext_zlib', 'ext_mysqli', 'ext_hash', 'storage' ), true ) ) {
				self::fail( $r['label'] . ': ' . ( $r['hint'] ?: $r['value'] ) );
			}
		}
		$type = 'backup' === $o['purpose'] ? 'backup' : 'export';
		wp_send_json_success( self::begin( $type, $o, array( 'purpose' => $o['purpose'] ) ) );
	}

	/* ----------------------------------------------------------------- upload */

	/**
	 * Directory for an upload id.
	 *
	 * @param string $id Id.
	 * @return string|null
	 */
	private static function up_dir( $id ) {
		return ( is_string( $id ) && preg_match( '/^[a-f0-9]{24}$/', $id ) ) ? Storage::upload_dir() . '/' . $id : null;
	}

	/**
	 * Begin a chunked upload.
	 *
	 * @return void
	 */
	public static function upload_init() {
		Security::guard( 'upload_init', 600 );
		Storage::ensure();
		if ( false === System_Info::storage_protected() ) {
			self::fail( __( 'Your server lets anyone download files from the backup or working folder, so uploads are blocked to keep your data private.', 'viusoko-migration' ), __( 'In Settings, set a Backup location (and Temporary folder) outside the web root, or add a server rule that denies access to these folders. Then try again.', 'viusoko-migration' ), 403 );
		}
		$name = sanitize_file_name( (string) self::req( 'name' ) );
		$size = (int) self::req( 'size' );
		if ( '' === $name || $size < 100 ) {
			self::fail( __( 'The selected file is empty or invalid.', 'viusoko-migration' ) );
		}
		if ( ! preg_match( '/\.vwm$/i', $name ) ) {
			self::fail( __( 'Only Viusoko migration packages (.vwm) can be uploaded.', 'viusoko-migration' ), __( 'Export the website with Viusoko Migration on the source site first.', 'viusoko-migration' ) );
		}
		$free = Util::disk_free( Storage::upload_dir() );
		if ( null !== $free && $free < $size * 1.15 ) {
			self::fail( sprintf( /* translators: %s: size */ __( 'There is not enough free disk space for this upload (%s needed).', 'viusoko-migration' ), Util::bytes( $size * 1.15 ) ), __( 'Free up disk space or delete old backups.', 'viusoko-migration' ) );
		}
		$limit = min( 8 * 1048576, max( 0, Util::ini_bytes( ini_get( 'upload_max_filesize' ) ) ), max( 0, Util::ini_bytes( ini_get( 'post_max_size' ) ) ) - 262144 );
		$chunk = $limit > 262144 ? (int) min( $limit, 4 * 1048576 ) : 262144;
		$id    = Util::rand_hex( 12 );
		$dir   = self::up_dir( $id );
		wp_mkdir_p( $dir );
		Storage::protect( $dir );
		Util::write_json( $dir . '/meta.json', array( 'name' => $name, 'size' => $size, 'chunk' => $chunk, 'received' => 0, 'user' => get_current_user_id(), 'created' => time() ) );
		wp_send_json_success( array( 'upload_id' => $id, 'chunk_size' => $chunk ) );
	}

	/**
	 * Resume information.
	 *
	 * @return void
	 */
	public static function upload_status() {
		Security::guard( 'upload_status', 600 );
		$dir  = self::up_dir( (string) self::req( 'upload_id' ) );
		$meta = $dir ? Util::read_json( $dir . '/meta.json' ) : null;
		if ( ! $meta || (int) $meta['user'] !== get_current_user_id() ) {
			self::fail( __( 'Upload not found.', 'viusoko-migration' ), '', 404 );
		}
		wp_send_json_success( array( 'received' => (int) $meta['received'], 'chunk_size' => (int) $meta['chunk'] ) );
	}

	/**
	 * Receive one chunk (strictly sequential).
	 *
	 * @return void
	 */
	public static function upload_chunk() {
		Security::guard( 'upload_chunk', 2400 );
		$dir  = self::up_dir( (string) self::req( 'upload_id' ) );
		$meta = $dir ? Util::read_json( $dir . '/meta.json' ) : null;
		if ( ! $meta || (int) $meta['user'] !== get_current_user_id() ) {
			self::fail( __( 'Upload not found.', 'viusoko-migration' ), '', 404 );
		}
		$offset = (int) self::req( 'offset' );
		if ( $offset !== (int) $meta['received'] ) {
			self::fail( __( 'Chunk out of order.', 'viusoko-migration' ), '', 409, array( 'received' => (int) $meta['received'] ) );
		}
		if ( empty( $_FILES['chunk'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) || UPLOAD_ERR_OK !== (int) $_FILES['chunk']['error'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authorised by Security::guard() or the per-job token; read-only display value.
			self::fail( __( 'The chunk was not received. Your server may limit upload size.', 'viusoko-migration' ) );
		}
		$len = (int) $_FILES['chunk']['size']; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Authorised by Security::guard() or the per-job token; read-only display value.
		if ( $len <= 0 || $len > (int) $meta['chunk'] || $offset + $len > (int) $meta['size'] ) {
			self::fail( __( 'Invalid chunk size.', 'viusoko-migration' ) );
		}
		$part = $dir . '/data.part';
		$in   = fopen( $_FILES['chunk']['tmp_name'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( 0 === $offset ) {
			$magic = (string) fread( $in, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			rewind( $in );
			if ( "\x1f\x8b\x08\x04" !== $magic ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
				Util::rrmdir( $dir );
				self::fail( __( 'This file is not a Viusoko migration package.', 'viusoko-migration' ) );
			}
		}
		$out = fopen( $part, 'c+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		ftruncate( $out, $offset );
		fseek( $out, $offset );
		stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		$meta['received'] = $offset + $len;
		Util::write_json( $dir . '/meta.json', $meta );
		wp_send_json_success( array( 'received' => (int) $meta['received'] ) );
	}

	/**
	 * Finish an upload: verify and move into the package folder.
	 *
	 * @return void
	 */
	public static function upload_finish() {
		Security::guard( 'upload_finish', 60 );
		$dir  = self::up_dir( (string) self::req( 'upload_id' ) );
		$meta = $dir ? Util::read_json( $dir . '/meta.json' ) : null;
		if ( ! $meta || (int) $meta['user'] !== get_current_user_id() ) {
			self::fail( __( 'Upload not found.', 'viusoko-migration' ), '', 404 );
		}
		$part = $dir . '/data.part';
		if ( (int) $meta['received'] !== (int) $meta['size'] || ! is_file( $part ) || filesize( $part ) !== (int) $meta['size'] ) {
			self::fail( __( 'The upload is incomplete.', 'viusoko-migration' ), __( 'Try the upload again.', 'viusoko-migration' ) );
		}
		try {
			$r = new Package_Reader( $part );
			$r->quick_info();
			$r->close();
		} catch ( Package_Exception $e ) {
			Util::rrmdir( $dir );
			self::fail( $e->getMessage(), $e->hint ?: __( 'Export the package again on the source site.', 'viusoko-migration' ) );
		}
		$id   = 'viusoko-uploaded-' . gmdate( 'Ymd-His' ) . '-' . Util::rand_hex( 4 );
		$dest = Storage::packages_dir() . '/' . $id . '.vwm';
		wp_mkdir_p( dirname( $dest ) );
		Storage::protect( dirname( $dest ) );
		if ( ! @rename( $part, $dest ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-volume move; WP_Filesystem::move() deletes the target first.
			if ( ! @copy( $part, $dest ) ) {
				self::fail( __( 'The package could not be saved.', 'viusoko-migration' ) );
			}
			wp_delete_file( $part );
		}
		Util::rrmdir( $dir );
		wp_send_json_success( array( 'package_id' => $id ) );
	}

	/**
	 * Abort an upload.
	 *
	 * @return void
	 */
	public static function delete_upload() {
		Security::guard( 'upload_del', 60 );
		$dir = self::up_dir( (string) self::req( 'upload_id' ) );
		if ( $dir && is_dir( $dir ) ) {
			Util::rrmdir( $dir );
		}
		wp_send_json_success();
	}

	/* ----------------------------------------------------------------- import */

	/**
	 * Analyse a package and describe the migration before anything changes.
	 *
	 * @return void
	 */
	public static function validate_package() {
		Security::guard( 'validate', 60 );
		global $wp_version, $wpdb;
		$id   = Security::package_id( self::req( 'package_id' ) );
		$path = $id ? Storage::package_path( $id ) : null;
		if ( ! $path ) {
			self::fail( __( 'Package not found.', 'viusoko-migration' ) );
		}
		try {
			$r    = new Package_Reader( $path );
			$info = $r->quick_info();
			$r->close();
		} catch ( Package_Exception $e ) {
			self::fail( $e->getMessage(), $e->hint ?: __( 'Export the package again on the source site.', 'viusoko-migration' ) );
		}
		$m   = $info['manifest'];
		$src = $m['source'] ?? array();
		$sc  = $m['scope'] ?? array();
		$checks = array();
		$push   = static function ( $status, $label, $msg = '' ) use ( &$checks ) {
			$checks[] = array( 'status' => $status, 'label' => $label, 'message' => $msg );
		};
		$ver_ok = (int) ( $m['package_version'] ?? 0 ) <= VIUSOKO_WPM_PACKAGE_VERSION;
		$push( $ver_ok ? 'pass' : 'fail', __( 'Package format', 'viusoko-migration' ), $ver_ok ? sprintf( 'v%d', $m['package_version'] ) : __( 'Created by a newer plugin version. Update this plugin first.', 'viusoko-migration' ) );
		$push( ! empty( $src['multisite'] ) || is_multisite() ? 'fail' : 'pass', __( 'Single-site', 'viusoko-migration' ), ! empty( $src['multisite'] ) || is_multisite() ? __( 'Multisite networks are not supported.', 'viusoko-migration' ) : '' );
		$wp_new = ! empty( $src['wp_version'] ) && version_compare( preg_replace( '/-.*/', '', $src['wp_version'] ), preg_replace( '/-.*/', '', $wp_version ), '>' );
		$push( $wp_new ? 'warn' : 'pass', __( 'WordPress version', 'viusoko-migration' ), sprintf( /* translators: 1: source version 2: this version */ __( 'Package: %1$s, this site: %2$s', 'viusoko-migration' ), $src['wp_version'] ?? '?', $wp_version ) . ( $wp_new ? ' — ' . __( 'update WordPress here after importing.', 'viusoko-migration' ) : '' ) );
		$push( 'info', __( 'PHP version', 'viusoko-migration' ), sprintf( __( 'Package: %1$s, this site: %2$s', 'viusoko-migration' ), $src['php_version'] ?? '?', PHP_VERSION ) );
		$sp = $src['db']['prefix'] ?? '';
		$push( 'info', __( 'Table prefix', 'viusoko-migration' ), $sp === $wpdb->base_prefix ? $sp : sprintf( /* translators: 1: table prefix in the package, 2: table prefix on this site */ __( 'Differs (%1$s → %2$s). Tables are renamed automatically.', 'viusoko-migration' ), $sp, $wpdb->base_prefix ) );
		$perm = '';
		try {
			$perm = Db_Importer::test_privileges();
		} catch ( \Throwable $e ) {
			$perm = $e->getMessage();
		}
		$push( '' === $perm ? 'pass' : 'fail', __( 'Database permissions', 'viusoko-migration' ), $perm );
		$need = (int) ( $m['inventory']['files_bytes'] ?? 0 ) * 1.05 + (int) filesize( $path ) + Db::site_size() * 2;
		$free = Util::disk_free( Storage::root() );
		if ( null === $free ) {
			$push( 'info', __( 'Disk space', 'viusoko-migration' ), sprintf( /* translators: %s: amount of disk space */ __( 'About %s needed (free space not reported by your host).', 'viusoko-migration' ), Util::bytes( $need ) ) );
		} else {
			$push( $free >= $need ? 'pass' : 'fail', __( 'Disk space', 'viusoko-migration' ), sprintf( /* translators: 1: space needed, 2: space available */ __( 'About %1$s needed, %2$s available.', 'viusoko-migration' ), Util::bytes( $need ), Util::bytes( $free ) ) );
		}
		$labels = array(
			'database'      => __( 'Database', 'viusoko-migration' ),
			'plugins'       => __( 'Plugins', 'viusoko-migration' ),
			'themes'        => __( 'Themes', 'viusoko-migration' ),
			'uploads'       => __( 'Media & uploads', 'viusoko-migration' ),
			'mu_plugins'    => __( 'Must-use plugins', 'viusoko-migration' ),
			'content_other' => __( 'Other wp-content files', 'viusoko-migration' ),
			'root_other'    => __( 'Other files in the site root', 'viusoko-migration' ),
			'core'          => __( 'WordPress core files', 'viusoko-migration' ),
		);
		$have_files = ! empty( $sc['include_files'] );
		$have_comp  = ( 'custom' === ( $sc['type'] ?? '' ) ) ? array_keys( $labels ) : ( $sc['components'] ?? array() );
		$comps      = array();
		foreach ( $labels as $k => $label ) {
			$avail = 'database' === $k ? ! empty( $sc['include_db'] ) : ( $have_files && ( 'custom' === ( $sc['type'] ?? '' ) || in_array( $k, $have_comp, true ) ) );
			$comps[] = array( 'key' => $k, 'label' => $label, 'available' => (bool) $avail, 'default' => $avail && 'core' !== $k );
		}
		$from = untrailingslashit( (string) ( $src['home_url'] ?? '' ) );
		$to   = untrailingslashit( (string) get_option( 'home' ) );
		$side = Util::read_json( $path . '.json' );
		wp_send_json_success(
			array(
				'package'    => array(
					'id'      => $id,
					'size'    => (int) filesize( $path ),
					'size_h'  => Util::bytes( filesize( $path ) ),
					'created' => (int) ( $m['created'] ?? 0 ),
					'purpose' => $m['purpose'] ?? '',
					'type'    => $sc['type'] ?? '',
					'sha256'  => $side['sha256'] ?? '',
					'files'   => (int) ( $m['inventory']['files_count'] ?? 0 ),
					'tables'  => (int) ( $m['inventory']['tables_count'] ?? 0 ),
					'bytes_h' => Util::bytes( (int) ( $m['inventory']['files_bytes'] ?? 0 ) ),
				),
				'source'     => array(
					'url'    => $from,
					'name'   => $src['site_name'] ?? '',
					'wp'     => $src['wp_version'] ?? '',
					'php'    => $src['php_version'] ?? '',
				),
				'dest'       => array( 'url' => $to, 'name' => get_bloginfo( 'name' ), 'wp' => $wp_version, 'php' => PHP_VERSION ),
				'url_change' => array( 'from' => $from, 'to' => $to, 'changes' => $from !== $to ),
				'components' => $comps,
				'checks'     => $checks,
				'can_start'  => ! in_array( 'fail', array_column( $checks, 'status' ), true ),
				'sensitive'  => ! empty( $sc['include_db'] ),
			)
		);
	}

	/**
	 * Start an import or restore.
	 *
	 * @return void
	 */
	public static function start_import() {
		Security::guard( 'start', 20 );
		$id   = Security::package_id( self::req( 'package_id' ) );
		$path = $id ? Storage::package_path( $id ) : null;
		if ( ! $path ) {
			self::fail( __( 'Package not found.', 'viusoko-migration' ) );
		}
		if ( empty( $_POST['confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authorised by Security::guard() or the per-job token; read-only display value.
			self::fail( __( 'Please confirm that you understand your current website will be replaced.', 'viusoko-migration' ) );
		}
		try {
			$r    = new Package_Reader( $path );
			$info = $r->quick_info();
			$r->close();
		} catch ( Package_Exception $e ) {
			self::fail( $e->getMessage(), $e->hint );
		}
		$o = Import_Pipeline::normalize(
			array(
				'package_id'      => $id,
				'purpose'         => 'restore' === self::req( 'purpose' ) ? 'restore' : 'import',
				'mode'            => sanitize_key( (string) self::req( 'mode', 'full' ) ),
				'components'      => (array) self::req( 'components', array() ),
				'replace_urls'    => ! isset( $_POST['replace_urls'] ) || ! empty( $_POST['replace_urls'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authorised by Security::guard() or the per-job token; read-only display value.
				'www_equiv'       => ! isset( $_POST['www_equiv'] ) || ! empty( $_POST['www_equiv'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Authorised by Security::guard() or the per-job token; read-only display value.
				'expected_sha256' => (string) self::req( 'expected_sha256' ),
				'confirm'         => true,
			),
			$info['manifest']
		);
		if ( ! $o['include_db'] && ! $o['include_files'] ) {
			self::fail( __( 'Choose at least one part of the package to import.', 'viusoko-migration' ) );
		}
		$perm = $o['include_db'] ? Db_Importer::test_privileges() : '';
		if ( '' !== $perm ) {
			self::fail( $perm, __( 'Ask your host to grant the database user full privileges.', 'viusoko-migration' ) );
		}
		$type = 'restore' === $o['purpose'] ? 'restore' : 'import';
		wp_send_json_success( self::begin( $type, $o, array( 'purpose' => $o['purpose'], 'source_url' => $o['src']['home'], 'dest_url' => $o['dst']['home'], 'package_id' => $id, 'package_name' => $id . '.vwm' ) ) );
	}

	/* -------------------------------------------------------------- job control */

	/**
	 * Resume lookup: active job id + token for the logged-in administrator.
	 * The token is stable for the life of the job so several tabs can follow it.
	 *
	 * @return void
	 */
	public static function active_job() {
		Security::guard( 'active', 120 );
		$job = Job::find_active();
		if ( ! $job ) {
			wp_send_json_success( array( 'job' => null ) );
		}
		$token = isset( $job->s['token'] ) ? (string) $job->s['token'] : '';
		if ( '' === $token ) {
			// Jobs created before tokens were stored: issue one (only possible when no client holds it).
			$token                = Util::rand_hex( 32 );
			$job->s['token']      = $token;
			$job->s['token_hash'] = hash( 'sha256', $token );
			$job->save( true );
		}
		wp_send_json_success( array( 'job' => $job->s['id'], 'token' => $token, 'snapshot' => $job->snapshot() ) );
	}

	/**
	 * Token-authenticated job endpoints via admin-ajax (used by the browser).
	 *
	 * @return void
	 */
	public static function job_endpoint() {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce and capability are checked below; the action name only selects the operation.
		$op     = str_replace( 'viusoko_wpm_', '', $action );
		$id     = preg_replace( '/[^a-f0-9-]/', '', (string) self::req( 'job' ) );
		$tok    = preg_replace( '/[^a-f0-9]/', '', (string) self::req( 'token' ) );

		if ( is_user_logged_in() ) {
			// Normal case: administrator with a valid nonce.
			Security::guard( 'job', 1500 );
			$job = Runner::authorise( $id, $tok );
		} else {
			// The only logged-out case: an import has already replaced the database, which
			// ends the administrator's login. Only read progress / continue that one job,
			// and only with the job's secret token.
			if ( ! in_array( $op, array( 'tick', 'status' ), true ) || ! Security::rate_ok( 'job:' . Security::ip(), 600 ) ) {
				wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'viusoko-migration' ), 'code' => 'forbidden' ), 403 );
			}
			$job = Runner::authorise( $id, $tok );
			if ( $job && ( ! in_array( $job->s['type'], array( 'import', 'restore' ), true ) || empty( $job->s['db_switched'] ) ) ) {
				$job = null;
			}
		}
		if ( ! $job ) {
			wp_send_json_error( array( 'message' => __( 'Unknown job or invalid token.', 'viusoko-migration' ), 'code' => 'forbidden' ), 403 );
		}
		$max = max( 2.0, min( 120.0, (float) Settings::get( 'max_time', 15 ) ) );
		switch ( $op ) {
			case 'status':
				wp_send_json_success( $job->snapshot() );
				break;
			case 'cancel':
				wp_send_json_success( self::do_cancel( $job ) );
				break;
			case 'retry':
				wp_send_json_success( self::do_retry( $job ) );
				break;
			default:
				wp_send_json_success( Runner::tick( $id, max( 1.0, min( $max, (float) self::req( 'budget', 6 ) ) ), true ) );
		}
	}

	/**
	 * Cancel (or discard) a job.
	 *
	 * @param Job $job Job.
	 * @return array
	 */
	public static function do_cancel( Job $job ) {
		if ( 'failed' === $job->s['status'] ) {
			Runner::discard( $job );
			return $job->snapshot();
		}
		if ( $job->s['critical'] ) {
			return $job->snapshot() + array( 'refused' => 'critical' );
		}
		$job->request_cancel();
		// If nothing is running, apply the cancellation immediately.
		$lock = fopen( $job->dir . '/.lock', 'c' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		if ( $lock && flock( $lock, LOCK_EX | LOCK_NB ) ) {
			$fresh = Job::load( $job->s['id'] );
			if ( $fresh && in_array( $fresh->s['status'], Job::ACTIVE, true ) ) {
				Runner::discard( $fresh );
			}
			flock( $lock, LOCK_UN );
			fclose( $lock ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			$job = Job::load( $job->s['id'] ) ?: $job;
		}
		return $job->snapshot();
	}

	/**
	 * Retry a failed job from its last checkpoint.
	 *
	 * @param Job $job Job.
	 * @return array
	 */
	public static function do_retry( Job $job ) {
		if ( 'failed' === $job->s['status'] ) {
			$job->s['status']   = 'processing';
			$job->s['error']    = null;
			$job->s['finished'] = 0;
			unset( $job->s['done_hooks'] );
			$job->log( 'Retrying from the last checkpoint.' );
			$job->save( true );
			History::upsert( $job->s );
		}
		return $job->snapshot();
	}

	/* ------------------------------------------------------------ misc admin */

	/**
	 * Signed (nonce) download links for a package or job log.
	 *
	 * @return void
	 */
	public static function link() {
		Security::guard( 'link', 120 );
		$kind = sanitize_key( (string) self::req( 'kind' ) );
		if ( 'package' === $kind ) {
			$id = Security::package_id( self::req( 'id' ) );
			if ( ! $id || ! Storage::package_path( $id ) ) {
				self::fail( __( 'Package not found.', 'viusoko-migration' ), '', 404 );
			}
			wp_send_json_success( array( 'url' => Admin\Admin::package_url( $id ) ) );
		}
		$job = preg_replace( '/[^a-f0-9-]/', '', (string) self::req( 'id' ) );
		if ( ! Storage::valid_job_id( $job ) ) {
			self::fail( __( 'Invalid job.', 'viusoko-migration' ) );
		}
		wp_send_json_success( array( 'url' => Admin\Admin::log_url( $job ) ) );
	}

	/**
	 * Delete a package.
	 *
	 * @return void
	 */
	public static function delete_package() {
		Security::guard( 'delete', 30 );
		$id = Security::package_id( self::req( 'package_id' ) );
		if ( ! $id || ! Backup_Manager::get( $id ) ) {
			self::fail( __( 'Package not found.', 'viusoko-migration' ), '', 404 );
		}
		Backup_Manager::delete( $id );
		wp_send_json_success();
	}

	/**
	 * Privacy and maintenance actions.
	 *
	 * @return void
	 */
	public static function privacy() {
		Security::guard( 'privacy', 20 );
		$op = sanitize_key( (string) self::req( 'op' ) );
		if ( Job::any_active() && in_array( $op, array( 'delete_backups', 'delete_temp', 'reset_settings' ), true ) ) {
			self::fail( __( 'A migration is running. Please wait until it has finished.', 'viusoko-migration' ), '', 409 );
		}
		switch ( $op ) {
			case 'clear_history':
				$n = History::clear();
				wp_send_json_success( array( 'message' => sprintf( /* translators: %d: number of history entries */ _n( '%d history entry deleted.', '%d history entries deleted.', $n, 'viusoko-migration' ), $n ) ) );
				break;
			case 'delete_temp':
				$r = Storage::cleanup_temp( true );
				delete_transient( System_Info::SIZE_TRANSIENT );
				wp_send_json_success( array( 'message' => sprintf( /* translators: %d: number of temporary items */ _n( '%d temporary item deleted.', '%d temporary items deleted.', $r['removed'], 'viusoko-migration' ), $r['removed'] ) ) );
				break;
			case 'delete_backups':
				$n = Backup_Manager::delete_all();
				wp_send_json_success( array( 'message' => sprintf( /* translators: %d: number of packages */ _n( '%d package deleted.', '%d packages deleted.', $n, 'viusoko-migration' ), $n ) ) );
				break;
			case 'reset_settings':
				Settings::reset();
				wp_send_json_success( array( 'message' => __( 'Settings were reset to their defaults.', 'viusoko-migration' ) ) );
				break;
		}
		self::fail( __( 'Unknown action.', 'viusoko-migration' ) );
	}

	/* -------------------------------------------------------------- downloads */

	/**
	 * Stream a package to an authenticated administrator.
	 *
	 * @return void
	 */
	public static function download() {
		$id = Security::package_id( isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '' );
		if ( ! current_user_can( Security::CAP ) || ! $id || ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '', 'viusoko_wpm_dl_' . $id ) ) {
			wp_die( esc_html__( 'You are not allowed to download this file.', 'viusoko-migration' ), '', array( 'response' => 403 ) );
		}
		if ( ! Security::rate_ok( 'dl:u' . get_current_user_id(), 30 ) ) {
			wp_die( esc_html__( 'Too many downloads. Please wait a minute.', 'viusoko-migration' ), '', array( 'response' => 429 ) );
		}
		$path = Storage::package_path( $id );
		if ( ! $path ) {
			wp_die( esc_html__( 'Package not found.', 'viusoko-migration' ), '', array( 'response' => 404 ) );
		}
		self::stream( $path, basename( $path ), 'application/octet-stream' );
	}

	/**
	 * Download a job log.
	 *
	 * @return void
	 */
	public static function download_log() {
		$job = isset( $_GET['job'] ) ? preg_replace( '/[^a-f0-9-]/', '', sanitize_text_field( wp_unslash( $_GET['job'] ) ) ) : '';
		if ( ! current_user_can( Security::CAP ) || ! Storage::valid_job_id( $job ) || ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '', 'viusoko_wpm_log_' . $job ) ) {
			wp_die( esc_html__( 'You are not allowed to download this log.', 'viusoko-migration' ), '', array( 'response' => 403 ) );
		}
		$f = Storage::logs_dir() . '/' . $job . '.log';
		if ( ! is_file( $f ) ) {
			$d = Job::dir_for( $job );
			$f = $d ? $d . '/job.log' : '';
		}
		if ( ! $f || ! is_readable( $f ) ) {
			wp_die( esc_html__( 'The log is no longer available.', 'viusoko-migration' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="viusoko-migration-' . $job . '.log"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo esc_html( Util::mask( (string) file_get_contents( $f ) ) );
		exit;
	}

	/**
	 * Stream a file with Range support.
	 *
	 * @param string $path File.
	 * @param string $name Download name.
	 * @param string $type Content type.
	 * @return void
	 */
	private static function stream( $path, $name, $type ) {
		$size  = (int) filesize( $path );
		$start = 0;
		$end   = $size - 1;
		if ( isset( $_SERVER['HTTP_RANGE'] ) && preg_match( '/bytes=(\d*)-(\d*)/', sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ), $m ) ) {
			if ( '' !== $m[1] ) {
				$start = (int) $m[1];
			}
			if ( '' !== $m[2] ) {
				$end = min( $end, (int) $m[2] );
			}
			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}
			status_header( 206 );
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Disposition: attachment; filename="' . rawurlencode( $name ) . '"' );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'X-Content-Type-Options: nosniff' );
		@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Long migration steps need extra run time.
		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		fseek( $fh, $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $fh ) && 0 === connection_aborted() ) {
			$buf = fread( $fh, min( 1048576, $left ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
			if ( false === $buf ) {
				break;
			}
			echo $buf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw bytes of a package file being downloaded.
			$left -= strlen( $buf );
			flush();
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Large package files are streamed in small chunks, which WP_Filesystem cannot do.
		exit;
	}
}
