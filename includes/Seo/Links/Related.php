<?php
/**
 * Related content: internal link suggestions for the editor and the [uxstudio_related] list.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

defined( 'ABSPATH' ) || exit;

/**
 * Candidates share a category or tag, or words of the title or the keyword. Both lookups are bounded. The result of a
 * post is cached in its meta and refreshed by the queue, never on an anonymous request.
 */
final class Related {

	public const META = '_uxstudio_seo_related';

	private const CANDIDATES = 50;
	private const CACHED     = 8;

	/** Significant words. */
	public static function words( string $text, int $max = 5 ): array {
		$words = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $text ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		return array_slice( array_values( array_unique( array_filter( $words, static fn ( string $w ): bool => mb_strlen( $w ) > 3 ) ) ), 0, $max );
	}

	/**
	 * @param array<int,int>    $shared Candidate id => number of shared terms.
	 * @param array<int,string> $titles Candidate id => title.
	 * @param string[]          $words  Words of the post.
	 * @return array<int,float> id => score, best first.
	 */
	public static function score( array $shared, array $titles, array $words ): array {
		$scores = array();
		foreach ( $titles as $id => $title ) {
			$hits  = count( array_intersect( $words, self::words( (string) $title, 20 ) ) );
			$score = 2.0 * $hits + (float) ( $shared[ $id ] ?? 0 );
			if ( $score > 0 ) {
				$scores[ (int) $id ] = $score;
			}
		}
		arsort( $scores );
		return $scores;
	}

	/**
	 * @param int    $post_id Post.
	 * @param string $keyword Extra words to look for.
	 * @param int[]  $exclude Ids to leave out.
	 * @return int[] Best matches.
	 */
	public static function find( int $post_id, string $keyword = '', array $exclude = array(), int $limit = self::CACHED ): array {
		global $wpdb;
		$post = get_post( $post_id );
		if ( ! $post ) {
			return array();
		}
		$types = LinkIndex::post_types();
		if ( ! $types ) {
			return array();
		}
		$words  = self::words( $keyword . ' ' . $post->post_title, 6 );
		$in     = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$public = "p.post_status = 'publish' AND p.post_password = '' AND p.ID <> %d AND p.post_type IN ({$in})";
		$params = array_merge( array( $post_id ), $types );
		$shared = array();
		$terms  = array();
		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( $taxonomy->public ) {
				foreach ( (array) get_the_terms( $post, $taxonomy->name ) as $term ) {
					if ( is_object( $term ) ) {
						$terms[] = (int) $term->term_taxonomy_id;
					}
				}
			}
		}
		// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		if ( $terms ) {
			$term_in = implode( ',', array_slice( $terms, 0, 20 ) );
			$rows    = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, COUNT(*) AS shared FROM {$wpdb->term_relationships} r INNER JOIN {$wpdb->posts} p ON p.ID = r.object_id WHERE r.term_taxonomy_id IN ({$term_in}) AND {$public} GROUP BY p.ID ORDER BY shared DESC, p.ID DESC LIMIT %d", array_merge( $params, array( self::CANDIDATES ) ) ), ARRAY_A );
		} else {
			$rows = array();
		}
		if ( $words ) {
			$like   = implode( ' OR ', array_fill( 0, count( $words ), 'p.post_title LIKE %s' ) );
			$values = array_map( static fn ( string $w ): string => '%' . $wpdb->esc_like( $w ) . '%', $words );
			$rows   = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_title, 0 AS shared FROM {$wpdb->posts} p WHERE {$public} AND ({$like}) ORDER BY p.ID DESC LIMIT %d", array_merge( $params, $values, array( self::CANDIDATES ) ) ), ARRAY_A ) );
		}
		// phpcs:enable
		$titles = array();
		foreach ( $rows as $row ) {
			$id            = (int) $row['ID'];
			$titles[ $id ] = (string) $row['post_title'];
			$shared[ $id ] = max( (int) $row['shared'], $shared[ $id ] ?? 0 );
		}
		$ids = array_keys( self::score( $shared, array_diff_key( $titles, array_flip( $exclude ) ), $words ) );
		return array_slice( $ids, 0, $limit );
	}

	/** Suggestions for the editor: related posts not linked yet. */
	public static function suggest( int $post_id, string $keyword = '' ): array {
		global $wpdb;
		Schema::ensure();
		$table  = Schema::table( 'links' );
		$linked = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT target_id FROM {$table} WHERE source_id = %d AND target_id > 0", $post_id ) ) );
		$out    = array();
		foreach ( self::find( $post_id, $keyword, $linked, 10 ) as $id ) {
			$out[] = array(
				'id'    => $id,
				'title' => html_entity_decode( (string) get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
				'url'   => (string) get_permalink( $id ),
			);
		}
		return $out;
	}

	/** Recompute the cached list of one post (queue). */
	public static function refresh( int $post_id ): void {
		$post = get_post( $post_id );
		$ids  = $post && 'publish' === $post->post_status && in_array( $post->post_type, LinkIndex::post_types(), true ) ? self::find( $post_id ) : array();
		if ( $ids ) {
			update_post_meta( $post_id, self::META, $ids );
		} else {
			delete_post_meta( $post_id, self::META );
		}
	}

	/** [uxstudio_related count="5" title=""] */
	public static function shortcode( $atts = array() ): string {
		$atts = shortcode_atts( array( 'count' => 5, 'title' => __( 'Related articles', 'ux-studio' ) ), (array) $atts, 'uxstudio_related' );
		$post = get_post();
		if ( ! $post ) {
			return '';
		}
		$ids = array_values( array_filter( array_map( 'intval', (array) get_post_meta( $post->ID, self::META, true ) ) ) );
		if ( ! $ids ) {
			return '';
		}
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, false );
		}
		$items = '';
		$count = max( 1, min( self::CACHED, (int) $atts['count'] ) );
		foreach ( $ids as $id ) {
			$other = get_post( $id );
			// Checked on every view: a post made private or protected since must not show.
			if ( ! $other || 'publish' !== $other->post_status || '' !== (string) $other->post_password ) {
				continue;
			}
			$items .= '<li><a href="' . esc_url( (string) get_permalink( $other ) ) . '">' . esc_html( html_entity_decode( (string) get_the_title( $other ), ENT_QUOTES, 'UTF-8' ) ) . '</a></li>';
			if ( --$count < 1 ) {
				break;
			}
		}
		if ( '' === $items ) {
			return '';
		}
		$title = '' !== (string) $atts['title'] ? '<h2>' . esc_html( (string) $atts['title'] ) . '</h2>' : '';
		return '<div class="uxstudio-related">' . $title . '<ul>' . $items . '</ul></div>';
	}
}
