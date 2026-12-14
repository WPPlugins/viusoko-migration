<?php
/**
 * Dashboard view.
 *
 * @package Viusoko\WPM
 */

use Viusoko\WPM\Admin\Admin as A;
use Viusoko\WPM\Backup_Manager;
use Viusoko\WPM\Db;
use Viusoko\WPM\History;
use Viusoko\WPM\Settings;
use Viusoko\WPM\System_Info;
use Viusoko\WPM\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $wp_version, $wpdb;
$viusoko_wpm_sizes   = System_Info::sizes();
$viusoko_wpm_db_size = Db::site_size();
$viusoko_wpm_free    = Util::disk_free( WP_CONTENT_DIR );
$viusoko_wpm_recent  = History::query( array( 'limit' => 5 ) );
$viusoko_wpm_trend   = array_reverse( History::query( array( 'limit' => 40 ) ) );
$viusoko_wpm_maxb    = 1;
foreach ( $viusoko_wpm_trend as $viusoko_wpm_t ) {
	$viusoko_wpm_maxb = max( $viusoko_wpm_maxb, (int) $viusoko_wpm_t['package_size'] );
}
$viusoko_wpm_upd = get_site_transient( 'update_plugins' );
$viusoko_wpm_upd_available = ( $viusoko_wpm_upd && isset( $viusoko_wpm_upd->response[ VIUSOKO_WPM_BASENAME ] ) ) ? $viusoko_wpm_upd->response[ VIUSOKO_WPM_BASENAME ] : null;
$viusoko_wpm_files_sz = isset( $viusoko_wpm_sizes['install'] ) ? max( 0, $viusoko_wpm_sizes['install'] - $viusoko_wpm_sizes['uploads'] ) : 0;
$viusoko_wpm_total    = isset( $viusoko_wpm_sizes['install'] ) ? $viusoko_wpm_sizes['install'] + $viusoko_wpm_db_size : 0;
?>
<?php if ( $viusoko_wpm_upd_available ) : ?>
	<div class="vwpm-callout vwpm-callout--info">
		<?php A::html( A::icon( 'bolt' ) );?>
		<div><strong><?php /* translators: %s: version */ echo esc_html( sprintf( __( 'Version %s is available.', 'viusoko-migration' ), $viusoko_wpm_upd_available->new_version ) ); ?></strong>
		<a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Update from the Plugins page', 'viusoko-migration' ); ?></a></div>
	</div>
<?php endif; ?>

<section class="vwpm-grid vwpm-grid--hero">
	<article class="vwpm-card vwpm-hero" id="vwpm-footprint" data-total="<?php echo esc_attr( $viusoko_wpm_total ); ?>">
		<div class="vwpm-hero__top">
			<div>
				<div class="vwpm-eyebrow"><?php esc_html_e( 'Your website', 'viusoko-migration' ); ?></div>
				<div class="vwpm-site"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></div>
				<a class="vwpm-site__url" href="<?php echo esc_url( home_url( '/' ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( preg_replace( '#^https?://#', '', untrailingslashit( home_url() ) ) ); ?></a>
			</div>
			<div class="vwpm-hero__num">
				<div class="vwpm-bignum" id="vwpm-total"><?php echo $viusoko_wpm_total ? esc_html( Util::bytes( $viusoko_wpm_total ) ) : esc_html__( 'Calculating…', 'viusoko-migration' ); ?></div>
				<div class="vwpm-cap"><?php esc_html_e( 'Total size to migrate', 'viusoko-migration' ); ?></div>
			</div>
		</div>
		<div class="vwpm-meter" id="vwpm-meter" aria-hidden="true">
			<span class="vwpm-meter__fill" style="width:<?php echo $viusoko_wpm_total ? '100' : '35'; ?>%"></span>
			<span class="vwpm-meter__seg vwpm-meter__seg--files" style="width:<?php echo $viusoko_wpm_total ? esc_attr( round( 100 * $viusoko_wpm_files_sz / $viusoko_wpm_total, 2 ) ) : 0; ?>%"></span>
			<span class="vwpm-meter__seg vwpm-meter__seg--uploads" style="left:<?php echo $viusoko_wpm_total ? esc_attr( round( 100 * $viusoko_wpm_files_sz / $viusoko_wpm_total, 2 ) ) : 0; ?>%;width:<?php echo $viusoko_wpm_total ? esc_attr( round( 100 * ( $viusoko_wpm_sizes['uploads'] ?? 0 ) / $viusoko_wpm_total, 2 ) ) : 0; ?>%"></span>
			<span class="vwpm-meter__handle" style="left:calc(<?php echo $viusoko_wpm_total ? '100' : '35'; ?>% - 16px)"></span>
		</div>
		<ul class="vwpm-legend">
			<li><i class="vwpm-dot vwpm-dot--files"></i><?php esc_html_e( 'Files', 'viusoko-migration' ); ?> <b id="vwpm-sz-files"><?php echo $viusoko_wpm_total ? esc_html( Util::bytes( $viusoko_wpm_files_sz ) ) : '…'; ?></b></li>
			<li><i class="vwpm-dot vwpm-dot--uploads"></i><?php esc_html_e( 'Media', 'viusoko-migration' ); ?> <b id="vwpm-sz-uploads"><?php echo $viusoko_wpm_total ? esc_html( Util::bytes( $viusoko_wpm_sizes['uploads'] ?? 0 ) ) : '…'; ?></b></li>
			<li><i class="vwpm-dot vwpm-dot--db"></i><?php esc_html_e( 'Database', 'viusoko-migration' ); ?> <b><?php echo esc_html( Util::bytes( $viusoko_wpm_db_size ) ); ?></b></li>
			<li class="vwpm-legend__act"><button type="button" class="vwpm-link" id="vwpm-remeasure"><?php A::html( A::icon( 'refresh' ) );?><?php esc_html_e( 'Recalculate', 'viusoko-migration' ); ?></button></li>
		</ul>
		<div class="vwpm-trend">
			<div class="vwpm-trend__label"><?php esc_html_e( 'Package sizes over time', 'viusoko-migration' ); ?></div>
			<div class="vwpm-bars" role="img" aria-label="<?php esc_attr_e( 'Sizes of your recent exports and backups', 'viusoko-migration' ); ?>">
				<?php
				$viusoko_wpm_n = count( $viusoko_wpm_trend );
				for ( $viusoko_wpm_i = 0; $viusoko_wpm_i < max( 0, 40 - $viusoko_wpm_n ); $viusoko_wpm_i++ ) {
					echo '<span class="vwpm-bar is-ghost" style="--h:' . esc_attr( 18 + ( ( $viusoko_wpm_i * 37 ) % 30 ) ) . '%"></span>';
				}
				foreach ( $viusoko_wpm_trend as $viusoko_wpm_t ) {
					$viusoko_wpm_h = $viusoko_wpm_t['package_size'] > 0 ? max( 8, (int) round( 100 * $viusoko_wpm_t['package_size'] / $viusoko_wpm_maxb ) ) : 8;
					echo '<span class="vwpm-bar vwpm-bar--' . esc_attr( $viusoko_wpm_t['status'] ) . '" style="--h:' . esc_attr( $viusoko_wpm_h ) . '%" title="' . esc_attr( A::op_label( $viusoko_wpm_t['type'] ) . ' · ' . Util::bytes( $viusoko_wpm_t['package_size'] ) . ' · ' . $viusoko_wpm_t['status'] ) . '"></span>';
				}
				?>
			</div>
		</div>
	</article>

	<aside class="vwpm-card vwpm-activity">
		<div class="vwpm-card__title"><?php esc_html_e( 'Recent activity', 'viusoko-migration' ); ?>
			<a class="vwpm-link" href="<?php echo esc_url( A::url( 'history' ) ); ?>"><?php esc_html_e( 'View all', 'viusoko-migration' ); ?></a></div>
		<?php if ( ! $viusoko_wpm_recent ) : ?>
			<div class="vwpm-empty">
				<?php A::html( A::icon( 'history' ) );?>
				<p><?php esc_html_e( 'Nothing yet. Your exports, imports and backups will appear here.', 'viusoko-migration' ); ?></p>
			</div>
		<?php else : ?>
			<ul class="vwpm-list">
				<?php foreach ( $viusoko_wpm_recent as $viusoko_wpm_r ) : ?>
					<li class="vwpm-list__row">
						<span class="vwpm-avatar vwpm-avatar--<?php echo esc_attr( $viusoko_wpm_r['status'] ); ?>"><?php A::html( A::icon( in_array( $viusoko_wpm_r['type'], array( 'export', 'backup' ), true ) ? 'export' : 'import' ) );?></span>
						<span class="vwpm-list__main"><strong><?php echo esc_html( A::op_label( $viusoko_wpm_r['type'] ) ); ?></strong><small><?php echo esc_html( A::date( strtotime( $viusoko_wpm_r['started_at'] . ' UTC' ) ) ); ?></small></span>
						<?php A::html( A::chip( $viusoko_wpm_r['status'] ) );?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</aside>
</section>

<section class="vwpm-metrics">
	<article class="vwpm-card vwpm-metric">
		<div class="vwpm-metric__head"><span><?php esc_html_e( 'Database', 'viusoko-migration' ); ?></span><?php A::html( A::icon( 'database' ) );?></div>
		<div class="vwpm-metric__num"><?php echo esc_html( Util::bytes( $viusoko_wpm_db_size ) ); ?></div>
		<div class="vwpm-metric__sub"><?php echo esc_html( sprintf( /* translators: %s: version */ __( 'Server %s', 'viusoko-migration' ), $wpdb->db_version() ) ); ?></div>
		<div class="vwpm-line"><span style="width:<?php echo $viusoko_wpm_total ? esc_attr( min( 100, round( 100 * $viusoko_wpm_db_size / $viusoko_wpm_total ) ) ) : 20; ?>%"></span></div>
	</article>
	<article class="vwpm-card vwpm-metric">
		<div class="vwpm-metric__head"><span><?php esc_html_e( 'Installation size', 'viusoko-migration' ); ?></span><?php A::html( A::icon( 'folder' ) );?></div>
		<div class="vwpm-metric__num" id="vwpm-m-install"><?php echo isset( $viusoko_wpm_sizes['install'] ) ? esc_html( Util::bytes( $viusoko_wpm_sizes['install'] ) ) : '…'; ?></div>
		<div class="vwpm-metric__sub"><?php esc_html_e( 'WordPress files, plugins, themes, media', 'viusoko-migration' ); ?></div>
		<div class="vwpm-line"><span style="width:100%"></span></div>
	</article>
	<article class="vwpm-card vwpm-metric">
		<div class="vwpm-metric__head"><span><?php esc_html_e( 'Uploads', 'viusoko-migration' ); ?></span><?php A::html( A::icon( 'upload' ) );?></div>
		<div class="vwpm-metric__num" id="vwpm-m-uploads"><?php echo isset( $viusoko_wpm_sizes['uploads'] ) ? esc_html( Util::bytes( $viusoko_wpm_sizes['uploads'] ) ) : '…'; ?></div>
		<div class="vwpm-metric__sub"><?php echo isset( $viusoko_wpm_sizes['files'] ) ? esc_html( sprintf( /* translators: %s: number */ __( '%s files in total', 'viusoko-migration' ), number_format_i18n( $viusoko_wpm_sizes['files'] ) ) ) : esc_html__( 'Media library', 'viusoko-migration' ); ?></div>
		<div class="vwpm-line"><span style="width:<?php echo ! empty( $viusoko_wpm_sizes['install'] ) ? esc_attr( min( 100, round( 100 * $viusoko_wpm_sizes['uploads'] / max( 1, $viusoko_wpm_sizes['install'] ) ) ) ) : 30; ?>%"></span></div>
	</article>
	<article class="vwpm-card vwpm-metric">
		<div class="vwpm-metric__head"><span><?php esc_html_e( 'Free disk space', 'viusoko-migration' ); ?></span><?php A::html( A::icon( 'disk' ) );?></div>
		<div class="vwpm-metric__num"><?php echo null === $viusoko_wpm_free ? '—' : esc_html( Util::bytes( $viusoko_wpm_free ) ); ?></div>
		<div class="vwpm-metric__sub"><?php echo null === $viusoko_wpm_free ? esc_html__( 'Not reported by your host', 'viusoko-migration' ) : esc_html__( 'Available for migrations', 'viusoko-migration' ); ?></div>
		<div class="vwpm-line"><span style="width:<?php echo null === $viusoko_wpm_free ? 0 : esc_attr( $viusoko_wpm_total && $viusoko_wpm_free > 0 ? max( 8, min( 100, round( 100 * $viusoko_wpm_free / ( $viusoko_wpm_free + $viusoko_wpm_total ) ) ) ) : 50 ); ?>%"></span></div>
	</article>
</section>

<section class="vwpm-facts vwpm-card">
	<div><span><?php esc_html_e( 'Website', 'viusoko-migration' ); ?></span><b><?php echo esc_html( get_bloginfo( 'name' ) ); ?></b></div>
	<div><span><?php esc_html_e( 'Address', 'viusoko-migration' ); ?></span><b><?php echo esc_html( home_url() ); ?></b></div>
	<div><span>WordPress</span><b><?php echo esc_html( $wp_version ); ?></b></div>
	<div><span>PHP</span><b><?php echo esc_html( PHP_VERSION ); ?></b></div>
</section>

<section class="vwpm-actions" aria-label="<?php esc_attr_e( 'Quick actions', 'viusoko-migration' ); ?>">
	<a class="vwpm-action" href="<?php echo esc_url( A::url( 'export' ) ); ?>">
		<span class="vwpm-action__icon"><?php A::html( A::icon( 'export' ) );?></span>
		<strong><?php esc_html_e( 'Export Website', 'viusoko-migration' ); ?></strong>
		<small><?php esc_html_e( 'Package everything to move it somewhere else.', 'viusoko-migration' ); ?></small>
		<?php A::html( A::icon( 'arrow', 'vwpm-action__go' ) );?>
	</a>
	<a class="vwpm-action" href="<?php echo esc_url( A::url( 'import' ) ); ?>">
		<span class="vwpm-action__icon"><?php A::html( A::icon( 'import' ) );?></span>
		<strong><?php esc_html_e( 'Import Website', 'viusoko-migration' ); ?></strong>
		<small><?php esc_html_e( 'Bring a website here, even to a new domain.', 'viusoko-migration' ); ?></small>
		<?php A::html( A::icon( 'arrow', 'vwpm-action__go' ) );?>
	</a>
	<button type="button" class="vwpm-action" data-quick-backup="<?php echo esc_attr( Settings::get( 'backup_default', 'full' ) ); ?>">
		<span class="vwpm-action__icon"><?php A::html( A::icon( 'database' ) );?></span>
		<strong><?php esc_html_e( 'Create Backup', 'viusoko-migration' ); ?></strong>
		<small><?php esc_html_e( 'Save a restore point of your website right now.', 'viusoko-migration' ); ?></small>
		<?php A::html( A::icon( 'arrow', 'vwpm-action__go' ) );?>
	</button>
	<a class="vwpm-action" href="<?php echo esc_url( A::url( 'backups' ) ); ?>#restore">
		<span class="vwpm-action__icon"><?php A::html( A::icon( 'restore' ) );?></span>
		<strong><?php esc_html_e( 'Restore Backup', 'viusoko-migration' ); ?></strong>
		<small><?php esc_html_e( 'Go back to a previous version of your website.', 'viusoko-migration' ); ?></small>
		<?php A::html( A::icon( 'arrow', 'vwpm-action__go' ) );?>
	</a>
</section>
