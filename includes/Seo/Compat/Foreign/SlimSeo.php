<?php
/**
 * Slim SEO.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

defined( 'ABSPATH' ) || exit;

final class SlimSeo extends ForeignPlugin {

	public static function id(): string {
		return 'slim-seo';
	}

	public static function hook_prefix(): string {
		return 'slim_seo_';
	}

	public static function calls(): string {
		return '/(?<![A-Za-z0-9_>:\$\'"])(slim_seo(?:_[a-z0-9_]+)?)\\s*\\(/';
	}

	public static function convert( string $text, array &$unknown, array &$differs ): string {
		return $text;
	}
}
