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
 * POST     uxstudio/v1/seo/resolve              same object check; writes nothing
 * GET      uxstudio/v1/seo/variables            edit_posts
 */
final class CoreController extends Controller {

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
		if ( in_array( $type, array( 'home', 'archive' ), true ) ) {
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
}
