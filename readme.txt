=== Viusoko Migration ===
Contributors: viusoko
Tags: migration, backup, restore, export, import
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free, unlimited migration and backup. Move your whole website to a new host or domain, create backups and restore them, with real-time progress.

== Description ==

Viusoko Migration is completely free. There are no paid tiers, no licence keys and no artificial file-size limits.

**What you can do**

* Export your entire website (database, plugins, themes, media, settings) into a single `.vwm` package.
* Import a package on another host or domain. Website addresses are updated everywhere, including serialized plugin data and page-builder (Elementor) content.
* Create database, files-only or full backups, download them, and restore them with one click.
* Watch real progress: every percentage reflects work actually completed. Leave the page and come back; the job keeps running.
* Resume interrupted exports and imports from their last checkpoint.
* Download logs for every job. Logs never contain passwords, keys or cookies.

**Built for safety**

* A recovery backup of your current site is created before any import or restore.
* Imports are staged: files and database are prepared on the side, and the live database is switched in one atomic step.
* Packages are verified (block checksums, per-file SHA-256, manifest) before anything is changed.
* Path-traversal / "zip-slip" protection, strict upload validation, safe SQL import (only three statement types are accepted), nonces, capability checks and rate limiting.
* Backups are stored in a random, protected folder and only ever downloaded through an authenticated request.

**Built for real hosting**

Large websites are processed in small resumable steps (chunked file processing, batched database exports, checkpoints), so shared hosting time limits do not stop a migration. Hosting limits still apply: the plugin explains what your server allows instead of failing silently.

Requirements: PHP 8.1+, the zlib and mysqli extensions, a database user that may create, alter and rename tables, and free disk space for the package. WordPress Multisite networks are not supported yet.

**Privacy**

Viusoko Migration does not contact viusoko.com or any other external service, does not track you, and does not show adverts. Your website, packages and backups stay on your own server. The only network request the plugin makes is to your own website, to check that background processing works. Updates are delivered through the normal WordPress.org plugin updates.

**Credits**

The interface bundles the Poppins and Bricolage Grotesque fonts, both licensed under the SIL Open Font License 1.1 (see `assets/fonts/OFL.txt`).

== Installation ==

1. In WordPress go to Plugins → Add New → Upload Plugin and choose the ZIP file.
2. Activate the plugin.
3. Open "Viusoko Migration" in the admin menu.

To migrate: on the old site choose Export Website → Full website, download the `.vwm` file, then on the new site choose Import Website and upload it.

== Frequently Asked Questions ==

= Is there a size limit? =
No. Packages are uploaded in small pieces and processed in small steps. Your host's disk space and database permissions are the only real limits.

= Will importing log me out? =
If the database is imported, your users are replaced by the users from the source website, so you log in with the source website's credentials.

= Can I undo an import? =
Yes. A recovery backup is saved in Backups before every import or restore. Restore it from the Backups page.

= I used the older "Viusoko WordPress Migration" plugin. Can I switch? =
Yes. Deactivate and delete the older plugin, then install and activate Viusoko Migration. Settings, history and backups are kept. Both plugins cannot be active at the same time.

= Does it work on Multisite? =
Not yet.

= Is wp-config.php exported? =
No, never. It contains your database password and secret keys, and the destination site keeps its own wp-config.php.

= What happens to my data if I delete the plugin? =
Nothing is deleted unless you enable "Delete all plugin data" in Settings → Privacy.

== Screenshots ==

1. Dashboard: your website's size, recent activity and package history at a glance.
2. Export Website: choose a full website, database only, files only or a custom selection, with a compatibility report.
3. Import Website: upload a package or use one already on your server, with a step-by-step overview.
4. Backups: create full, database or files-only backups, then download, restore or delete them.
5. Migration History: every export, import, backup and restore with downloadable logs.

== Changelog ==

= 1.0.3 =
* wp-config.php is never included in packages.
* Job progress requests require a nonce and administrator rights. Logged-out access is limited to following an import after its database switch.
* Background continuation uses WP-Cron instead of a loopback request.
* The exposure check tests every folder in use, and exports, imports and uploads are blocked when backups are publicly reachable.
* The package SHA-256 now covers the complete file.
* Admin notices only appear on the Dashboard and Plugins screens.
* Bundled translation files removed; translations come from translate.wordpress.org.

= 1.0.2 =
* Renamed to "Viusoko Migration" and prepared for the WordPress.org plugin directory.
* Updates now come from WordPress.org. The custom updater, the product catalogue and the plugin installer were removed, so the plugin makes no requests to external servers.
* Background processing now runs through WordPress's own admin-ajax endpoint. The separate tick.php loader was removed.
* Hardened output escaping, input sanitising and database queries.
* Requires WordPress 6.2 or newer.

= 1.0.1 =
* Entire interface recoloured to the Viusoko theme palette; the blue/purple/pink gradients are gone. Logo and plugin icons updated to match.
* Progress screen, loading indicators, notifications and confirmation dialogs restyled to match the Viusoko theme (teal and amber, Bricolage Grotesque).
* Buttons show a spinner while an action is in progress; results are shown only after the server confirms them.
* Layout and all existing features are unchanged.

= 1.0.0 =
* First release.
