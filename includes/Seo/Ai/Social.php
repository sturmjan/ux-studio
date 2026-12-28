<?php
/**
 * Calls into the sharing image and cache refresh parts, when they are there.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

use UxStudio\Modules\AiAssistant\ImageService;

defined( 'ABSPATH' ) || exit;

/**
 * Uses UxStudio\Seo\Social\OgImages and Refresh through class_exists guards.
 */
final class Social {

	private const OG      = 'UxStudio\\Seo\\Social\\OgImages';
	private const REFRESH = 'UxStudio\\Seo\\Social\\Refresh';

	/** Send the page to the networks and search engines again. */
	public static function refresh( string $type, int $id ): array {
		if ( ! class_exists( self::REFRESH ) ) {
			throw new AiError( 'unavailable', __( 'Refreshing social network caches is not available in this version.', 'ux-studio' ), 501 );
		}
		return (array) call_user_func( array( self::REFRESH, 'process' ), $type . ':' . $id, true, 'manual' );
	}

	/** Build the sharing image again after its source changed. */
	public static function rebuild( string $type, int $id ): bool {
		if ( ! class_exists( self::OG ) ) {
			return false;
		}
		$built = call_user_func( array( self::OG, 'build' ), $type . ':' . $id, true );
		if ( is_wp_error( $built ) ) {
			throw new AiError( 'og_failed', $built->get_error_message(), 500 );
		}
		if ( class_exists( self::REFRESH ) ) {
			call_user_func( array( self::REFRESH, 'request' ), $type . ':' . $id, 'save', 5 );
		}
		return true;
	}

	/**
	 * A new image from the site's own image provider, set as the sharing image.
	 *
	 * @return array{old:string,new:string}
	 */
	public static function generate_ai( string $type, int $id, string $prompt ): array {
		if ( ! class_exists( ImageService::class ) || ! ImageService::has_key() ) {
			throw new AiError( 'no_api_key', __( 'Add your own image provider key in the AI Assistant settings first.', 'ux-studio' ), 424 );
		}
		$prompt = '' !== trim( $prompt ) ? $prompt : Source::resolved( $type, $id )['title'];
		try {
			$made = ( new ImageService() )->generate(
				array(
					'prompt'       => mb_substr( $prompt, 0, 1000 ),
					'aspect_ratio' => '16:9',
				),
				'post' === $type ? $id : 0
			);
		} catch ( \RuntimeException $e ) {
			throw new AiError( 'og_failed', $e->getMessage(), 424 );
		}
		$old = Writer::read( $type, $id, 'og_image' );
		$new = Writer::write( $type, $id, 'og_image', (string) wp_json_encode( array( 'image_id' => (int) $made['attachment_id'] ) ) );
		self::rebuild( $type, $id );
		return array(
			'old' => $old,
			'new' => $new,
		);
	}
}
