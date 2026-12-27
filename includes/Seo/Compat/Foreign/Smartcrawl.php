<?php
/**
 * SmartCrawl.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

defined( 'ABSPATH' ) || exit;

final class Smartcrawl extends ForeignPlugin {

	public static function id(): string {
		return 'smartcrawl';
	}

	public static function hook_prefix(): string {
		return '(?:wds|smartcrawl)[_-]';
	}

	public static function calls(): string {
		return '/(?<![A-Za-z0-9_>:\$\'"])((?:smartcrawl|wds)_[a-z0-9_]+)\\s*\\(/';
	}

	public static function convert( string $text, array &$unknown, array &$differs ): string {
		return $text;
	}
}
