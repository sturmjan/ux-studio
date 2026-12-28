<?php
/**
 * Slim SEO.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

use UxStudio\Seo\Breadcrumbs\Render;
use UxStudio\Seo\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Templates use `{{ object.property }}`. The public surface is the [slim_seo_breadcrumbs] shortcode and the
 * slim-seo/breadcrumbs block, both kept working; the plugin has no template functions.
 */
final class SlimSeo extends ForeignPlugin {

	/** Variables with an equivalent. */
	private const MAP = array(
		'sep'                       => '%sep%',
		'page'                      => '%page%',
		'site.title'                => '%sitename%',
		'site.description'          => '%sitedesc%',
		'post.title'                => '%title%',
		'post.excerpt'              => '%excerpt_only%',
		'post.auto_description'     => '%excerpt%',
		'post.content'              => '%excerpt%',
		'post.date'                 => '%date%',
		'post.modified_date'        => '%modified%',
		'post.thumbnail'            => '%post_thumbnail%',
		'post.tags'                 => '%tags%',
		'post.categories'           => '%categories%',
		'term.name'                 => '%term%',
		'term.description'          => '%term_description%',
		'term.auto_description'     => '%term_description%',
		'post_type.labels.singular' => '%pt_single%',
		'post_type.labels.plural'   => '%pt_plural%',
		'author.display_name'       => '%name%',
		'author.description'        => '%user_description%',
		'author.auto_description'   => '%user_description%',
		'current.year'              => '%currentyear%',
		'current.month'             => '%currentdate(m)%',
	);

	/** Mapped, but the printed value is not quite the same. */
	private const DIFFERS = array( 'page', 'post.content', 'term.description' );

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
		// What already looks like one of our variables would be replaced from now on.
		SeoFramework::convert( $text, $unknown, $differs );
		if ( false === strpos( $text, '{{' ) ) {
			return $text;
		}
		$out = (string) preg_replace_callback(
			'/\{\{\s*([^}\s]+?)\s*\}\}/u',
			static function ( array $m ) use ( &$unknown, &$differs ): string {
				$name = $m[1];
				$to   = self::MAP[ $name ] ?? null;
				if ( null === $to && preg_match( '/^post\.custom_field\.([A-Za-z0-9\-][A-Za-z0-9_\-]*)$/', $name, $field ) ) {
					$to = '%customfield(' . $field[1] . ')%';
				} elseif ( null === $to && preg_match( '/^post\.tax\.([A-Za-z0-9_\-]+)$/', $name, $tax ) ) {
					// All terms are printed by the old plugin, we have the primary one.
					self::count( $differs, $m[0] );
					return '%customterm(' . $tax[1] . ')%';
				}
				if ( null === $to ) {
					self::count( $unknown, $m[0] );
					return $m[0];
				}
				if ( in_array( $name, self::DIFFERS, true ) ) {
					self::count( $differs, $m[0] );
				}
				return $to;
			},
			$text
		);
		// %page% brings its own separator.
		return (string) preg_replace( '/%sep%\s*(?=%page%)/', '', $out );
	}

	public static function register(): void {
		if ( ! shortcode_exists( 'slim_seo_breadcrumbs' ) ) {
			add_shortcode( 'slim_seo_breadcrumbs', array( self::class, 'breadcrumbs' ) );
		}
		if ( ! \WP_Block_Type_Registry::get_instance()->is_registered( 'slim-seo/breadcrumbs' ) ) {
			register_block_type( 'slim-seo/breadcrumbs', array( 'render_callback' => array( self::class, 'breadcrumbs' ) ) );
		}
	}

	/** Breadcrumbs with the attributes of the old shortcode and block. */
	public static function breadcrumbs( $atts = array() ): string {
		$atts   = is_array( $atts ) ? $atts : array();
		$label  = (string) ( $atts['label_home'] ?? '' );
		$rename = static function ( $items ) use ( $label ) {
			if ( isset( $items[0]['label'] ) ) {
				$items[0]['label'] = $label;
			}
			return $items;
		};
		if ( '' !== $label ) {
			add_filter( 'uxstudio_seo_breadcrumbs', $rename );
		}
		$html = Render::html( Context::current() );
		if ( '' !== $label ) {
			remove_filter( 'uxstudio_seo_breadcrumbs', $rename );
		}
		if ( in_array( $atts['display_current'] ?? true, array( false, 'false', '0' ), true ) ) {
			$html = (string) preg_replace( '#(?:<span class="uxs-breadcrumbs__sep"[^>]*>[^<]*</span>)?</li><li aria-current="page">[^<]*</li>#', '</li>', $html );
		}
		if ( isset( $atts['separator'] ) ) {
			$separator = esc_html( html_entity_decode( (string) $atts['separator'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$html      = (string) preg_replace_callback(
				'#(<span class="uxs-breadcrumbs__sep"[^>]*>)[^<]*(</span>)#',
				static fn ( array $m ): string => $m[1] . $separator . $m[2],
				$html
			);
		}
		return $html;
	}
}
