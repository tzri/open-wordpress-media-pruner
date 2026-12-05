<?php
namespace OpenWPMediaPruner;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/modules/open-wp-media-pruner-schedule.php';
require_once __DIR__ . '/modules/open-wp-media-pruner-guard.php';
require_once __DIR__ . '/modules/open-wp-media-pruner-job.php';

Schedule::for_sites( is_multisite(), static function () {
	wp_clear_scheduled_hook( Schedule::HOOK );
	delete_option( Schedule::OPTION );
	delete_option( Job::HISTORY );
	delete_option( Guard::OPTION );
} );
