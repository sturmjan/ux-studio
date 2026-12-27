<?php
/**
 * Squirrly SEO.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

defined( 'ABSPATH' ) || exit;

final class Squirrly extends ForeignPlugin {

	public static function id(): string {
		return 'squirrly';
	}

	public static function hook_prefix(): string {
		return 'sq_';
	}

	public static function calls(): string {
		return '/(?<![A-Za-z0-9_>:\$\'"])(sq_[a-z0-9_]+)\\s*\\(/';
	}

	public static function convert( string $text, array &$unknown, array &$differs ): string {
		return $text;
	}
}
