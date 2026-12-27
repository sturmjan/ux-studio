<?php
/**
 * One row per indexable object: what the bulk editor, sitemap and audits need without loading content.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

use UxStudio\Core\DB;

defined( 'ABSPATH' ) || exit;

/**
 * Table uxstudio_seo_index. The link counters belong to the links part and are never overwritten here.
 */
final class Index {

	/** Create the table when missing (cheap after the first time). */
	public static function ensure(): void {
		DB::ensure_module_tables(
			'seo-index',
			1,
			static function (): void {
				global $wpdb;
				$charset = $wpdb->get_charset_collate();
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_seo_index (
						object_type VARCHAR(10) NOT NULL,
						object_id BIGINT UNSIGNED NOT NULL,
						subtype VARCHAR(32) NOT NULL DEFAULT '',
						noindex TINYINT(1) NOT NULL DEFAULT 0,
						canonical_other TINYINT(1) NOT NULL DEFAULT 0,
						score TINYINT UNSIGNED NOT NULL DEFAULT 0,
						keyword_hash CHAR(32) NOT NULL DEFAULT '',
						title_hash CHAR(32) NOT NULL DEFAULT '',
						description_hash CHAR(32) NOT NULL DEFAULT '',
						has_title TINYINT(1) NOT NULL DEFAULT 0,
						has_description TINYINT(1) NOT NULL DEFAULT 0,
						has_og_image TINYINT(1) NOT NULL DEFAULT 0,
						links_in INT UNSIGNED NOT NULL DEFAULT 0,
						links_out INT UNSIGNED NOT NULL DEFAULT 0,
						links_external INT UNSIGNED NOT NULL DEFAULT 0,
						og_fingerprint CHAR(40) NOT NULL DEFAULT '',
						modified_gmt DATETIME NULL,
						updated_at DATETIME NOT NULL,
						PRIMARY KEY  (object_type,object_id),
						KEY subtype (object_type,subtype),
						KEY keyword_hash (keyword_hash),
						KEY title_hash (title_hash),
						KEY description_hash (description_hash)
					) {$charset};"
				);
			}
		);
	}

	/** Keep the rows current while content changes (only with the master switch on). */
	public static function init(): void {
		add_action( 'wp_after_insert_post', array( self::class, 'on_post' ), 20, 1 );
		add_action( 'deleted_post', array( self::class, 'on_post_deleted' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'on_thumbnail' ), 10, 3 );
		}
		add_action( 'created_term', array( self::class, 'on_term' ) );
		add_action( 'edited_term', array( self::class, 'on_term' ) );
		add_action( 'delete_term', array( self::class, 'on_term_deleted' ) );
	}

	public static function on_post( $post_id ): void {
		if ( ! wp_is_post_revision( $post_id ) && ! wp_is_post_autosave( $post_id ) ) {
			self::touch( 'post', (int) $post_id );
		}
	}

	public static function on_post_deleted( $post_id ): void {
		self::delete( 'post', (int) $post_id );
	}

	public static function on_thumbnail( $meta_id, $post_id, $key ): void {
		if ( '_thumbnail_id' === $key ) {
			self::touch( 'post', (int) $post_id );
		}
	}

	public static function on_term( $term_id ): void {
		self::touch( 'term', (int) $term_id );
	}

	public static function on_term_deleted( $term_id ): void {
		self::delete( 'term', (int) $term_id );
	}

	/** Does the object have a public page of its own? */
	private static function is_public( string $type, Context $context ): bool {
		if ( 'post' === $type ) {
			return $context->object instanceof \WP_Post && 'publish' === $context->object->post_status && is_post_type_viewable( $context->object->post_type );
		}
		if ( 'term' === $type ) {
			return $context->object instanceof \WP_Term && is_taxonomy_viewable( $context->object->taxonomy );
		}
		return 'user' === $type && null !== $context->object;
	}

	/**
	 * Recompute one row.
	 *
	 * @param string $type post|term|user.
	 * @param int    $id   Object id.
	 */
	public static function touch( string $type, int $id ): void {
		if ( $id <= 0 || ! in_array( $type, Meta::TYPES, true ) ) {
			return;
		}
		self::ensure();
		$context = 'post' === $type ? Context::for_post( $id ) : ( 'term' === $type ? Context::for_term( $id ) : Context::for_user( $id ) );
		if ( ! self::is_public( $type, $context ) ) {
			self::delete( $type, $id );
			return;
		}
		// Parts keep their own per-object caches current here (also when the whole index is rebuilt).
		do_action( 'uxstudio_seo_indexed', $type, $id, $context->object );
		$meta = Meta::get( $type, $id );
		Social\Image::refresh_cache( $context, (int) $meta['og']['image_id'] );

		$resolver    = new Resolver( $context );
		$title       = $resolver->title();
		$description = $resolver->description();
		$canonical   = $resolver->canonical();
		$image       = $resolver->image();
		$og          = $resolver->og();
		$keyword     = mb_strtolower( (string) ( $meta['keywords'][0] ?? '' ) );
		$modified    = $context->object instanceof \WP_Post ? (string) $context->object->post_modified_gmt : '';
		if ( '' === $modified || str_starts_with( $modified, '0000' ) ) {
			$modified = gmdate( 'Y-m-d H:i:s' );
		}

		global $wpdb;
		$row     = array(
			'object_type'      => $type,
			'object_id'        => $id,
			'subtype'          => substr( $context->subtype, 0, 32 ),
			'noindex'          => $resolver->index_robots()['index'] ? 0 : 1,
			'canonical_other'  => '' !== $meta['canonical'] && untrailingslashit( $meta['canonical'] ) !== untrailingslashit( $resolver->permalink() ) ? 1 : 0,
			'score'            => (int) $meta['score'],
			'keyword_hash'     => '' !== $keyword ? md5( $keyword ) : '',
			'title_hash'       => '' !== $title ? md5( $title ) : '',
			'description_hash' => '' !== $description ? md5( $description ) : '',
			'has_title'        => '' !== $meta['title'] ? 1 : 0,
			'has_description'  => '' !== $meta['description'] ? 1 : 0,
			'has_og_image'     => $image ? 1 : 0,
			'og_fingerprint'   => sha1( implode( '|', array( $og['title'], $og['description'], $og['url'], $image['url'] ?? '', $canonical ) ) ),
			'modified_gmt'     => $modified,
			'updated_at'       => gmdate( 'Y-m-d H:i:s' ),
		);
		$columns = array_keys( $row );
		$holders = implode( ',', array_map( static fn ( $v ): string => is_int( $v ) ? '%d' : '%s', array_values( $row ) ) );
		$updates = implode( ',', array_map( static fn ( string $c ): string => "{$c} = VALUES({$c})", array_slice( $columns, 2 ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- column names are literals above.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->prefix}uxstudio_seo_index (" . implode( ',', $columns ) . ") VALUES ({$holders}) ON DUPLICATE KEY UPDATE {$updates}", array_values( $row ) ) );
	}

	public static function delete( string $type, int $id ): void {
		self::ensure();
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'uxstudio_seo_index', array( 'object_type' => $type, 'object_id' => $id ), array( '%s', '%d' ) );
	}

	/**
	 * Index the next batch of objects (keyset paging).
	 *
	 * @param int    $cursor Last processed ID.
	 * @param int    $limit  Batch size.
	 * @param string $type   post|term|user.
	 * @return int Next cursor, 0 when there is nothing left.
	 */
	public static function rebuild_batch( int $cursor, int $limit, string $type = 'post' ): int {
		global $wpdb;
		$limit = max( 1, min( 500, $limit ) );
		if ( 'term' === $type ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_id > %d ORDER BY term_id LIMIT %d", $cursor, $limit ) );
		} elseif ( 'user' === $type ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID > %d ORDER BY ID LIMIT %d", $cursor, $limit ) );
		} else {
			$types = array_values( get_post_types( array( 'public' => true ) ) );
			if ( ! $types ) {
				return 0;
			}
			$in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type IN ({$in}) ORDER BY ID LIMIT %d", array_merge( array( $cursor ), $types, array( $limit ) ) ) );
		}
		$ids = array_map( 'intval', (array) $ids );
		if ( ! $ids ) {
			return 0;
		}
		if ( 'post' === $type && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids );
		}
		foreach ( $ids as $id ) {
			self::touch( $type, $id );
		}
		return count( $ids ) < $limit ? 0 : (int) end( $ids );
	}
}
