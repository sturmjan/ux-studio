<?php
/**
 * XML sitemaps: requests, invalidation, background generation.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Sitemap;

use UxStudio\Core\Migration\PreviewBoot;
use UxStudio\Modules\AiMarkdown\IndexCache;
use UxStudio\Seo\Bootstrap;
use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Part;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Rest\SitemapController;
use UxStudio\Seo\Urls\Robots;

defined( 'ABSPATH' ) || exit;

/**
 * Addresses: sitemap_index.xml and {name}-sitemap{n}.xml (the same as Rank Math and Yoast), main-sitemap.xsl.
 * /sitemap.xml and the core wp-sitemap*.xml redirect to the index. A request only streams a file.
 */
final class SitemapPart implements Part {

	public const JOB_CHUNK   = 'sitemap_chunk';
	public const JOB_REBUILD = 'sitemap_rebuild';

	/** Seconds between a change and the rebuild of its chunk. */
	private const DELAY = 30;

	public static function boot(): void {
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'schema' ), 10, 2 );
		add_filter( 'wp_sitemaps_enabled', array( self::class, 'core_sitemaps' ) );
		add_action( 'parse_request', array( self::class, 'serve' ), 1 );

		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'on_settings' ), 20 );
		if ( Config::enabled() ) {
			add_action( 'wp_after_insert_post', array( self::class, 'on_post' ), 30, 4 );
			add_action( 'deleted_post', array( self::class, 'on_post_deleted' ), 30, 2 );
			add_action( 'set_object_terms', array( self::class, 'on_object_terms' ), 30, 6 );
			add_action( 'created_term', array( self::class, 'on_term' ), 30, 3 );
			add_action( 'edited_term', array( self::class, 'on_term' ), 30, 3 );
			add_action( 'delete_term', array( self::class, 'on_term' ), 30, 3 );
			add_action( 'profile_update', array( self::class, 'on_user' ), 30 );
			add_action( 'uxstudio_seo_meta_updated', array( self::class, 'on_meta' ), 30, 2 );
			add_action( 'uxstudio_seo_sitemap_invalidate', array( self::class, 'invalidate' ), 10, 2 );
			add_action( 'uxstudio_seo_index_rebuilt', array( self::class, 'flush' ) );
			add_action( 'update_option_permalink_structure', array( self::class, 'flush' ) );
			add_action( 'update_option_home', array( self::class, 'flush' ) );
		}

		Queue::handler( self::JOB_CHUNK, array( self::class, 'job_chunk' ), 20 );
		Queue::handler( self::JOB_REBUILD, array( self::class, 'job_rebuild' ), 20 );

		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		Html::boot();
		Robots::boot();
	}

	public static function rest(): void {
		( new SitemapController() )->register_routes();
	}

	public static function schema( array $fields, string $section ): array {
		if ( 'sitemap' !== $section ) {
			return $fields;
		}
		$field = static fn ( string $key, string $type, string $label, $default ): array => compact( 'key', 'type', 'label', 'default' );
		return array(
			$field( 'per_page', 'number', __( 'Addresses in one sitemap file', 'ux-studio' ), 1000 ),
			$field( 'excluded_types', 'list', __( 'Content types left out', 'ux-studio' ), array() ),
			$field( 'excluded_taxonomies', 'list', __( 'Taxonomies left out', 'ux-studio' ), array() ),
			$field( 'authors', 'toggle', __( 'Author archives', 'ux-studio' ), true ),
			$field( 'images', 'toggle', __( 'Images', 'ux-studio' ), true ),
			$field( 'empty_terms', 'toggle', __( 'Categories and tags without content', 'ux-studio' ), false ),
			$field( 'exclude_posts', 'text', __( 'IDs of posts and pages left out', 'ux-studio' ), '' ),
			$field( 'exclude_terms', 'text', __( 'IDs of categories and tags left out', 'ux-studio' ), '' ),
			$field( 'exclude_roles', 'list', __( 'User roles without an author sitemap', 'ux-studio' ), array() ),
		);
	}

	/** @param bool $enabled Value of core. */
	public static function core_sitemaps( $enabled ): bool {
		return Coexist::output_allowed() ? false : (bool) $enabled;
	}

	/**
	 * What a path below the home address asks for.
	 *
	 * @return array{type:string,name?:string,number?:int}|null type: index|chunk|xsl|redirect
	 */
	public static function route( string $path ): ?array {
		if ( 'sitemap_index.xml' === $path ) {
			return array( 'type' => 'index' );
		}
		if ( 'main-sitemap.xsl' === $path ) {
			return array( 'type' => 'xsl' );
		}
		if ( 'sitemap.xml' === $path || preg_match( '/^wp-sitemap(-[a-z0-9_\-]+)?\.xml$/', $path ) ) {
			return array( 'type' => 'redirect' );
		}
		if ( preg_match( '/^([a-z0-9_\-]+?)-sitemap([1-9][0-9]{0,4})?\.xml$/', $path, $m ) ) {
			return array(
				'type'   => 'chunk',
				'name'   => $m[1],
				'number' => (int) ( $m[2] ?? 0 ) ?: 1,
			);
		}
		return null;
	}

	/** Requested path below the home address. */
	private static function path(): string {
		if ( isset( $_GET['uxs_sitemap'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public document, for sites without rewrites.
			return (string) preg_replace( '/[^a-z0-9_\-.]/', '', (string) wp_unslash( $_GET['uxs_sitemap'] ) ); // phpcs:ignore
		}
		$path = rawurldecode( (string) parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ) ); // phpcs:ignore
		$home = rtrim( (string) parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $home && str_starts_with( $path, $home . '/' ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		return ltrim( str_replace( '/index.php/', '/', $path ), '/' );
	}

	public static function serve(): void {
		$route = self::route( self::path() );
		if ( null === $route || ! Coexist::output_allowed() ) {
			return;
		}
		// A safe preview has no sitemap: the index it is built from is filled only after the switch, and the
		// files would stay on the disk.
		if ( class_exists( PreviewBoot::class, false ) && PreviewBoot::is_active() ) {
			return;
		}
		if ( 'redirect' === $route['type'] ) {
			wp_safe_redirect( home_url( '/sitemap_index.xml' ), 301 );
			exit;
		}
		if ( 'xsl' === $route['type'] ) {
			$body = Xml::xsl( __( 'XML sitemap', 'ux-studio' ), __( 'Address', 'ux-studio' ), __( 'Last change', 'ux-studio' ) );
			self::send( array( 'body' => $body, 'etag' => '"' . md5( $body ) . '"', 'modified' => (int) filemtime( __FILE__ ) ), 'text/xsl; charset=UTF-8' );
		}
		$entry = self::entry( $route );
		if ( null !== $entry ) {
			self::send( $entry, 'application/xml; charset=UTF-8' );
		}
		// No such sitemap: WordPress answers with its 404.
	}

	/**
	 * The file of a route, built when missing.
	 *
	 * @return array{body:string,etag:string,modified:int}|null
	 */
	public static function entry( array $route ): ?array {
		if ( 'index' === $route['type'] ) {
			$file = Store::file( 'index' );
			if ( ! is_file( $file ) && ! Generator::build_index() ) {
				return null;
			}
		} else {
			$file = Store::file( $route['name'], $route['number'] );
			// A file of a source that was switched off meanwhile is removed by the settings change.
			if ( ! is_file( $file ) && ! Generator::build( $route['name'], $route['number'] ) ) {
				return null;
			}
		}
		clearstatcache( true, $file );
		$body = (string) file_get_contents( $file ); // phpcs:ignore
		return array(
			'body'     => $body,
			'etag'     => '"' . md5( $body ) . '"',
			'modified' => (int) filemtime( $file ),
		);
	}

	/** Neither Content-Length nor Content-Encoding: compression is left to the server. */
	private static function send( array $entry, string $content_type ): void {
		while ( ob_get_level() > 0 && @ob_end_clean() ) { // phpcs:ignore
			continue;
		}
		IndexCache::send( $entry, $content_type );
		exit;
	}

	/**
	 * Queue the rebuild of the chunk that holds an object (nothing to do before the sitemap was first built).
	 *
	 * @param string $name Sitemap name.
	 * @param int    $id   Object id (custom sources: chunk number, 0 = all).
	 */
	public static function invalidate( string $name, int $id = 0 ): void {
		$manifest = Store::manifest();
		if ( ! isset( $manifest[ $name ] ) ) {
			return;
		}
		$number = 1;
		foreach ( $manifest[ $name ] as $i => $chunk ) {
			if ( $id > $chunk['from'] && ( 0 === $chunk['to'] || $id <= $chunk['to'] ) ) {
				$number = $i + 1;
				break;
			}
		}
		Queue::push( self::JOB_CHUNK, $name . ':' . $number, array( 'name' => $name, 'number' => $number ), self::DELAY );
	}

	public static function job_chunk( array $payload ): void {
		Generator::refresh( (string) ( $payload['name'] ?? '' ), (int) ( $payload['number'] ?? 1 ) );
	}

	/** Build every missing file, one per queue run. */
	public static function job_rebuild( array $payload ): void {
		foreach ( Sources::all() as $name => $source ) {
			foreach ( array_keys( Generator::chunks( $name, $source ) ) as $i ) {
				if ( ! is_file( Store::file( $name, $i + 1 ) ) ) {
					Generator::build( $name, $i + 1 );
					Queue::push( self::JOB_REBUILD, 'all' );
					return;
				}
			}
		}
		Generator::build_index();
	}

	/**
	 * @param int         $post_id Post id.
	 * @param object      $post    Post.
	 * @param bool        $update  Update.
	 * @param object|null $before  Post before the change.
	 */
	public static function on_post( $post_id, $post = null, $update = false, $before = null ): void {
		if ( ! $post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		$was = $before ? $before->post_status : '';
		if ( 'publish' !== $post->post_status && 'publish' !== $was ) {
			return;
		}
		self::invalidate( $post->post_type, (int) $post_id );
		// Publishing and unpublishing changes which terms and authors have content.
		if ( $post->post_status !== $was ) {
			self::invalidate_related( $post );
		}
	}

	public static function on_post_deleted( $post_id, $post = null ): void {
		if ( $post && 'revision' !== $post->post_type && is_post_type_viewable( $post->post_type ) ) {
			self::invalidate( $post->post_type, (int) $post_id );
		}
	}

	private static function invalidate_related( object $post ): void {
		self::invalidate( 'author', (int) $post->post_author );
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$terms = get_the_terms( $post->ID, $taxonomy );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				self::invalidate_term( $taxonomy, (int) $term->term_id );
			}
		}
	}

	/** A term and its ancestors: a category is listed also when only its subcategories have content. */
	private static function invalidate_term( string $taxonomy, int $term_id ): void {
		self::invalidate( $taxonomy, $term_id );
		foreach ( is_taxonomy_hierarchical( $taxonomy ) ? get_ancestors( $term_id, $taxonomy, 'taxonomy' ) : array() as $parent ) {
			self::invalidate( $taxonomy, (int) $parent );
		}
	}

	/**
	 * Terms of a published post changed without a change of its status: the counts of those terms did.
	 *
	 * @param int      $object_id Post id.
	 * @param array    $terms     Given terms.
	 * @param array    $tt_ids    New term taxonomy ids.
	 * @param string   $taxonomy  Taxonomy.
	 * @param bool     $append    Appended.
	 * @param array    $old       Previous term taxonomy ids.
	 */
	public static function on_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append = false, $old = array() ): void {
		$new     = array_map( 'intval', (array) $tt_ids );
		$old     = array_map( 'intval', (array) $old );
		$changed = array_merge( array_diff( $new, $old ), $append ? array() : array_diff( $old, $new ) );
		if ( ! $changed || 'publish' !== get_post_status( (int) $object_id ) || ! isset( Store::manifest()[ $taxonomy ] ) ) {
			return;
		}
		foreach ( $changed as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', $tt_id );
			if ( $term ) {
				self::invalidate_term( (string) $taxonomy, (int) $term->term_id );
			}
		}
	}

	public static function on_term( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		if ( $taxonomy ) {
			self::invalidate( (string) $taxonomy, (int) $term_id );
		}
	}

	public static function on_user( $user_id ): void {
		self::invalidate( 'author', (int) $user_id );
	}

	public static function on_meta( string $type, int $id ): void {
		self::track_forced( $type, $id );
		if ( 'post' === $type ) {
			$post = get_post( $id );
			if ( $post ) {
				self::invalidate( $post->post_type, $id );
			}
		} elseif ( 'term' === $type ) {
			$term = get_term( $id );
			if ( $term && ! is_wp_error( $term ) ) {
				self::invalidate( $term->taxonomy, $id );
			}
		} else {
			self::invalidate( 'author', $id );
		}
	}

	/** A type hidden by its template appears or disappears with its first or last item set to "index". */
	private static function track_forced( string $type, int $id ): void {
		$object = 'post' === $type ? get_post( $id ) : ( 'term' === $type ? get_term( $id ) : null );
		$name   = $object instanceof \WP_Term ? $object->taxonomy : (string) ( $object->post_type ?? '' );
		if ( '' === $name || ! Sources::type_hidden( $object instanceof \WP_Term ? 'tax' : 'pt', $name ) ) {
			return;
		}
		if ( isset( Store::manifest()[ $name ] ) !== isset( Sources::all()[ $name ] ) ) {
			Store::remember( $name, null );
		}
		Store::delete( Store::file( 'index' ) );
	}

	/** Settings that change what is listed: drop everything, then build again in the background. */
	public static function on_settings( string $section ): void {
		// Switching SEO on flushes anyway; while it is off nothing is queued.
		if ( ! Config::enabled() || ! in_array( $section, array( 'general', 'sitemap', 'titles', 'urls' ), true ) ) {
			return;
		}
		if ( 'titles' === $section ) {
			// The index holds the noindex flags of the old templates.
			Queue::push( Bootstrap::REBUILD_JOB, 'all', array( 'type' => 'post', 'cursor' => 0 ) );
		}
		self::flush();
	}

	public static function flush(): void {
		Store::purge();
		Queue::push( self::JOB_REBUILD, 'all', array(), self::DELAY );
	}
}
