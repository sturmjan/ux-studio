<?php
/**
 * SEOPress.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

use UxStudio\Seo\Breadcrumbs\Render;
use UxStudio\Seo\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Variables are `%%name%%`, `%%_cf_field%%` and `%%_ct_taxonomy%%`. The newer FAQ block saves its HTML in the content,
 * the legacy FAQ and the HTML sitemap block are drawn from their attributes.
 */
final class Seopress extends ForeignPlugin {

	/** Set at the switch when the paid version was in use: only it printed FAQPage data for the legacy block. */
	public const PRO_OPTION = 'uxstudio_seo_seopress_pro';

	private const MAP = array(
		'sep'                     => 'sep',
		'sitetitle'               => 'sitename',
		'sitename'                => 'sitename',
		'tagline'                 => 'sitedesc',
		'sitedesc'                => 'sitedesc',
		'title'                   => 'title',
		'post_title'              => 'title',
		'post_excerpt'            => 'excerpt',
		'excerpt'                 => 'excerpt',
		'post_thumbnail_url'      => 'post_thumbnail',
		'post_url'                => 'url',
		'post_date'               => 'date',
		'date'                    => 'date',
		'post_modified_date'      => 'modified',
		'post_author'             => 'name',
		'post_category'           => 'category',
		'post_tag'                => 'tag',
		'_category_title'         => 'term',
		'_category_description'   => 'term_description',
		'tag_title'               => 'term',
		'tag_description'         => 'term_description',
		'term_title'              => 'term',
		'term_description'        => 'term_description',
		'page'                    => 'page',
		'cpt_plural'              => 'pt_plural',
		'archive_title'           => 'title',
		'archive_date'            => 'date',
		'archive_date_day'        => 'date(j)',
		'archive_date_month'      => 'date(n)',
		'archive_date_month_name' => 'date(F)',
		'archive_date_year'       => 'date(Y)',
		'wc_single_cat'           => 'categories',
		'wc_single_tag'           => 'tags',
		'wc_single_short_desc'    => 'wc_shortdesc',
		'wc_single_price'         => 'wc_price',
		'wc_get_price'            => 'wc_price',
		'wc_sku'                  => 'wc_sku',
		'currentday'              => 'currentday',
		'currentmonth'            => 'currentmonth',
		'currentmonth_short'      => 'currentdate(M)',
		'currentmonth_num'        => 'currentdate(n)',
		'currentyear'             => 'currentyear',
		'currentdate'             => 'currentdate',
		'currenttime'             => 'currenttime',
		'author_bio'              => 'user_description',
		'target_keyword'          => 'focuskw',
		'max_pages'               => 'pagetotal',
	);

	/** Variables whose value is a little different. */
	private const DIFFERS = array(
		'post_content'            => 'excerpt',
		// The plugin printed the bare number from page 2 on, ours would print "1" on the first page.
		'current_pagination'      => 'page',
		'wc_single_price_exc_tax' => 'wc_price',
	);

	public static function id(): string {
		return 'seopress';
	}

	public static function hook_prefix(): string {
		return 'seopress_';
	}

	public static function calls(): string {
		return '/(?<![A-Za-z0-9_>:\$\'"])(seopress_[a-z0-9_]+)\\s*\\(/';
	}

	public static function convert( string $text, array &$unknown, array &$differs ): string {
		if ( false === strpos( $text, '%%' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/%%([A-Za-z_][A-Za-z0-9_\-]*)%%/',
			static function ( array $m ) use ( &$unknown, &$differs ): string {
				if ( preg_match( '/^_(cf|ct)_(.+)$/', $m[1], $custom ) ) {
					return '%' . ( 'cf' === $custom[1] ? 'customfield' : 'customterm' ) . '(' . $custom[2] . ')%';
				}
				// The plugin printed the searched phrase in quotes.
				if ( 'search_keywords' === $m[1] ) {
					return '"%search_query%"';
				}
				if ( isset( self::MAP[ $m[1] ] ) ) {
					return '%' . self::MAP[ $m[1] ] . '%';
				}
				if ( isset( self::DIFFERS[ $m[1] ] ) ) {
					self::count( $differs, $m[0] );
					return '%' . self::DIFFERS[ $m[1] ] . '%';
				}
				self::count( $unknown, $m[0] );
				return $m[0];
			},
			$text
		);
	}

	public static function functions(): array {
		return array( 'seopress_display_breadcrumbs' );
	}

	public static function register(): void {
		if ( ! function_exists( 'seopress_display_breadcrumbs' ) ) {
			require __DIR__ . '/seopress-functions.php';
		}
		foreach ( array( 'seopress_html_sitemap' => 'html_sitemap', 'seopress_preferred_source' => 'preferred_source' ) as $code => $method ) {
			if ( ! shortcode_exists( $code ) ) {
				add_shortcode( $code, array( self::class, $method ) );
			}
		}
		$registry = \WP_Block_Type_Registry::get_instance();
		$blocks   = array(
			'wpseopress/faq-block'        => 'legacy_faq',
			'wpseopress/faq-block-v2'     => 'faq',
			'wpseopress/faq-item'         => '',
			'wpseopress/sitemap'          => 'sitemap_block',
			'wpseopress/preferred-source' => 'preferred_source',
		);
		foreach ( $blocks as $name => $method ) {
			if ( ! $registry->is_registered( $name ) ) {
				register_block_type( $name, '' === $method ? array() : array( 'render_callback' => array( self::class, $method ) ) );
			}
		}
		add_filter( 'uxstudio_seo_schema_graph', array( self::class, 'schema_graph' ), 21, 2 );
	}

	public static function breadcrumbs(): string {
		return Render::html( Context::current() );
	}

	public static function html_sitemap(): string {
		return (string) apply_filters( 'uxstudio_seo_html_sitemap', '' );
	}

	public static function sitemap_block(): string {
		$html = self::html_sitemap();
		return '' === $html ? '' : '<div class="wp-block-wpseopress-sitemap">' . $html . '</div>';
	}

	/**
	 * Saved HTML of the block. Some versions left the structured data in it as visible text.
	 *
	 * @param mixed $attributes Attributes.
	 */
	public static function faq( $attributes, $content = '' ): string {
		return (string) preg_replace_callback(
			'/\{"@context"(?:[^{}]++|(\{(?:[^{}]++|(?1))*+\}))*+\}/',
			static function ( array $m ): string {
				$data = json_decode( $m[0], true );
				return 'FAQPage' === ( $data['@type'] ?? '' ) ? '' : $m[0];
			},
			(string) $content,
			1
		);
	}

	/**
	 * @param mixed $attributes Attributes.
	 */
	public static function legacy_faq( $attributes ): string {
		$a     = (array) $attributes;
		$tag   = in_array( $a['titleWrapper'] ?? 'p', array( 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div' ), true ) ? (string) ( $a['titleWrapper'] ?? 'p' ) : 'div';
		$list  = in_array( $a['listStyle'] ?? '', array( 'ul', 'ol' ), true ) ? (string) $a['listStyle'] : 'div';
		$item  = 'div' === $list ? 'div' : 'li';
		$items = '';
		foreach ( (array) ( $a['faqs'] ?? array() ) as $faq ) {
			if ( empty( $faq['question'] ) ) {
				continue;
			}
			$image = ! empty( $faq['image'] ) ? (string) wp_get_attachment_image( (int) $faq['image'], (string) ( $a['imageSize'] ?? 'thumbnail' ) ) : '';
			$items .= "<$item class=\"wpseopress-faq\"><$tag class=\"wpseopress-faq-question\">" . wp_kses_post( (string) $faq['question'] ) . "</$tag>"
				. '<div class="wpseopress-faq-answer">'
				. ( '' === $image ? '' : '<div class="wpseopress-faq-answer-image">' . $image . '</div>' )
				. ( empty( $faq['answer'] ) ? '' : '<p class="wpseopress-faq-answer-desc">' . wp_kses_post( (string) $faq['answer'] ) . '</p>' )
				. "</div></$item>";
		}
		return '' === $items ? '' : "<$list class=\"wp-block-wpseopress-faq-block wpseopress-faqs\">$items</$list>";
	}

	/**
	 * Button leading to the source preferences of Google.
	 *
	 * @param mixed $attributes Attributes of the block or shortcode.
	 */
	public static function preferred_source( $attributes = array() ): string {
		$a      = (array) $attributes;
		$domain = (string) ( ! empty( $a['domain'] ) ? $a['domain'] : wp_parse_url( home_url(), PHP_URL_HOST ) );
		$label  = (string) ( ! empty( $a['label'] ) ? $a['label'] : __( 'Add as a preferred source', 'ux-studio' ) );
		return '<p class="seopress-preferred-source"><a class="seopress-preferred-source__link" href="' . esc_url( 'https://www.google.com/preferences/source?q=' . rawurlencode( $domain ) ) . '" target="_blank" rel="noopener nofollow">' . esc_html( $label ) . '</a></p>';
	}

	/**
	 * @param mixed $graph   Graph of the schema part.
	 * @param mixed $context Page.
	 * @return mixed
	 */
	public static function schema_graph( $graph, $context = null ) {
		if ( ! $context instanceof Context || ! $context->object instanceof \WP_Post || '' !== (string) $context->object->post_password
			|| ! str_contains( (string) $context->object->post_content, '<!-- wp:wpseopress/faq' ) ) {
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
	 * Questions the plugin described as structured data.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array<int, array<string, mixed>>
	 */
	public static function questions( array $blocks ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			$name = $block['blockName'] ?? '';
			$a    = (array) ( $block['attrs'] ?? array() );
			if ( 'wpseopress/faq-block-v2' === $name ) {
				if ( $a['printSchema'] ?? true ) {
					foreach ( (array) ( $a['schema']['mainEntity'] ?? array() ) as $question ) {
						if ( is_array( $question ) ) {
							$out[] = $question;
						}
					}
				}
			} elseif ( 'wpseopress/faq-block' === $name ) {
				if ( ! empty( $a['showFAQScheme'] ) && ( $a['isProActive'] ?? (bool) get_option( self::PRO_OPTION ) ) ) {
					foreach ( (array) ( $a['faqs'] ?? array() ) as $faq ) {
						if ( ! empty( $faq['question'] ) ) {
							$out[] = array( '@type' => 'Question', 'name' => wp_strip_all_tags( (string) $faq['question'] ), 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => (string) ( $faq['answer'] ?? '' ) ) );
						}
					}
				}
			} else {
				$out = array_merge( $out, self::questions( (array) ( $block['innerBlocks'] ?? array() ) ) );
			}
		}
		return $out;
	}
}
