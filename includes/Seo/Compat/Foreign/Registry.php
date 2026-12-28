<?php
/**
 * SEO plugins besides Rank Math and Yoast.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

defined( 'ABSPATH' ) || exit;

final class Registry {

	/** @var array<string, class-string<ForeignPlugin>> */
	public const PLUGINS = array(
		'aioseo'            => Aioseo::class,
		'seopress'          => Seopress::class,
		'the-seo-framework' => SeoFramework::class,
		'slim-seo'          => SlimSeo::class,
		'smartcrawl'        => Smartcrawl::class,
		'squirrly'          => Squirrly::class,
	);

	/** @return class-string<ForeignPlugin>|null */
	public static function get( string $id ): ?string {
		return self::PLUGINS[ $id ] ?? null;
	}
}
