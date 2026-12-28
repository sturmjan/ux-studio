<?php
/**
 * SEO meta storage for AI-generated titles/descriptions/keywords.
 *
 * The legacy ux1-wordpress-customizer module rendered its own jQuery
 * post-edit metabox for this (includes/SeoManager.php); that admin UI is
 * superseded here by the React Content Creator tab, which calls
 * ContentRestController::generate_seo() and, optionally, save_seo_meta()
 * to persist the result onto a post. This class keeps the storage/plugin
 * detection logic, without re-registering a metabox.
 *
 * Own storage goes through Seo\Meta (row `_uxstudio_seo`, which also keeps
 * the old `_uxstudio_ai_seo_*` keys in step).
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

use UxStudio\Seo\Clean;
use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

final class SeoManager {

	public const META_TITLE       = '_uxstudio_ai_seo_title';
	public const META_DESCRIPTION = '_uxstudio_ai_seo_description';
	public const META_KEYWORDS    = '_uxstudio_ai_seo_keywords';

	/**
	 * Postmeta keys used by each detected SEO plugin to render its own
	 * title/description/focus-keyword - keyed by detect_seo_plugin()'s
	 * return value. Only plugins that store meta as plain postmeta are
	 * listed here; All in One SEO (v4+) keeps its data in a dedicated
	 * `wp_aioseo_posts` table instead and is intentionally not covered.
	 *
	 * @return array{title?:string,description?:string,keywords?:string}
	 */
	private static function plugin_meta_keys( string $plugin ): array {
		switch ( $plugin ) {
			case 'Yoast SEO':
				return array(
					'title'       => '_yoast_wpseo_title',
					'description' => '_yoast_wpseo_metadesc',
					'keywords'    => '_yoast_wpseo_focuskw',
				);
			case 'Rank Math':
				return array(
					'title'       => 'rank_math_title',
					'description' => 'rank_math_description',
					'keywords'    => 'rank_math_focus_keyword',
				);
			case 'SEOPress':
				return array(
					'title'       => '_seopress_titles_title',
					'description' => '_seopress_titles_desc',
				);
			default:
				return array();
		}
	}

	/**
	 * Saves AI-generated SEO meta onto a post.
	 *
	 * Writes into UX1 Studio's own data (always, the SEO module prints it
	 * and it is the fallback when no SEO plugin is active) AND, when a
	 * supported SEO plugin is detected, into that plugin's own meta keys -
	 * otherwise the AI-generated title/description silently never affects
	 * the rendered `<title>`/meta description on sites that already run
	 * Yoast/Rank Math/SEOPress.
	 *
	 * @param array{seo_title?:string,seo_description?:string,seo_keywords?:string} $seo
	 * @param string                                                                $source manual|ai|import|rule.
	 */
	public static function save_meta( int $post_id, array $seo, string $source = 'ai' ): bool {
		if ( $post_id <= 0 || ! get_post( $post_id ) ) {
			return false;
		}

		$title       = isset( $seo['seo_title'] ) ? sanitize_text_field( (string) $seo['seo_title'] ) : null;
		$description = isset( $seo['seo_description'] ) ? sanitize_text_field( (string) $seo['seo_description'] ) : null;
		$keywords    = isset( $seo['seo_keywords'] ) ? sanitize_text_field( (string) $seo['seo_keywords'] ) : null;

		// From the raw input: Meta cleans it without cutting "%xx" out of variables.
		$patch = array();
		foreach ( array( 'seo_title' => 'title', 'seo_description' => 'description', 'seo_keywords' => 'keywords' ) as $from => $to ) {
			if ( isset( $seo[ $from ] ) ) {
				$value        = Clean::template( $seo[ $from ] );
				$patch[ $to ] = '' === $value ? null : ( 'keywords' === $to ? Meta::split_keywords( $value ) : $value );
			}
		}
		if ( $patch ) {
			Meta::update( 'post', $post_id, $patch, $source );
		}

		$plugin_keys = self::plugin_meta_keys( self::detect_seo_plugin() );
		if ( null !== $title && isset( $plugin_keys['title'] ) ) {
			update_post_meta( $post_id, $plugin_keys['title'], $title );
		}
		if ( null !== $description && isset( $plugin_keys['description'] ) ) {
			update_post_meta( $post_id, $plugin_keys['description'], $description );
		}
		if ( null !== $keywords && isset( $plugin_keys['keywords'] ) ) {
			update_post_meta( $post_id, $plugin_keys['keywords'], $keywords );
		}

		return true;
	}

	/**
	 * @return array{seo_title:string,seo_description:string,seo_keywords:string}
	 */
	public static function get_meta( int $post_id ): array {
		$meta = Meta::get( 'post', $post_id );
		return array(
			'seo_title'       => (string) $meta['title'],
			'seo_description' => (string) $meta['description'],
			'seo_keywords'    => implode( ', ', $meta['keywords'] ),
		);
	}

	/**
	 * Whether a post already has an SEO title - either from the detected
	 * plugin's own meta key, or (no plugin active) our own convenience key.
	 * Used to find posts that still need one (bulk SEO fix).
	 */
	public static function has_seo_title( int $post_id ): bool {
		$plugin_keys = self::plugin_meta_keys( self::detect_seo_plugin() );
		if ( isset( $plugin_keys['title'] ) ) {
			return '' !== (string) get_post_meta( $post_id, $plugin_keys['title'], true );
		}
		return '' !== (string) Meta::get( 'post', $post_id )['title'];
	}

	/**
	 * Post IDs of a given type that have no SEO title yet (see
	 * has_seo_title()), oldest-published-first so a bulk run makes steady
	 * progress across repeated batches instead of re-scanning the same posts.
	 *
	 * @return int[]
	 */
	public static function find_missing_seo_post_ids( string $post_type, int $limit ): array {
		$plugin_keys = self::plugin_meta_keys( self::detect_seo_plugin() );
		$key         = $plugin_keys['title'] ?? self::META_TITLE;

		$query = new \WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'publish',
				'posts_per_page' => max( 1, $limit ),
				'orderby'        => 'date',
				'order'          => 'ASC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'     => $key,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		return array_map( 'intval', $query->posts );
	}

	/**
	 * Total count of posts of a given type still missing an SEO title -
	 * for the "X posts left" progress the bulk-run UI shows.
	 */
	public static function count_missing_seo( string $post_type ): int {
		$plugin_keys = self::plugin_meta_keys( self::detect_seo_plugin() );
		$key         = $plugin_keys['title'] ?? self::META_TITLE;

		$query = new \WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'     => array(
					array(
						'key'     => $key,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Detects a known SEO plugin, so the UI can hint that these AI-generated
	 * fields are a convenience copy rather than the plugin's own meta.
	 */
	public static function detect_seo_plugin(): string {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'Yoast SEO';
		}
		if ( class_exists( 'RankMath' ) ) {
			return 'Rank Math';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'All in One SEO';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'SEOPress';
		}
		$others = array(
			'the-seo-framework' => 'The SEO Framework',
			'slim-seo'          => 'Slim SEO',
			'smartcrawl'        => 'SmartCrawl',
			'squirrly'          => 'Squirrly SEO',
		);
		return $others[ \UxStudio\Seo\Coexist::other_plugin() ] ?? '';
	}
}
