<?php
/**
 * Coexistence with other SEO plugins.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * While another SEO plugin is active, no SEO part prints anything on the public site.
 */
final class Coexist {

	/** '' | rank-math | yoast | aioseo | seopress */
	public static function other_plugin(): string {
		if ( class_exists( 'RankMath', false ) || defined( 'RANK_MATH_VERSION' ) ) {
			return 'rank-math';
		}
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return 'aioseo';
		}
		if ( defined( 'SEOPRESS_VERSION' ) ) {
			return 'seopress';
		}
		return '';
	}

	/** May the SEO parts print on the public site? */
	public static function output_allowed(): bool {
		return (bool) apply_filters( 'uxstudio_seo_output_allowed', '' === self::other_plugin() );
	}
}
