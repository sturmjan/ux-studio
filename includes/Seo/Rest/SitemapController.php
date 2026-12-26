<?php
/**
 * REST of the sitemap settings screen.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Sitemap\SitemapPart;
use UxStudio\Seo\Sitemap\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * GET  uxstudio/v1/seo/sitemap/status    addresses, available types, taxonomies and roles
 * POST uxstudio/v1/seo/sitemap/rebuild   drop the files and build them again
 */
final class SitemapController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/sitemap/status', 'GET', array( $this, 'status' ) );
		$this->route( '/seo/sitemap/rebuild', 'POST', array( $this, 'rebuild' ) );
	}

	public function status() {
		$list = static function ( array $objects ): array {
			$out = array();
			foreach ( $objects as $object ) {
				if ( 'attachment' !== $object->name && 'post_format' !== $object->name ) {
					$out[] = array( 'name' => $object->name, 'label' => (string) $object->labels->name );
				}
			}
			return $out;
		};
		$roles = array();
		foreach ( wp_roles()->get_names() as $name => $label ) {
			$roles[] = array( 'name' => $name, 'label' => translate_user_role( $label ) );
		}
		return $this->ok(
			array(
				'url'          => home_url( '/sitemap_index.xml' ),
				'output'       => Config::enabled() && Coexist::output_allowed(),
				'types'        => $list( get_post_types( array( 'public' => true ), 'objects' ) ),
				'taxonomies'   => $list( get_taxonomies( array( 'public' => true ), 'objects' ) ),
				'roles'        => $roles,
				'sitemaps'     => array_keys( Sources::all() ),
			)
		);
	}

	public function rebuild() {
		SitemapPart::flush();
		return $this->ok( true );
	}
}
