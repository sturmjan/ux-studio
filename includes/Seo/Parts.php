<?php
/**
 * Registry of the parts of the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Every part of the contract is listed here. A part whose class file does not exist yet is skipped, so adding
 * a part means adding its file (one line here already points to it).
 */
final class Parts {

	/** @var array<string, bool> Parts booted in this request. */
	private static array $booted = array();

	/**
	 * @return array<string, array{class:string,default:bool,front:bool}>
	 */
	public static function all(): array {
		$ns = 'UxStudio\\Seo\\';
		return array(
			'meta'        => array( 'class' => $ns . 'Head\\MetaPart', 'default' => true, 'front' => true ),
			'social'      => array( 'class' => $ns . 'Social\\SocialPart', 'default' => true, 'front' => true ),
			'sitemap'     => array( 'class' => $ns . 'Sitemap\\SitemapPart', 'default' => true, 'front' => true ),
			'urls'        => array( 'class' => $ns . 'Urls\\UrlsPart', 'default' => false, 'front' => true ),
			'breadcrumbs' => array( 'class' => $ns . 'Breadcrumbs\\BreadcrumbsPart', 'default' => true, 'front' => true ),
			'schema'      => array( 'class' => $ns . 'Schema\\SchemaPart', 'default' => true, 'front' => true ),
			'images'      => array( 'class' => $ns . 'Images\\ImagesPart', 'default' => false, 'front' => true ),
			'links'       => array( 'class' => $ns . 'Links\\LinksPart', 'default' => false, 'front' => true ),
			'local'       => array( 'class' => $ns . 'Local\\LocalPart', 'default' => false, 'front' => true ),
			'woo'         => array( 'class' => $ns . 'Woo\\WooPart', 'default' => false, 'front' => true ),
			'news'        => array( 'class' => $ns . 'News\\NewsPart', 'default' => false, 'front' => true ),
			'video'       => array( 'class' => $ns . 'Video\\VideoPart', 'default' => false, 'front' => true ),
			'stats'       => array( 'class' => $ns . 'Stats\\StatsPart', 'default' => false, 'front' => false ),
			'ai'          => array( 'class' => $ns . 'Ai\\AiPart', 'default' => false, 'front' => false ),
			'compat'      => array( 'class' => $ns . 'Compat\\CompatPart', 'default' => true, 'front' => true ),
			'editor'      => array( 'class' => $ns . 'Editor\\EditorPart', 'default' => true, 'front' => false ),
			'tools'       => array( 'class' => $ns . 'Tools\\ToolsPart', 'default' => true, 'front' => false ),
		);
	}

	/**
	 * Is the part switched on (stored switch, else its default)?
	 *
	 * @param string $id Part id.
	 */
	public static function enabled( string $id ): bool {
		$all = self::all();
		return isset( $all[ $id ] ) && (bool) Config::runtime( 'parts.' . $id, $all[ $id ]['default'] );
	}

	/**
	 * Does the class of the part exist?
	 *
	 * @param string $id Part id.
	 */
	public static function available( string $id ): bool {
		$all = self::all();
		return isset( $all[ $id ] ) && class_exists( $all[ $id ]['class'] );
	}

	/**
	 * Boot every switched-on part (each one once per request).
	 *
	 * @param bool $front_only Only parts that work on the public site.
	 */
	public static function boot( bool $front_only = false ): void {
		foreach ( self::all() as $id => $part ) {
			if ( isset( self::$booted[ $id ] ) || ( $front_only && ! $part['front'] ) || ! self::enabled( $id ) || ! self::available( $id ) ) {
				continue;
			}
			self::$booted[ $id ] = true;
			$part['class']::boot();
		}
	}
}
