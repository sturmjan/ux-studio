<?php
/**
 * Which objects match a filter.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

use UxStudio\Seo\Index;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the SEO index (images: the posts table) with keyset paging. "short" and "long" need the resolved text,
 * so they are tested object by object on the pages that the SQL returns.
 */
final class Finder {

	private const LENGTHS = array(
		'title'       => array( 30, 60 ),
		'description' => array( 70, 160 ),
	);

	/** Validated filter. */
	public static function clean( array $in ): array {
		$pick = static fn ( string $key, array $allowed, string $default = '' ): string => in_array( $in[ $key ] ?? '', $allowed, true ) ? (string) $in[ $key ] : $default;
		return array(
			'object_type'  => $pick( 'object_type', array( 'post', 'term', 'attachment' ), 'post' ),
			'subtypes'     => array_values( array_filter( array_map( 'sanitize_key', (array) ( $in['subtypes'] ?? array() ) ) ) ),
			'missing'      => $pick( 'missing', array( 'title', 'description', 'og_image', 'alt' ) ),
			'duplicate'    => $pick( 'duplicate', array( 'title', 'description' ) ),
			'short'        => $pick( 'short', array( 'title', 'description' ) ),
			'long'         => $pick( 'long', array( 'title', 'description' ) ),
			'score_below'  => max( 0, min( 101, (int) ( $in['score_below'] ?? 0 ) ) ),
			'noindex'      => ! empty( $in['noindex'] ),
			'ids'          => array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) ( $in['ids'] ?? array() ) ) ) ) ), 0, 5000 ),
		);
	}

	/** Number of objects the SQL part of the filter matches (an upper bound with short/long). */
	public static function count( array $filter ): int {
		global $wpdb;
		list( $from, $where, $args ) = self::sql( self::clean( $filter ) );
		$sql = "SELECT COUNT(*) FROM {$from} WHERE {$where}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from literals and placeholders in sql().
		return (int) $wpdb->get_var( $args ? $wpdb->prepare( $sql, $args ) : $sql );
	}

	/**
	 * @return array{ids:int[],cursor:int} Next cursor, 0 when there is nothing left.
	 */
	public static function page( array $filter, int $cursor, int $limit ): array {
		global $wpdb;
		$filter                      = self::clean( $filter );
		list( $from, $where, $args, $column ) = self::sql( $filter );
		$limit = max( 1, min( 500, $limit ) );
		$sql   = "SELECT {$column} FROM {$from} WHERE {$where} AND {$column} > %d ORDER BY {$column} LIMIT %d";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$ids   = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, array_merge( $args, array( $cursor, $limit ) ) ) ) );
		$next  = count( $ids ) < $limit ? 0 : (int) end( $ids );
		if ( $filter['short'] || $filter['long'] ) {
			$ids = array_values( array_filter( $ids, static fn ( int $id ): bool => self::length_matches( $filter, $id ) ) );
		}
		return array(
			'ids'    => $ids,
			'cursor' => $next,
		);
	}

	private static function length_matches( array $filter, int $id ): bool {
		if ( 'attachment' === $filter['object_type'] ) {
			return true;
		}
		$values = Source::resolved( $filter['object_type'], $id );
		$short  = $filter['short'];
		$long   = $filter['long'];
		return ( '' === $short || mb_strlen( $values[ $short ] ) < self::LENGTHS[ $short ][0] )
			&& ( '' === $long || mb_strlen( $values[ $long ] ) > self::LENGTHS[ $long ][1] );
	}

	/** @return array{0:string,1:string,2:array,3:string} FROM, WHERE, arguments, id column. */
	private static function sql( array $f ): array {
		global $wpdb;
		$where = array();
		$args  = array();
		$in    = static function ( string $column, array $values, string $holder ) use ( &$where, &$args ): void {
			$where[] = $column . ' IN (' . implode( ',', array_fill( 0, count( $values ), $holder ) ) . ')';
			$args    = array_merge( $args, $values );
		};

		if ( 'attachment' === $f['object_type'] ) {
			$where[] = "p.post_type = 'attachment' AND p.post_mime_type LIKE %s";
			$args[]  = 'image/%';
			if ( 'alt' === $f['missing'] ) {
				$where[] = "NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt' AND m.meta_value <> '')";
			}
			if ( $f['ids'] ) {
				$in( 'p.ID', $f['ids'], '%d' );
			}
			return array( "{$wpdb->posts} p", implode( ' AND ', $where ), $args, 'p.ID' );
		}

		Index::ensure();
		$table   = $wpdb->prefix . 'uxstudio_seo_index';
		$where[] = 'i.object_type = %s';
		$args[]  = $f['object_type'];
		if ( $f['subtypes'] ) {
			$in( 'i.subtype', $f['subtypes'], '%s' );
		}
		if ( $f['ids'] ) {
			$in( 'i.object_id', $f['ids'], '%d' );
		}
		if ( $f['missing'] && 'alt' !== $f['missing'] ) {
			$where[] = 'i.has_' . $f['missing'] . ' = 0';
		}
		if ( $f['duplicate'] ) {
			$hash    = $f['duplicate'] . '_hash';
			$where[] = "i.{$hash} IN (SELECT {$hash} FROM {$table} WHERE {$hash} <> '' GROUP BY {$hash} HAVING COUNT(*) > 1)";
		}
		if ( $f['score_below'] ) {
			$where[] = 'i.score < %d';
			$args[]  = $f['score_below'];
		}
		if ( $f['noindex'] ) {
			$where[] = 'i.noindex = 1';
		}
		return array( "{$table} i", implode( ' AND ', $where ), $args, 'i.object_id' );
	}
}
