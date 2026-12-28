<?php
/**
 * The AI part of the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

use UxStudio\Seo\Part;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Rest\AiController;

defined( 'ABSPATH' ) || exit;

final class AiPart implements Part {

	public static function boot(): void {
		Queue::handler( Jobs::QUEUE_JOB, array( Jobs::class, 'run' ), 5 );
		add_filter( 'uxstudio_mcp_abilities', array( Abilities::class, 'definitions' ) );
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'settings' ), 10, 2 );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
	}

	public static function rest(): void {
		( new AiController() )->register_routes();
	}

	public static function settings( array $fields, string $section ): array {
		if ( 'ai' !== $section ) {
			return $fields;
		}
		return array(
			array(
				'key'     => 'price_input',
				'type'    => 'number',
				'label'   => __( 'Price of a million input tokens (USD)', 'ux-studio' ),
				'default' => 3,
				'min'     => 0,
				'max'     => 1000,
			),
			array(
				'key'     => 'price_output',
				'type'    => 'number',
				'label'   => __( 'Price of a million output tokens (USD)', 'ux-studio' ),
				'default' => 15,
				'min'     => 0,
				'max'     => 1000,
			),
		);
	}
}
