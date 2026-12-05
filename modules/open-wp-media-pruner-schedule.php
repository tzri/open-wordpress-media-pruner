<?php
namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

final class Schedule {
	public const HOOK = 'open_wp_media_pruner_scheduled_run';
	public const OPTION = 'open_wp_media_pruner_schedule';
	public const DEFAULTS = array( 'enabled' => false, 'frequency' => 'monthly' );
	private const LOCAL_HOUR = 3;

	public static function settings(): array {
		return wp_parse_args( get_option( self::OPTION, array() ), self::DEFAULTS );
	}

	public static function frequencies(): array {
		return array(
			'daily'   => __( 'Daily', 'open-wp-media-pruner' ),
			'weekly'  => __( 'Weekly', 'open-wp-media-pruner' ),
			'monthly' => __( 'Monthly (recommended)', 'open-wp-media-pruner' ),
		);
	}

	public static function save( bool $enabled, string $frequency ): bool {
		if ( ! isset( self::frequencies()[ $frequency ] ) ) {
			return false;
		}
		$old = self::settings();
		$new = array( 'enabled' => $enabled, 'frequency' => $frequency );
		if ( $old !== $new && ! update_option( self::OPTION, $new, false ) && self::settings() !== $new ) {
			return false;
		}
		if ( $old !== $new || ! $enabled ) {
			$cleared = wp_clear_scheduled_hook( self::HOOK, array(), true );
			if ( is_wp_error( $cleared ) || false === $cleared ) {
				update_option( self::OPTION, $old, false );
				return false;
			}
		}
		if ( ! self::ensure_event() ) {
			update_option( self::OPTION, $old, false );
			self::ensure_event();
			return false;
		}
		return true;
	}

	public static function ensure_event(): bool {
		$settings = self::settings();
		if ( ! $settings['enabled'] || wp_next_scheduled( self::HOOK ) ) {
			return true;
		}
		$next = array( 'daily' => 'tomorrow', 'weekly' => 'next Monday', 'monthly' => 'first day of next month' );
		if ( ! isset( $next[ $settings['frequency'] ] ) ) {
			return false;
		}
		$due = current_datetime()->modify( $next[ $settings['frequency'] ] )->setTime( self::LOCAL_HOUR, 0 );
		return true === wp_schedule_single_event( $due->getTimestamp(), self::HOOK, array(), true );
	}

	public static function run(): void {
		if ( self::settings()['enabled'] ) {
			// WordPress has consumed the current event. Arm its successor even if cleaning fails.
			self::ensure_event();
			run_prune();
		}
	}

	public static function activate( bool $network_wide ): void {
		self::for_sites( $network_wide, array( self::class, 'ensure_event' ) );
	}

	public static function deactivate( bool $network_wide ): void {
		self::for_sites( $network_wide, static function () {
			wp_clear_scheduled_hook( self::HOOK );
		} );
	}

	public static function for_sites( bool $network_wide, callable $action ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$action();
			return;
		}
		$page_size = 100;
		$offset = 0;
		do {
			$sites = get_sites( array( 'fields' => 'ids', 'number' => $page_size, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC' ) );
			foreach ( $sites as $site ) {
				switch_to_blog( $site );
				try {
					$action();
				} finally {
					restore_current_blog();
				}
			}
			$offset += count( $sites );
		} while ( $page_size === count( $sites ) );
	}
}
