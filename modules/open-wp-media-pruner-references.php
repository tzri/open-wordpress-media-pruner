<?php
namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

/** Match stored values against an index of this site's attachments. */
final class References {
	private const MAX_DEPTH = 96;
	private const TOKEN = '#[a-zA-Z0-9_./+@~\x80-\xff-]+#';

	private array $candidates = array();
	private array $paths = array();
	private array $filenames = array();
	private array $slugs = array();
	private array $gallery_parents = array();

	public function register( int $id, string $slug, Attachment_Files $files, string $signature, bool $old_enough ): void {
		if ( $old_enough && $files->valid ) {
			$this->candidates[ $id ] = $signature;
		}
		$this->index_name( $this->slugs, rawurldecode( $slug ), $id );
		foreach ( $files->paths as $path ) {
			$path = strtolower( $path );
			if ( isset( $this->paths[ $path ] ) && $id !== $this->paths[ $path ] ) {
				// Deleting either record would unlink a file owned by the other.
				unset( $this->candidates[ $id ], $this->candidates[ $this->paths[ $path ] ] );
			}
			$this->paths[ $path ] = $id;
			$this->index_name( $this->filenames, basename( $path ), $id );
		}
	}

	private function index_name( array &$index, string $name, int $id ): void {
		if ( '' === $name ) {
			return;
		}
		if ( ! isset( $index[ $name ] ) ) {
			$index[ $name ] = $id;
		} elseif ( $id !== $index[ $name ] ) {
			$index[ $name ] = (array) $index[ $name ];
			$index[ $name ][] = $id;
		}
	}

	public function candidates(): array {
		return $this->candidates;
	}

	public function in_gallery( int $parent ): bool {
		return isset( $this->gallery_parents[ $parent ] ) || ( $parent > 0 && isset( $this->gallery_parents[0] ) );
	}

	private function keep( $ids, int $owner = 0 ): void {
		foreach ( (array) $ids as $id ) {
			if ( $owner !== $id ) {
				unset( $this->candidates[ $id ] );
			}
		}
	}

	private function match_token( string $token, int $owner ): void {
		$is_path = false !== strpos( $token, '/' );
		$token = strtolower( rtrim( $token, './' ) );
		$name  = basename( $token );
		if ( $is_path && isset( $this->slugs[ $name ] ) ) {
			$this->keep( $this->slugs[ $name ], $owner );
		}
		if ( ! isset( $this->filenames[ $name ] ) ) {
			if ( false === strpos( $name, '.' ) ) {
				return;
			}
			// A site can still link to a size generated before its metadata was rebuilt.
			$token = preg_replace( '~(\.[^./]+)\.(webp|avif)$~i', '$1', $token );
			$token = preg_replace( '~-\d+x\d+(?=\.[^./]+$)~', '', $token );
			$name  = basename( $token );
		}
		if ( ! isset( $this->filenames[ $name ] ) ) {
			return;
		}
		$owners = $this->filenames[ $name ];
		if ( is_array( $owners ) ) {
			// A full path distinguishes same-named uploads in different months.
			while ( false !== ( $slash = strpos( $token, '/' ) ) ) {
				if ( isset( $this->paths[ $token ] ) ) {
					$this->keep( $this->paths[ $token ], $owner );
					return;
				}
				$token = substr( $token, $slash + 1 );
			}
		}
		$this->keep( $owners, $owner );
	}

	/** Accepts an ID, URL, list, or structured value, including integration-supplied data. */
	public function inspect( $value, int $post_id = 0, int $depth = 0 ): void {
		if ( $depth > self::MAX_DEPTH ) {
			throw new \RuntimeException( __( 'A stored reference is too deeply nested to check.', 'open-wp-media-pruner' ) );
		}
		if ( is_array( $value ) || is_object( $value ) ) {
			$position = 0;
			foreach ( (array) $value as $key => $child ) {
				// Some galleries use attachment IDs as keys rather than values.
				if ( is_int( $key ) && $position !== $key ) {
					$this->keep( $key, $post_id );
				} elseif ( is_string( $key ) && false !== strpos( $key, '.' ) ) {
					$this->match_token( $key, $post_id );
				}
				$this->inspect( $child, $post_id, $depth + 1 );
				++$position;
			}
			return;
		}
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			$this->keep( (int) $value, $post_id );
			return;
		}
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return;
		}
		$value = trim( $value );
		if ( is_serialized( $value ) ) {
			// Never instantiate classes or execute their wakeup methods while scanning.
			$decoded = @unserialize( $value, array( 'allowed_classes' => false, 'max_depth' => self::MAX_DEPTH ) );
			if ( false === $decoded && 'b:0;' !== $value ) {
				throw new \RuntimeException( __( 'A serialized reference could not be read.', 'open-wp-media-pruner' ) );
			}
			$this->inspect( $decoded, $post_id, $depth + 1 );
			return;
		}
		if ( '{' === $value[0] || '[' === $value[0] ) {
			$decoded = json_decode( $value, true );
			if ( is_array( $decoded ) ) {
				$this->inspect( $decoded, $post_id, $depth + 1 );
				return;
			}
			if ( JSON_ERROR_DEPTH === json_last_error() ) {
				throw new \RuntimeException( __( 'A stored reference is too deeply nested to check.', 'open-wp-media-pruner' ) );
			}
		}
		if ( preg_match( '/^[\d,\s]+$/D', $value ) ) {
			$this->keep( array_map( 'intval', preg_split( '/[,\s]+/', $value ) ), $post_id );
			return;
		}
		$this->text( $value, $post_id, $depth );
	}

	public function text( string $text, int $post_id = 0, int $depth = 0 ): void {
		if ( '' === $text ) {
			return;
		}
		if ( false !== stripos( $text, 'data-' ) && false !== strpos( $text, '<' ) ) {
			$tags = new \WP_HTML_Tag_Processor( $text );
			while ( $tags->next_tag() ) {
				foreach ( $tags->get_attribute_names_with_prefix( 'data-' ) ?? array() as $name ) {
					$this->inspect( $tags->get_attribute( $name ), $post_id, $depth + 1 );
				}
			}
		}
		// Read block JSON before decoding HTML entities or percent-encoded URLs inside it.
		foreach ( $this->matches( '~<!--\s+wp:([^\s>]+)\s+(\{.*?\})\s*/?-->~s', $text ) as $match ) {
			$attributes = json_decode( $match[2], true );
			if ( ! is_array( $attributes ) ) {
				throw new \RuntimeException( __( 'A block has unreadable media attributes.', 'open-wp-media-pruner' ) );
			}
			if ( in_array( $match[1], array( 'query', 'core/query' ), true ) && 'attachment' === ( $attributes['query']['postType'] ?? '' ) ) {
				$this->candidates = array(); // A paginated media query can display the entire library.
			}
			$this->inspect( $attributes, $post_id, $depth + 1 );
		}
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = rawurldecode( str_replace( array( '\/', '\u002F', '\u002f' ), '/', $text ) );
		foreach ( $this->matches( self::TOKEN, $text ) as $match ) {
			$this->match_token( $match[0], $post_id );
		}
		$ids = '~(?:\b(?:wp-image-|wp-att-|attachment[_-])|[?&](?:attachment_id|p)=|\bdata-(?:[a-z-]+-)?id\s*=\s*["\']?)(\d+)\b~i';
		foreach ( $this->matches( $ids, $text ) as $match ) {
			$this->keep( (int) $match[1], $post_id );
		}
		foreach ( $this->matches( '~[?&]attachment=([\w%\x80-\xff-]+)~i', $text ) as $match ) {
			$this->keep( $this->slugs[ $match[1] ] ?? array(), $post_id );
		}
		$media_attribute = '~["\'](?:id|ids|mediaId|imageId|attachment_id|galleryIds)["\']\s*:\s*["\[]?\s*(\d+(?:\s*,\s*\d+)*)~i';
		foreach ( $this->matches( $media_attribute, $text ) as $match ) {
			$this->keep( array_map( 'intval', explode( ',', $match[1] ) ), $post_id );
		}
		foreach ( $this->matches( '~\[([\w-]+)\b([^\]]*)\]~', $text ) as $match ) {
			$attributes = (array) shortcode_parse_atts( $match[2] );
			$this->inspect( $attributes, $post_id, $depth + 1 );
			if ( in_array( strtolower( $match[1] ), array( 'gallery', 'playlist' ), true ) && empty( $attributes['ids'] ) && empty( $attributes['include'] ) ) {
				$this->gallery_parents[ (int) ( $attributes['id'] ?? $post_id ) ] = true;
			}
		}
	}

	/** Iterate without allocating one large array of every match in a document. */
	private function matches( string $pattern, string $text ): \Generator {
		$offset = 0;
		while ( 1 === ( $result = preg_match( $pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset ) ) ) {
			$offset = $match[0][1] + strlen( $match[0][0] );
			yield array_column( $match, 0 );
		}
		if ( false === $result ) {
			throw new \RuntimeException( __( 'A reference search could not finish.', 'open-wp-media-pruner' ) );
		}
	}
}
