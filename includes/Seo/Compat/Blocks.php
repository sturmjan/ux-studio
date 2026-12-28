<?php
/**
 * Blocks of the old plugins: rendered and known to WordPress after the plugin is gone.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Breadcrumbs\Render;
use UxStudio\Seo\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Yoast FAQ / How-to and the table of contents keep their HTML in the content, so they only need to be registered.
 * The Rank Math FAQ and HowTo are drawn from their attributes.
 */
final class Blocks {

	private const RANK_MATH = array(
		'rank-math/faq-block'      => 'faq',
		'rank-math/howto-block'    => 'howto',
		'rank-math/toc-block'      => '',
		'rank-math/rich-snippet'   => 'snippet',
		'rank-math/local-business' => 'business',
		'rank-math/related-posts'  => 'related',
	);

	private const YOAST = array(
		'yoast/faq-block'         => '',
		'yoast/how-to-block'      => '',
		'yoast-seo/breadcrumbs'   => 'breadcrumbs',
	);

	/**
	 * @param string[] $origins Plugins to stand in for.
	 */
	public static function register( array $origins ): void {
		$blocks = array();
		if ( in_array( VariableConverter::RANK_MATH, $origins, true ) ) {
			$blocks += self::RANK_MATH;
		}
		if ( in_array( VariableConverter::YOAST, $origins, true ) ) {
			$blocks += self::YOAST;
		}
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( $blocks as $name => $method ) {
			if ( ! $registry->is_registered( $name ) ) {
				register_block_type( $name, '' === $method ? array() : array( 'render_callback' => array( self::class, $method ) ) );
			}
		}
	}

	private static function image( array $item, string $size ): string {
		if ( ! empty( $item['imageUrl'] ) ) {
			return '<img src="' . esc_url( (string) $item['imageUrl'] ) . '" alt="" loading="lazy" />';
		}
		return ! empty( $item['imageID'] ) ? (string) wp_get_attachment_image( (int) $item['imageID'], '' !== $size ? $size : 'full' ) : '';
	}

	private static function visible( array $items ): array {
		return array_filter( $items, static fn ( $i ): bool => is_array( $i ) && ! empty( $i['visible'] ) );
	}

	private static function tag( $value ): string {
		return in_array( $value, array( 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div' ), true ) ? $value : 'h3';
	}

	public static function faq( $attributes ): string {
		$tag = self::tag( $attributes['titleWrapper'] ?? '' );
		$out = '';
		foreach ( self::visible( (array) ( $attributes['questions'] ?? array() ) ) as $q ) {
			if ( empty( $q['title'] ) || empty( $q['content'] ) ) {
				continue;
			}
			$id   = (string) ( $q['id'] ?? 'rm-faq-' . md5( (string) $q['title'] ) );
			$out .= '<div id="' . esc_attr( $id ) . '" class="rank-math-list-item"><' . $tag . ' class="rank-math-question">' . wp_kses_post( (string) $q['title'] ) . '</' . $tag . '>'
				. '<div class="rank-math-answer">' . self::image( $q, (string) ( $attributes['sizeSlug'] ?? 'thumbnail' ) ) . wp_kses_post( wpautop( (string) $q['content'] ) ) . '</div></div>';
		}
		return '' === $out ? '' : '<div id="rank-math-faq" class="rank-math-block ' . esc_attr( (string) ( $attributes['className'] ?? '' ) ) . '"><div class="rank-math-list">' . $out . '</div></div>';
	}

	private static function duration( array $a ): string {
		$d = (int) ( $a['days'] ?? 0 );
		$h = (int) ( $a['hours'] ?? 0 );
		$m = (int) ( $a['minutes'] ?? 0 );
		return empty( $a['hasDuration'] ) || ! ( $d + $h + $m ) ? '' : 'P' . ( $d ? $d . 'D' : '' ) . ( $h + $m ? 'T' . ( $h ? $h . 'H' : '' ) . ( $m ? $m . 'M' : '' ) : '' );
	}

	public static function howto( $attributes ): string {
		$tag   = self::tag( $attributes['titleWrapper'] ?? '' );
		$steps = '';
		foreach ( self::visible( (array) ( $attributes['steps'] ?? array() ) ) as $step ) {
			$steps .= '<li id="' . esc_attr( (string) ( $step['id'] ?? '' ) ) . '" class="rank-math-step">'
				. ( ! empty( $step['title'] ) ? '<' . $tag . ' class="rank-math-step-title">' . wp_kses_post( (string) $step['title'] ) . '</' . $tag . '>' : '' )
				. '<div class="rank-math-step-content">' . self::image( $step, (string) ( $attributes['sizeSlug'] ?? '' ) ) . wp_kses_post( wpautop( (string) ( $step['content'] ?? '' ) ) ) . '</div></li>';
		}
		if ( '' === $steps ) {
			return '';
		}
		$time = self::duration( (array) $attributes );
		if ( '' !== $time ) {
			$parts = array_filter(
				array(
					(int) ( $attributes['days'] ?? 0 ) ? (int) $attributes['days'] . ' d' : '',
					(int) ( $attributes['hours'] ?? 0 ) ? (int) $attributes['hours'] . ' h' : '',
					(int) ( $attributes['minutes'] ?? 0 ) ? (int) $attributes['minutes'] . ' min' : '',
				)
			);
			$label = (string) ( $attributes['timeLabel'] ?? '' );
			$time  = '<p class="rank-math-howto-duration"><strong>' . esc_html( '' !== $label ? $label : __( 'Total time:', 'ux-studio' ) ) . '</strong> ' . esc_html( implode( ' ', $parts ) ) . '</p>';
		}
		return '<div id="rank-math-howto" class="rank-math-block ' . esc_attr( (string) ( $attributes['className'] ?? '' ) ) . '"><div class="rank-math-howto-description">'
			. self::image( (array) $attributes, (string) ( $attributes['mainSizeSlug'] ?? '' ) ) . wp_kses_post( wpautop( (string) ( $attributes['description'] ?? '' ) ) )
			. '</div>' . $time . '<ol class="rank-math-steps">' . $steps . '</ol></div>';
	}

	public static function snippet( $attributes ): string {
		return Shortcodes::rich_snippet( array( 'post_id' => (int) ( $attributes['post_id'] ?? 0 ) ) );
	}

	public static function business(): string {
		return Shortcodes::contact();
	}

	public static function breadcrumbs( $attributes ): string {
		$html = Render::html( Context::current() );
		return '' === $html ? '' : '<div class="yoast-breadcrumbs ' . esc_attr( (string) ( $attributes['className'] ?? '' ) ) . '">' . $html . '</div>';
	}

	/** Newest posts of the same category (only queried on a page that has the block). */
	public static function related(): string {
		$id = (int) get_the_ID();
		if ( ! $id ) {
			return '';
		}
		$posts = get_posts(
			array(
				'post_type'    => get_post_type( $id ),
				'post_status'  => 'publish',
				'numberposts'  => 5,
				'post__not_in' => array( $id ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
				'category__in' => (array) wp_get_post_categories( $id ),
				'has_password' => false,
			)
		);
		$out = '';
		foreach ( $posts as $post ) {
			$out .= '<li><a href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html( wp_strip_all_tags( get_the_title( $post ) ) ) . '</a></li>';
		}
		return '' === $out ? '' : '<ul class="uxs-related">' . $out . '</ul>';
	}

	/* ── Structured data ── */

	/**
	 * FAQ and HowTo nodes of the blocks of a post.
	 *
	 * @param mixed $graph   Graph of the schema part.
	 * @param mixed $context Page.
	 * @return mixed
	 */
	public static function schema_graph( $graph, $context = null ) {
		if ( ! $context instanceof Context || ! $context->object instanceof \WP_Post || '' !== (string) $context->object->post_password ) {
			return $graph;
		}
		$content = (string) $context->object->post_content;
		if ( ! preg_match( '#<!-- wp:(rank-math/(faq|howto)-block|yoast/(faq|how-to)-block)#', $content ) ) {
			return $graph;
		}
		$graph = (array) $graph;
		foreach ( self::nodes( parse_blocks( $content ) ) as $node ) {
			// One FAQPage per page: questions of the blocks join those the graph already has.
			if ( 'FAQPage' === $node['@type'] ) {
				foreach ( $graph as $i => $have ) {
					if ( 'FAQPage' === ( $have['@type'] ?? '' ) ) {
						$graph[ $i ]['mainEntity'] = array_merge( (array) ( $have['mainEntity'] ?? array() ), $node['mainEntity'] );
						continue 2;
					}
				}
			}
			$graph[] = $node;
		}
		return $graph;
	}

	/**
	 * @param array $blocks Parsed blocks.
	 * @return array<int, array<string, mixed>>
	 */
	public static function nodes( array $blocks ): array {
		$questions = array();
		$howtos    = array();
		$walk      = static function ( array $list ) use ( &$walk, &$questions, &$howtos ): void {
			foreach ( $list as $block ) {
				$a    = (array) ( $block['attrs'] ?? array() );
				$name = (string) ( $block['blockName'] ?? '' );
				if ( 'rank-math/faq-block' === $name ) {
					foreach ( self::visible( (array) ( $a['questions'] ?? array() ) ) as $q ) {
						$questions[] = array( (string) ( $q['title'] ?? '' ), (string) ( $q['content'] ?? '' ) );
					}
				} elseif ( 'yoast/faq-block' === $name ) {
					foreach ( (array) ( $a['questions'] ?? array() ) as $q ) {
						$questions[] = array( (string) ( $q['jsonQuestion'] ?? '' ), (string) ( $q['jsonAnswer'] ?? '' ) );
					}
				} elseif ( 'rank-math/howto-block' === $name ) {
					$steps = array();
					foreach ( self::visible( (array) ( $a['steps'] ?? array() ) ) as $s ) {
						$steps[] = self::step( (string) ( $s['title'] ?? '' ), (string) ( $s['content'] ?? '' ), (string) ( $s['imageUrl'] ?? '' ) );
					}
					$howtos[] = array( (string) ( $a['description'] ?? '' ), self::duration( $a ), $steps );
				} elseif ( 'yoast/how-to-block' === $name ) {
					$steps = array();
					foreach ( (array) ( $a['steps'] ?? array() ) as $s ) {
						$steps[] = self::step( (string) ( $s['jsonName'] ?? '' ), (string) ( $s['jsonText'] ?? '' ), (string) ( $s['jsonImageSrc'] ?? '' ) );
					}
					$howtos[] = array( (string) ( $a['jsonDescription'] ?? '' ), self::duration( $a ), $steps );
				}
				$walk( (array) ( $block['innerBlocks'] ?? array() ) );
			}
		};
		$walk( $blocks );

		$nodes = array();
		$main  = array();
		foreach ( $questions as $q ) {
			$name = trim( wp_strip_all_tags( $q[0] ) );
			$text = trim( wp_strip_all_tags( $q[1] ) );
			if ( '' !== $name && '' !== $text ) {
				$main[] = array( '@type' => 'Question', 'name' => $name, 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $text ) );
			}
		}
		if ( $main ) {
			$nodes[] = array( '@type' => 'FAQPage', 'mainEntity' => $main );
		}
		foreach ( $howtos as $h ) {
			$steps = array_values( array_filter( $h[2] ) );
			if ( $steps ) {
				$nodes[] = array_filter(
					array(
						'@type'       => 'HowTo',
						'description' => trim( wp_strip_all_tags( $h[0] ) ),
						'totalTime'   => $h[1],
						'step'        => $steps,
					)
				);
			}
		}
		return $nodes;
	}

	private static function step( string $name, string $text, string $image ): array {
		$out = array_filter(
			array(
				'name'  => trim( wp_strip_all_tags( $name ) ),
				'text'  => trim( wp_strip_all_tags( $text ) ),
				'image' => esc_url_raw( $image ),
			)
		);
		return $out ? array( '@type' => 'HowToStep' ) + $out : array();
	}
}
