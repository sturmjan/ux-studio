<?php
/**
 * [uxstudio_seo_score]: the score of a page on the public site.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * Attributes: `id` (default: the current content), `label`. Prints nothing for content without a score and for
 * content that is not public. The style is added only on pages that use the shortcode.
 */
final class ScoreShortcode {

	public const TAG = 'uxstudio_seo_score';

	private const STYLE = 'uxstudio-seo-score';

	private const CSS = '.uxs-score{display:inline-flex;align-items:center;gap:.4em;padding:.2em .6em;border:2px solid;border-radius:999px;font-weight:600;line-height:1.4}'
		. '.uxs-score--good{color:#137333}.uxs-score--fair{color:#8a5300}.uxs-score--poor{color:#b3261e}';

	public static function register(): void {
		add_shortcode( self::TAG, array( self::class, 'render' ) );
	}

	/** @param mixed $attributes Attributes of the shortcode. */
	public static function render( $attributes ): string {
		$attributes = shortcode_atts(
			array(
				'id'    => 0,
				'label' => __( 'SEO score', 'ux-studio' ),
			),
			(array) $attributes,
			self::TAG
		);
		$post = get_post( (int) $attributes['id'] ?: null );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== (string) $post->post_password || ! is_post_type_viewable( $post->post_type ) ) {
			return '';
		}
		$score = (int) Meta::get( 'post', (int) $post->ID )['score'];
		if ( $score <= 0 ) {
			return '';
		}
		wp_register_style( self::STYLE, false, array(), '1' );
		wp_add_inline_style( self::STYLE, self::CSS );
		wp_enqueue_style( self::STYLE );

		$level = $score >= 80 ? 'good' : ( $score >= 50 ? 'fair' : 'poor' );
		return '<span class="uxs-score uxs-score--' . $level . '">' . esc_html( (string) $attributes['label'] ) . ' <span>' . $score . ' / 100</span></span>';
	}
}
