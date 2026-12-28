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

	/** '' | rank-math | yoast | an id of Compat\Foreign\Registry */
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
		if ( defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
			return 'the-seo-framework';
		}
		if ( defined( 'SLIM_SEO_VER' ) ) {
			return 'slim-seo';
		}
		if ( defined( 'SMARTCRAWL_VERSION' ) ) {
			return 'smartcrawl';
		}
		if ( defined( 'SQ_VERSION' ) ) {
			return 'squirrly';
		}
		return '';
	}

	/** May the SEO parts print on the public site? */
	public static function output_allowed(): bool {
		return (bool) apply_filters( 'uxstudio_seo_output_allowed', '' === self::other_plugin() );
	}
}
