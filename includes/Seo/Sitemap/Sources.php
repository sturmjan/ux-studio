<?php
/**
 * What goes into the sitemaps: definitions and keyset queries.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Sitemap;

use UxStudio\Seo\Config;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Parts;
use UxStudio\Seo\TermContent;

defined( 'ABSPATH' ) || exit;

/**
 * One source per post type, taxonomy and for authors, plus custom ones of other parts (filter
 * uxstudio_seo_sitemaps). Chunks are ranges of IDs: from (exclusive) to (inclusive, 0 = open end), so a change of
 * one object touches only the chunk its ID falls into.
 */
final class Sources {

	/** Hard limit of the protocol. */
	public const PROTOCOL_LIMIT = 50000;

	public static function per_page(): int {
		return max( 1, min( self::PROTOCOL_LIMIT, (int) Config::get( 'sitemap.per_page', 1000 ) ) );
	}

	/**
	 * @return array<string, array<string, mixed>> name => { kind: post|term|author|custom, subtype, label, ... }
	 */
	public static function all(): array {
		$out      = array();
		$excluded = (array) Config::get( 'sitemap.excluded_types', array() );
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name || in_array( $type->name, $excluded, true ) ) {
				continue;
			}
			$source = array(
				'kind'    => 'post',
				'subtype' => $type->name,
				'label'   => (string) $type->labels->name,
			);
			if ( self::type_hidden( 'pt', $type->name ) ) {
				$source['forced_only'] = true;
				if ( ! self::has_forced( $source ) ) {
					continue;
				}
			}
			$out[ $type->name ] = $source;
		}
		$excluded = (array) Config::get( 'sitemap.excluded_taxonomies', array() );
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			if ( 'post_format' === $taxonomy->name || isset( $out[ $taxonomy->name ] ) || in_array( $taxonomy->name, $excluded, true ) ) {
				continue;
			}
			$source = array(
				'kind'    => 'term',
				'subtype' => $taxonomy->name,
				'label'   => (string) $taxonomy->labels->name,
			);
			if ( self::type_hidden( 'tax', $taxonomy->name ) ) {
				$source['forced_only'] = true;
				if ( ! self::has_forced( $source ) ) {
					continue;
				}
			}
			$out[ $taxonomy->name ] = $source;
		}
		if ( self::authors_on() ) {
			$out['author'] = array(
				'kind'    => 'author',
				'subtype' => '',
				'label'   => __( 'Authors', 'ux-studio' ),
			);
		}

		/**
		 * Other parts add their sitemaps: name => { count: callable(): int, entries: callable( int $page, int
		 * $per_page ): array, per_page?: int, lastmod?: callable( int $page ): string, namespaces?: array,
		 * document?: callable( int $page ): string (whole XML instead of entries), ids?: callable( int $after, int
		 * $limit ): int[] (keyset paging: `entries` then gets the ID to start after instead of the page number) }.
		 *
		 * @param array $sitemaps name => definition.
		 */
		$custom = (array) apply_filters( 'uxstudio_seo_sitemaps', array() );
		foreach ( $custom as $name => $definition ) {
			$name = sanitize_key( (string) $name );
			if ( '' !== $name && 'index' !== $name && ! isset( $out[ $name ] ) && is_array( $definition ) && isset( $definition['count'] ) ) {
				$out[ $name ] = array( 'kind' => 'custom', 'subtype' => '' ) + $definition;
			}
		}
		return $out;
	}

	private static function authors_on(): bool {
		if ( ! Config::get( 'sitemap.authors', true ) || ( Parts::enabled( 'urls' ) && Config::runtime( 'urls.disable_author', false ) ) ) {
			return false;
		}
		return false !== ( Config::template( 'author', '', false )['robots']['index'] ?? null );
	}

	/** Does the template of a whole type say noindex? */
	public static function type_hidden( string $kind, string $name ): bool {
		$own = Config::template( $kind, $name, false )['robots']['index'] ?? null;
		return false === ( $own ?? Config::get( 'titles.robots_default', array() )['index'] ?? null );
	}

	/** Is at least one item of a hidden type set to be indexed? */
	private static function has_forced( array $source ): bool {
		global $wpdb;
		$query = self::query( $source );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built by query() from literals.
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT {$query['id']} FROM {$query['sql']} LIMIT %d", array_merge( $query['args'], array( 1 ) ) ) );
	}

	/**
	 * Items of a type whose template says noindex are listed only when set to "index" one by one. The object's own
	 * data decides: the index may still hold the flags of the previous template.
	 */
	private static function forced( string $table, string $key, string $column, array &$args ): string {
		global $wpdb;
		$args[] = Meta::KEY;
		$args[] = '%' . $wpdb->esc_like( 's:5:"index";b:1;' ) . '%';
		return "EXISTS (SELECT 1 FROM {$table} f WHERE f.{$key} = {$column} AND f.meta_key = %s AND f.meta_value LIKE %s)";
	}

	/**
	 * Ids written by the user as "3, 7, 12".
	 *
	 * @return int[]
	 */
	public static function ids( string $text ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', (array) preg_split( '/[^0-9]+/', $text ) ) ) ) );
	}

	/**
	 * FROM and WHERE of a source, with the arguments of its placeholders. The ID column is aliased t.
	 *
	 * @param array  $source Definition.
	 * @param string $robots Template noindex decides how rows missing in the index are treated.
	 * @return array{sql:string,args:array<int, mixed>,id:string,modified:string}
	 */
	public static function query( array $source ): array {
		global $wpdb;
		$index = $wpdb->prefix . 'uxstudio_seo_index';
		$args  = array();

		if ( 'post' === $source['kind'] ) {
			$sql    = "{$wpdb->posts} p LEFT JOIN {$index} i ON i.object_type = 'post' AND i.object_id = p.ID"
				. " WHERE p.post_type = %s AND p.post_status = 'publish' AND p.post_password = ''"
				. ( empty( $source['forced_only'] ) ? ' AND COALESCE(i.noindex, 0) = 0' : '' ) . ' AND COALESCE(i.canonical_other, 0) = 0';
			$args[] = $source['subtype'];
			if ( ! empty( $source['forced_only'] ) ) {
				$sql .= ' AND ' . self::forced( $wpdb->postmeta, 'post_id', 'p.ID', $args );
			}
			$sql   .= self::not_in( 'p.ID', self::ids( (string) Config::get( 'sitemap.exclude_posts', '' ) ), $args );
			return array( 'sql' => $sql, 'args' => $args, 'id' => 'p.ID', 'modified' => 'p.post_modified_gmt' );
		}

		if ( 'term' === $source['kind'] ) {
			$sql    = "{$wpdb->term_taxonomy} tt LEFT JOIN {$index} i ON i.object_type = 'term' AND i.object_id = tt.term_id"
				. ' WHERE tt.taxonomy = %s' . ( empty( $source['forced_only'] ) ? ' AND COALESCE(i.noindex, 0) = 0' : '' ) . ' AND COALESCE(i.canonical_other, 0) = 0';
			$args[] = $source['subtype'];
			if ( ! empty( $source['forced_only'] ) ) {
				$sql .= ' AND ' . self::forced( $wpdb->termmeta, 'term_id', 'tt.term_id', $args );
			}
			// The index does not know which terms are empty; that is decided here, the same way as in the head.
			$listed = (bool) Config::get( 'sitemap.empty_terms', false );
			if ( ! $listed ) {
				$sql .= ' AND (' . TermContent::condition( $source['subtype'], $args ) . ')';
			} elseif ( Config::get( 'titles.noindex_empty_terms', true ) ) {
				$has  = TermContent::condition( $source['subtype'], $args );
				$sql .= ' AND (' . $has . ' OR ' . self::forced( $wpdb->termmeta, 'term_id', 'tt.term_id', $args ) . ')';
			}
			$sql .= self::not_in( 'tt.term_id', self::ids( (string) Config::get( 'sitemap.exclude_terms', '' ) ), $args );
			return array( 'sql' => $sql, 'args' => $args, 'id' => 'tt.term_id', 'modified' => 'i.modified_gmt' );
		}

		$sql = "{$wpdb->users} u LEFT JOIN {$index} i ON i.object_type = 'user' AND i.object_id = u.ID"
			. ' WHERE COALESCE(i.noindex, 0) = 0 AND COALESCE(i.canonical_other, 0) = 0'
			. " AND EXISTS (SELECT 1 FROM {$wpdb->posts} p WHERE p.post_author = u.ID AND p.post_type = 'post' AND p.post_status = 'publish')";
		foreach ( (array) Config::get( 'sitemap.exclude_roles', array() ) as $role ) {
			$sql   .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->usermeta} m WHERE m.user_id = u.ID AND m.meta_key = %s AND m.meta_value LIKE %s)";
			$args[] = $wpdb->prefix . 'capabilities';
			$args[] = '%' . $wpdb->esc_like( '"' . sanitize_key( (string) $role ) . '"' ) . '%';
		}
		$modified = "(SELECT MAX(a.post_modified_gmt) FROM {$wpdb->posts} a WHERE a.post_author = u.ID AND a.post_type = 'post' AND a.post_status = 'publish')";
		return array( 'sql' => $sql, 'args' => $args, 'id' => 'u.ID', 'modified' => $modified );
	}

	private static function not_in( string $column, array $ids, array &$args ): string {
		if ( ! $ids ) {
			return '';
		}
		$args = array_merge( $args, $ids );
		return " AND {$column} NOT IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
	}

	/**
	 * Count, last ID and newest change of the next $limit items after $from (up to $to when given).
	 *
	 * @return array{count:int,last:int,lastmod:string}
	 */
	public static function stats( array $source, int $from, int $to, int $limit ): array {
		global $wpdb;
		$q    = self::query( $source );
		$sql  = "SELECT COUNT(*) AS c, MAX(x.id) AS last, MAX(x.m) AS lm FROM (SELECT {$q['id']} AS id, {$q['modified']} AS m FROM {$q['sql']} AND {$q['id']} > %d";
		$args = array_merge( $q['args'], array( $from ) );
		if ( $to > 0 ) {
			$sql   .= " AND {$q['id']} <= %d";
			$args[] = $to;
		}
		$sql   .= " ORDER BY {$q['id']} LIMIT %d) x";
		$args[] = $limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from literals above.
		$row = (array) $wpdb->get_row( $wpdb->prepare( $sql, $args ), ARRAY_A );
		return array(
			'count'   => (int) ( $row['c'] ?? 0 ),
			'last'    => (int) ( $row['last'] ?? 0 ),
			'lastmod' => (string) ( $row['lm'] ?? '' ),
		);
	}

	/**
	 * IDs (and newest change) of a chunk.
	 *
	 * @return array<int, array{id:int,lastmod:string}>
	 */
	public static function rows( array $source, int $from, int $to ): array {
		global $wpdb;
		$q    = self::query( $source );
		$sql  = "SELECT {$q['id']} AS id, {$q['modified']} AS m FROM {$q['sql']} AND {$q['id']} > %d";
		$args = array_merge( $q['args'], array( $from ) );
		if ( $to > 0 ) {
			$sql   .= " AND {$q['id']} <= %d";
			$args[] = $to;
		}
		$sql   .= " ORDER BY {$q['id']} LIMIT %d";
		$args[] = self::PROTOCOL_LIMIT;
		$out    = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from literals above.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) as $row ) {
			$out[] = array(
				'id'      => (int) $row['id'],
				'lastmod' => (string) ( $row['m'] ?? '' ),
			);
		}
		return $out;
	}
}
