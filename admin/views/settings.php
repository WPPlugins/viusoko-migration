<?php
/**
 * Settings view.
 *
 * @package Viusoko\WPM
 */

use Viusoko\WPM\Admin\Admin as A;
use Viusoko\WPM\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$viusoko_wpm_s   = Settings::all();
$viusoko_wpm_n   = Settings::OPTION;
$viusoko_wpm_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorised by Security::guard() or the per-job token; read-only display value.
$viusoko_wpm_tabs = array(
	'general'   => __( 'General', 'viusoko-migration' ),
	'migration' => __( 'Migration', 'viusoko-migration' ),
	'backup'    => __( 'Backup', 'viusoko-migration' ),
	'privacy'   => __( 'Privacy', 'viusoko-migration' ),
);
if ( ! isset( $viusoko_wpm_tabs[ $viusoko_wpm_tab ] ) ) {
	$viusoko_wpm_tab = 'general';
}
?>
<?php if ( isset( $_GET['settings-updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorised by Security::guard() or the per-job token; read-only display value. ?>
	<div class="vwpm-callout vwpm-callout--ok"><?php A::html( A::icon( 'check' ) );?><div><strong><?php esc_html_e( 'Settings saved.', 'viusoko-migration' ); ?></strong></div></div>
<?php endif; ?>
<div class="vwpm-seg vwpm-seg--tabs" role="tablist">
	<?php foreach ( $viusoko_wpm_tabs as $viusoko_wpm_k => $viusoko_wpm_l ) : ?>
		<button type="button" class="vwpm-seg__b<?php echo $viusoko_wpm_k === $viusoko_wpm_tab ? ' is-on' : ''; ?>" role="tab" data-stab="<?php echo esc_attr( $viusoko_wpm_k ); ?>"><?php echo esc_html( $viusoko_wpm_l ); ?></button>
	<?php endforeach; ?>
</div>

<form method="post" action="options.php" class="vwpm-settings" id="vwpm-settings-form">
	<?php settings_fields( 'viusoko_wpm_group' ); ?>
	<input type="hidden" name="_wp_http_referer" value="<?php echo esc_attr( add_query_arg( 'settings-updated', '1', A::url( 'settings' ) ) ); ?>">

	<section class="vwpm-card vwpm-pane" data-pane="general"<?php echo 'general' === $viusoko_wpm_tab ? '' : ' hidden'; ?>>
		<h3><?php esc_html_e( 'General', 'viusoko-migration' ); ?></h3>
		<div class="vwpm-form vwpm-form--2">
			<label class="vwpm-field"><span><?php esc_html_e( 'Plugin language', 'viusoko-migration' ); ?></span>
				<select class="vwpm-input" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[language]">
					<option value="site" <?php selected( (string) $viusoko_wpm_s['language'], (string) 'site' );?>><?php esc_html_e( 'Same as the website', 'viusoko-migration' ); ?></option>
					<option value="en_US" <?php selected( (string) $viusoko_wpm_s['language'], (string) 'en_US' );?>>English</option>
					<option value="sw_KE" <?php selected( (string) $viusoko_wpm_s['language'], (string) 'sw_KE' );?>>Kiswahili</option>
				</select></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'Colour mode', 'viusoko-migration' ); ?></span>
				<select class="vwpm-input" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[theme]">
					<option value="light" <?php selected( (string) $viusoko_wpm_s['theme'], (string) 'light' );?>><?php esc_html_e( 'Light', 'viusoko-migration' ); ?></option>
					<option value="dark" <?php selected( (string) $viusoko_wpm_s['theme'], (string) 'dark' );?>><?php esc_html_e( 'Dark', 'viusoko-migration' ); ?></option>
					<option value="auto" <?php selected( (string) $viusoko_wpm_s['theme'], (string) 'auto' );?>><?php esc_html_e( 'Follow my device', 'viusoko-migration' ); ?></option>
				</select></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'Date format', 'viusoko-migration' ); ?></span>
				<select class="vwpm-input" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[date_format]">
					<option value="site" <?php selected( (string) $viusoko_wpm_s['date_format'], (string) 'site' );?>><?php esc_html_e( 'Same as WordPress', 'viusoko-migration' ); ?></option>
					<?php foreach ( array( 'Y-m-d', 'd/m/Y', 'm/d/Y', 'j F Y' ) as $viusoko_wpm_f ) : ?>
						<option value="<?php echo esc_attr( $viusoko_wpm_f ); ?>" <?php selected( (string) $viusoko_wpm_s['date_format'], (string) $viusoko_wpm_f );?>><?php echo esc_html( wp_date( $viusoko_wpm_f ) ); ?></option>
					<?php endforeach; ?>
				</select></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'Time format', 'viusoko-migration' ); ?></span>
				<select class="vwpm-input" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[time_format]">
					<option value="site" <?php selected( (string) $viusoko_wpm_s['time_format'], (string) 'site' );?>><?php esc_html_e( 'Same as WordPress', 'viusoko-migration' ); ?></option>
					<?php foreach ( array( 'H:i', 'g:i a' ) as $viusoko_wpm_f ) : ?>
						<option value="<?php echo esc_attr( $viusoko_wpm_f ); ?>" <?php selected( (string) $viusoko_wpm_s['time_format'], (string) $viusoko_wpm_f );?>><?php echo esc_html( wp_date( $viusoko_wpm_f ) ); ?></option>
					<?php endforeach; ?>
				</select></label>
		</div>
		<label class="vwpm-switch"><input type="checkbox" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[reduce_motion]" value="1" <?php checked( $viusoko_wpm_s['reduce_motion'] ); ?>><span class="vwpm-switch__t"></span><span><strong><?php esc_html_e( 'Reduce animations', 'viusoko-migration' ); ?></strong></span></label>
		<label class="vwpm-switch"><input type="checkbox" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[notify_dashboard]" value="1" <?php checked( $viusoko_wpm_s['notify_dashboard'] ); ?>><span class="vwpm-switch__t"></span><span><strong><?php esc_html_e( 'Show a dashboard notice when a job finishes', 'viusoko-migration' ); ?></strong></span></label>
		<label class="vwpm-switch"><input type="checkbox" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[notify_email]" value="1" <?php checked( $viusoko_wpm_s['notify_email'] ); ?>><span class="vwpm-switch__t"></span><span><strong><?php esc_html_e( 'E-mail me when a job finishes or fails', 'viusoko-migration' ); ?></strong></span></label>
		<label class="vwpm-field"><span><?php esc_html_e( 'Send notifications to', 'viusoko-migration' ); ?></span>
			<input class="vwpm-input" type="email" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[notify_address]" value="<?php echo esc_attr( $viusoko_wpm_s['notify_address'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>"></label>
		<label class="vwpm-switch"><input type="checkbox" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[promo_enabled]" value="1" <?php checked( $viusoko_wpm_s['promo_enabled'] ); ?>><span class="vwpm-switch__t"></span><span><strong><?php esc_html_e( 'Show Viusoko plugin suggestions on the dashboard', 'viusoko-migration' ); ?></strong></span></label>
	</section>

	<section class="vwpm-card vwpm-pane" data-pane="migration"<?php echo 'migration' === $viusoko_wpm_tab ? '' : ' hidden'; ?>>
		<h3><?php esc_html_e( 'Migration', 'viusoko-migration' ); ?></h3>
		<p class="vwpm-muted"><?php esc_html_e( 'These control speed and resource use. If your host is slow or strict, lower the values.', 'viusoko-migration' ); ?></p>
		<div class="vwpm-form vwpm-form--2">
			<label class="vwpm-field"><span><?php esc_html_e( 'Database rows per batch', 'viusoko-migration' ); ?> <?php A::html( A::tip( __( 'How many rows are read at a time. Lower uses less memory.', 'viusoko-migration' ) ) );?></span>
				<input class="vwpm-input" type="number" min="50" max="5000" step="50" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[batch_size]" value="<?php echo esc_attr( $viusoko_wpm_s['batch_size'] ); ?>"></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'Maximum processing time per step (seconds)', 'viusoko-migration' ); ?> <?php A::html( A::tip( __( 'Each step stops after this long and continues in the next one. Keep it below your server’s time limit.', 'viusoko-migration' ) ) );?></span>
				<input class="vwpm-input" type="number" min="5" max="120" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[max_time]" value="<?php echo esc_attr( $viusoko_wpm_s['max_time'] ); ?>"></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'File copy chunk size (KB)', 'viusoko-migration' ); ?></span>
				<input class="vwpm-input" type="number" min="128" max="8192" step="128" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[file_chunk_kb]" value="<?php echo esc_attr( $viusoko_wpm_s['file_chunk_kb'] ); ?>"></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'Archive format', 'viusoko-migration' ); ?></span>
				<select class="vwpm-input" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[archive_format]">
					<option value="gzip" <?php selected( (string) $viusoko_wpm_s['archive_format'], (string) 'gzip' );?>><?php esc_html_e( 'Compressed .vwm (smaller)', 'viusoko-migration' ); ?></option>
					<option value="store" <?php selected( (string) $viusoko_wpm_s['archive_format'], (string) 'store' );?>><?php esc_html_e( 'Uncompressed .vwm (fastest)', 'viusoko-migration' ); ?></option>
				</select></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'Compression level (1 fastest – 9 smallest)', 'viusoko-migration' ); ?></span>
				<input class="vwpm-input" type="number" min="1" max="9" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[compression_level]" value="<?php echo esc_attr( $viusoko_wpm_s['compression_level'] ); ?>"></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'Temporary directory (optional)', 'viusoko-migration' ); ?> <?php A::html( A::tip( __( 'An absolute path with plenty of free space. Leave empty to use the private folder inside wp-content.', 'viusoko-migration' ) ) );?></span>
				<input class="vwpm-input" type="text" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[temp_dir]" value="<?php echo esc_attr( $viusoko_wpm_s['temp_dir'] ); ?>" placeholder="/path/with/space"></label>
		</div>
		<label class="vwpm-switch"><input type="checkbox" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[auto_cleanup]" value="1" <?php checked( $viusoko_wpm_s['auto_cleanup'] ); ?>><span class="vwpm-switch__t"></span><span><strong><?php esc_html_e( 'Automatic cleanup of temporary files', 'viusoko-migration' ); ?></strong></span></label>
		<label class="vwpm-field vwpm-field--narrow"><span><?php esc_html_e( 'Remove leftovers older than (hours)', 'viusoko-migration' ); ?></span>
			<input class="vwpm-input" type="number" min="1" max="720" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[temp_ttl_hours]" value="<?php echo esc_attr( $viusoko_wpm_s['temp_ttl_hours'] ); ?>"></label>
		<div class="vwpm-form vwpm-form--2">
			<label class="vwpm-field"><span><?php esc_html_e( 'Always exclude these folders', 'viusoko-migration' ); ?> <?php A::html( A::tip( __( 'One per line, relative to the WordPress folder.', 'viusoko-migration' ) ) );?></span>
				<textarea class="vwpm-input" rows="4" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[excluded_dirs]" placeholder="wp-content/uploads/videos"><?php echo esc_textarea( $viusoko_wpm_s['excluded_dirs'] ); ?></textarea></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'Always exclude these database tables', 'viusoko-migration' ); ?> <?php A::html( A::tip( __( 'One per line. The prefix may be omitted. * is a wildcard.', 'viusoko-migration' ) ) );?></span>
				<textarea class="vwpm-input" rows="4" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[excluded_tables]" placeholder="actionscheduler_logs"><?php echo esc_textarea( $viusoko_wpm_s['excluded_tables'] ); ?></textarea></label>
		</div>
	</section>

	<section class="vwpm-card vwpm-pane" data-pane="backup"<?php echo 'backup' === $viusoko_wpm_tab ? '' : ' hidden'; ?>>
		<h3><?php esc_html_e( 'Backup', 'viusoko-migration' ); ?></h3>
		<div class="vwpm-form vwpm-form--2">
			<label class="vwpm-field"><span><?php esc_html_e( 'Keep the latest … backups', 'viusoko-migration' ); ?></span>
				<input class="vwpm-input" type="number" min="1" max="100" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[retention_count]" value="<?php echo esc_attr( $viusoko_wpm_s['retention_count'] ); ?>"></label>
			<label class="vwpm-field"><span><?php esc_html_e( 'Default backup type', 'viusoko-migration' ); ?></span>
				<select class="vwpm-input" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[backup_default]">
					<option value="full" <?php selected( (string) $viusoko_wpm_s['backup_default'], (string) 'full' );?>><?php esc_html_e( 'Full (database + files)', 'viusoko-migration' ); ?></option>
					<option value="database" <?php selected( (string) $viusoko_wpm_s['backup_default'], (string) 'database' );?>><?php esc_html_e( 'Database only', 'viusoko-migration' ); ?></option>
					<option value="files" <?php selected( (string) $viusoko_wpm_s['backup_default'], (string) 'files' );?>><?php esc_html_e( 'Files only', 'viusoko-migration' ); ?></option>
				</select></label>
		</div>
		<label class="vwpm-field"><span><?php esc_html_e( 'Backup location (optional)', 'viusoko-migration' ); ?> <?php A::html( A::tip( __( 'An absolute folder path, ideally outside your public web folder. Leave empty for the private default.', 'viusoko-migration' ) ) );?></span>
			<input class="vwpm-input" type="text" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[backup_location]" value="<?php echo esc_attr( $viusoko_wpm_s['backup_location'] ); ?>" placeholder="/home/user/viusoko-backups"></label>
		<label class="vwpm-switch"><input type="checkbox" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[backup_cleanup]" value="1" <?php checked( $viusoko_wpm_s['backup_cleanup'] ); ?>><span class="vwpm-switch__t"></span><span><strong><?php esc_html_e( 'Automatically delete older backups', 'viusoko-migration' ); ?></strong> <small><?php esc_html_e( 'The only remaining backup or recovery point is never deleted automatically.', 'viusoko-migration' ); ?></small></span></label>
	</section>

	<section class="vwpm-card vwpm-pane" data-pane="privacy"<?php echo 'privacy' === $viusoko_wpm_tab ? '' : ' hidden'; ?>>
		<h3><?php esc_html_e( 'Privacy and cleanup', 'viusoko-migration' ); ?></h3>
		<p class="vwpm-muted"><?php esc_html_e( 'These actions cannot be undone. You will be asked to confirm each one.', 'viusoko-migration' ); ?></p>
		<div class="vwpm-danger-list">
			<?php
			$viusoko_wpm_ops = array(
				'clear_history'  => array( __( 'Clear migration history', 'viusoko-migration' ), __( 'Removes the list of past jobs. Backups are not affected.', 'viusoko-migration' ) ),
				'delete_temp'    => array( __( 'Delete temporary files', 'viusoko-migration' ), __( 'Removes unfinished uploads, staging data and leftover work folders.', 'viusoko-migration' ) ),
				'delete_backups' => array( __( 'Delete all backup archives', 'viusoko-migration' ), __( 'Permanently deletes every backup, export and recovery package from this server.', 'viusoko-migration' ) ),
				'reset_settings' => array( __( 'Reset plugin settings', 'viusoko-migration' ), __( 'Restores every setting on this page to its default.', 'viusoko-migration' ) ),
			);
			foreach ( $viusoko_wpm_ops as $viusoko_wpm_k => $viusoko_wpm_o ) :
				?>
				<div class="vwpm-danger-row">
					<div><strong><?php echo esc_html( $viusoko_wpm_o[0] ); ?></strong><small><?php echo esc_html( $viusoko_wpm_o[1] ); ?></small></div>
					<button type="button" class="vwpm-btn vwpm-btn--danger-o" data-privacy="<?php echo esc_attr( $viusoko_wpm_k ); ?>" data-title="<?php echo esc_attr( $viusoko_wpm_o[0] ); ?>"><?php echo esc_html( $viusoko_wpm_o[0] ); ?></button>
				</div>
			<?php endforeach; ?>
		</div>
		<label class="vwpm-switch"><input type="checkbox" name="<?php echo esc_attr( $viusoko_wpm_n ); ?>[delete_on_uninstall]" value="1" <?php checked( $viusoko_wpm_s['delete_on_uninstall'] ); ?>><span class="vwpm-switch__t"></span><span><strong><?php esc_html_e( 'Delete all plugin data when the plugin is deleted', 'viusoko-migration' ); ?></strong> <small><?php esc_html_e( 'Off by default, so reinstalling never loses your backups or history.', 'viusoko-migration' ); ?></small></span></label>
	</section>

	<div class="vwpm-savebar"><button type="submit" class="vwpm-btn vwpm-btn--primary vwpm-btn--lg"><?php A::html( A::icon( 'check' ) );?><?php esc_html_e( 'Save settings', 'viusoko-migration' ); ?></button></div>
</form>
