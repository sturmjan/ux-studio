<?php
/**
 * Loads the panel on the screens that edit content.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Parts;
use UxStudio\Seo\Resolver;
use UxStudio\Seo\Social\Image;
use UxStudio\Seo\Variables;
use UxStudio\Plugin;
use UxStudio\Modules\Redirects\Api as RedirectsApi;

defined( 'ABSPATH' ) || exit;

/**
 * The bundle (webpack entry `seo-editor`) loads only on the edit screens of content that is switched on: block
 * editor, classic editor, Elementor, term edit and user profile. The values are handed over with the page.
 */
final class Assets {

	private const HANDLE = 'ux-studio-seo-editor';

	/** Variables the browser computes itself from what is being typed, and those that need an argument. */
	private const LOCAL = array( 'sep', 'title', 'excerpt', 'excerpt_only', 'seo_title', 'seo_description', 'focuskw', 'keywords', 'customfield', 'primary_term', 'customterm', 'customterm_desc', 'randomword' );

	public static function register(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'block_editor' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'screens' ) );
		add_action( 'add_meta_boxes', array( self::class, 'meta_box' ), 10, 2 );
		add_action( 'elementor/editor/after_enqueue_scripts', array( self::class, 'elementor' ) );
		add_action( 'show_user_profile', array( self::class, 'user_fields' ) );
		add_action( 'edit_user_profile', array( self::class, 'user_fields' ) );
		add_action( 'admin_init', array( self::class, 'term_forms' ) );
		add_filter( 'load_script_translation_file', array( self::class, 'translation_file' ), 10, 3 );
	}

	public static function term_forms(): void {
		foreach ( Objects::taxonomies() as $taxonomy ) {
			add_action( "{$taxonomy}_edit_form_fields", array( self::class, 'term_fields' ), 50 );
		}
	}

	private static function allowed(): bool {
		$sections = Access::sections();
		return (bool) array_filter( $sections );
	}

	public static function block_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();
		if ( ! $screen || 'post' !== $screen->base || ! $post ) {
			return;
		}
		self::enqueue_post( $post, 'block', array( 'wp-plugins', 'wp-editor', 'wp-data' ) );
	}

	/** Classic editor, term edit and profile screens. */
	public static function screens( $hook ): void {
		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			$screen = get_current_screen();
			$post   = get_post();
			if ( $post && $screen && ! $screen->is_block_editor() ) {
				self::enqueue_post( $post, 'classic' );
			}
		} elseif ( 'term.php' === $hook ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which term is on screen.
			$term = get_term( isset( $_GET['tag_ID'] ) ? (int) $_GET['tag_ID'] : 0 );
			if ( $term instanceof \WP_Term && in_array( $term->taxonomy, Objects::taxonomies(), true ) && current_user_can( 'edit_term', $term->term_id ) ) {
				self::enqueue( 'term', 'term', (int) $term->term_id );
			}
		} elseif ( 'profile.php' === $hook || 'user-edit.php' === $hook ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which user is on screen.
			$user_id = isset( $_GET['user_id'] ) ? (int) $_GET['user_id'] : get_current_user_id();
			if ( self::has_archive( $user_id ) && current_user_can( 'edit_user', $user_id ) ) {
				self::enqueue( 'user', 'user', $user_id );
			}
		}
	}

	/** Only people who can write have an author archive worth describing. */
	private static function has_archive( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, 'edit_posts' );
	}

	public static function elementor(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which post is being built.
		$post = get_post( isset( $_GET['post'] ) ? (int) $_GET['post'] : 0 );
		if ( $post ) {
			self::enqueue_post( $post, 'elementor' );
		}
	}

	private static function enqueue_post( \WP_Post $post, string $screen, array $deps = array() ): void {
		if ( in_array( $post->post_type, Objects::post_types(), true ) && current_user_can( 'edit_post', $post->ID ) ) {
			self::enqueue( $screen, 'post', (int) $post->ID, $deps );
		}
	}

	private static function file( string $base, string $ext ): string {
		$matches = glob( UXSTUDIO_PATH . 'build/' . $base . '.*.' . $ext ) ?: array();
		return $matches ? basename( $matches[0] ) : ( is_file( UXSTUDIO_PATH . "build/{$base}.{$ext}" ) ? "{$base}.{$ext}" : '' );
	}

	private static function enqueue( string $screen, string $type, int $id, array $deps = array() ): void {
		$script = self::file( 'seo-editor', 'js' );
		if ( '' === $script || ! self::allowed() || wp_script_is( self::HANDLE ) ) {
			return;
		}
		$asset_file = UXSTUDIO_PATH . 'build/' . preg_replace( '/\.js$/', '.asset.php', $script );
		$asset      = is_readable( $asset_file ) ? include $asset_file : array( 'dependencies' => array(), 'version' => UXSTUDIO_VERSION );

		if ( 'elementor' !== $screen ) {
			wp_enqueue_media( 'post' === $type ? array( 'post' => $id ) : array() );
		} else {
			wp_enqueue_media();
		}
		wp_enqueue_script( self::HANDLE, UXSTUDIO_URL . 'build/' . $script, array_values( array_unique( array_merge( $asset['dependencies'], $deps ) ) ), $asset['version'], true );
		foreach ( array( self::file( 'seo-editor', 'css' ), self::file( 'style-seo-editor', 'css' ) ) as $i => $style ) {
			if ( '' !== $style ) {
				wp_enqueue_style( self::HANDLE . ( $i ? '-base' : '' ), UXSTUDIO_URL . 'build/' . $style, array(), $asset['version'] );
			}
		}
		wp_set_script_translations( self::HANDLE, 'ux-studio', UXSTUDIO_PATH . 'languages' );
		wp_add_inline_script(
			self::HANDLE,
			'window.uxStudioSeoEditor=' . wp_json_encode( self::data( $screen, $type, $id ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';',
			'before'
		);
	}

	/** The panel shares the merged translation file of the admin app (it holds the strings of every chunk). */
	public static function translation_file( $file, $handle, $domain ) {
		if ( self::HANDLE !== $handle || 'ux-studio' !== $domain ) {
			return $file;
		}
		$merged = UXSTUDIO_PATH . 'languages/ux-studio-' . determine_locale() . '-ux-studio-app.json';
		return is_readable( $merged ) ? $merged : $file;
	}

	/** Everything the panel needs on the first paint. */
	public static function data( string $screen, string $type, int $id ): array {
		$context = 'post' === $type ? Context::for_post( $id ) : ( 'term' === $type ? Context::for_term( $id ) : Context::for_user( $id ) );
		$kind    = array( 'home' => array( 'home', '' ), 'post' => array( 'pt', $context->subtype ), 'term' => array( 'tax', $context->subtype ), 'author' => array( 'author', '' ) )[ $context->kind ] ?? array( 'pt', '' );
		$entry   = Config::template( $kind[0], $kind[1], false );
		$saved   = (array) Config::get( 'titles.' . implode( '.', array_filter( $kind ) ), array() );
		$meta    = Meta::get( $type, $id );

		$variables = array();
		foreach ( Variables::list() as $variable ) {
			if ( ! in_array( $variable['name'], self::LOCAL, true ) ) {
				$variables[ $variable['name'] ] = Variables::replace( '%' . $variable['name'] . '%', $context );
			}
		}

		$sections = Access::sections();
		$object   = $context->object;
		$data     = array(
			'screen'    => $screen,
			'type'      => $type,
			'id'        => $id,
			'subtype'   => $context->subtype,
			'kind'      => $context->kind,
			'restUrl'   => esc_url_raw( rest_url( 'uxstudio/v1' ) ),
			'wpRestUrl' => esc_url_raw( rest_url( 'wp/v2' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'locale'    => get_locale(),
			'siteUrl'   => home_url( '/' ),
			'siteName'  => trim( html_entity_decode( wp_strip_all_tags( get_bloginfo( 'name' ) ), ENT_QUOTES, 'UTF-8' ) ),
			'favicon'   => (string) get_site_icon_url( 64 ),
			'separator' => (string) Config::runtime( 'titles.separator', '-' ),
			'capitalize' => (bool) Config::runtime( 'titles.capitalize', false ),
			'meta'      => $meta,
			'history'   => Meta::history( $type, $id ),
			'sections'  => $sections,
			'templates' => array(
				'title'         => (string) $entry['title'],
				'defaultTitle'  => (string) Config::entry_defaults( $kind[0] )['title'],
				'description'   => (string) $entry['description'],
				'ogTitle'       => (string) ( $entry['og_title'] ?? '' ),
				'ogDescription' => (string) ( $entry['og_description'] ?? '' ),
				'titleSource'   => array_key_exists( 'title', $saved ) ? 'template' : 'default',
				'descriptionSource' => array_key_exists( 'description', $saved ) ? 'template' : 'default',
			),
			'variables' => Variables::list(),
			'values'    => (object) $variables,
			'object'    => self::object_data( $type, $id, $object ),
			'images'    => array(
				'term'     => 'term' === $type ? Image::from_attachment( (int) get_term_meta( $id, 'thumbnail_id', true ) ) : null,
				'template' => Image::from_attachment( (int) ( $entry['og_image'] ?? 0 ) ),
				'fallback' => Image::from_attachment( (int) Config::get( 'social.default_image_id', 0 ) ),
			),
			'twitterCard' => (string) Config::get( 'social.twitter_card', 'summary_large_image' ),
			'features'  => self::features( $type, $sections ) + array( 'news' => 'post' === $type && self::news( $context->subtype ) ),
			'refresh'   => 'post' === $type && ! empty( $sections['social'] ) ? apply_filters( 'uxstudio_seo_social_refresh', null, get_post( $id ) ) : null,
		);
		return $data;
	}

	private static function features( string $type, array $sections ): array {
		$modules = class_exists( Plugin::class ) && isset( Plugin::instance()->modules ) ? Plugin::instance()->modules->enabled_ids() : array();
		return array(
			'ai'        => Parts::available( 'ai' ) && Parts::enabled( 'ai' ),
			'schema'    => ! empty( $sections['schema'] ) && Parts::available( 'schema' ) && Parts::enabled( 'schema' ),
			'redirects' => 'post' === $type && ! empty( $sections['links'] ) && in_array( 'redirects', $modules, true ) && RedirectsApi::can_manage(),
			'share'     => class_exists( 'UxStudio\\Seo\\Rest\\SocialController' ),
		);
	}

	/** Does the news sitemap list this content type? */
	private static function news( string $post_type ): bool {
		return Parts::available( 'news' ) && Parts::enabled( 'news' ) && in_array( $post_type, (array) Config::get( 'news.post_types', array( 'post' ) ), true );
	}

	/** Stored content of the object, the starting point of the live values. */
	private static function object_data( string $type, int $id, ?object $object ): array {
		$context = 'post' === $type ? Context::for_post( $id ) : ( 'term' === $type ? Context::for_term( $id ) : Context::for_user( $id ) );
		$data    = array(
			'title'      => '',
			'content'    => '',
			'excerpt'    => '',
			'slug'       => '',
			'url'        => ( new Resolver( $context ) )->permalink(),
			'urlPattern' => '',
			'date'       => '',
			'featured'   => 0,
			'terms'      => array(),
			'extra'      => '',
			'commentsOpen' => false,
		);
		if ( $object instanceof \WP_Post ) {
			$data['title']        = (string) $object->post_title;
			$data['content']      = (string) $object->post_content;
			$data['excerpt']      = (string) $object->post_excerpt;
			$data['slug']         = (string) $object->post_name;
			$data['date']         = (string) get_the_date( '', $object );
			$data['featured']     = (int) get_post_thumbnail_id( $object );
			$data['commentsOpen'] = 'open' === $object->comment_status;
			$data['extra']        = Content::acf( $id );
			if ( function_exists( 'get_sample_permalink' ) || file_exists( ABSPATH . 'wp-admin/includes/post.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/post.php';
				$sample             = get_sample_permalink( $object );
				$data['urlPattern'] = (string) $sample[0];
				$data['slug']       = (string) $sample[1];
			}
			foreach ( get_object_taxonomies( $object->post_type, 'objects' ) as $taxonomy ) {
				if ( ! $taxonomy->public || 'post_format' === $taxonomy->name ) {
					continue;
				}
				$terms              = get_the_terms( $object, $taxonomy->name );
				$data['terms'][]    = array(
					'taxonomy'     => $taxonomy->name,
					'label'        => (string) $taxonomy->labels->singular_name,
					'restBase'     => (string) ( $taxonomy->rest_base ?: $taxonomy->name ),
					'hierarchical' => $taxonomy->hierarchical,
					'items'        => is_array( $terms ) ? array_map( static fn ( $t ): array => array( 'id' => (int) $t->term_id, 'name' => html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ) ), array_values( $terms ) ) : array(),
				);
			}
		} elseif ( $object instanceof \WP_Term ) {
			$data['title']   = (string) $object->name;
			$data['content'] = (string) $object->description;
			$data['slug']    = (string) $object->slug;
		} elseif ( $object instanceof \WP_User ) {
			$data['title']   = (string) $object->display_name;
			$data['content'] = (string) $object->description;
			$data['slug']    = (string) $object->user_nicename;
		}
		return $data;
	}

	/** Meta box of the classic editor. The block editor has its sidebar instead. */
	public static function meta_box( $post_type, $post = null ): void {
		if ( ! $post instanceof \WP_Post || ! in_array( $post_type, Objects::post_types(), true ) || ! self::allowed()
			|| ( function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) ) {
			return;
		}
		add_meta_box( 'uxstudio-seo', __( 'SEO', 'ux-studio' ), array( self::class, 'render_box' ), $post_type, 'normal', 'high' );
	}

	/** @param \WP_Post $post Post. */
	public static function render_box( $post ): void {
		self::root( (int) $post->ID );
	}

	/** Where the panel mounts, with the hidden fields that carry the changes. */
	private static function root( int $id ): void {
		wp_nonce_field( Saving::ACTION, Saving::NONCE );
		printf(
			'<input type="hidden" name="%1$s" value="%2$d"><input type="hidden" id="uxstudio-seo-patch" name="%3$s" value=""><div id="uxstudio-seo-root"></div>',
			esc_attr( Saving::OBJECT ),
			(int) $id,
			esc_attr( Saving::INPUT )
		);
	}

	/** @param \WP_Term $term Term. */
	public static function term_fields( $term ): void {
		if ( ! self::allowed() || ! current_user_can( 'edit_term', $term->term_id ) ) {
			return;
		}
		echo '<tr class="form-field"><th scope="row">' . esc_html__( 'SEO', 'ux-studio' ) . '</th><td>';
		self::root( (int) $term->term_id );
		echo '</td></tr>';
	}

	/** @param \WP_User $user User. */
	public static function user_fields( $user ): void {
		if ( ! self::allowed() || ! self::has_archive( (int) $user->ID ) || ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		echo '<h2>' . esc_html__( 'SEO of the author page', 'ux-studio' ) . '</h2>';
		self::root( (int) $user->ID );
	}
}
