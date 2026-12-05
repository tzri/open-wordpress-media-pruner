# Open WordPress Media Pruner

A fast, lightweight, no-BS media file cleaner for WordPress by Mike Moisio. It is 100% free and open source. Run it from Settings, put it on a schedule, or preview a cleanup from the command line. [Plugin homepage](https://wpgod.com/wordpress-plugins/open-wp-media-pruner/)

## Installation

Upload the plugin ZIP under **Plugins → Add Plugin → Upload Plugin**, then activate it. For a manual installation, place the plugin files in `wp-content/plugins/open-wp-media-pruner/`. Requires WordPress 6.2 or newer, PHP 7.4 or newer, and WordPress's MySQL or MariaDB database.

Open **Settings → Open WordPress Media Pruner**. **Prune Media Now** starts a cleanup immediately. **Last run** shows the start time in the site's timezone, elapsed seconds, attachments checked, and items fully removed. A failed run also shows where it stopped. Deletions completed before a failure are permanent.

**Keep a backup of the database and uploads.** An image used only in an email, on another site, or through an external app can be deleted. In a multisite network, each site's Media Library and schedule are independent. Treat links from another site in the network as external references.

## What gets checked

| Source | Examples of references the cleaner recognizes |
| --- | --- |
| Posts, pages and custom post types | File links, image classes, attachment-page links, blocks, shortcodes and HTML data attributes. Includes drafts, scheduled posts, revisions, reusable blocks and saved templates. |
| Metadata, widgets and theme settings | Featured images, site icons, custom logos, gallery IDs, serialized PHP values, JSON, CSS background URLs and custom fields. |
| Builders | Media IDs and URLs in saved Elementor data, shortcode attributes and other settings in WordPress posts, metadata and options. |
| WooCommerce | Product and variation images, product galleries, category thumbnails, downloadable product files, order-item metadata and High-Performance Order Storage order metadata. |
| Other WordPress content | Term descriptions, term and user metadata, comments, comment metadata and blogroll links. |

The scanner checks the registered original, intermediate sizes, edited backups and companion files together. A link to a thumbnail protects the whole attachment. Attachments sharing a registered file are kept. A complete upload path can distinguish two files with the same name. An ambiguous bare filename protects all matching items.

An upload's parent records where it was added. A classic gallery or playlist can use that relationship to select its children, so the cleaner checks for those shortcodes. An association with an ordinary post alone leaves an unused upload eligible.

## Which files are eligible

The unit of cleanup is a **Media Library attachment** with verifiable local files. The plugin keeps recent uploads and items whose original or any registered size has a filesystem access time within **90 days**. Reading a file during backup can extend this period. Some hosts suppress access-time updates, and a CDN can serve a cached file without touching the origin. [PHP access-time documentation](https://www.php.net/manual/en/function.fileatime.php)

Remote-only attachments, unverifiable primary paths, and files outside the site's uploads directory are left in place. Loose files without a Media Library record stay outside the cleanup. WordPress handles each permanent deletion and runs its usual attachment hooks. [WordPress attachment deletion](https://developer.wordpress.org/reference/functions/wp_delete_attachment/)

Saved data provides evidence of use. Media chosen at runtime by custom PHP, a theme file, an external service or a plugin-specific table can require an integration. Ambiguous values in custom fields can retain extra items. For a site with custom storage, check a preview and register its references before enabling the schedule.

## Schedule

Automatic cleaning starts disabled. Enable **Run cleaning automatically**, choose a frequency and save. Jobs are due at 03:00 in the site's timezone, daily, on Mondays, or on the first of each month. Monthly is the default selection. WP-Cron runs a due job when WordPress processes cron events, so low-traffic sites can run later. Disabling the schedule or deactivating the plugin clears its event. [WordPress cron timing](https://developer.wordpress.org/reference/functions/wp_schedule_single_event/)

## WP-CLI

```sh
wp media-pruner run --dry-run
wp media-pruner run --yes
wp media-pruner status
```

The preview prints an attachment ID and relative upload path per candidate, followed by totals. It preserves files and the last real run. A live CLI run prompts unless given `--yes`. Use the usual `--url` flag to select a site in a network.

## Integration hooks

Use `open_wp_media_pruner_scan_references` to supply IDs, URLs or structured values from a custom source. The collector accepts one value or a group of values at a time. For example, an integration with a custom gallery table can pass each page of attachment IDs to the collector.

```php
add_action( 'open_wp_media_pruner_scan_references', static function ( callable $inspect ) {
    // Replace these example IDs with the values from your custom source.
    $inspect( array( 481, 619 ) );
} );
```

Use `open_wp_media_pruner_keep_attachment` to veto an individual candidate. This example protects attachments with a site-defined flag.

```php
add_filter( 'open_wp_media_pruner_keep_attachment', static function ( bool $keep, int $id ): bool {
    return $keep || (bool) get_post_meta( $id, '_keep_for_newsletters', true );
}, 10, 2 );
```

## Operation and development

The cleaner builds an in-memory lookup of attachment names and paths, then reads each reference source in primary-key order in batches. The lookup grows with the library. Each run uses one PHP process. WP-CLI is the suitable entry point for a library that exceeds the host's web request limits.

A site-scoped database lock coordinates manual, CLI and cron runs. If a monitored write occurs during cleaning, the report identifies the first WordPress hook that fired and, when available, the field name. Retry after the edit or background job finishes. WordPress editor lock refreshes can run during cleaning. Direct database writes and external services can bypass WordPress hooks. The plugin creates no database tables and loads the scanner only when cleaning runs.

The development checkout contains the feature and benefit inventory in `docs/feature-material.md`. Its integration suite uses a disposable WordPress site. Activate the plugin, define `OPEN_WP_MEDIA_PRUNER_TESTS` as `true` in that site's configuration and run `wp eval-file tests/integration.php`. Activate WooCommerce to exercise its product and order APIs as well.

Licensed under GPL-3.0-or-later. [License](LICENSE) · [Mike Moisio](https://mikemoisio.com)
