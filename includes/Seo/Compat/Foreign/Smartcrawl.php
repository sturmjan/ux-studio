<?php
/**
 * SmartCrawl.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

use UxStudio\Seo\Breadcrumbs\Render;

defined( 'ABSPATH' ) || exit;

/**
 * SmartCrawl variables are `%%name%%`, plus `%%cf_<field>%%`, `%%ct_<taxonomy>%%` and `%%ct_desc_<taxonomy>%%`. The
 * free plugin has no FAQ or table of contents blocks; content only holds the breadcrumb shortcodes, themes may call
 * the breadcrumb functions.
 */
final class Smartcrawl extends ForeignPlugin {

	/** SmartCrawl name => ours. */
	private const MAP = array(
		'sep'                  => 'sep',
		'sitename'             => 'sitename',
		'sitedesc'             => 'sitedesc',
		'title'                => 'title',
		'excerpt'              => 'excerpt',
		'excerpt_only'         => 'excerpt_only',
		'id'                   => 'id',
		'name'                 => 'name',
		'userid'               => 'userid',
		'user_description'     => 'user_description',
		'date'                 => 'date',
		'modified'             => 'modified(Y-m-d H:i:s)',
		'currentdate'          => 'currentdate',
		'currentmonth'         => 'currentmonth',
		'currentyear'          => 'currentyear',
		'currenttime'          => 'currenttime',
		'term_title'           => 'term',
		'term_description'     => 'term_description',
		'category_description' => 'term_description',
		'tag_description'      => 'term_description',
		'original-title'       => 'title',
		'searchphrase'         => 'search_query',
		'pt_single'            => 'pt_single',
		'pt_plural'            => 'pt_plural',
	);

	/** Mapped to something that does not print quite the same. */
	private const DIFFERS = array(
		'category'         => 'category',
		'tag'              => 'tag',
		'caption'          => 'excerpt_only',
		'archive-title'    => 'title',
		'page'             => 'page',
		'spell_page'       => 'page',
		'pagenumber'       => 'pagenumber',
		'spell_pagenumber' => 'pagenumber',
		'pagetotal'        => 'pagetotal',
		'spell_pagetotal'  => 'pagetotal',
	);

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
		if ( false === strpos( $text, '%%' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/%%([A-Za-z][A-Za-z0-9_\-]*)%%/',
			static function ( array $m ) use ( &$unknown, &$differs ): string {
				$name = strtolower( $m[1] );
				// ct_desc_ before ct_, otherwise "desc_<taxonomy>" would be taken for a taxonomy.
				foreach ( array( 'ct_desc_' => 'customterm_desc', 'ct_' => 'customterm', 'cf_' => 'customfield' ) as $prefix => $target ) {
					if ( str_starts_with( $name, $prefix ) && strlen( $name ) > strlen( $prefix ) ) {
						if ( 'cf_' !== $prefix ) {
							self::count( $differs, $m[0] );
						}
						// Field and taxonomy names keep their case.
						return '%' . $target . '(' . substr( $m[1], strlen( $prefix ) ) . ')%';
					}
				}
				if ( isset( self::MAP[ $name ] ) ) {
					return '%' . self::MAP[ $name ] . '%';
				}
				if ( isset( self::DIFFERS[ $name ] ) ) {
					self::count( $differs, $m[0] );
					return '%' . self::DIFFERS[ $name ] . '%';
				}
				self::count( $unknown, $m[0] );
				return $m[0];
			},
			$text
		);
	}

	public static function functions(): array {
		return array( 'smartcrawl_breadcrumbs', 'smartcrawl_breadcrumb' );
	}

	public static function register(): void {
		foreach ( self::functions() as $code ) {
			if ( ! shortcode_exists( $code ) ) {
				add_shortcode( $code, array( self::class, 'breadcrumbs' ) );
			}
		}
		require_once __DIR__ . '/smartcrawl-functions.php';
		uxstudio_seo_smartcrawl_functions();
	}

	/**
	 * @param array|string $atts before, after.
	 */
	public static function breadcrumbs( $atts = array() ): string {
		$atts = (array) $atts;
		$html = Render::html();
		return '' === $html ? '' : wp_kses_post( (string) ( $atts['before'] ?? '' ) ) . $html . wp_kses_post( (string) ( $atts['after'] ?? '' ) );
	}
}
