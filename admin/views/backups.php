<?php
/**
 * Backups view.
 *
 * @package Viusoko\WPM
 */

use Viusoko\WPM\Admin\Admin as A;
use Viusoko\WPM\Backup_Manager;
use Viusoko\WPM\Settings;
use Viusoko\WPM\Storage;
use Viusoko\WPM\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$viusoko_wpm_all   = Backup_Manager::all();
$viusoko_wpm_total = array_sum( array_column( $viusoko_wpm_all, 'size' ) );
$viusoko_wpm_def   = Settings::get( 'backup_default', 'full' );
$viusoko_wpm_purpose = array(
	'backup'   => __( 'Backup', 'viusoko-migration' ),
	'export'   => __( 'Export', 'viusoko-migration' ),
	'recovery' => __( 'Recovery point', 'viusoko-migration' ),
	'imported' => __( 'Uploaded', 'viusoko-migration' ),
);
$viusoko_wpm_scope = array(
	'full'     => __( 'Full', 'viusoko-migration' ),
	'database' => __( 'Database', 'viusoko-migration' ),
	'files'    => __( 'Files', 'viusoko-migration' ),
	'custom'   => __( 'Custom', 'viusoko-migration' ),
);
?>
<section class="vwpm-card vwpm-bk-create">
	<div>
		<h3><?php esc_html_e( 'Create a backup', 'viusoko-migration' ); ?></h3>
		<p class="vwpm-muted"><?php echo esc_html( sprintf( /* translators: %d: number */ __( 'Keeps your latest %d backups automatically. The newest recovery point is never deleted.', 'viusoko-migration' ), (int) Settings::get( 'retention_count', 5 ) ) ); ?></p>
	</div>
	<div class="vwpm-bk-create__act">
		<div class="vwpm-seg" id="vwpm-bk-type">
			<?php foreach ( array( 'full' => __( 'Full', 'viusoko-migration' ), 'database' => __( 'Database', 'viusoko-migration' ), 'files' => __( 'Files only', 'viusoko-migration' ) ) as $viusoko_wpm_k => $viusoko_wpm_l ) : ?>
				<button type="button" class="vwpm-seg__b<?php echo $viusoko_wpm_k === $viusoko_wpm_def ? ' is-on' : ''; ?>" data-bk="<?php echo esc_attr( $viusoko_wpm_k ); ?>"><?php echo esc_html( $viusoko_wpm_l ); ?></button>
			<?php endforeach; ?>
		</div>
		<button type="button" class="vwpm-btn vwpm-btn--primary" id="vwpm-bk-start"><?php A::html( A::icon( 'shield' ) );?><?php esc_html_e( 'Create backup', 'viusoko-migration' ); ?></button>
	</div>
</section>

<section class="vwpm-card" id="restore">
	<div class="vwpm-card__title"><?php esc_html_e( 'Backups and packages', 'viusoko-migration' ); ?>
		<span class="vwpm-muted"><?php echo esc_html( sprintf( /* translators: 1: count 2: size */ _n( '%1$d file · %2$s', '%1$d files · %2$s', count( $viusoko_wpm_all ), 'viusoko-migration' ), count( $viusoko_wpm_all ), Util::bytes( $viusoko_wpm_total ) ) ); ?></span></div>
	<?php if ( ! $viusoko_wpm_all ) : ?>
		<div class="vwpm-empty"><?php A::html( A::icon( 'database' ) );?><p><?php esc_html_e( 'No backups yet. Create your first backup above.', 'viusoko-migration' ); ?></p></div>
	<?php else : ?>
	<div class="vwpm-tablewrap">
	<table class="vwpm-table">
		<thead><tr>
			<th><?php esc_html_e( 'Name', 'viusoko-migration' ); ?></th><th><?php esc_html_e( 'Type', 'viusoko-migration' ); ?></th><th><?php esc_html_e( 'Size', 'viusoko-migration' ); ?></th>
			<th><?php esc_html_e( 'Created', 'viusoko-migration' ); ?></th><th><?php esc_html_e( 'Status', 'viusoko-migration' ); ?></th><th class="vwpm-t-r"><?php esc_html_e( 'Actions', 'viusoko-migration' ); ?></th></tr></thead>
		<tbody>
		<?php foreach ( $viusoko_wpm_all as $viusoko_wpm_p ) : ?>
			<tr data-id="<?php echo esc_attr( $viusoko_wpm_p['id'] ); ?>">
				<td data-label="<?php esc_attr_e( 'Name', 'viusoko-migration' ); ?>"><strong class="vwpm-wrapany"><?php echo esc_html( $viusoko_wpm_p['label'] ?: $viusoko_wpm_p['file'] ); ?></strong>
					<?php if ( $viusoko_wpm_p['label'] ) : ?><small class="vwpm-wrapany"><?php echo esc_html( $viusoko_wpm_p['file'] ); ?></small><?php endif; ?>
					<?php if ( $viusoko_wpm_p['sha256'] ) : ?><small class="vwpm-mono" title="SHA-256">sha256 <?php echo esc_html( substr( $viusoko_wpm_p['sha256'], 0, 16 ) ); ?>…</small><?php endif; ?></td>
				<td data-label="<?php esc_attr_e( 'Type', 'viusoko-migration' ); ?>"><span class="vwpm-tag"><?php echo esc_html( $viusoko_wpm_purpose[ $viusoko_wpm_p['purpose'] ] ?? $viusoko_wpm_p['purpose'] ); ?></span> <?php echo $viusoko_wpm_p['scope'] ? '<span class="vwpm-muted">' . esc_html( $viusoko_wpm_scope[ $viusoko_wpm_p['scope'] ] ?? $viusoko_wpm_p['scope'] ) . '</span>' : '';?></td>
				<td data-label="<?php esc_attr_e( 'Size', 'viusoko-migration' ); ?>"><?php echo esc_html( Util::bytes( $viusoko_wpm_p['size'] ) ); ?></td>
				<td data-label="<?php esc_attr_e( 'Created', 'viusoko-migration' ); ?>"><?php echo esc_html( A::date( $viusoko_wpm_p['created'] ) ); ?></td>
				<td data-label="<?php esc_attr_e( 'Status', 'viusoko-migration' ); ?>"><?php A::html( A::chip( $viusoko_wpm_p['status'] ) );?></td>
				<td class="vwpm-t-r vwpm-acts">
					<a class="vwpm-btn vwpm-btn--sm" href="<?php echo esc_url( A::package_url( $viusoko_wpm_p['id'] ) ); ?>"><?php A::html( A::icon( 'download' ) );?><?php esc_html_e( 'Download', 'viusoko-migration' ); ?></a>
					<button type="button" class="vwpm-btn vwpm-btn--sm" data-restore="<?php echo esc_attr( $viusoko_wpm_p['id'] ); ?>"><?php A::html( A::icon( 'restore' ) );?><?php esc_html_e( 'Restore', 'viusoko-migration' ); ?></button>
					<button type="button" class="vwpm-btn vwpm-btn--sm vwpm-btn--ghost vwpm-danger-t" data-delete="<?php echo esc_attr( $viusoko_wpm_p['id'] ); ?>" aria-label="<?php esc_attr_e( 'Delete', 'viusoko-migration' ); ?>"><?php A::html( A::icon( 'trash' ) );?></button>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
	<?php endif; ?>
	<p class="vwpm-note"><?php echo esc_html( sprintf( /* translators: %s: folder */ __( 'Stored in a private folder (%s). Files are never reachable by a public link; downloads need an administrator login.', 'viusoko-migration' ), basename( dirname( Storage::packages_dir() ) ) === 'wp-content' ? basename( Storage::packages_dir() ) : 'wp-content/…/packages' ) ); ?></p>
</section>
