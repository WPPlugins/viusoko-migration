<?php
/**
 * Page shell: sidebar, header, current view.
 *
 * @package Viusoko\WPM
 * @var string $view Current view slug.
 */

use Viusoko\WPM\Admin\Admin as A;
use Viusoko\WPM\Backup_Manager;
use Viusoko\WPM\History;
use Viusoko\WPM\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$viusoko_wpm_views = A::views();
$viusoko_wpm_heads = array(
	'dashboard' => array( __( 'Overview', 'viusoko-migration' ), __( 'Migrate, back up and restore your WordPress website, free and without limits.', 'viusoko-migration' ) ),
	'export'    => array( __( 'Export Website', 'viusoko-migration' ), __( 'Create a package you can import on another host or domain.', 'viusoko-migration' ) ),
	'import'    => array( __( 'Import Website', 'viusoko-migration' ), __( 'Bring a website here from a Viusoko package, safely and step by step.', 'viusoko-migration' ) ),
	'backups'   => array( __( 'Backups', 'viusoko-migration' ), __( 'Create, download, restore and manage your backups and packages.', 'viusoko-migration' ) ),
	'history'   => array( __( 'Migration History', 'viusoko-migration' ), __( 'Every export, import, backup and restore, with downloadable logs.', 'viusoko-migration' ) ),
	'settings'  => array( __( 'Settings', 'viusoko-migration' ), __( 'Tune how migrations run. The defaults work for most websites.', 'viusoko-migration' ) ),
);
$viusoko_wpm_last_backup = Backup_Manager::latest_backup();
$viusoko_wpm_last_job    = History::latest( 'completed' );
$viusoko_wpm_any_last    = History::query( array( 'limit' => 1 ) );
$viusoko_wpm_any_last    = $viusoko_wpm_any_last ? $viusoko_wpm_any_last[0] : null;
?>
<div class="wrap vwpm-wrap">
<h1 class="screen-reader-text"><?php esc_html_e( 'Viusoko Migration', 'viusoko-migration' ); ?></h1>
<div class="vwpm" data-theme="<?php echo esc_attr( Settings::get( 'theme', 'light' ) ); ?>" data-view="<?php echo esc_attr( $view ); ?>" data-motion="<?php echo Settings::get( 'reduce_motion' ) ? 'reduce' : 'full'; ?>">
	<?php include __DIR__ . '/sprite.php'; ?>
	<div class="vwpm-shell">
		<aside class="vwpm-side" aria-label="<?php esc_attr_e( 'Viusoko Migration navigation', 'viusoko-migration' ); ?>">
			<a class="vwpm-brand" href="<?php echo esc_url( A::url( 'dashboard' ) ); ?>">
				<?php A::html( A::icon( 'logo', 'vwpm-brand__mark' ) );?>
				<span class="vwpm-brand__name">Viusoko<small><?php esc_html_e( 'Migration', 'viusoko-migration' ); ?></small></span>
			</a>
			<nav class="vwpm-nav">
				<?php foreach ( $viusoko_wpm_views as $viusoko_wpm_slug => $viusoko_wpm_v ) : ?>
					<a class="vwpm-nav__item<?php echo $viusoko_wpm_slug === $view ? ' is-active' : ''; ?>" href="<?php echo esc_url( A::url( $viusoko_wpm_slug ) ); ?>"<?php echo $viusoko_wpm_slug === $view ? ' aria-current="page"' : ''; ?>>
						<?php A::html( A::icon( $viusoko_wpm_v[1] ) );?>
						<span><?php echo esc_html( $viusoko_wpm_v[0] ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>
			<div class="vwpm-side__foot">
				<div class="vwpm-version">v<?php echo esc_html( VIUSOKO_WPM_VERSION ); ?> · <?php esc_html_e( '100% free', 'viusoko-migration' ); ?></div>
				<div class="vwpm-theme" role="group" aria-label="<?php esc_attr_e( 'Colour mode', 'viusoko-migration' ); ?>">
					<span class="vwpm-theme__label"><?php esc_html_e( 'Appearance', 'viusoko-migration' ); ?></span>
					<div class="vwpm-theme__switch">
						<button type="button" class="vwpm-theme__btn" data-theme-set="light" aria-label="<?php esc_attr_e( 'Light mode', 'viusoko-migration' ); ?>"><?php A::html( A::icon( 'sun' ) );?></button>
						<button type="button" class="vwpm-theme__btn" data-theme-set="dark" aria-label="<?php esc_attr_e( 'Dark mode', 'viusoko-migration' ); ?>"><?php A::html( A::icon( 'moon' ) );?></button>
					</div>
				</div>
			</div>
		</aside>

		<main class="vwpm-main" id="vwpm-main">
			<header class="vwpm-head">
				<div class="vwpm-head__text">
					<h2 class="vwpm-title"><?php echo esc_html( $viusoko_wpm_heads[ $view ][0] ); ?></h2>
					<p class="vwpm-sub"><?php echo esc_html( $viusoko_wpm_heads[ $view ][1] ); ?></p>
				</div>
				<div class="vwpm-head__chips">
					<span class="vwpm-pill is-dark" title="<?php esc_attr_e( 'Last successful backup', 'viusoko-migration' ); ?>">
						<?php A::html( A::icon( 'shield' ) );?>
						<?php echo $viusoko_wpm_last_backup ? esc_html( sprintf( /* translators: %s: date */ __( 'Backup %s', 'viusoko-migration' ), A::date( $viusoko_wpm_last_backup['created'] ) ) ) : esc_html__( 'No backup yet', 'viusoko-migration' ); ?>
					</span>
					<span class="vwpm-pill">
						<?php A::html( $viusoko_wpm_any_last ? A::chip( $viusoko_wpm_any_last['status'] ) : '<span class="vwpm-chip vwpm-chip--pending">' . esc_html__( 'No migrations yet', 'viusoko-migration' ) . '</span>' );?>
					</span>
				</div>
			</header>
			<div class="vwpm-banner-slot" id="vwpm-banner"></div>
			<?php include __DIR__ . '/' . $view . '.php'; ?>
		</main>
	</div>
	<div class="vwpm-toasts" id="vwpm-toasts" aria-live="polite"></div>
</div>
</div>
