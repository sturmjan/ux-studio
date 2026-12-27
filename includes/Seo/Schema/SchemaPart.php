<?php
/**
 * Structured data: output, settings and upkeep.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Schema;

use UxStudio\Seo\Config;
use UxStudio\Seo\Head\MetaPart;
use UxStudio\Seo\Local\Entity;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Part;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Rest\SchemaController;

defined( 'ABSPATH' ) || exit;

/**
 * Settings section `schema`: website_search, about_page, contact_page, navigation_menu, job_expired
 * (remove|unpublish).
 */
final class SchemaPart implements Part {

	public const CRON       = 'uxstudio_seo_schema_expiry';
	public const EXPIRY_JOB = 'schema_job_expiry';
	public const AUTHOR_JOB = 'schema_author_cache';

	/** Posts whose stored author is rewritten in one step. */
	private const AUTHOR_BATCH = 50;

	public static function boot(): void {
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'settings_schema' ), 10, 2 );
		add_filter( 'uxstudio_seo_runtime', array( Entity::class, 'runtime' ), 10, 2 );
		add_filter( 'uxstudio_seo_runtime', array( self::class, 'runtime' ), 10, 2 );
		// Modules that used to print their own JSON-LD join the graph instead.
		add_filter( 'uxstudio_seo_schema_active', '__return_true' );
		add_action( 'wp_head', array( self::class, 'head' ), 20 );

		if ( did_action( 'init' ) && ! doing_action( 'init' ) ) {
			Blocks::register();
		} else {
			add_action( 'init', array( Blocks::class, 'register' ) );
		}

		Edd::boot();

		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'settings_saved' ) );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		Queue::handler( self::EXPIRY_JOB, array( self::class, 'expire_jobs' ), 1 );
		Queue::handler( self::AUTHOR_JOB, array( self::class, 'refresh_author' ), 4 );

		// Nothing about the content is written while SEO is off.
		if ( ! Config::enabled() ) {
			return;
		}
		add_action( 'save_post', array( self::class, 'cache_author' ), 20, 2 );
		add_action( 'uxstudio_seo_indexed', array( self::class, 'indexed' ), 10, 3 );
		add_action( 'profile_update', array( self::class, 'profile_updated' ), 10, 2 );
		add_action( 'wp_update_nav_menu', array( self::class, 'compile_navigation' ) );
		add_action( self::CRON, array( self::class, 'schedule_expiry_job' ) );
		// Deactivating the plugin unschedules the daily check of job offers.
		if ( is_admin() && ! wp_next_scheduled( self::CRON ) && 'unpublish' === Config::get( 'schema.job_expired' ) ) {
			wp_schedule_event( time() + 300, 'daily', self::CRON );
		}
	}

	public static function rest(): void {
		( new SchemaController() )->register_routes();
	}

	public static function head(): void {
		$resolver = MetaPart::resolver();
		$nodes    = Graph::build( $resolver->context(), $resolver );
		if ( $nodes ) {
			echo '<script type="application/ld+json" class="uxstudio-schema">' . Graph::json( $nodes ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- encoded with JSON_HEX_TAG.
		}
	}

	/**
	 * @param array  $fields  Schema fields.
	 * @param string $section Section id.
	 * @return array
	 */
	public static function settings_schema( $fields, $section ): array {
		if ( 'schema' !== $section ) {
			return (array) $fields;
		}
		return array(
			array(
				'key'     => 'website_search',
				'type'    => 'toggle',
				'label'   => __( 'Tell search engines about the search of the site', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'about_page',
				'type'    => 'number',
				'label'   => __( 'About page', 'ux-studio' ),
				'default' => 0,
			),
			array(
				'key'     => 'contact_page',
				'type'    => 'number',
				'label'   => __( 'Contact page', 'ux-studio' ),
				'default' => 0,
			),
			array(
				'key'     => 'navigation_menu',
				'type'    => 'number',
				'label'   => __( 'Menu to describe as site navigation', 'ux-studio' ),
				'default' => 0,
			),
			array(
				'key'     => 'job_expired',
				'type'    => 'select',
				'label'   => __( 'When a job posting expires', 'ux-studio' ),
				'options' => array(
					'remove'    => __( 'Remove its structured data', 'ux-studio' ),
					'unpublish' => __( 'Unpublish the content', 'ux-studio' ),
				),
				'default' => 'remove',
			),
		);
	}

	/**
	 * @param array $runtime Runtime.
	 * @param array $stored  Saved settings.
	 * @return array
	 */
	public static function runtime( $runtime, $stored ): array {
		$runtime = (array) $runtime;
		if ( ! empty( $stored['schema'] ) ) {
			$runtime['schema'] = (array) $stored['schema'];
		}
		return $runtime;
	}

	public static function settings_saved( string $section ): void {
		if ( 'schema' !== $section ) {
			return;
		}
		self::compile_navigation();
		$scheduled = wp_next_scheduled( self::CRON );
		if ( 'unpublish' === Config::get( 'schema.job_expired' ) ) {
			if ( ! $scheduled ) {
				wp_schedule_event( time() + 300, 'daily', self::CRON );
			}
		} elseif ( $scheduled ) {
			wp_unschedule_event( $scheduled, self::CRON );
		}
	}

	/** Menu items are read when saved, never on a public request. */
	public static function compile_navigation(): void {
		$menu  = (int) Config::get( 'schema.navigation_menu', 0 );
		$items = array();
		foreach ( $menu > 0 ? (array) wp_get_nav_menu_items( $menu ) : array() as $item ) {
			$name = trim( wp_strip_all_tags( (string) ( $item->title ?? '' ) ) );
			if ( '' !== $name && ! empty( $item->url ) && ! (int) ( $item->menu_item_parent ?? 0 ) && count( $items ) < 12 ) {
				$items[] = array(
					'name' => mb_substr( $name, 0, 60 ),
					'url'  => (string) $item->url,
				);
			}
		}
		$option = (array) get_option( Templates::COMPILED, array() );
		if ( $items || ! empty( $option['navigation'] ) ) {
			$option['navigation'] = $items;
			update_option( Templates::COMPILED, $option, true );
		}
	}

	/**
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 */
	public static function cache_author( $post_id, $post = null ): void {
		if ( ! $post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$data = Graph::author_data( (int) $post->post_author );
		if ( $data ) {
			update_metadata( 'post', (int) $post_id, Graph::AUTHOR_CACHE, wp_slash( $data ) );
		}
	}

	/** The index was rebuilt: content not saved since SEO was switched on gets its author data too. */
	public static function indexed( string $type, int $id, $post = null ): void {
		if ( 'post' === $type ) {
			self::cache_author( $id, $post );
		}
	}

	/**
	 * A saved profile (also of a shop customer) matters only when what is stored for the posts changed: the
	 * name, or the address of the author page (nicename; url as the shown website).
	 *
	 * @param int         $user_id User id.
	 * @param object|null $old     User before the change.
	 */
	public static function profile_updated( $user_id, $old = null ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return;
		}
		if ( $old ) {
			$changed = false;
			foreach ( array( 'display_name', 'user_nicename', 'user_url' ) as $field ) {
				$changed = $changed || (string) ( $old->$field ?? '' ) !== (string) ( $user->$field ?? '' );
			}
			if ( ! $changed ) {
				return;
			}
		}
		self::refresh_author( array( 'id' => (int) $user_id ) );
	}

	/**
	 * Store the author again on their posts, so that public pages never have to look the user up. The first
	 * batch runs at once, the rest through the queue.
	 *
	 * @param array $payload id, cursor.
	 */
	public static function refresh_author( array $payload ): void {
		$user_id = (int) ( $payload['id'] ?? 0 );
		$data    = $user_id > 0 ? Graph::author_data( $user_id ) : null;
		if ( ! $data ) {
			return;
		}
		global $wpdb;
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_author = %d AND p.ID > %d ORDER BY p.ID LIMIT %d",
				Graph::AUTHOR_CACHE,
				$user_id,
				(int) ( $payload['cursor'] ?? 0 ),
				self::AUTHOR_BATCH
			)
		);
		foreach ( $ids as $id ) {
			update_metadata( 'post', (int) $id, Graph::AUTHOR_CACHE, wp_slash( $data ) );
		}
		if ( self::AUTHOR_BATCH === count( $ids ) ) {
			Queue::push( self::AUTHOR_JOB, (string) $user_id, array( 'id' => $user_id, 'cursor' => (int) end( $ids ) ) );
		}
	}

	public static function schedule_expiry_job(): void {
		Queue::push( self::EXPIRY_JOB, 'all', array( 'cursor' => 0 ) );
	}

	/**
	 * Queue handler: drafts published content whose job posting has expired.
	 *
	 * @param array $payload cursor.
	 */
	public static function expire_jobs( array $payload ): void {
		if ( 'unpublish' !== Config::get( 'schema.job_expired' ) ) {
			return;
		}
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s AND post_id > %d ORDER BY post_id LIMIT %d",
				Meta::KEY,
				'%JobPosting%',
				(int) ( $payload['cursor'] ?? 0 ),
				50
			)
		);
		foreach ( $ids as $id ) {
			if ( 'publish' !== get_post_status( (int) $id ) ) {
				continue;
			}
			$jobs    = array_filter( (array) Meta::get( 'post', (int) $id )['schema'], static fn ( array $s ): bool => 'JobPosting' === ( $s['type'] ?? '' ) );
			$expired = array_filter(
				$jobs,
				static fn ( array $s ): bool => Graph::expired( array( 'validThrough' => (string) ( $s['data']['validThrough'] ?? '' ) ) )
			);
			// Only when every posting of the content is over.
			if ( $jobs && count( $jobs ) === count( $expired ) ) {
				wp_update_post(
					array(
						'ID'          => (int) $id,
						'post_status' => 'draft',
					)
				);
			}
		}
		if ( 50 === count( $ids ) ) {
			Queue::push( self::EXPIRY_JOB, 'all', array( 'cursor' => (int) end( $ids ) ) );
		}
	}
}
