<?php
/**
 * All in One SEO.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

defined( 'ABSPATH' ) || exit;

final class Aioseo extends ForeignPlugin {

	public static function id(): string {
		return 'aioseo';
	}

	public static function hook_prefix(): string {
		return '(?:aioseo|aioseop)_';
	}

	public static function calls(): string {
		return '/(?<![A-Za-z0-9_>:\$\'"])(aioseo(?:_[a-z0-9_]+)?)\\s*\\(/';
	}

	public static function convert( string $text, array &$unknown, array &$differs ): string {
		return $text;
	}
}
