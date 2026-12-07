<?php
namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

final class Job {
	public const HISTORY = 'open_wp_media_pruner_last_run';
	private const GRACE_DAYS = 90;

	private float $started;
	private bool $recording = false;
	private array $report;

	public static function last_run(): array {
		global $wpdb;
		$last = get_option( self::HISTORY, array() );
		if ( isset( $last['state'] ) && 'running' === $last['state'] ) {
			$free = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', Guard::name() ) );
			if ( '1' === (string) $free ) {
				$last['state'] = 'failed';
				$last['detail'] = __( 'The worker stopped before recording completion.', 'open-wp-media-pruner' );
			}
		}
		return $last;
	}

	public function run( bool $preview, ?callable $on_candidate ): array {
		$this->started = microtime( true );
		$this->report = array(
			'state' => 'running', 'timestamp' => time(), 'seconds' => 0.0,
			'covered' => 0, 'removed' => 0, 'candidates' => 0, 'detail' => '',
		);
		$locked = false;
		try {
			$locked = Guard::acquire();
			if ( ! $locked ) {
				$this->report['state'] = 'busy';
				return $this->report;
			}
			if ( ! $preview ) {
				$this->recording = true;
				register_shutdown_function( array( $this, 'interrupted' ) );
				$this->save();
			}
			// Option hooks can write site data while saving history. Scan their committed changes too.
			Guard::arm();
			$this->clean( $preview, $on_candidate );
			$this->report['state'] = 'complete';
		} catch ( \Throwable $error ) {
			$this->report['state'] = 'failed';
			$this->report['detail'] = $error->getMessage();
		} finally {
			try {
				$this->report['seconds'] = microtime( true ) - $this->started;
				if ( $locked && ! $preview ) {
					$this->save();
				}
			} catch ( \Throwable $error ) {
				$this->report['state'] = 'failed';
				$this->report['detail'] = $error->getMessage();
			} finally {
				$this->recording = false;
				if ( $locked ) {
					Guard::release();
				}
			}
		}
		return $this->report;
	}

	private function clean( bool $preview, ?callable $on_candidate ): void {
		global $wpdb;
		wp_raise_memory_limit( 'admin' );
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			throw new \RuntimeException( __( 'The uploads directory could not be located.', 'open-wp-media-pruner' ) );
		}
		$base   = untrailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$cutoff = $this->report['timestamp'] - self::GRACE_DAYS * DAY_IN_SECONDS;
		$index  = new References();
		$scan   = new Scan( $wpdb, $base );
		$scan->inventory( $index, $cutoff, function ( int $count ) {
			$this->report['covered'] += $count;
		} );
		if ( ! $index->candidates() ) {
			return;
		}
		$scan->references( $index );
		Guard::check();
		$real_base = realpath( $base );
		if ( false === $real_base ) {
			return; // Remote-only libraries have no verifiable local files.
		}
		$real_base = wp_normalize_path( $real_base );
		foreach ( $index->candidates() as $id => $signature ) {
			$post = get_post( $id );
			if ( ! $post || 'attachment' !== $post->post_type || ! Scan::old_enough( $post->post_date_gmt, $cutoff ) || $index->in_gallery( (int) $post->post_parent ) ) {
				continue;
			}
			/** A site integration can protect an item held in external or computed storage. */
			if ( apply_filters( 'open_wp_media_pruner_keep_attachment', false, $id ) ) {
				continue;
			}
			// Compare the values core and storage plugins will actually use to the scanned inventory.
			$files = new Attachment_Files( $base, get_attached_file( $id ), wp_get_attachment_metadata( $id ) ?: array(), get_post_meta( $id, '_wp_attachment_backup_sizes', true ) ?: array() );
			if ( ! $files->valid || Scan::signature( $files ) !== $signature ) {
				continue;
			}
			$paths = $files->eligible_paths( $real_base, $cutoff );
			if ( ! $paths ) {
				continue;
			}
			if ( $on_candidate ) {
				$on_candidate( $id, $files->paths[0] );
			}
			Guard::check();
			++$this->report['candidates'];
			if ( ! $preview ) {
				$this->remove( $id, $paths );
				++$this->report['removed'];
				if ( 0 === $this->report['removed'] % Scan::PAGE_SIZE ) {
					$this->save();
				}
			}
		}
	}

	private function remove( int $id, array $paths ): void {
		foreach ( $paths as $path ) {
			if ( ! is_writable( dirname( $path ) ) ) {
				/* translators: %d is a Media Library attachment ID. */
				throw new \RuntimeException( sprintf( __( 'The directory for attachment %d is read-only.', 'open-wp-media-pruner' ), $id ) );
			}
		}
		if ( ! wp_delete_attachment( $id, true ) || get_post( $id ) ) {
			/* translators: %d is a Media Library attachment ID. */
			throw new \RuntimeException( sprintf( __( 'WordPress could not delete attachment %d.', 'open-wp-media-pruner' ), $id ) );
		}
		// Core returns the deleted post even if a filesystem deletion failed.
		foreach ( $paths as $path ) {
			clearstatcache( true, $path );
			if ( file_exists( $path ) ) {
				/* translators: %d is a Media Library attachment ID. */
				throw new \RuntimeException( sprintf( __( 'A file for attachment %d remains on disk.', 'open-wp-media-pruner' ), $id ) );
			}
		}
	}

	private function save(): void {
		if ( ! Guard::owns_lock() ) {
			throw new \RuntimeException( __( 'The database no longer holds the cleaning lock.', 'open-wp-media-pruner' ) );
		}
		$this->report['seconds'] = microtime( true ) - $this->started;
		if ( ! update_option( self::HISTORY, $this->report, false ) && get_option( self::HISTORY ) !== $this->report ) {
			throw new \RuntimeException( __( 'The cleaning result could not be saved.', 'open-wp-media-pruner' ) );
		}
	}

	public function interrupted(): void {
		if ( $this->recording && Guard::owns_lock() ) {
			$this->recording = false;
			$this->report['state'] = 'failed';
			$this->report['detail'] = __( 'The worker stopped before recording completion.', 'open-wp-media-pruner' );
			try {
				$this->save();
			} finally {
				Guard::release();
			}
		}
	}
}
