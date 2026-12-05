<?php
namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

/** The files WordPress can remove in one call to wp_delete_attachment(). */
final class Attachment_Files {
	private const COMPANIONS = array( 'thumb', 'original_image', 'source_image', 'animated_video', 'animated_video_poster' );

	public array $paths = array();
	public bool $valid = true;

	public function __construct( string $base, $attached_file, $metadata, $backups ) {
		$primary = $this->relative_path( $attached_file, $base );
		$this->add( $primary );
		if ( ! is_array( $metadata ) || ! is_array( $backups ) ) {
			$this->valid = false;
			return;
		}

		$metadata_path = isset( $metadata['file'] ) ? $this->relative_path( $metadata['file'], $base ) : $primary;
		if ( $primary !== $metadata_path ) {
			$this->add( $metadata_path );
			$this->valid = false;
		}
		foreach ( self::COMPANIONS as $key ) {
			if ( ! empty( $metadata[ $key ] ) ) {
				$this->add_sibling( $primary, $metadata[ $key ] );
			}
		}
		$this->add_sizes( $primary, $metadata['sizes'] ?? array() );
		$this->add_sizes( $metadata_path, $backups );
		$this->paths = array_values( array_unique( $this->paths ) );
	}

	private function relative_path( $path, string $base ): string {
		if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, "\0" ) ) {
			return '';
		}
		$path = wp_normalize_path( $path );
		$base = trailingslashit( $base );
		return 0 === strpos( $path, $base ) ? substr( $path, strlen( $base ) ) : $path;
	}

	private function add( string $path ): void {
		if ( '' === $path || '/' === $path[0] || preg_match( '~(^|/)\.{0,2}(/|$)|:~', $path ) ) {
			$this->valid = false;
			return;
		}
		$this->paths[] = $path;
		// If a custom filename cannot be recognized as a URL token, keep the item.
		if ( ! preg_match( '#^[a-zA-Z0-9_./+@~\x80-\xff-]+$#D', $path ) ) {
			$this->valid = false;
		}
	}

	private function add_sibling( string $primary, $filename ): void {
		if ( ! is_string( $filename ) || '' === $primary || wp_basename( $filename ) !== $filename ) {
			$this->valid = false;
			return;
		}
		$directory = dirname( $primary );
		$this->add( '.' === $directory ? $filename : $directory . '/' . $filename );
	}

	private function add_sizes( string $primary, $sizes ): void {
		if ( ! is_array( $sizes ) ) {
			$this->valid = false;
			return;
		}
		foreach ( $sizes as $size ) {
			$this->add_sibling( $primary, $size['file'] ?? null );
		}
	}

	/** Returns existing local files, or an empty list when the item must be kept. */
	public function eligible_paths( string $real_base, int $cutoff ): array {
		$existing = array();
		foreach ( $this->paths as $index => $relative ) {
			$path = $real_base . '/' . $relative;
			clearstatcache( true, $path );
			$resolved = realpath( $path );
			if ( false === $resolved && 0 !== $index && ! is_link( $path ) && is_readable( dirname( $path ) ) ) {
				continue; // A previously removed thumbnail is common.
			}
			if ( false === $resolved || wp_normalize_path( $resolved ) !== $path || ! is_file( $path ) ) {
				return array();
			}
			$accessed = fileatime( $path );
			if ( false === $accessed || $accessed >= $cutoff ) {
				return array();
			}
			$existing[] = $path;
		}
		return $existing;
	}
}
