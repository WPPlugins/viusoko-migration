<?php
/**
 * Export view.
 *
 * @package Viusoko\WPM
 */

use Viusoko\WPM\Admin\Admin as A;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="vwpm-cols">
	<div class="vwpm-col-main">
		<section class="vwpm-card vwpm-step">
			<div class="vwpm-step__n">1</div>
			<div class="vwpm-step__body">
				<h3><?php esc_html_e( 'What do you want to export?', 'viusoko-migration' ); ?></h3>
				<p class="vwpm-muted"><?php esc_html_e( 'Not sure? Choose “Full website”. It contains everything needed to rebuild your site elsewhere.', 'viusoko-migration' ); ?></p>
				<div class="vwpm-choices" role="radiogroup" id="vwpm-ex-type">
					<label class="vwpm-choice is-on"><input type="radio" name="ex_type" value="full" checked>
						<span class="vwpm-choice__icon"><?php A::html( A::icon( 'globe' ) );?></span>
						<strong><?php esc_html_e( 'Full website', 'viusoko-migration' ); ?></strong>
						<small><?php esc_html_e( 'Database, plugins, themes, media and settings.', 'viusoko-migration' ); ?></small>
						<em class="vwpm-badge"><?php esc_html_e( 'Recommended', 'viusoko-migration' ); ?></em></label>
					<label class="vwpm-choice"><input type="radio" name="ex_type" value="database">
						<span class="vwpm-choice__icon"><?php A::html( A::icon( 'database' ) );?></span>
						<strong><?php esc_html_e( 'Database only', 'viusoko-migration' ); ?></strong>
						<small><?php esc_html_e( 'Posts, pages, users, orders and settings.', 'viusoko-migration' ); ?></small></label>
					<label class="vwpm-choice"><input type="radio" name="ex_type" value="files">
						<span class="vwpm-choice__icon"><?php A::html( A::icon( 'folder' ) );?></span>
						<strong><?php esc_html_e( 'Files only', 'viusoko-migration' ); ?></strong>
						<small><?php esc_html_e( 'Plugins, themes, media and WordPress files.', 'viusoko-migration' ); ?></small></label>
					<label class="vwpm-choice"><input type="radio" name="ex_type" value="custom">
						<span class="vwpm-choice__icon"><?php A::html( A::icon( 'settings' ) );?></span>
						<strong><?php esc_html_e( 'Custom selection', 'viusoko-migration' ); ?></strong>
						<small><?php esc_html_e( 'Pick the exact folders and database tables.', 'viusoko-migration' ); ?></small></label>
				</div>
			</div>
		</section>

		<section class="vwpm-card vwpm-step" id="vwpm-ex-custom" hidden>
			<div class="vwpm-step__n">2</div>
			<div class="vwpm-step__body">
				<h3><?php esc_html_e( 'Choose folders and tables', 'viusoko-migration' ); ?></h3>
				<div class="vwpm-two">
					<div>
						<div class="vwpm-picker__head"><strong><?php A::html( A::icon( 'folder' ) );?><?php esc_html_e( 'Folders', 'viusoko-migration' ); ?></strong>
							<input type="search" class="vwpm-input vwpm-input--sm" placeholder="<?php esc_attr_e( 'Filter…', 'viusoko-migration' ); ?>" data-filter="#vwpm-folders"></div>
						<div class="vwpm-picker" id="vwpm-folders"><div class="vwpm-skeleton"></div></div>
					</div>
					<div>
						<div class="vwpm-picker__head"><strong><?php A::html( A::icon( 'database' ) );?><?php esc_html_e( 'Database tables', 'viusoko-migration' ); ?></strong>
							<input type="search" class="vwpm-input vwpm-input--sm" placeholder="<?php esc_attr_e( 'Filter…', 'viusoko-migration' ); ?>" data-filter="#vwpm-tables"></div>
						<div class="vwpm-picker" id="vwpm-tables"><div class="vwpm-skeleton"></div></div>
					</div>
				</div>
			</div>
		</section>

		<section class="vwpm-card vwpm-step">
			<div class="vwpm-step__n" id="vwpm-ex-n3">2</div>
			<div class="vwpm-step__body">
				<details class="vwpm-adv">
					<summary><?php A::html( A::icon( 'settings' ) );?><?php esc_html_e( 'Advanced options', 'viusoko-migration' ); ?> <small><?php esc_html_e( '(optional, the defaults are safe)', 'viusoko-migration' ); ?></small></summary>
					<div class="vwpm-form">
						<label class="vwpm-switch"><input type="checkbox" id="ex_core" checked><span class="vwpm-switch__t"></span>
							<span><strong><?php esc_html_e( 'Include WordPress core files', 'viusoko-migration' ); ?></strong> <small><?php esc_html_e( 'wp-admin, wp-includes and root files.', 'viusoko-migration' ); ?></small></span></label>
						<label class="vwpm-switch"><input type="checkbox" id="ex_other_tables"><span class="vwpm-switch__t"></span>
							<span><strong><?php esc_html_e( 'Include tables without the WordPress prefix', 'viusoko-migration' ); ?></strong> <small><?php esc_html_e( 'Only needed when a plugin stores data in custom-named tables.', 'viusoko-migration' ); ?></small></span></label>
						<label class="vwpm-field"><span><?php esc_html_e( 'Also exclude these folders', 'viusoko-migration' ); ?> <?php A::html( A::tip( __( 'One path per line, relative to your WordPress folder, for example wp-content/uploads/videos.', 'viusoko-migration' ) ) );?></span>
							<textarea id="ex_exdirs" class="vwpm-input" rows="3" placeholder="wp-content/uploads/videos"></textarea></label>
						<label class="vwpm-field"><span><?php esc_html_e( 'Also exclude these database tables', 'viusoko-migration' ); ?> <?php A::html( A::tip( __( 'One table per line. You can leave out the prefix and use * as a wildcard.', 'viusoko-migration' ) ) );?></span>
							<textarea id="ex_extables" class="vwpm-input" rows="2" placeholder="actionscheduler_logs"></textarea></label>
						<label class="vwpm-field"><span><?php esc_html_e( 'Label (optional)', 'viusoko-migration' ); ?></span>
							<input type="text" id="ex_label" class="vwpm-input" maxlength="80" placeholder="<?php esc_attr_e( 'e.g. Before moving to new host', 'viusoko-migration' ); ?>"></label>
					</div>
					<p class="vwpm-note"><?php esc_html_e( 'Cache folders, temporary files, debug logs and other backup archives are skipped automatically. Nothing WordPress needs is ever skipped automatically.', 'viusoko-migration' ); ?></p>
				</details>
				<div class="vwpm-callout vwpm-callout--warn">
					<?php A::html( A::icon( 'lock' ) );?>
					<div><strong><?php esc_html_e( 'This package contains private data.', 'viusoko-migration' ); ?></strong>
					<?php esc_html_e( 'Your database includes customer details, order history and user accounts. Keep the file safe, transfer it securely, and delete it when you are done.', 'viusoko-migration' ); ?></div>
				</div>
				<div class="vwpm-submit">
					<button type="button" class="vwpm-btn vwpm-btn--primary vwpm-btn--lg" id="vwpm-ex-start"><?php A::html( A::icon( 'play' ) );?><?php esc_html_e( 'Start export', 'viusoko-migration' ); ?></button>
					<span class="vwpm-muted"><?php esc_html_e( 'You can leave this page while it runs.', 'viusoko-migration' ); ?></span>
				</div>
			</div>
		</section>
	</div>

	<aside class="vwpm-col-side">
		<section class="vwpm-card">
			<div class="vwpm-card__title"><?php esc_html_e( 'Compatibility report', 'viusoko-migration' ); ?>
				<button type="button" class="vwpm-link" id="vwpm-sys-refresh"><?php A::html( A::icon( 'refresh' ) );?><?php esc_html_e( 'Re-check', 'viusoko-migration' ); ?></button></div>
			<div id="vwpm-sys" class="vwpm-checks"><div class="vwpm-skeleton"></div></div>
			<p class="vwpm-note"><?php esc_html_e( 'Hosting limits differ. Work is split into small resumable steps so large websites can still migrate, within what your host allows.', 'viusoko-migration' ); ?></p>
		</section>
	</aside>
</div>
