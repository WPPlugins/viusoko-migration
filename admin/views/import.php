<?php
/**
 * Import view.
 *
 * @package Viusoko\WPM
 */

use Viusoko\WPM\Admin\Admin as A;
use Viusoko\WPM\Backup_Manager;
use Viusoko\WPM\Util;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$viusoko_wpm_pk = array_filter( Backup_Manager::all(), static function ( $viusoko_wpm_p ) {
	return 'recovery' !== $viusoko_wpm_p['purpose'];
} );
?>
<div class="vwpm-cols">
	<div class="vwpm-col-main">
		<section class="vwpm-card vwpm-step" id="vwpm-im-s1">
			<div class="vwpm-step__n">1</div>
			<div class="vwpm-step__body">
				<h3><?php esc_html_e( 'Choose a package', 'viusoko-migration' ); ?></h3>
				<p class="vwpm-muted"><?php esc_html_e( 'Use a .vwm file created by Viusoko Migration on your other website.', 'viusoko-migration' ); ?></p>
				<div class="vwpm-seg" role="tablist">
					<button type="button" class="vwpm-seg__b is-on" data-im-tab="upload"><?php A::html( A::icon( 'upload' ) );?><?php esc_html_e( 'Upload a file', 'viusoko-migration' ); ?></button>
					<button type="button" class="vwpm-seg__b" data-im-tab="existing"><?php A::html( A::icon( 'database' ) );?><?php esc_html_e( 'Use a package on this server', 'viusoko-migration' ); ?></button>
				</div>
				<div id="vwpm-im-upload">
					<div class="vwpm-drop" id="vwpm-drop" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Choose or drop a package file', 'viusoko-migration' ); ?>">
						<?php A::html( A::icon( 'upload', 'vwpm-drop__i' ) );?>
						<strong><?php esc_html_e( 'Drop your .vwm package here', 'viusoko-migration' ); ?></strong>
						<span><?php esc_html_e( 'or click to choose a file. There is no size limit: large files are uploaded in small pieces and can resume.', 'viusoko-migration' ); ?></span>
						<input type="file" id="vwpm-file" accept=".vwm" hidden>
					</div>
					<div class="vwpm-upl" id="vwpm-upl" hidden>
						<div class="vwpm-upl__row"><span id="vwpm-upl-name"></span><b id="vwpm-upl-pct">0%</b></div>
						<div class="vwpm-bar2"><span id="vwpm-upl-bar"></span></div>
						<div class="vwpm-muted" id="vwpm-upl-msg"></div>
					</div>
					<p class="vwpm-note"><?php esc_html_e( 'Tip: very large packages can also be copied to your server by FTP into the Backups folder and then chosen under “Use a package on this server”.', 'viusoko-migration' ); ?></p>
				</div>
				<div id="vwpm-im-existing" hidden>
					<?php if ( ! $viusoko_wpm_pk ) : ?>
						<div class="vwpm-empty"><?php A::html( A::icon( 'database' ) );?><p><?php esc_html_e( 'No packages found on this server yet.', 'viusoko-migration' ); ?></p></div>
					<?php else : ?>
						<ul class="vwpm-pk">
							<?php foreach ( $viusoko_wpm_pk as $viusoko_wpm_p ) : ?>
								<li><label class="vwpm-pk__row"><input type="radio" name="im_pkg" value="<?php echo esc_attr( $viusoko_wpm_p['id'] ); ?>">
									<span class="vwpm-pk__main"><strong><?php echo esc_html( $viusoko_wpm_p['file'] ); ?></strong>
									<small><?php echo esc_html( A::date( $viusoko_wpm_p['created'] ) . ' · ' . Util::bytes( $viusoko_wpm_p['size'] ) . ( $viusoko_wpm_p['source_url'] ? ' · ' . preg_replace( '#^https?://#', '', $viusoko_wpm_p['source_url'] ) : '' ) ); ?></small></span></label></li>
							<?php endforeach; ?>
						</ul>
						<button type="button" class="vwpm-btn vwpm-btn--primary" id="vwpm-im-use"><?php esc_html_e( 'Continue', 'viusoko-migration' ); ?><?php A::html( A::icon( 'arrow' ) );?></button>
					<?php endif; ?>
				</div>
			</div>
		</section>

		<section class="vwpm-card vwpm-step" id="vwpm-im-s2" hidden>
			<div class="vwpm-step__n">2</div>
			<div class="vwpm-step__body">
				<h3><?php esc_html_e( 'Review the migration', 'viusoko-migration' ); ?></h3>
				<div class="vwpm-flow" id="vwpm-im-flow"></div>
				<div class="vwpm-facts-grid" id="vwpm-im-facts"></div>
				<h4><?php esc_html_e( 'What should be imported?', 'viusoko-migration' ); ?></h4>
				<div class="vwpm-seg" id="vwpm-im-mode">
					<button type="button" class="vwpm-seg__b is-on" data-mode="full"><?php esc_html_e( 'Complete website', 'viusoko-migration' ); ?></button>
					<button type="button" class="vwpm-seg__b" data-mode="database"><?php esc_html_e( 'Database only', 'viusoko-migration' ); ?></button>
					<button type="button" class="vwpm-seg__b" data-mode="files"><?php esc_html_e( 'Files only', 'viusoko-migration' ); ?></button>
					<button type="button" class="vwpm-seg__b" data-mode="selected"><?php esc_html_e( 'Choose parts', 'viusoko-migration' ); ?></button>
				</div>
				<div class="vwpm-comps" id="vwpm-im-comps" hidden></div>
				<p class="vwpm-note" id="vwpm-im-modehelp"></p>
				<details class="vwpm-adv">
					<summary><?php A::html( A::icon( 'settings' ) );?><?php esc_html_e( 'Advanced options', 'viusoko-migration' ); ?></summary>
					<div class="vwpm-form">
						<label class="vwpm-switch"><input type="checkbox" id="im_urls" checked><span class="vwpm-switch__t"></span><span><strong><?php esc_html_e( 'Update website addresses automatically', 'viusoko-migration' ); ?></strong> <small><?php esc_html_e( 'Replaces the old address everywhere, including serialized plugin and page-builder data.', 'viusoko-migration' ); ?></small></span></label>
						<label class="vwpm-switch"><input type="checkbox" id="im_www" checked><span class="vwpm-switch__t"></span><span><strong><?php esc_html_e( 'Treat www and non-www as the same', 'viusoko-migration' ); ?></strong></span></label>
						<label class="vwpm-field"><span><?php esc_html_e( 'Expected SHA-256 checksum (optional)', 'viusoko-migration' ); ?> <?php A::html( A::tip( __( 'Paste the checksum shown after the export finished to prove the file was not damaged in transfer.', 'viusoko-migration' ) ) );?></span>
							<input type="text" id="im_sha" class="vwpm-input" maxlength="64" placeholder="64 characters"></label>
					</div>
				</details>
				<h4><?php esc_html_e( 'Compatibility', 'viusoko-migration' ); ?></h4>
				<div class="vwpm-checks" id="vwpm-im-checks"></div>
			</div>
		</section>

		<section class="vwpm-card vwpm-step" id="vwpm-im-s3" hidden>
			<div class="vwpm-step__n">3</div>
			<div class="vwpm-step__body">
				<h3><?php esc_html_e( 'Confirm and import', 'viusoko-migration' ); ?></h3>
				<div class="vwpm-callout vwpm-callout--danger">
					<?php A::html( A::icon( 'alert' ) );?>
					<div><strong><?php esc_html_e( 'This replaces your current website.', 'viusoko-migration' ); ?></strong>
					<?php esc_html_e( 'The selected content on this site will be overwritten. Before anything changes, a full recovery backup of this site is created, and your live database is only switched at the very end, in one step. Only import packages you created yourself or fully trust: they contain code that will run on this server.', 'viusoko-migration' ); ?></div>
				</div>
				<label class="vwpm-check"><input type="checkbox" id="im_confirm"><span><?php esc_html_e( 'I understand my current website will be replaced.', 'viusoko-migration' ); ?></span></label>
				<div class="vwpm-submit">
					<button type="button" class="vwpm-btn vwpm-btn--danger vwpm-btn--lg" id="vwpm-im-start" disabled><?php A::html( A::icon( 'import' ) );?><?php esc_html_e( 'Import website', 'viusoko-migration' ); ?></button>
					<button type="button" class="vwpm-btn vwpm-btn--ghost" id="vwpm-im-back"><?php esc_html_e( 'Choose another package', 'viusoko-migration' ); ?></button>
				</div>
			</div>
		</section>
	</div>
	<aside class="vwpm-col-side">
		<section class="vwpm-card">
			<div class="vwpm-card__title"><?php esc_html_e( 'How importing works', 'viusoko-migration' ); ?></div>
			<ol class="vwpm-how">
				<li><b><?php esc_html_e( 'Check', 'viusoko-migration' ); ?></b><span><?php esc_html_e( 'The package is verified byte by byte before anything is touched.', 'viusoko-migration' ); ?></span></li>
				<li><b><?php esc_html_e( 'Protect', 'viusoko-migration' ); ?></b><span><?php esc_html_e( 'A recovery backup of your current site is saved.', 'viusoko-migration' ); ?></span></li>
				<li><b><?php esc_html_e( 'Prepare', 'viusoko-migration' ); ?></b><span><?php esc_html_e( 'Files and database are staged on the side and addresses are updated.', 'viusoko-migration' ); ?></span></li>
				<li><b><?php esc_html_e( 'Switch', 'viusoko-migration' ); ?></b><span><?php esc_html_e( 'Everything goes live in one quick step.', 'viusoko-migration' ); ?></span></li>
			</ol>
			<p class="vwpm-note"><?php esc_html_e( 'You may need to log in again afterwards, because the imported users replace the current ones.', 'viusoko-migration' ); ?></p>
		</section>
	</aside>
</div>
