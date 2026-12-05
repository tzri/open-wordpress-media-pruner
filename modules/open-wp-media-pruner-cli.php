<?php
namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

/** Find and remove unused Media Library items. */
final class CLI {
	/**
	 * Run the media cleaner on the selected site.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List eligible attachment IDs and files and leave run history intact.
	 *
	 * [--yes]
	 * : Confirm permanent deletion without prompting.
	 */
	public function run( array $args, array $options ): void {
		$preview = isset( $options['dry-run'] );
		$print = null;
		if ( $preview ) {
			$print = static function ( int $id, string $file ) {
				\WP_CLI::log( "$id\t$file" );
			};
		} else {
			\WP_CLI::confirm( 'Permanently delete unreferenced media and their files?', $options );
		}
		$result = run_prune( $preview, $print );
		if ( 'busy' === $result['state'] ) {
			\WP_CLI::error( 'A cleaning job is already running.' );
		}
		if ( 'complete' !== $result['state'] ) {
			\WP_CLI::error( 'Media cleaning failed. ' . $result['detail'] );
		}
		\WP_CLI::success( $preview
			? sprintf( '%d checked, %d would be removed.', $result['covered'], $result['candidates'] )
			: sprintf( 'Media cleaning complete. %d checked, %d removed.', $result['covered'], $result['removed'] ) );
	}

	/** Show the latest cleaning result for the selected site. */
	public function status(): void {
		require_once __DIR__ . '/open-wp-media-pruner-job.php';
		$last = Job::last_run();
		if ( ! $last ) {
			\WP_CLI::log( 'Last run: never.' );
			return;
		}
		\WP_CLI::log( sprintf( 'Last run: %s · %s · %.2f s · %d checked · %d removed',
			wp_date( 'Y-m-d H:i:s T', $last['timestamp'] ), $last['state'], $last['seconds'], $last['covered'], $last['removed'] ) );
		if ( $last['detail'] ) {
			\WP_CLI::log( $last['detail'] );
		}
	}
}
