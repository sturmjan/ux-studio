<?php
/**
 * REST routes of structured data.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Schema\Builder;
use UxStudio\Seo\Schema\Graph;
use UxStudio\Seo\Schema\Import;
use UxStudio\Seo\Schema\Registry;
use UxStudio\Seo\Schema\Templates;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * GET  uxstudio/v1/seo/schema/types       edit_posts
 * POST uxstudio/v1/seo/schema/validate    edit_posts (+ edit_post when a post_id gives the variable values)
 * POST uxstudio/v1/seo/schema/preview/<type>/<id>  edit right of the object; unsaved schemas in `schema`, writes nothing
 * POST uxstudio/v1/seo/schema/import      edit_posts; `source` url|code and `value`, writes nothing
 * GET|POST uxstudio/v1/seo/schema/templates, DELETE .../templates/<id>   manage_options
 */
final class SchemaController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/schema/types', 'GET', array( $this, 'types' ), array(), 'edit_posts' );
		$this->route_readonly( '/seo/schema/validate', array( $this, 'validate' ), array(), 'edit_posts' );
		$this->route( '/seo/schema/import', 'POST', array( $this, 'import' ), array(), 'edit_posts' );
		register_rest_route(
			self::NS,
			'/seo/schema/preview/(?P<type>post|term|user|home|archive)/(?P<id>\d+)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( new CoreController(), 'can_edit_object' ),
			)
		);
		$this->route( '/seo/schema/templates', 'GET', array( $this, 'templates' ) );
		$this->route( '/seo/schema/templates', 'POST', array( $this, 'save_template' ) );
		$this->route( '/seo/schema/templates/(?P<id>[a-z0-9_\-]+)', 'DELETE', array( $this, 'delete_template' ) );
	}

	public function types() {
		$out = array();
		foreach ( Registry::all() as $id => $type ) {
			$out[] = array(
				'id'     => $id,
				'label'  => $type['label'],
				'group'  => $type['group'] ?? '',
				'page'   => $type['page'],
				'fields' => array_map( array( self::class, 'field' ), $type['fields'] ),
			);
		}
		$post_types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			$post_types[] = array(
				'name'    => $post_type->name,
				'label'   => (string) $post_type->labels->name,
				'default' => Registry::default_for( $post_type->name ),
				'archive' => (bool) $post_type->has_archive,
			);
		}
		$taxonomies = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$taxonomies[] = array(
				'name'  => $taxonomy->name,
				'label' => (string) $taxonomy->labels->name,
			);
		}
		return $this->ok(
			array(
				'types'      => $out,
				'post_types' => $post_types,
				'taxonomies' => $taxonomies,
			)
		);
	}

	/** A field for the editor: options as a list, sub-fields too. */
	public static function field( array $field ): array {
		$out = array_intersect_key( $field, array_flip( array( 'key', 'label', 'type', 'level', 'default' ) ) );
		if ( isset( $field['options'] ) ) {
			$out['options'] = array();
			foreach ( $field['options'] as $value => $label ) {
				$out['options'][] = array(
					'value' => (string) $value,
					'label' => (string) $label,
				);
			}
		}
		if ( isset( $field['fields'] ) ) {
			$out['fields'] = array_map( array( self::class, 'field' ), $field['fields'] );
		}
		return $out;
	}

	public function validate( WP_REST_Request $request ) {
		$type    = Builder::type_name( (string) $request->get_param( 'type' ) );
		$data    = (array) $request->get_param( 'data' );
		$post_id = (int) $request->get_param( 'post_id' );
		$context = null;
		if ( $post_id > 0 ) {
			if ( ! current_user_can( 'edit_post', $post_id ) ) {
				return new WP_Error( 'uxstudio_forbidden', __( 'You cannot edit this content.', 'ux-studio' ), array( 'status' => 403 ) );
			}
			$context = Context::for_post( $post_id );
		}
		return $this->ok( Builder::validate( $type, $data, $context ) + array( 'node' => Builder::node( $type, $data, $context ) ) );
	}

	public function preview( WP_REST_Request $request ) {
		// The object comes from the address only: a body value would win in get_param().
		$type    = (string) ( $request->get_url_params()['type'] ?? '' );
		$id      = (int) ( $request->get_url_params()['id'] ?? 0 );
		$context = match ( $type ) {
			'post'    => Context::for_post( $id ),
			'term'    => Context::for_term( $id ),
			'user'    => Context::for_user( $id ),
			'archive' => Context::for_archive( sanitize_key( (string) $request->get_param( 'subtype' ) ) ),
			default   => Context::for_home(),
		};
		$schema = $request->get_param( 'schema' );
		$build  = static fn (): array => Graph::build( $context );
		$meta   = $context->meta_type();
		$nodes  = '' !== $meta && is_array( $schema ) ? Meta::preview( $meta, $context->id, array( 'schema' => $schema ), $build ) : $build();
		return $this->ok(
			array(
				'graph' => array(
					'@context' => 'https://schema.org',
					'@graph'   => $nodes,
				),
			)
		);
	}

	public function import( WP_REST_Request $request ) {
		$value  = $request->get_param( 'value' );
		$value  = is_string( $value ) ? $value : '';
		$result = 'url' === $request->get_param( 'source' ) ? Import::from_url( $value ) : Import::from_code( $value );
		return is_wp_error( $result ) ? $result : $this->ok( $result );
	}

	public function templates() {
		return $this->ok( Templates::all() );
	}

	public function save_template( WP_REST_Request $request ) {
		$saved = Templates::save( (array) $request->get_json_params() );
		return is_wp_error( $saved ) ? $saved : $this->ok( $saved );
	}

	public function delete_template( WP_REST_Request $request ) {
		if ( ! Templates::delete( sanitize_key( (string) ( $request->get_url_params()['id'] ?? '' ) ) ) ) {
			return new WP_Error( 'uxstudio_seo_schema_missing', __( 'Template not found.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		return $this->ok( true );
	}
}
