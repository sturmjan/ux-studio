<?php
/**
 * The SEO Framework.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

defined( 'ABSPATH' ) || exit;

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

	public static function convert( string $text, array &$unknown, array &$differs ): string {
		return $text;
	}
}
