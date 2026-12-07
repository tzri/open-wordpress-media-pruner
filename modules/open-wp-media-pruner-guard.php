<?php
namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

/** Coordinate workers and invalidate a scan when a writer introduces new references. */
final class Guard {
	public const OPTION = 'open_wp_media_pruner_scan_guard';

	public static function register(): void {
		foreach ( array( 'wp_after_insert_post', 'add_attachment', 'edit_attachment', 'created_term', 'edited_term', 'wp_insert_comment', 'edit_comment', 'add_link', 'edit_link', 'woocommerce_new_order', 'woocommerce_update_order' ) as $hook ) {
			add_action( $hook, array( self::class, 'changed' ), 10, 0 );
		}
		foreach ( array( 'post', 'term', 'user', 'comment', 'order_item', 'order' ) as $type ) {
			foreach ( array( 'added', 'updated' ) as $operation ) {
				add_action( "{$operation}_{$type}_meta", array( self::class, 'changed' ), 10, 0 );
			}
		}
		foreach ( array( 'added_option', 'updated_option', 'add_site_option', 'update_site_option' ) as $hook ) {
			add_action( $hook, array( self::class, 'option_changed' ) );
		}
	}

	public static function option_changed( string $name ): void {
		if ( 'cron' === $name || preg_match( '/^(?:_(?:site_)?transient_|open_wp_media_pruner_)/', $name ) ) {
			return;
		}
		// Open WP Cache records a purge timestamp/generation or a storage error after attachment deletion.
		if ( in_array( $name, array( 'open_wp_cache_last_clear', 'open_wp_cache_invalidation_error' ), true )
			&& in_array( current_filter(), array( 'added_option', 'updated_option' ), true ) ) {
			return;
		}
		self::changed();
	}

	public static function changed(): void {
		global $wpdb;
		// Indexed lookup on writes only. Bypass option caches shared by long-lived requests.
		$wpdb->query( $wpdb->prepare( "UPDATE $wpdb->options SET option_value = 'changed' WHERE option_name = %s AND option_value = 'scanning'", self::OPTION ) );
	}

	public static function name(): string {
		global $wpdb;
		return 'owmp_' . sha1( DB_NAME . '|' . $wpdb->options );
	}

	public static function acquire(): bool {
		global $wpdb;
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT IF(IS_USED_LOCK(%s) = CONNECTION_ID(), 0, GET_LOCK(%s, 0))', self::name(), self::name() ) );
		if ( null === $result ) {
			throw new \RuntimeException( __( 'The database could not lock the cleaning job.', 'open-wp-media-pruner' ) );
		}
		return '1' === (string) $result;
	}

	public static function arm(): void {
		global $wpdb;
		$sql = "REPLACE INTO $wpdb->options (option_name, option_value, autoload)
			SELECT %s, 'scanning', 'no' WHERE IS_USED_LOCK(%s) = CONNECTION_ID()";
		if ( ! $wpdb->query( $wpdb->prepare( $sql, self::OPTION, self::name() ) ) ) {
			throw new \RuntimeException( __( 'The database could not start the reference check.', 'open-wp-media-pruner' ) );
		}
	}

	public static function owns_lock(): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::name() ) );
	}

	public static function check(): void {
		global $wpdb;
		$sql = "SELECT option_value FROM $wpdb->options WHERE option_name = %s AND IS_USED_LOCK(%s) = CONNECTION_ID()";
		$state = $wpdb->get_var( $wpdb->prepare( $sql, self::OPTION, self::name() ) );
		if ( 'scanning' === $state ) {
			return;
		}
		if ( 'changed' === $state ) {
			throw new \RuntimeException( __( 'Site data changed during the scan. Run cleaning again.', 'open-wp-media-pruner' ) );
		}
		if ( ! self::owns_lock() ) {
			throw new \RuntimeException( __( 'The database no longer holds the cleaning lock.', 'open-wp-media-pruner' ) );
		}
		throw new \RuntimeException( __( 'The database could not verify the scan guard. Run cleaning again.', 'open-wp-media-pruner' ) );
	}

	public static function release(): void {
		global $wpdb;
		// A reconnected worker must never clear another worker's guard.
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name = %s AND IS_USED_LOCK(%s) = CONNECTION_ID()", self::OPTION, self::name() ) );
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::name() ) );
	}
}
