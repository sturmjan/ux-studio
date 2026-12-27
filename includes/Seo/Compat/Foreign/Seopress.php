<?php
/**
 * SEOPress.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

defined( 'ABSPATH' ) || exit;

final class Seopress extends ForeignPlugin {

	public static function id(): string {
		return 'seopress';
	}

	public static function hook_prefix(): string {
		return 'seopress_';
	}

	public static function calls(): string {
		return '/(?<![A-Za-z0-9_>:\$\'"])(seopress_[a-z0-9_]+)\\s*\\(/';
	}

	public static function convert( string $text, array &$unknown, array &$differs ): string {
		return $text;
	}
}
