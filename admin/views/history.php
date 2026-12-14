<?php
/**
 * History view.
 *
 * @package Viusoko\WPM
 */

use Viusoko\WPM\Admin\Admin as A;
use Viusoko\WPM\History;
use Viusoko\WPM\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$viusoko_wpm_status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorised by Security::guard() or the per-job token; read-only display value.
if ( ! in_array( $viusoko_wpm_status, array( 'pending', 'preparing', 'processing', 'completed', 'failed', 'cancelled' ), true ) ) {
	$viusoko_wpm_status = '';
}
$viusoko_wpm_page  = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorised by Security::guard() or the per-job token; read-only display value.
$viusoko_wpm_per   = 15;
$viusoko_wpm_rows  = History::query( array( 'status' => $viusoko_wpm_status, 'limit' => $viusoko_wpm_per, 'offset' => ( $viusoko_wpm_page - 1 ) * $viusoko_wpm_per ) );
$viusoko_wpm_count = History::count( $viusoko_wpm_status );
$viusoko_wpm_pages = max( 1, (int) ceil( $viusoko_wpm_count / $viusoko_wpm_per ) );
$viusoko_wpm_filters = array(
	''           => __( 'All', 'viusoko-migration' ),
	'completed'  => __( 'Completed', 'viusoko-migration' ),
	'failed'     => __( 'Failed', 'viusoko-migration' ),
	'cancelled'  => __( 'Cancelled', 'viusoko-migration' ),
	'processing' => __( 'Running', 'viusoko-migration' ),
);
?>
<section class="vwpm-card">
	<div class="vwpm-card__title">
		<div class="vwpm-seg vwpm-seg--sm">
			<?php foreach ( $viusoko_wpm_filters as $viusoko_wpm_k => $viusoko_wpm_l ) : ?>
				<a class="vwpm-seg__b<?php echo $viusoko_wpm_k === $viusoko_wpm_status ? ' is-on' : ''; ?>" href="<?php echo esc_url( A::url( 'history', $viusoko_wpm_k ? array( 'status' => $viusoko_wpm_k ) : array() ) ); ?>"><?php echo esc_html( $viusoko_wpm_l ); ?></a>
			<?php endforeach; ?>
		</div>
		<span class="vwpm-muted"><?php echo esc_html( sprintf( /* translators: %d: number */ _n( '%d entry', '%d entries', $viusoko_wpm_count, 'viusoko-migration' ), $viusoko_wpm_count ) ); ?></span>
	</div>
	<?php if ( ! $viusoko_wpm_rows ) : ?>
		<div class="vwpm-empty"><?php A::html( A::icon( 'history' ) );?><p><?php esc_html_e( 'No entries to show.', 'viusoko-migration' ); ?></p></div>
	<?php else : ?>
	<div class="vwpm-tablewrap">
	<table class="vwpm-table vwpm-table--hist">
		<thead><tr>
			<th><?php esc_html_e( 'Operation', 'viusoko-migration' ); ?></th>
			<th><?php esc_html_e( 'Date & time', 'viusoko-migration' ); ?></th>
			<th><?php esc_html_e( 'Source → Destination', 'viusoko-migration' ); ?></th>
			<th><?php esc_html_e( 'Package', 'viusoko-migration' ); ?></th>
			<th><?php esc_html_e( 'Duration', 'viusoko-migration' ); ?></th>
			<th><?php esc_html_e( 'Files', 'viusoko-migration' ); ?></th>
			<th><?php esc_html_e( 'Tables', 'viusoko-migration' ); ?></th>
			<th><?php esc_html_e( 'Status', 'viusoko-migration' ); ?></th>
			<th class="vwpm-t-r"><span class="screen-reader-text"><?php esc_html_e( 'Details', 'viusoko-migration' ); ?></span></th></tr></thead>
		<tbody>
		<?php foreach ( $viusoko_wpm_rows as $viusoko_wpm_r ) : ?>
			<tr>
				<td data-label="<?php esc_attr_e( 'Operation', 'viusoko-migration' ); ?>"><strong><?php echo esc_html( A::op_label( $viusoko_wpm_r['type'] ) ); ?></strong></td>
				<td data-label="<?php esc_attr_e( 'Date & time', 'viusoko-migration' ); ?>"><?php echo esc_html( A::date( strtotime( $viusoko_wpm_r['started_at'] . ' UTC' ) ) ); ?></td>
				<td data-label="<?php esc_attr_e( 'Source → Destination', 'viusoko-migration' ); ?>" class="vwpm-wrapany">
					<?php
					$s = preg_replace( '#^https?://#', '', (string) $viusoko_wpm_r['source_url'] );
					$viusoko_wpm_d = preg_replace( '#^https?://#', '', (string) $viusoko_wpm_r['dest_url'] );
					echo esc_html( $s === $viusoko_wpm_d || ! $s ? ( $viusoko_wpm_d ?: '—' ) : $s . ' → ' . $viusoko_wpm_d );
					?></td>
				<td data-label="<?php esc_attr_e( 'Package', 'viusoko-migration' ); ?>"><?php echo $viusoko_wpm_r['package_size'] ? esc_html( Util::bytes( $viusoko_wpm_r['package_size'] ) ) : '—'; ?></td>
				<td data-label="<?php esc_attr_e( 'Duration', 'viusoko-migration' ); ?>"><?php echo esc_html( A::duration( $viusoko_wpm_r['duration'] ) ); ?></td>
				<td data-label="<?php esc_attr_e( 'Files', 'viusoko-migration' ); ?>"><?php echo esc_html( number_format_i18n( $viusoko_wpm_r['files_processed'] ) ); ?></td>
				<td data-label="<?php esc_attr_e( 'Tables', 'viusoko-migration' ); ?>"><?php echo esc_html( number_format_i18n( $viusoko_wpm_r['tables_processed'] ) ); ?></td>
				<td data-label="<?php esc_attr_e( 'Status', 'viusoko-migration' ); ?>"><?php A::html( A::chip( $viusoko_wpm_r['status'] ) );?></td>
				<td class="vwpm-t-r"><button type="button" class="vwpm-btn vwpm-btn--sm vwpm-btn--ghost" data-toggle-row aria-expanded="false"><?php esc_html_e( 'Details', 'viusoko-migration' ); ?></button></td>
			</tr>
			<tr class="vwpm-detail" hidden>
				<td colspan="9">
					<div class="vwpm-detail__grid">
						<div><span><?php esc_html_e( 'Job', 'viusoko-migration' ); ?></span><code><?php echo esc_html( $viusoko_wpm_r['job_id'] ); ?></code></div>
						<?php if ( $viusoko_wpm_r['package_id'] ) : ?><div><span><?php esc_html_e( 'Package', 'viusoko-migration' ); ?></span><code class="vwpm-wrapany"><?php echo esc_html( $viusoko_wpm_r['package_id'] ); ?>.vwm</code></div><?php endif; ?>
						<?php if ( $viusoko_wpm_r['finished_at'] ) : ?><div><span><?php esc_html_e( 'Finished', 'viusoko-migration' ); ?></span><?php echo esc_html( A::date( strtotime( $viusoko_wpm_r['finished_at'] . ' UTC' ) ) ); ?></div><?php endif; ?>
					</div>
					<?php if ( $viusoko_wpm_r['error_message'] ) : ?>
						<div class="vwpm-callout vwpm-callout--danger"><?php A::html( A::icon( 'alert' ) );?><div><strong><?php esc_html_e( 'What went wrong', 'viusoko-migration' ); ?></strong> <?php echo esc_html( $viusoko_wpm_r['error_message'] ); ?></div></div>
					<?php endif; ?>
					<a class="vwpm-btn vwpm-btn--sm" href="<?php echo esc_url( A::log_url( $viusoko_wpm_r['job_id'] ) ); ?>"><?php A::html( A::icon( 'download' ) );?><?php esc_html_e( 'Download log', 'viusoko-migration' ); ?></a>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
	<?php if ( $viusoko_wpm_pages > 1 ) : ?>
		<nav class="vwpm-pager" aria-label="<?php esc_attr_e( 'Pagination', 'viusoko-migration' ); ?>">
			<?php for ( $viusoko_wpm_i = 1; $viusoko_wpm_i <= $viusoko_wpm_pages; $viusoko_wpm_i++ ) : ?>
				<a class="vwpm-pager__i<?php echo $viusoko_wpm_i === $viusoko_wpm_page ? ' is-on' : ''; ?>" href="<?php echo esc_url( A::url( 'history', array_filter( array( 'status' => $viusoko_wpm_status, 'paged' => $viusoko_wpm_i > 1 ? $viusoko_wpm_i : null ) ) ) ); ?>"><?php echo (int) $viusoko_wpm_i; ?></a>
			<?php endfor; ?>
		</nav>
	<?php endif; ?>
	<?php endif; ?>
	<p class="vwpm-note"><?php esc_html_e( 'Logs never contain database passwords, secret keys, cookies or personal customer data.', 'viusoko-migration' ); ?></p>
</section>
