<?php
/**
 * The SEO Framework.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

use UxStudio\Seo\Variables;

defined( 'ABSPATH' ) || exit;

/**
 * Has no template variables, no shortcodes and no blocks: the only thing a theme calls for output is
 * tsf_breadcrumb().
 */
final class SeoFramework extends ForeignPlugin {

	public static function id(): string {
		return 'the-seo-framework';
	}

	public static function hook_prefix(): string {
		return 'the_seo_framework_';
	}

	public static function calls(): string {
		return '/(?<![A-Za-z0-9_>:\$\'"])(the_seo_framework|tsf(?:_[a-z0-9_]+)?)\\s*\\(/';
	}

	/**
	 * The text stays as it is. What happens to look like one of our variables is reported, because it would be
	 * replaced (or removed) from now on.
	 */
	public static function convert( string $text, array &$unknown, array &$differs ): string {
		if ( false !== strpos( $text, '%' ) && preg_match_all( '/(%%?)([a-zA-Z][a-zA-Z0-9_]*)(?:\((?:(?!\)%).)*\))?\1/u', $text, $matches, PREG_SET_ORDER ) ) {
			$known = array_column( Variables::list(), 'name' );
			foreach ( $matches as $match ) {
				// Bytes of an encoded address (%C5%99) are not variables.
				if ( preg_match( '/^%[0-9A-F]{2}%$/', $match[0] ) ) {
					continue;
				}
				if ( in_array( strtolower( $match[2] ), $known, true ) ) {
					self::count( $differs, $match[0] );
				} else {
					self::count( $unknown, $match[0] );
				}
			}
		}
		return $text;
	}

	public static function functions(): array {
		return array( 'tsf_breadcrumb' );
	}

	public static function register(): void {
		require_once __DIR__ . '/seo-framework-functions.php';
	}
}
