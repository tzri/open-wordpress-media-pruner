<?php
namespace OpenWPMediaPruner;

defined( 'ABSPATH' ) || exit;

/** Keyset-paged reads. All table and column names come from WordPress or this class. */
final class Scan {
	public const PAGE_SIZE = 128;
	private const FILE_KEYS = "'_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes'";
	private const OPTION_WHERE = "option_name NOT IN ('cron', 'rewrite_rules', 'active_plugins', 'recently_activated',
		'posts_per_page', 'posts_per_rss', 'start_of_week', 'blog_public', 'default_category', 'blog_charset',
		'comment_max_links', 'thread_comments_depth', 'comments_per_page', 'close_comments_days_old',
		'thumbnail_size_w', 'thumbnail_size_h', 'medium_size_w', 'medium_size_h', 'medium_large_size_w',
		'medium_large_size_h', 'large_size_w', 'large_size_h')
		AND option_name NOT REGEXP '^(_(site_)?transient_|open_wp_media_pruner_)'";

	private \wpdb $db;
	private string $base;
	private array $templates = array();

	public function __construct( \wpdb $db, string $base ) {
		$this->db = $db;
		$this->base = $base;
	}

	private function check_read(): void {
		if ( '' !== $this->db->last_error ) {
			throw new \RuntimeException( __( 'A database table could not be read.', 'open-wp-media-pruner' ) );
		}
	}

	private function pages( string $table, string $key, string $columns, string $where = '1=1' ): \Generator {
		$last = (int) $this->db->get_var( "SELECT MAX($key) FROM $table" );
		$this->check_read();
		$cursor = 0;
		while ( $cursor < $last ) {
			$sql = "SELECT $key, $columns FROM $table WHERE $key > %d AND $key <= %d AND ($where) ORDER BY $key LIMIT %d";
			$rows = $this->db->get_results( $this->db->prepare( $sql, $cursor, $last, self::PAGE_SIZE ) );
			$this->check_read();
			if ( ! $rows ) {
				break;
			}
			$cursor = (int) end( $rows )->$key;
			yield $rows;
		}
	}

	public function inventory( References $index, int $cutoff, callable $covered ): void {
		foreach ( $this->pages( $this->db->posts, 'ID', 'post_name, post_date_gmt', "post_type = 'attachment'" ) as $rows ) {
			$ids = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'ID' ) ) );
			$sql = "SELECT post_id, meta_key, meta_value FROM {$this->db->postmeta} WHERE post_id IN ($ids) AND meta_key IN (" . self::FILE_KEYS . ')';
			$metadata = $this->db->get_results( $sql );
			$this->check_read();
			$by_post = array();
			foreach ( $metadata as $row ) {
				if ( isset( $by_post[ $row->post_id ][ $row->meta_key ] ) && $by_post[ $row->post_id ][ $row->meta_key ] !== $row->meta_value ) {
					throw new \RuntimeException( __( 'An attachment has conflicting file records.', 'open-wp-media-pruner' ) );
				}
				$by_post[ $row->post_id ][ $row->meta_key ] = $row->meta_value;
			}
			foreach ( $rows as $post ) {
				$meta = $by_post[ $post->ID ] ?? array();
				$files = new Attachment_Files(
					$this->base,
					$meta['_wp_attached_file'] ?? '',
					$this->file_metadata( $meta['_wp_attachment_metadata'] ?? '' ),
					$this->file_metadata( $meta['_wp_attachment_backup_sizes'] ?? '' )
				);
				$index->register( (int) $post->ID, $post->post_name, $files, self::signature( $files ), self::old_enough( $post->post_date_gmt, $cutoff ) );
			}
			$covered( count( $rows ) );
		}
	}

	private function file_metadata( string $value ) {
		if ( '' === $value ) {
			return array();
		}
		return is_serialized( $value ) ? @unserialize( $value, array( 'allowed_classes' => false ) ) : false;
	}

	public static function signature( Attachment_Files $files ): string {
		return hash( 'sha256', implode( "\0", $files->paths ), true );
	}

	public static function old_enough( string $date_gmt, int $cutoff ): bool {
		$uploaded = strtotime( $date_gmt . ' UTC' );
		return $uploaded > 0 && $uploaded < $cutoff;
	}

	public function references( References $index ): void {
		$db = $this->db;
		$columns = 'post_type, post_parent, post_title, post_content, post_excerpt, post_content_filtered';
		foreach ( $this->pages( $db->posts, 'ID', $columns ) as $rows ) {
			foreach ( $rows as $post ) {
				if ( in_array( $post->post_type, array( 'wp_block', 'wp_template', 'wp_template_part', 'elementor_library', 'et_pb_layout', 'fl-builder-template' ), true ) ) {
					$this->templates[ $post->ID ] = true;
				}
				$owner = (int) ( 'revision' === $post->post_type ? $post->post_parent : $post->ID );
				$owner = isset( $this->templates[ $owner ] ) ? 0 : $owner;
				foreach ( array( 'post_content', 'post_excerpt', 'post_content_filtered' ) as $column ) {
					$index->inspect( $post->$column, $owner );
				}
				if ( 'attachment' !== $post->post_type ) {
					$index->text( $post->post_title, $owner );
				}
			}
		}

		// An attachment's own file inventory describes ownership, not document use.
		$where = 'meta_key NOT IN (' . self::FILE_KEYS . ", '_edit_lock', '_edit_last', '_wp_attachment_image_alt',
			'_price', '_regular_price', '_sale_price', '_stock', '_weight', '_length', '_width', '_height', 'total_sales')";
		$this->values( $index, $db->postmeta, 'meta_id', 'meta_value', $where, 'post_id' );
		$this->values( $index, $db->options, 'option_id', 'option_value', self::OPTION_WHERE );
		$this->values( $index, $db->termmeta, 'meta_id', 'meta_value' );
		$this->values( $index, $db->usermeta, 'umeta_id', 'meta_value' );
		$this->values( $index, $db->commentmeta, 'meta_id', 'meta_value' );
		$this->values( $index, $db->comments, 'comment_ID', 'comment_content, comment_author_url' );
		$this->values( $index, $db->term_taxonomy, 'term_taxonomy_id', 'description' );
		$this->values( $index, $db->links, 'link_id', 'link_image, link_url, link_description, link_notes' );
		if ( is_multisite() ) {
			$this->values( $index, $db->sitemeta, 'meta_id', 'meta_value', "meta_key NOT REGEXP '^_site_transient_'" );
		}
		foreach ( array( 'woocommerce_order_itemmeta' => 'meta_id', 'wc_orders_meta' => 'id' ) as $suffix => $key ) {
			$table = $db->prefix . $suffix;
			$exists = $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) );
			$this->check_read();
			if ( $exists === $table ) {
				$this->values( $index, $table, $key, 'meta_value' );
			}
		}
		/** Integrations may pass additional IDs, paths or values to the supplied callable. */
		do_action( 'open_wp_media_pruner_scan_references', array( $index, 'inspect' ) );
	}

	private function values( References $index, string $table, string $key, string $columns, string $where = '1=1', string $parent = '' ): void {
		$fields = explode( ', ', $columns );
		foreach ( $this->pages( $table, $key, $columns . ( $parent ? ', ' . $parent : '' ), $where ) as $rows ) {
			foreach ( $rows as $row ) {
				$owner = $parent ? (int) $row->$parent : 0;
				foreach ( $fields as $field ) {
					$index->inspect( $row->$field, isset( $this->templates[ $owner ] ) ? 0 : $owner );
				}
			}
		}
	}
}
