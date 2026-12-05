<?php
namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

/** Coordinate workers and invalidate a scan when a writer introduces new references. */
final class Guard {
	public const OPTION = 'open_wp_media_pruner_scan_guard';
	private const CHANGE_PREFIX = 'changed:';

	public static function register(): void {
		foreach ( array( 'wp_after_insert_post', 'add_attachment', 'edit_attachment', 'created_term', 'edited_term', 'wp_insert_comment', 'edit_comment', 'add_link', 'edit_link', 'woocommerce_new_order', 'woocommerce_update_order' ) as $hook ) {
			add_action( $hook, array( self::class, 'changed' ), 10, 0 );
		}
		foreach ( array( 'added_post_meta', 'updated_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'post_meta_changed' ), 10, 3 );
		}
		foreach ( array( 'term', 'user', 'comment', 'order_item', 'order' ) as $type ) {
			foreach ( array( 'added', 'updated' ) as $operation ) {
				add_action( "{$operation}_{$type}_meta", array( self::class, 'changed' ), 10, 0 );
			}
		}
		foreach ( array( 'added_option', 'updated_option', 'add_site_option', 'update_site_option' ) as $hook ) {
			add_action( $hook, array( self::class, 'option_changed' ) );
		}
	}

	public static function post_meta_changed( $meta_id, $post_id, string $key ): void {
		// Core refreshes these editor fields even when no media reference changes.
		if ( '_edit_lock' !== $key && '_edit_last' !== $key ) {
			self::changed( $key );
		}
	}

	public static function option_changed( string $name ): void {
		if ( 'cron' !== $name && ! preg_match( '/^(?:_(?:site_)?transient_|open_wp_media_pruner_)/', $name ) ) {
			self::changed( $name );
		}
	}

	public static function changed( string $key = '' ): void {
		global $wpdb;
		// Keep the first invalidating hook and field name, without storing field values.
		$source = current_filter();
		// Use a printable identifier even if the source table uses a different charset.
		if ( $source && preg_match( '/^[a-zA-Z0-9_.-]{1,255}$/D', $key ) ) {
			$source .= ", $key";
		}
		$marker = $source ? self::CHANGE_PREFIX . $source : 'changed';
		$wpdb->query( $wpdb->prepare( "UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND option_value = 'scanning'", $marker, self::OPTION ) );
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
		$result = $wpdb->replace( $wpdb->options, array( 'option_name' => self::OPTION, 'option_value' => 'scanning', 'autoload' => 'no' ) );
		if ( false === $result ) {
			throw new \RuntimeException( __( 'The database could not start the reference check.', 'open-wp-media-pruner' ) );
		}
	}

	public static function owns_lock(): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', self::name() ) );
	}

	public static function check(): void {
		global $wpdb;
		$sql = "SELECT IF(IS_USED_LOCK(%s) = CONNECTION_ID(), (SELECT option_value FROM $wpdb->options WHERE option_name = %s), 'unlocked')";
		$state = $wpdb->get_var( $wpdb->prepare( $sql, self::name(), self::OPTION ) );
		if ( 'scanning' === $state ) {
			return;
		}
		if ( 'unlocked' === $state ) {
			throw new \RuntimeException( __( 'The database no longer holds the cleaning lock.', 'open-wp-media-pruner' ) );
		}
		if ( 'changed' === $state ) {
			// A request started before the plugin update may have written the old marker.
			throw new \RuntimeException( __( 'Site data changed during the scan. Run cleaning again when the site is quiet.', 'open-wp-media-pruner' ) );
		}
		if ( is_string( $state ) && 0 === strpos( $state, self::CHANGE_PREFIX ) ) {
			/* translators: %s is the WordPress hook and, when available, the field name. */
			throw new \RuntimeException( sprintf( __( 'Site data changed during the scan (%s). Run cleaning again when the site is quiet.', 'open-wp-media-pruner' ), substr( $state, strlen( self::CHANGE_PREFIX ) ) ) );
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
