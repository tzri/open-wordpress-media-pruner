<?php
namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

final class Settings {
	private const SLUG = 'open-wp-media-pruner';
	private const CAPABILITY = 'manage_options';
	private const RUN = 'open_wp_media_pruner_run';
	private const SAVE = 'open_wp_media_pruner_save';

	public static function register(): void {
		add_action( 'admin_menu', static function () {
			add_options_page( 'Open WordPress Media Pruner', 'Open WordPress Media Pruner', self::CAPABILITY, self::SLUG, array( self::class, 'page' ) );
		} );
		add_action( 'admin_post_' . self::RUN, array( self::class, 'prune' ) );
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'save' ) );
	}

	private static function authorize( string $action ): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Access denied.', 'open-wp-media-pruner' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	private static function redirect( string $notice ): void {
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'pruner_notice' => $notice ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	public static function prune(): void {
		self::authorize( self::RUN );
		$result = run_prune();
		self::redirect( empty( $result['lock_lost'] ) ? $result['state'] : 'lock-lost' );
	}

	public static function save(): void {
		self::authorize( self::SAVE );
		$frequency = isset( $_POST['frequency'] ) && is_string( $_POST['frequency'] ) ? sanitize_key( wp_unslash( $_POST['frequency'] ) ) : '';
		$saved = Schedule::save( isset( $_POST['enabled'] ), $frequency );
		self::redirect( $saved ? 'saved' : 'schedule-error' );
	}

	private static function form_fields( string $action ): void {
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
	}

	public static function page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		require_once __DIR__ . '/open-wp-media-pruner-job.php';
		$last = Job::last_run();
		$settings = Schedule::settings();
		$notice = isset( $_GET['pruner_notice'] ) && is_string( $_GET['pruner_notice'] ) ? sanitize_key( wp_unslash( $_GET['pruner_notice'] ) ) : '';
		$schedule_ok = Schedule::ensure_event();
		?>
		<div class="wrap">
			<h1>Open WordPress Media Pruner</h1>
			<p><strong><?php esc_html_e( 'Last run:', 'open-wp-media-pruner' ); ?></strong>
				<?php
				if ( $last ) {
					/* translators: 1: local date and time, 2: seconds, 3: items checked, 4: items removed. */
					printf( esc_html__( '%1$s · %2$s s · %3$s items checked · %4$s removed', 'open-wp-media-pruner' ),
						esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last['timestamp'] ) ),
						esc_html( number_format_i18n( $last['seconds'], 2 ) ),
						esc_html( number_format_i18n( $last['covered'] ) ), esc_html( number_format_i18n( $last['removed'] ) ) );
				} else {
					esc_html_e( 'Never.', 'open-wp-media-pruner' );
				}
				?>
			</p>
			<?php if ( 'lock-lost' === $notice ) : ?>
				<p role="alert"><strong style="color:#900"><?php esc_html_e( 'Media cleaning failed.', 'open-wp-media-pruner' ); ?></strong> <?php esc_html_e( 'The database no longer holds the cleaning lock.', 'open-wp-media-pruner' ); ?></p>
			<?php elseif ( 'busy' === $notice || 'running' === ( $last['state'] ?? '' ) ) : ?>
				<p role="status"><?php esc_html_e( 'A cleaning job is already running.', 'open-wp-media-pruner' ); ?></p>
			<?php elseif ( 'failed' === ( $last['state'] ?? '' ) || 'failed' === $notice ) : ?>
				<p role="alert"><strong style="color:#900"><?php esc_html_e( 'Media cleaning failed.', 'open-wp-media-pruner' ); ?></strong> <?php echo esc_html( $last['detail'] ?? '' ); ?></p>
			<?php elseif ( 'complete' === ( $last['state'] ?? '' ) ) : ?>
				<p role="status"><strong style="color:#16703a"><?php esc_html_e( 'Media cleaning complete.', 'open-wp-media-pruner' ); ?></strong></p>
			<?php endif; ?>
			<p><?php esc_html_e( 'Cleaning permanently deletes unreferenced Media Library items and their files, including files linked only from other sites, emails, or apps. Keep a backup of your database and uploads.', 'open-wp-media-pruner' ); ?></p>
			<p><?php esc_html_e( 'Items uploaded or accessed locally in the past 90 days are kept.', 'open-wp-media-pruner' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::form_fields( self::RUN ); ?>
				<?php submit_button( __( 'Prune Media Now', 'open-wp-media-pruner' ) ); ?>
			</form>
			<h2><?php esc_html_e( 'Schedule Prune', 'open-wp-media-pruner' ); ?></h2>
			<?php if ( ! $schedule_ok || 'schedule-error' === $notice ) : ?>
				<p role="alert"><strong style="color:#900"><?php esc_html_e( 'The schedule could not be saved.', 'open-wp-media-pruner' ); ?></strong></p>
			<?php elseif ( 'saved' === $notice ) : ?>
				<p role="status"><?php esc_html_e( 'Schedule saved.', 'open-wp-media-pruner' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php self::form_fields( self::SAVE ); ?>
				<p><label><input type="checkbox" name="enabled" value="1" <?php checked( $settings['enabled'] ); ?>>
					<?php esc_html_e( 'Run cleaning automatically.', 'open-wp-media-pruner' ); ?></label></p>
				<label for="owmp-frequency" class="screen-reader-text"><?php esc_html_e( 'Frequency', 'open-wp-media-pruner' ); ?></label>
				<select id="owmp-frequency" name="frequency">
					<?php foreach ( Schedule::frequencies() as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $settings['frequency'] ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php submit_button( __( 'Save', 'open-wp-media-pruner' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}
}
