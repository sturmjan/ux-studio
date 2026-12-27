<?php
/**
 * What the site itself uses of the old SEO plugin: hooks and functions in the theme and mu-plugins.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Compat\Foreign\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * A text scan, run by the migration (never on a public request). Nothing is executed.
 */
final class Usage {

	/** Result of the scan, read by CompatPart (autoloaded, small). */
	public const OPTION = 'uxstudio_seo_compat';

	private const MAX_FILES = 2000;
	private const MAX_BYTES = 1048576;

	/** Template functions CompatPart declares. */
	public const FUNCTIONS = array( 'rank_math_the_breadcrumbs', 'rank_math_get_breadcrumbs', 'yoast_breadcrumb' );

	/**
	 * @param string   $flavor VariableConverter::RANK_MATH, YOAST or an id of Foreign\Registry.
	 * @param string[] $dirs   Directories (default: child theme, parent theme, mu-plugins).
	 * @return array{origin:string,hooks:array<string,string>,unsupported:array<string,string>}
	 *         hooks / unsupported: name => first file that uses it (relative).
	 */
	public static function scan( string $flavor, ?array $dirs = null ): array {
		if ( null === $dirs ) {
			$dirs = array();
			if ( function_exists( 'get_stylesheet_directory' ) ) {
				$dirs = array( get_stylesheet_directory(), get_template_directory() );
			}
			if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
				$dirs[] = WPMU_PLUGIN_DIR;
			}
		}
		$yoast = VariableConverter::YOAST === $flavor;
		$hooks = $yoast
			? '/\b(?:add_filter|add_action|remove_filter|remove_action|has_filter)\s*\(\s*[\'"]((?:wpseo|yoast)[A-Za-z0-9_\/\-]*)[\'"]/'
			: '/\b(?:add_filter|add_action|remove_filter|remove_action|has_filter)\s*\(\s*[\'"](rank_math[A-Za-z0-9_\/\-]*)[\'"]/';
		$calls = $yoast
			? '/(?<![A-Za-z0-9_>:\$\'"])((?:yoast|wpseo)_[a-z0-9_]+)\s*\(|\b(WPSEO_[A-Za-z0-9_]+)::|\b(YoastSEO)\s*\(/'
			: '/(?<![A-Za-z0-9_>:\$\'"])(rank_math(?:_[a-z0-9_]+)?)\s*\(|\b(RankMath\\\\[A-Za-z0-9_\\\\]+)::/';
		$known   = self::FUNCTIONS;
		$foreign = Registry::get( $flavor );
		if ( $foreign ) {
			$hooks = '/\b(?:add_filter|add_action|remove_filter|remove_action|has_filter)\s*\(\s*[\'"](' . $foreign::hook_prefix() . '[A-Za-z0-9_\/\-]*)[\'"]/';
			$calls = $foreign::calls();
			$known = $foreign::functions();
		}

		$found = array(
			'origin'      => $flavor,
			'hooks'       => array(),
			'unsupported' => array(),
		);
		$files = 0;
		foreach ( array_unique( $dirs ) as $dir ) {
			if ( ! is_string( $dir ) || ! is_dir( $dir ) ) {
				continue;
			}
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
					static fn ( \SplFileInfo $f ): bool => ! $f->isLink() && ! ( $f->isDir() && in_array( $f->getFilename(), array( 'node_modules', 'vendor' ), true ) )
				)
			);
			foreach ( $iterator as $file ) {
				if ( 'php' !== strtolower( $file->getExtension() ) || $file->getSize() > self::MAX_BYTES ) {
					continue;
				}
				if ( ++$files > self::MAX_FILES ) {
					break 2;
				}
				$code  = (string) file_get_contents( $file->getPathname() );
				$short = basename( $dir ) . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) ) );
				if ( preg_match_all( $hooks, $code, $m ) ) {
					foreach ( $m[1] as $name ) {
						if ( isset( Filters::MAP[ $name ] ) ) {
							$found['hooks'][ $name ] ??= $short;
						} else {
							$found['unsupported'][ $name ] ??= $short;
						}
					}
				}
				if ( preg_match_all( $calls, $code, $m, PREG_SET_ORDER ) ) {
					foreach ( $m as $match ) {
						$name = (string) end( $match );
						// Own declarations of a theme (function yoast_...) are not calls into the plugin.
						if ( ! in_array( $name, $known, true ) && false === strpos( $code, 'function ' . $name ) ) {
							$found['unsupported'][ $name ] ??= $short;
						}
					}
				}
			}
		}
		return $found;
	}
}
