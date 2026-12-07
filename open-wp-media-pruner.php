<?php
/**
 * Plugin Name: Open WordPress Media Pruner
 * Plugin URI: https://wpgod.com/wordpress-plugins/open-wp-media-pruner/
 * Description: A lightweight, free and open-source cleaner for unused WordPress Media Library files.
 * Version: 1.0.2
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Mike Moisio
 * Author URI: https://mikemoisio.com
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: open-wp-media-pruner
 * Domain Path: /lang
 */

namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/modules/open-wp-media-pruner-schedule.php';
require_once __DIR__ . '/modules/open-wp-media-pruner-guard.php';
Guard::register();

// Load the scanner only when a job actually runs.
function run_prune( bool $preview = false, ?callable $on_candidate = null ): array {
	require_once __DIR__ . '/modules/open-wp-media-pruner-files.php';
	require_once __DIR__ . '/modules/open-wp-media-pruner-references.php';
	require_once __DIR__ . '/modules/open-wp-media-pruner-scan.php';
	require_once __DIR__ . '/modules/open-wp-media-pruner-job.php';
	return ( new Job() )->run( $preview, $on_candidate );
}

add_action( Schedule::HOOK, array( Schedule::class, 'run' ) );
if ( is_admin() || wp_doing_cron() ) {
	add_action( 'init', array( Schedule::class, 'ensure_event' ) );
}
register_activation_hook( __FILE__, array( Schedule::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Schedule::class, 'deactivate' ) );

add_action( 'init', static function () {
	load_plugin_textdomain( 'open-wp-media-pruner', false, dirname( plugin_basename( __FILE__ ) ) . '/lang' );
} );

if ( is_admin() ) {
	require_once __DIR__ . '/modules/open-wp-media-pruner-settings.php';
	Settings::register();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/modules/open-wp-media-pruner-cli.php';
	\WP_CLI::add_command( 'media-pruner', CLI::class );
}
