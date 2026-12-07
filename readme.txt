=== Open WordPress Media Pruner ===
Contributors: tzri
Tags: media library, cleanup, unused media, attachments, woocommerce
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

A lightweight, free and open-source media cleaner with WooCommerce support, scheduled cleanup and a WP-CLI preview.

== Description ==

Open WordPress Media Pruner checks the Media Library against references saved in WordPress content, metadata, widgets, builder data and theme settings. It recognizes WooCommerce product and variation images, galleries, downloads and order metadata.

Use Settings → Open WordPress Media Pruner to clean immediately or enable automatic monthly cleaning. The same page records the latest execution time, duration and item counts.

Deletion is permanent. Keep a database and uploads backup. A file linked only from another website, email or app can be deleted. Custom code or storage that supplies media dynamically can register references through the plugin's integration hooks.

More information is available on the [plugin homepage](https://wpgod.com/wordpress-plugins/open-wp-media-pruner/).

== Installation ==

1. Upload the plugin ZIP through Plugins → Add Plugin, or copy its directory into wp-content/plugins/open-wp-media-pruner/.
2. Activate Open WordPress Media Pruner.
3. Open Settings → Open WordPress Media Pruner. Automatic runs start disabled.

== Frequently Asked Questions ==

= How do I preview a cleanup? =

Run `wp media-pruner run --dry-run` to list eligible IDs and upload paths. Run `wp media-pruner run --yes` for a live cleanup. View the latest result with `wp media-pruner status`.

= What does the three-month protection cover? =

An upload less than 90 days old is kept. A recent local filesystem access time on any registered file also protects the entire attachment. Caches and external storage can make access times incomplete.

= What happens to thumbnails, loose files and offloaded items? =

A reference to a registered thumbnail protects the original and its other sizes. WordPress deletes an eligible attachment and its registered files together. Unregistered files and attachments without a verifiable local original stay in place.

= When will my scheduled job run? =

Monthly runs are due at 03:00 on the first day of each month in the site's timezone. Actual execution follows the site's WP-Cron configuration and traffic.

== Changelog ==

= 1.0.2 =
* Simplified scheduling to a monthly checkbox. Existing daily and weekly schedules switch to monthly and keep their enabled setting.
* Manual cleaning status appears once after the run. The Info control beside Prune Media Now contains the deletion and backup guidance.

= 1.0.1 =
* Fixed a cleaning failure when Open WP Cache records a cache clear. Cleaning now includes changes made while saving the initial run status and reports a separate error if the database lock is lost.

= 1.0.0 =
* Initial release with reference scanning, WooCommerce support, manual and scheduled cleaning, run history, integration hooks and WP-CLI.
