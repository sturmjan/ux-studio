<?php
/**
 * REST of the robots.txt editor.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Urls\Robots;
use UxStudio\Seo\Urls\RobotsRules;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * GET  uxstudio/v1/seo/robots/status     effective text, physical file, default text, known AI crawlers
 * POST uxstudio/v1/seo/robots/preview    { content, blocked_bots, sitemap_line } -> text and problems
 * POST uxstudio/v1/seo/robots/test       { content, blocked_bots, sitemap_line, bot, url } -> allowed, rule
 */
final class RobotsController extends Controller {

	public function register_routes(): void {
		$this->route( '/seo/robots/status', 'GET', array( $this, 'status' ) );
		$this->route_readonly( '/seo/robots/preview', array( $this, 'preview' ) );
		$this->route_readonly( '/seo/robots/test', array( $this, 'test' ) );
	}

	public function status() {
		$file = Robots::physical_file();
		$bots = array();
		foreach ( Robots::AI_CRAWLERS as $bot => $owner ) {
			$bots[] = array( 'name' => $bot, 'owner' => $owner );
		}
		return $this->ok(
			array(
				'url'      => home_url( '/robots.txt' ),
				'physical' => '' !== $file,
				// WordPress serves the virtual file only at the root of a domain.
				'subfolder' => '' !== trim( (string) parse_url( home_url(), PHP_URL_PATH ), '/' ),
				'hidden'   => '0' === (string) get_option( 'blog_public', '1' ),
				'default'  => Robots::core_default(),
				'bots'     => $bots,
			)
		);
	}

	/** Unsaved values of the editor. */
	private function text( WP_REST_Request $request ): string {
		return Robots::compose(
			Robots::core_default(),
			array(
				'content'      => substr( (string) $request->get_param( 'content' ), 0, 100000 ),
				'blocked_bots' => array_map( 'strval', (array) $request->get_param( 'blocked_bots' ) ),
				'sitemap_line' => (bool) $request->get_param( 'sitemap_line' ),
			)
		);
	}

	public function preview( WP_REST_Request $request ) {
		$text = $this->text( $request );
		return $this->ok(
			array(
				'text'     => $text,
				'problems' => RobotsRules::validate( $text ),
			)
		);
	}

	public function test( WP_REST_Request $request ) {
		return $this->ok(
			RobotsRules::test(
				$this->text( $request ),
				substr( sanitize_text_field( (string) $request->get_param( 'bot' ) ), 0, 200 ),
				substr( (string) $request->get_param( 'url' ), 0, 2000 )
			)
		);
	}
}
