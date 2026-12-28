<?php
/**
 * REST routes of the sharing images and the cache refresh.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Core\Security;
use UxStudio\Modules\AiAssistant\ImageService;
use UxStudio\Modules\IndexingNotice\FacebookScraper;
use UxStudio\Plugin;
use UxStudio\Rest\Controller;
use UxStudio\Seo\Config;
use UxStudio\Seo\Editor\Access;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Social\Derivative;
use UxStudio\Seo\Social\Fonts;
use UxStudio\Seo\Social\OgImages;
use UxStudio\Seo\Social\Refresh;
use UxStudio\Seo\Social\Store;
use UxStudio\Seo\Social\Template;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * All under uxstudio/v1/seo/social/. A page is given by `ref` (post:12, term:3, user:4, home:0, archive:book):
 * the caller needs the right to edit that object, administrators for home and archives.
 *
 *   GET  image      ref, check   source, reason, image, checks
 *   GET  status     ref          state per network and manual tools
 *   POST refresh    ref          rebuild, purge and send now
 *   POST generate   ref          rebuild the image
 *   POST preview    ref, template  image as a data address, writes nothing
 *   POST ai         ref, prompt  image from the site's own AI key, set as the page's image
 *   GET  overview                keys, fonts, queue, Indexing & Sharing     (manage_options)
 *   POST keys       app_id, app_secret                                     (manage_options)
 *   POST switch                  Indexing & Sharing to own keys            (manage_options)
 *   POST bulk       missing      walk the whole site                       (manage_options)
 */
final class SocialController extends Controller {

	public function register_routes(): void {
		$this->object_route( 'image', 'GET', 'image' );
		$this->object_route( 'status', 'GET', 'status' );
		$this->object_route( 'refresh', 'POST', 'refresh' );
		$this->object_route( 'generate', 'POST', 'generate' );
		$this->object_route( 'preview', 'POST', 'preview' );
		$this->object_route( 'ai', 'POST', 'ai' );
		$this->route( '/seo/social/overview', 'GET', array( $this, 'overview' ) );
		$this->route( '/seo/social/keys', 'POST', array( $this, 'keys' ) );
		$this->route( '/seo/social/switch', 'POST', array( $this, 'switch_own' ) );
		$this->route( '/seo/social/bulk', 'POST', array( $this, 'bulk' ) );
	}

	private function object_route( string $path, string $method, string $callback ): void {
		register_rest_route(
			self::NS,
			'/seo/social/' . $path,
			array(
				'methods'             => $method,
				'callback'            => function ( WP_REST_Request $request ) use ( $callback, $method, $path ) {
					if ( 'POST' === $method && ! self::within_limit( $path ) ) {
						return new WP_Error( 'uxstudio_rate_limited', __( 'Too many requests, slow down.', 'ux-studio' ), array( 'status' => 429 ) );
					}
					return $this->$callback( $request );
				},
				'permission_callback' => array( $this, 'can' ),
				'args'                => array(
					'ref' => array(
						'required'          => true,
						'type'              => 'string',
						'validate_callback' => array( self::class, 'valid_ref' ),
					),
				),
			)
		);
	}

	/**
	 * A preview writes nothing and is called while the user types, so it has a budget of its own and never uses
	 * up the one of saving. Rebuilding renders and sends an image, so it gets a tighter one.
	 */
	private static function within_limit( string $path ): bool {
		if ( 'preview' === $path ) {
			return self::hit( 'preview', 30 );
		}
		if ( ( 'refresh' === $path || 'generate' === $path ) && ! self::hit( 'rebuild', 10 ) ) {
			return false;
		}
		return Security::check_write_rate_limit();
	}

	/** Count one request in the current minute of this user. */
	private static function hit( string $bucket, int $max ): bool {
		$key   = 'uxstudio_seo_rl_' . $bucket . '_' . get_current_user_id() . '_' . intdiv( time(), MINUTE_IN_SECONDS );
		$count = (int) get_transient( $key );
		if ( $count >= $max ) {
			return false;
		}
		set_transient( $key, $count + 1, 2 * MINUTE_IN_SECONDS );
		return true;
	}

	public static function valid_ref( $ref ): bool {
		return is_string( $ref ) && 1 === preg_match( '/^((post|term|user):\d+|home:0|archive:[a-z0-9_\-]+)$/', $ref );
	}

	public function can( WP_REST_Request $request ): bool {
		$ref = (string) $request->get_param( 'ref' );
		if ( ! self::valid_ref( $ref ) ) {
			return false;
		}
		list( $type, $id ) = Store::split( $ref );
		if ( 'home' === $type || 'archive' === $type ) {
			return current_user_can( 'manage_options' );
		}
		return Meta::can_edit( $type, (int) $id );
	}

	public function image( WP_REST_Request $request ) {
		return $this->ok( OgImages::explain( (string) $request['ref'], (bool) $request->get_param( 'check' ) ) );
	}

	public function status( WP_REST_Request $request ) {
		return $this->ok( Refresh::status( (string) $request['ref'] ) );
	}

	public function refresh( WP_REST_Request $request ) {
		$ref    = (string) $request['ref'];
		$result = Refresh::process( $ref, true, 'manual' );
		return $this->ok( Refresh::status( $ref ), $result );
	}

	public function generate( WP_REST_Request $request ) {
		$ref   = (string) $request['ref'];
		$built = OgImages::build( $ref, true );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		Refresh::request( $ref, 'save', 5 );
		return $this->ok( OgImages::explain( $ref ) );
	}

	/** The template with unsaved settings, as a data address. */
	public function preview( WP_REST_Request $request ) {
		$context  = Store::context( (string) $request['ref'] );
		$settings = OgImages::template_settings();
		$input    = (array) $request->get_param( 'template' );
		if ( $input ) {
			$fields = array();
			foreach ( Config::schema( 'social' ) as $field ) {
				if ( 'template' === $field['key'] ) {
					$fields = $field['fields'];
				}
			}
			$clean = array_filter( Config::clean( $input, $fields ), static fn ( $v ): bool => null !== $v );
			// Media of an unsaved form may be anybody's attachment; only administrators may try other files.
			if ( ! current_user_can( 'manage_options' ) ) {
				unset( $clean['logo_id'], $clean['watermark_id'], $clean['font_id'] );
			}
			$settings = array_merge( $settings, $clean );
		}
		$source = OgImages::source( $context );
		$meta   = '' !== $context->meta_type() ? Meta::get( $context->meta_type(), $context->id ) : Meta::get( 'post', 0 );
		$spec   = OgImages::spec( $context, $settings, OgImages::local_file( $source['image'] ), $meta['og']['focal'] );
		$image  = Template::render( $spec );
		if ( is_wp_error( $image ) ) {
			return $image;
		}
		$made = Derivative::encode( $image );
		imagedestroy( $image );
		return $this->ok(
			array(
				'image'  => 'data:' . $made['mime'] . ';base64,' . base64_encode( $made['data'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'width'  => Derivative::WIDTH,
				'height' => Derivative::HEIGHT,
				'bytes'  => strlen( $made['data'] ),
			)
		);
	}

	public function ai( WP_REST_Request $request ) {
		if ( ! Access::can( 'social' ) ) {
			return new WP_Error( 'uxstudio_forbidden', __( 'Your role may not change the sharing settings.', 'ux-studio' ), array( 'status' => 403 ) );
		}
		$ref    = (string) $request['ref'];
		$prompt = trim( sanitize_textarea_field( (string) $request->get_param( 'prompt' ) ) );
		list( $type, $id ) = Store::split( $ref );
		if ( 'home' === $type || 'archive' === $type ) {
			return new WP_Error( 'uxstudio_seo_og_ai_object', __( 'Images can be generated for pages, categories and authors.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		if ( '' === $prompt ) {
			$prompt = ( new \UxStudio\Seo\Resolver( Store::context( $ref ) ) )->title();
		}
		if ( ! ImageService::has_key() ) {
			return new WP_Error( 'uxstudio_seo_og_ai_key', __( 'Add your own image provider key in the AI Assistant settings first.', 'ux-studio' ), array( 'status' => 503 ) );
		}
		try {
			$made = ( new ImageService() )->generate(
				array(
					'prompt'       => mb_substr( $prompt, 0, 1000 ),
					'aspect_ratio' => '16:9',
				),
				'post' === $type ? (int) $id : 0
			);
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'uxstudio_seo_og_ai', $e->getMessage(), array( 'status' => $e->getCode() ?: 502 ) );
		}
		Meta::update( $type, (int) $id, array( 'og' => array( 'image_id' => (int) $made['attachment_id'] ) ), 'ai' );
		OgImages::build( $ref );
		return $this->ok( OgImages::explain( $ref ), array( 'cost_usd' => $made['cost_usd'] ) );
	}

	public function overview() {
		list( $app_id ) = Refresh::keys();
		$legacy         = Refresh::legacy();
		$state          = Refresh::state();
		return $this->ok(
			array(
				'has_keys'  => '' !== $app_id,
				'fonts'     => array(
					'supported' => Fonts::supported(),
					'found'     => '' !== Fonts::path( (int) Config::get( 'social.template.font_id', 0 ) ),
				),
				'engine'    => Derivative::has_gd() ? 'gd' : ( Derivative::has_imagick() ? 'imagick' : '' ),
				'ai'        => ImageService::has_key(),
				'queue'     => count( $state['items'] ),
				'legacy'    => array(
					'social' => $legacy['social'],
					'source' => $legacy['source'],
				),
				'sample'    => 'home:0',
			)
		);
	}

	public function keys( WP_REST_Request $request ) {
		$app_id = (string) preg_replace( '/\D/', '', (string) $request->get_param( 'app_id' ) );
		$secret = trim( (string) $request->get_param( 'app_secret' ) );
		if ( '' !== $app_id ) {
			$saved = Config::update( 'social', array( 'facebook_app_id' => $app_id ) );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		if ( '' !== $secret ) {
			Security::store_secret( Refresh::SECRET, $secret );
		}
		list( $id, $stored ) = Refresh::keys();
		$check               = FacebookScraper::verify( $id, $stored );
		return is_wp_error( $check ) ? $check : $this->ok( $check );
	}

	/** Move Indexing & Sharing from the Network app to the site's own keys. */
	public function switch_own() {
		list( $app_id, $secret ) = Refresh::keys();
		$modules                 = Plugin::instance()->modules ?? null;
		$module                  = null !== $modules && in_array( 'indexing-notice', $modules->enabled_ids(), true ) ? $modules->instance( 'indexing-notice' ) : null;
		if ( ! $module ) {
			return new WP_Error( 'uxstudio_seo_no_sharing', __( 'Indexing & Sharing is not switched on.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		if ( '' === $app_id ) {
			return new WP_Error( 'uxstudio_seo_no_keys', __( 'Save your Facebook app ID and app secret first.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$module->save_settings(
			array_merge(
				$module->settings_values(),
				array(
					'social_key_source'    => 'own',
					'social_fb_app_id'     => $app_id,
					'social_fb_app_secret' => $secret,
				)
			)
		);
		return $this->overview();
	}

	public function bulk( WP_REST_Request $request ) {
		Refresh::sweep( (bool) $request->get_param( 'missing' ) );
		return $this->ok( array( 'queued' => true ) );
	}
}
