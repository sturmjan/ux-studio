<?php
/**
 * REST routes of the SEO core.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Core\Security;
use UxStudio\Rest\Controller;
use UxStudio\Seo\Bootstrap;
use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Editor\Access;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Parts;
use UxStudio\Seo\Resolver;
use UxStudio\Seo\Variables;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * GET|POST uxstudio/v1/seo/settings/<section>   manage_options
 * GET|POST uxstudio/v1/seo/meta/<type>/<id>     Meta::can_edit() of that object
 * POST     uxstudio/v1/seo/resolve              same object check, with "templates" manage_options; writes nothing
 * GET      uxstudio/v1/seo/variables            edit_posts
 */
final class CoreController extends Controller {

	private const TEMPLATE_KINDS  = array( 'home', 'pt', 'archive', 'tax', 'author', 'date', 'search', 'error404' );
	private const TEMPLATE_FIELDS = array( 'title', 'description', 'og_title', 'og_description' );

	public function register_routes(): void {
		$this->route( '/seo/settings/(?P<section>[a-z0-9_\-]+)', 'GET', array( $this, 'get_settings' ) );
		$this->route( '/seo/settings/(?P<section>[a-z0-9_\-]+)', 'POST', array( $this, 'save_settings' ) );
		$this->route( '/seo/variables', 'GET', array( $this, 'variables' ), array(), 'edit_posts' );

		$object = '/seo/meta/(?P<type>post|term|user)/(?P<id>\d+)';
		register_rest_route(
			self::NS,
			$object,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_meta' ),
					'permission_callback' => array( $this, 'can_edit_object' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_meta' ),
					'permission_callback' => array( $this, 'can_edit_object' ),
				),
			)
		);
		register_rest_route(
			self::NS,
			'/seo/resolve',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'resolve' ),
				'permission_callback' => array( $this, 'can_edit_object' ),
			)
		);
	}

	/**
	 * A value of the address wins over one of the same name in the body (get_param() prefers the body), so that
	 * the object checked is always the object read or written.
	 *
	 * @return mixed
	 */
	private function param( WP_REST_Request $request, string $key ) {
		return $request->get_url_params()[ $key ] ?? $request->get_param( $key );
	}

	/** Capability of the object named in the request. */
	public function can_edit_object( WP_REST_Request $request ): bool {
		$type = (string) $this->param( $request, 'type' );
		$id   = (int) $this->param( $request, 'id' );
		// Unsaved templates are part of the settings.
		if ( null !== $request->get_param( 'templates' ) || in_array( $type, array( 'home', 'archive' ), true ) ) {
			return current_user_can( 'manage_options' );
		}
		return Meta::can_edit( $type, $id );
	}

	public function get_settings( WP_REST_Request $request ) {
		$section = (string) $this->param( $request, 'section' );
		$schema  = Config::schema( $section );
		if ( ! $schema ) {
			return new WP_Error( 'uxstudio_seo_unknown_section', __( 'Unknown settings section.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		return $this->ok( $this->payload( $section, $schema ) );
	}

	/** Refuses what cannot work on this server. */
	private function unsupported(): ?WP_Error {
		return Bootstrap::supported() ? null : new WP_Error( 'uxstudio_seo_mbstring', Bootstrap::unsupported_message(), array( 'status' => 501 ) );
	}

	public function save_settings( WP_REST_Request $request ) {
		$section = (string) $this->param( $request, 'section' );
		$values  = (array) $request->get_json_params();
		if ( 'general' === $section && ! empty( $values['enabled'] ) && $this->unsupported() ) {
			return $this->unsupported();
		}
		$saved = Config::update( $section, $values );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return $this->ok( $this->payload( $section, Config::schema( $section ) ) );
	}

	private function payload( string $section, array $schema ): array {
		$stored = (array) get_option( Config::OPTION, array() );
		if ( 'general' !== $section ) {
			$stored = (array) ( $stored[ $section ] ?? array() );
		}
		$values = array_replace_recursive( Config::defaults( $section ), $stored );
		// Lists are replaced as a whole, never merged by position.
		foreach ( $schema as $field ) {
			if ( 'list' === $field['type'] && isset( $stored[ $field['key'] ] ) ) {
				$values[ $field['key'] ] = $stored[ $field['key'] ];
			}
		}
		$data = array(
			'section' => $section,
			'schema'  => $schema,
			'values'  => $values,
		);
		if ( 'general' === $section ) {
			$data['other_plugin'] = Coexist::other_plugin();
			$data['available']    = array_values( array_filter( array_keys( Parts::all() ), array( Parts::class, 'available' ) ) );
		}
		if ( 'titles' === $section ) {
			$data['types'] = $this->content_types();
		}
		return $data;
	}

	/** Public post types, their archives and taxonomies, with effective templates. */
	private function content_types(): array {
		$out  = array();
		$item = static function ( string $kind, string $name, string $label ) use ( &$out ): void {
			$out[] = array(
				'kind'     => $kind,
				'name'     => $name,
				'label'    => $label,
				'defaults' => Config::entry_defaults( $kind ),
			);
		};
		$item( 'home', '', __( 'Homepage', 'ux-studio' ) );
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			$item( 'pt', $type->name, (string) $type->labels->name );
			if ( $type->has_archive ) {
				/* translators: %s: content type. */
				$item( 'archive', $type->name, sprintf( __( 'Archive: %s', 'ux-studio' ), $type->labels->name ) );
			}
		}
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$item( 'tax', $taxonomy->name, (string) $taxonomy->labels->name );
		}
		$item( 'author', '', __( 'Author archives', 'ux-studio' ) );
		$item( 'date', '', __( 'Date archives', 'ux-studio' ) );
		$item( 'search', '', __( 'Search results', 'ux-studio' ) );
		$item( 'error404', '', __( 'Page not found', 'ux-studio' ) );
		return $out;
	}

	public function variables() {
		return $this->ok( Variables::list() );
	}

	public function get_meta( WP_REST_Request $request ) {
		$type = (string) $this->param( $request, 'type' );
		$id   = (int) $this->param( $request, 'id' );
		return $this->ok( Meta::get( $type, $id ), array( 'history' => Meta::history( $type, $id ) ) );
	}

	public function save_meta( WP_REST_Request $request ) {
		if ( $this->unsupported() ) {
			return $this->unsupported();
		}
		if ( ! Security::check_write_rate_limit() ) {
			return new WP_Error( 'uxstudio_rate_limited', __( 'Too many requests, slow down.', 'ux-studio' ), array( 'status' => 429 ) );
		}
		$patch = (array) $request->get_json_params();
		// The object comes from the address only, never from the body.
		$source = in_array( $patch['_source'] ?? '', array( 'ai', 'rule' ), true ) ? $patch['_source'] : 'manual';
		unset( $patch['type'], $patch['id'], $patch['source'], $patch['_source'] );
		// What the user's role may change, also with the editor part switched off.
		$patch = Access::filter_patch( (array) apply_filters( 'uxstudio_seo_rest_patch', $patch ) );
		return $this->ok( Meta::update( (string) $this->param( $request, 'type' ), (int) $this->param( $request, 'id' ), $patch, $source ) );
	}

	/** Resolved values for previews, with unsaved changes applied. */
	public function resolve( WP_REST_Request $request ) {
		$type  = (string) $request->get_param( 'type' );
		$id    = (int) $request->get_param( 'id' );
		$patch = (array) $request->get_param( 'patch' );
		if ( $this->unsupported() ) {
			return $this->unsupported();
		}
		if ( null !== $request->get_param( 'templates' ) ) {
			return $this->resolve_templates( $type, sanitize_key( (string) $request->get_param( 'subtype' ) ), (array) $request->get_param( 'templates' ) );
		}

		$context = match ( $type ) {
			'post'    => Context::for_post( $id ),
			'term'    => Context::for_term( $id ),
			'user'    => Context::for_user( $id ),
			'archive' => Context::for_archive( sanitize_key( (string) $request->get_param( 'subtype' ) ) ),
			default   => Context::for_home(),
		};
		$build = static function () use ( $context ): array {
			$resolver = new Resolver( $context );
			return array(
				'title'       => $resolver->title(),
				'description' => $resolver->description(),
				'robots'      => $resolver->robots(),
				'canonical'   => $resolver->canonical(),
				'og'          => $resolver->og(),
				'x'           => $resolver->x(),
				'source'      => array(
					'title'       => $resolver->source( 'title' ),
					'description' => $resolver->source( 'description' ),
				),
			);
		};
		$meta_type = $context->meta_type();
		return $this->ok( '' !== $meta_type && $patch ? Meta::preview( $meta_type, $context->id, $patch, $build ) : $build() );
	}

	/** Unsaved templates of one kind of page, filled with the values of a real page of that kind. */
	private function resolve_templates( string $kind, string $name, array $templates ) {
		$public = match ( $kind ) {
			'pt', 'archive' => (bool) ( get_post_type_object( $name )->public ?? false ),
			'tax'           => (bool) ( get_taxonomy( $name )->public ?? false ),
			default         => '' === $name,
		};
		if ( ! in_array( $kind, self::TEMPLATE_KINDS, true ) || ! $public ) {
			return new WP_Error( 'uxstudio_seo_unknown_kind', __( 'Unknown kind of page.', 'ux-studio' ), array( 'status' => 400 ) );
		}

		$entry = Config::template( $kind, $name );
		foreach ( self::TEMPLATE_FIELDS as $field ) {
			// Not sanitize_text_field(): it would eat "%da" of %date% as an encoded byte.
			$value           = $templates[ $field ] ?? '';
			$entry[ $field ] = is_string( $value ) ? mb_substr( wp_strip_all_tags( $value ), 0, 1000 ) : '';
		}

		$context = self::sample( $kind, $name );
		// A sample content, term or author keeps quiet about its own texts; the homepage and the page of an
		// archive really print theirs instead of the template.
		$own      = in_array( $kind, array( 'home', 'archive' ), true );
		$resolver = Resolver::preview( $context, $entry, $own );
		$og       = $resolver->og();
		return $this->ok(
			array(
				'title'       => $resolver->title(),
				'description' => $resolver->description(),
				'og_title'    => (string) $og['title'],
				'og_description' => (string) $og['description'],
				'url'         => $resolver->permalink() ?: home_url( '/' ),
				'site_name'   => (string) $og['site_name'],
				'favicon'     => (string) get_site_icon_url( 32 ),
				'image'       => $og['image'],
				'sample'      => self::sample_label( $context ),
				'own'         => array(
					'title'       => $own && 'object' === $resolver->source( 'title' ),
					'description' => $own && 'object' === $resolver->source( 'description' ),
				),
			)
		);
	}

	/** A page that stands for its kind; without any content its variables simply stay empty. */
	private static function sample( string $kind, string $name ): Context {
		switch ( $kind ) {
			case 'home':
				return Context::for_home();
			case 'archive':
				return Context::for_archive( $name );
			case 'pt':
				$posts = get_posts(
					array(
						'post_type'        => $name,
						'post_status'      => 'attachment' === $name ? 'inherit' : 'publish',
						'has_password'     => false,
						'numberposts'      => 1,
						'suppress_filters' => false,
					)
				);
				// Built directly: the front page would turn into the homepage and use its template.
				return $posts ? new Context( 'post', (int) $posts[0]->ID, $name, 1, $posts[0] ) : new Context( 'post', 0, $name );
			case 'tax':
				$terms = get_terms(
					array(
						'taxonomy'   => $name,
						'hide_empty' => false,
						'orderby'    => 'count',
						'order'      => 'DESC',
						'number'     => 1,
					)
				);
				return is_array( $terms ) && $terms ? Context::for_term( (int) $terms[0]->term_id ) : new Context( 'term', 0, $name );
			case 'author':
				return Context::for_user( get_current_user_id() );
			case 'date':
				return new Context( 'date', 0, '', 1, null, array( 'year' => (int) wp_date( 'Y' ), 'month' => (int) wp_date( 'n' ) ) );
			case 'search':
				return new Context( 'search', 0, '', 1, null, array( 'search' => __( 'sample phrase', 'ux-studio' ) ) );
			default:
				return new Context( '404' );
		}
	}

	/** Name of the sample shown under the preview, '' when the kind needs none or has no content. */
	private static function sample_label( Context $c ): string {
		$name = match ( true ) {
			$c->object instanceof \WP_Post => $c->object->post_title,
			$c->object instanceof \WP_Term => $c->object->name,
			$c->object instanceof \WP_User => $c->object->display_name,
			default                        => '',
		};
		return html_entity_decode( wp_strip_all_tags( (string) $name ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
