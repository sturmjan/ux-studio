<?php
/**
 * Google News: news sitemap and the NewsArticle type.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\News;

use UxStudio\Seo\Config;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Part;
use UxStudio\Seo\Sitemap\Sources;
use UxStudio\Seo\Sitemap\Store;
use UxStudio\Seo\Sitemap\Xml;

defined( 'ABSPATH' ) || exit;

/**
 * The sitemap holds what was published in the last 48 hours, 1000 entries at most. Its file is dropped every hour
 * so that old articles leave it, and rebuilt by the next request for it.
 */
final class NewsPart implements Part {

	public const CRON      = 'uxstudio_seo_news_refresh';
	public const NAMESPACE = 'http://www.google.com/schemas/sitemap-news/0.9';
	private const WINDOW   = 172800;
	private const LIMIT    = 1000;

	public static function boot(): void {
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'settings_schema' ), 10, 2 );
		add_filter( 'uxstudio_seo_runtime', array( self::class, 'runtime' ), 10, 2 );
		add_filter( 'uxstudio_seo_sitemaps', array( self::class, 'sitemaps' ) );
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'on_settings' ), 30 );
		if ( ! Config::enabled() ) {
			return;
		}
		add_action( 'transition_post_status', array( self::class, 'on_status' ), 30, 3 );
		add_action( 'uxstudio_seo_meta_updated', array( self::class, 'invalidate' ), 40, 0 );
		add_action( self::CRON, array( self::class, 'expire' ) );
		if ( is_admin() && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 3600, 'hourly', self::CRON );
		}
	}

	/** @return string[] */
	private static function post_types(): array {
		return array_values( array_filter( array_map( 'sanitize_key', (array) Config::get( 'news.post_types', array( 'post' ) ) ) ) );
	}

	/**
	 * @param array  $fields  Schema fields.
	 * @param string $section Section id.
	 * @return array
	 */
	public static function settings_schema( $fields, $section ): array {
		if ( 'news' !== $section ) {
			return (array) $fields;
		}
		$field = static fn ( string $key, string $type, string $label, $default ): array => compact( 'key', 'type', 'label', 'default' );
		return array(
			$field( 'publication_name', 'text', __( 'Publication name in Google News', 'ux-studio' ), '' ),
			$field( 'post_types', 'list', __( 'Content types with news', 'ux-studio' ), array( 'post' ) ),
			$field( 'excluded_terms', 'text', __( 'Categories and tags without news', 'ux-studio' ), '' ),
			$field( 'article_type', 'toggle', __( 'Mark these content types as news articles', 'ux-studio' ), true ),
		);
	}

	/**
	 * NewsArticle becomes the default structured data type of the chosen content types.
	 *
	 * @param array $runtime Runtime.
	 * @param array $stored  Saved settings.
	 * @return array
	 */
	public static function runtime( $runtime, $stored ): array {
		$runtime = (array) $runtime;
		$news    = (array) ( $stored['news'] ?? array() );
		if ( empty( $stored['parts']['news'] ) || false === ( $news['article_type'] ?? true ) ) {
			return $runtime;
		}
		foreach ( (array) ( $news['post_types'] ?? array( 'post' ) ) as $type ) {
			$type = sanitize_key( (string) $type );
			if ( '' !== $type && '' === (string) ( $runtime['titles']['pt'][ $type ]['schema'] ?? '' ) ) {
				$runtime['titles']['pt'][ $type ]['schema'] = 'NewsArticle';
			}
		}
		return $runtime;
	}

	/** Two letter language of the publication, Chinese keeps its variant. */
	public static function language( string $locale ): string {
		$locale = strtolower( str_replace( '_', '-', $locale ) );
		if ( str_starts_with( $locale, 'zh' ) ) {
			return str_contains( $locale, 'tw' ) || str_contains( $locale, 'hk' ) ? 'zh-tw' : 'zh-cn';
		}
		return (string) strtok( $locale, '-' );
	}

	/**
	 * Published news of the last 48 hours, newest first.
	 *
	 * @return array<int, object> ID, post_title, post_date_gmt.
	 */
	public static function posts(): array {
		static $cache = array();
		global $wpdb;
		$types = self::post_types();
		if ( ! $types ) {
			return array();
		}
		$args  = $types;
		$sql   = "SELECT p.ID, p.post_title, p.post_date_gmt FROM {$wpdb->posts} p LEFT JOIN {$wpdb->prefix}uxstudio_seo_index i ON i.object_type = 'post' AND i.object_id = p.ID"
			. ' WHERE p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ") AND p.post_status = 'publish' AND p.post_password = '' AND COALESCE(i.noindex, 0) = 0 AND COALESCE(i.canonical_other, 0) = 0 AND p.post_date_gmt >= %s";
		$args[] = gmdate( 'Y-m-d H:i:s', time() - self::WINDOW );
		$terms = Sources::ids( (string) Config::get( 'news.excluded_terms', '' ) );
		if ( $terms ) {
			$sql .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->term_relationships} r INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id = p.ID AND tt.term_id IN (" . implode( ',', array_fill( 0, count( $terms ), '%d' ) ) . '))';
			$args = array_merge( $args, $terms );
		}
		$sql   .= ' ORDER BY p.post_date_gmt DESC LIMIT %d';
		$args[] = self::LIMIT;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from literals above.
		$query = (string) $wpdb->prepare( $sql, $args );
		return $cache[ $query ] ??= array_values( (array) $wpdb->get_results( $query ) );
	}

	/** @return array<int, array{loc:string,extra:string}> */
	public static function entries(): array {
		$name = trim( (string) Config::get( 'news.publication_name', '' ) );
		if ( '' === $name ) {
			$name = trim( html_entity_decode( wp_strip_all_tags( get_bloginfo( 'name' ) ), ENT_QUOTES, 'UTF-8' ) );
		}
		$language = self::language( (string) get_locale() );
		$out      = array();
		foreach ( self::posts() as $post ) {
			$id = (int) $post->ID;
			if ( ! empty( Meta::get( 'post', $id )['news']['exclude'] ) ) {
				continue;
			}
			$out[] = array(
				'loc'   => (string) get_permalink( $id ),
				'extra' => '<news:news><news:publication><news:name>' . Xml::escape( $name ) . '</news:name><news:language>' . Xml::escape( $language ) . '</news:language></news:publication>'
					. '<news:publication_date>' . Xml::date( (string) $post->post_date_gmt ) . '</news:publication_date>'
					. '<news:title>' . Xml::escape( html_entity_decode( wp_strip_all_tags( (string) $post->post_title ), ENT_QUOTES, 'UTF-8' ) ) . '</news:title></news:news>',
			);
		}
		return $out;
	}

	/** Name of the sitemap; a post type called "news" keeps its own. */
	public static function sitemap_name(): string {
		return function_exists( 'post_type_exists' ) && post_type_exists( 'news' ) ? 'google-news' : 'news';
	}

	/** @param array $sitemaps Sitemaps of other parts. */
	public static function sitemaps( $sitemaps ): array {
		$sitemaps = (array) $sitemaps;
		$sitemaps[ self::sitemap_name() ] = array(
			// Always one file, empty when there is nothing fresh.
			'count'      => static fn (): int => 1,
			'per_page'   => self::LIMIT,
			'entries'    => static fn (): array => self::entries(),
			'namespaces' => array( 'news' => self::NAMESPACE ),
		);
		return $sitemaps;
	}

	public static function on_status( $new, $old, $post ): void {
		if ( ( 'publish' === $new || 'publish' === $old ) && in_array( $post->post_type, self::post_types(), true ) ) {
			self::invalidate();
		}
	}

	public static function invalidate(): void {
		do_action( 'uxstudio_seo_sitemap_invalidate', self::sitemap_name(), 0 );
	}

	/** Drop the file so that articles older than 48 hours leave it. */
	public static function expire(): void {
		Store::delete( Store::file( self::sitemap_name(), 1 ) );
	}

	public static function on_settings( string $section ): void {
		if ( 'news' === $section ) {
			self::expire();
		}
	}
}
