<?php
/**
 * All in One SEO.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

use UxStudio\Seo\Breadcrumbs\Render;
use UxStudio\Seo\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Variables are `#name`, `#custom_field-x` and `#tax_name-x`. Blocks with their HTML saved in the content only need to
 * be registered.
 */
final class Aioseo extends ForeignPlugin {

	/** Set at the switch when the Pro version was in use: only Pro printed FAQPage data for its FAQ block. */
	public const FAQ_OPTION = 'uxstudio_seo_aioseo_faq';

	private const MAP = array(
		'post_title'             => 'title',
		'parent_title'           => 'parent_title',
		'site_title'             => 'sitename',
		'blog_title'             => 'sitename',
		'tagline'                => 'sitedesc',
		'site_description'       => 'sitedesc',
		'blog_description'       => 'sitedesc',
		'separator_sa'           => 'sep',
		'post_excerpt'           => 'excerpt',
		'post_excerpt_only'      => 'excerpt_only',
		'categories'             => 'categories',
		'category'               => 'category',
		'taxonomy_title'         => 'term',
		'taxonomy_description'   => 'term_description',
		'post_date'              => 'date',
		'post_modified_date'     => 'modified',
		'post_year'              => 'date(Y)',
		'post_month'             => 'date(F)',
		'post_day'               => 'date(j)',
		'archive_date'           => 'date',
		'archive_title'          => 'title',
		'current_date'           => 'currentdate',
		'current_day'            => 'currentdate(d)',
		'current_month'          => 'currentmonth',
		'current_year'           => 'currentyear',
		'search_term'            => 'search_query',
		'author_name'            => 'name',
		'author_bio'             => 'user_description',
		'page_number'            => 'pagenumber',
		'permalink'              => 'url',
		'featured_image_url'     => 'post_thumbnail',
		// Links used in the text of feed items.
		'post_link'              => 'postlink',
		'author_link'            => 'authorlink',
		'site_link'              => 'bloglink',
		'blog_link'              => 'bloglink',
	);

	/** Variables whose value is a little different. */
	private const DIFFERS = array(
		'post_content'            => 'excerpt',
		'attachment_caption'      => 'excerpt_only',
		'attachment_description'  => 'excerpt',
	);

	/** Variables of the plugin without a counterpart (names with an underscore are counted anyway). */
	private const MISSING = array( 'description' );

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
		if ( false === strpos( $text, '#' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			// Not after "&": "&#35;" is an entity. A name starts with a letter, so "#1" and colours stay.
			'/(?<!&)#(?:(custom_field|tax_name)-([A-Za-z0-9_\-]+)|([A-Za-z][A-Za-z0-9_]*))/i',
			static function ( array $m ) use ( &$unknown, &$differs ): string {
				if ( '' !== $m[1] ) {
					return '%' . ( 'custom_field' === strtolower( $m[1] ) ? 'customfield' : 'customterm' ) . '(' . $m[2] . ')%';
				}
				$name = strtolower( $m[3] );
				if ( isset( self::MAP[ $name ] ) ) {
					return '%' . self::MAP[ $name ] . '%';
				}
				if ( isset( self::DIFFERS[ $name ] ) ) {
					self::count( $differs, $m[0] );
					return '%' . self::DIFFERS[ $name ] . '%';
				}
				// Anything else is most likely a hashtag.
				if ( str_contains( $name, '_' ) || in_array( $name, self::MISSING, true ) ) {
					self::count( $unknown, $m[0] );
				}
				return $m[0];
			},
			$text
		);
	}

	public static function functions(): array {
		return array( 'aioseo_breadcrumbs', 'aioseo_html_sitemap' );
	}

	public static function register(): void {
		if ( ! function_exists( 'aioseo_breadcrumbs' ) ) {
			require __DIR__ . '/aioseo-functions.php';
		}
		foreach ( array( 'aioseo_breadcrumbs' => 'breadcrumbs', 'aioseo_html_sitemap' => 'html_sitemap' ) as $code => $method ) {
			if ( ! shortcode_exists( $code ) ) {
				add_shortcode( $code, array( self::class, $method ) );
			}
		}
		$registry = \WP_Block_Type_Registry::get_instance();
		$blocks   = array(
			'aioseo/breadcrumbs'       => 'breadcrumbs',
			'aioseo/html-sitemap'      => 'html_sitemap',
			'aioseo/table-of-contents' => 'toc',
			'aioseo/faq'               => 'faq',
			'aioseo/key-points'        => '',
			'aioseo/ai-assistant'      => '',
		);
		foreach ( $blocks as $name => $method ) {
			if ( ! $registry->is_registered( $name ) ) {
				register_block_type( $name, '' === $method ? array() : array( 'render_callback' => array( self::class, $method ) ) );
			}
		}
		if ( get_option( self::FAQ_OPTION ) ) {
			add_filter( 'uxstudio_seo_schema_graph', array( self::class, 'schema_graph' ), 21, 2 );
		}
	}

	public static function breadcrumbs(): string {
		return Render::html( Context::current() );
	}

	public static function html_sitemap(): string {
		return (string) apply_filters( 'uxstudio_seo_html_sitemap', '' );
	}

	/** The saved HTML, unless the block is hidden. */
	public static function faq( $attributes, $content = '' ): string {
		return true === ( $attributes['hidden'] ?? false ) ? '' : (string) $content;
	}

	/** Drawn from the headings kept in the attributes. */
	public static function toc( $attributes ): string {
		$list = self::headings( (array) ( $attributes['headings'] ?? array() ), 'ol' === ( $attributes['listStyle'] ?? '' ) ? 'ol' : 'ul' );
		if ( '' === $list ) {
			return '';
		}
		$class = trim( 'wp-block-aioseo-table-of-contents ' . (string) ( $attributes['className'] ?? '' ) );
		return '<div class="' . esc_attr( $class ) . '">' . $list . '</div>';
	}

	private static function headings( array $headings, string $tag ): string {
		$out = '';
		foreach ( $headings as $heading ) {
			if ( ! is_array( $heading ) || ! empty( $heading['hidden'] ) ) {
				continue;
			}
			$text = (string) ( ! empty( $heading['editedContent'] ) ? $heading['editedContent'] : ( $heading['content'] ?? '' ) );
			$out .= '<li><a class="aioseo-toc-item" href="#' . esc_attr( (string) ( $heading['anchor'] ?? '' ) ) . '">' . esc_html( $text ) . '</a>'
				. self::headings( (array) ( $heading['headings'] ?? array() ), $tag ) . '</li>';
		}
		return '' === $out ? '' : '<' . $tag . '>' . $out . '</' . $tag . '>';
	}

	/**
	 * @param mixed $graph   Graph of the schema part.
	 * @param mixed $context Page.
	 * @return mixed
	 */
	public static function schema_graph( $graph, $context = null ) {
		if ( ! $context instanceof Context || ! $context->object instanceof \WP_Post || '' !== (string) $context->object->post_password
			|| ! str_contains( (string) $context->object->post_content, '<!-- wp:aioseo/faq' ) ) {
			return $graph;
		}
		$questions = self::questions( parse_blocks( (string) $context->object->post_content ) );
		if ( ! $questions ) {
			return $graph;
		}
		$graph = (array) $graph;
		foreach ( $graph as $i => $node ) {
			if ( 'FAQPage' === ( $node['@type'] ?? '' ) ) {
				$graph[ $i ]['mainEntity'] = array_merge( (array) ( $node['mainEntity'] ?? array() ), $questions );
				return $graph;
			}
		}
		$graph[] = array( '@type' => 'FAQPage', 'mainEntity' => $questions );
		return $graph;
	}

	/**
	 * @param array $blocks Parsed blocks.
	 * @return array<int, array<string, mixed>>
	 */
	public static function questions( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( 'aioseo/faq' !== ( $block['blockName'] ?? '' ) ) {
				$out = array_merge( $out, self::questions( (array) ( $block['innerBlocks'] ?? array() ) ) );
				continue;
			}
			$a = (array) ( $block['attrs'] ?? array() );
			if ( true === ( $a['hidden'] ?? false ) ) {
				continue;
			}
			$html     = self::html_of( $block );
			$question = (string) ( $a['question'] ?? '' );
			if ( '' === $question && preg_match( '#<([a-z0-9]+)[^>]*class="[^"]*aioseo-faq-block-question[^"]*"[^>]*>(.*?)</\1>#is', $html, $m ) ) {
				$question = $m[2];
			}
			$answer   = preg_match( '#<div[^>]*class="[^"]*aioseo-faq-block-answer[^"]*"[^>]*>(.*)#is', $html, $m ) ? $m[1] : '';
			$question = trim( wp_strip_all_tags( $question ) );
			$answer   = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $answer ) ) );
			if ( '' !== $question && '' !== $answer ) {
				$out[] = array( '@type' => 'Question', 'name' => $question, 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $answer ) );
			}
		}
		return $out;
	}

	private static function html_of( array $block ): string {
		$html  = '';
		$inner = (array) ( $block['innerBlocks'] ?? array() );
		$next  = 0;
		foreach ( (array) ( $block['innerContent'] ?? array( $block['innerHTML'] ?? '' ) ) as $chunk ) {
			$html .= is_string( $chunk ) ? $chunk : self::html_of( (array) ( $inner[ $next++ ] ?? array() ) );
		}
		return $html;
	}
}
