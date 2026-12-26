<?php
/**
 * FAQ, How-to, Table of contents and Schema blocks, and the schema shortcode.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Schema;

use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * The editor saves static markup, so the content stays readable without the plugin. On the site the same markup is
 * rendered again from the attributes (escaped here).
 */
final class Blocks {

	public const SCRIPT = 'uxstudio-seo-blocks';
	public const STYLE  = 'uxstudio-seo-blocks';

	/** At most 1 KB, printed only on pages that show a block. */
	public const CSS = '.uxs-faq,.uxs-howto,.uxs-toc,.uxs-schema{margin:1.5em 0}'
		. '.uxs-faq__item{margin-bottom:1em}'
		. '.uxs-faq__question,.uxs-howto__title{margin:0 0 .4em}'
		. '.uxs-howto__step{margin-bottom:1em}'
		. '.uxs-howto img,.uxs-faq img,.uxs-schema img{max-width:100%;height:auto}'
		. '.uxs-toc__title{font-weight:700;margin:0 0 .4em}'
		. '.uxs-toc ul,.uxs-toc ol{margin:0}'
		. '.uxs-toc__l3{margin-left:1em}.uxs-toc__l4,.uxs-toc__l5,.uxs-toc__l6{margin-left:2em}'
		. '.uxs-schema dt{font-weight:600}.uxs-schema dd{margin:0 0 .6em}';

	public static function register(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		add_shortcode( 'uxstudio_schema', array( self::class, 'shortcode' ) );
		add_filter( 'the_content', array( self::class, 'add_anchors' ), 12 );
		self::register_script();

		$string = array(
			'type'    => 'string',
			'default' => '',
		);
		$list   = array(
			'type'    => 'array',
			'default' => array(),
		);
		$blocks = array(
			'faq'    => array(
				'attributes' => array(
					'items' => $list,
				),
				'render'     => 'render_faq',
			),
			'howto'  => array(
				'attributes' => array(
					'name'        => $string,
					'description' => $string,
					'totalTime'   => $string,
					'steps'       => $list,
				),
				'render'     => 'render_howto',
			),
			'toc'    => array(
				'attributes' => array(
					'title'    => $string,
					'maxLevel' => array(
						'type'    => 'number',
						'default' => 3,
					),
					'ordered'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
					'headings' => $list,
				),
				'render'     => 'render_toc',
			),
			'schema' => array(
				'attributes' => array(
					'schemaId'   => $string,
					'schemaType' => $string,
					'data'       => array(
						'type'    => 'object',
						'default' => array(),
					),
					// The visible copy saved by the editor; the site renders from `data`.
					'preview'    => array(
						'type'    => 'object',
						'default' => array(),
					),
				),
				'render'     => 'render_schema',
			),
		);
		foreach ( $blocks as $name => $block ) {
			register_block_type(
				'uxstudio/' . $name,
				array(
					'api_version'           => 3,
					'attributes'            => $block['attributes'],
					'editor_script_handles' => array( self::SCRIPT ),
					'render_callback'       => array( self::class, $block['render'] ),
				)
			);
		}
	}

	/** The editor script is the webpack entry `seo-blocks`. */
	private static function register_script(): void {
		$files = defined( 'UXSTUDIO_PATH' ) ? array_merge( glob( UXSTUDIO_PATH . 'build/seo-blocks.*.js' ) ?: array(), glob( UXSTUDIO_PATH . 'build/seo-blocks.js' ) ?: array() ) : array();
		if ( ! $files || ! defined( 'UXSTUDIO_URL' ) ) {
			return;
		}
		$file  = basename( $files[0] );
		$asset = UXSTUDIO_PATH . 'build/' . preg_replace( '/\.js$/', '.asset.php', $file );
		$asset = is_readable( $asset ) ? include $asset : array(
			'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-data' ),
			'version'      => UXSTUDIO_VERSION,
		);
		wp_register_script( self::SCRIPT, UXSTUDIO_URL . 'build/' . $file, $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( self::SCRIPT, 'ux-studio', UXSTUDIO_PATH . 'languages' );
		// The Schema block reuses the form of the SEO page, which talks to REST through this object.
		if ( is_admin() && current_user_can( 'edit_posts' ) ) {
			$boot = array(
				'restUrl' => untrailingslashit( rest_url( 'uxstudio/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
			);
			wp_add_inline_script( self::SCRIPT, 'window.uxStudioBoot = window.uxStudioBoot || ' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		}
	}

	private static function style(): void {
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			wp_register_style( self::STYLE, false, array(), '1' );
			wp_add_inline_style( self::STYLE, self::CSS );
		}
		wp_enqueue_style( self::STYLE );
	}

	private static function rich( $value ): string {
		return is_scalar( $value ) ? wp_kses_post( (string) $value ) : '';
	}

	private static function plain( $value ): string {
		return is_scalar( $value ) ? trim( wp_strip_all_tags( (string) $value ) ) : '';
	}

	private static function img( array $item ): string {
		$url = esc_url( self::plain( $item['imageUrl'] ?? '' ), array( 'http', 'https' ) );
		return '' !== $url && preg_match( '#^(https?:)?//|^/#i', $url ) ? '<img src="' . $url . '" alt="' . esc_attr( self::plain( $item['imageAlt'] ?? '' ) ) . '" loading="lazy" />' : '';
	}

	public static function render_faq( array $attributes, string $content = '' ): string {
		$html = '';
		foreach ( (array) ( $attributes['items'] ?? array() ) as $item ) {
			$question = self::plain( $item['question'] ?? '' );
			$answer   = self::rich( $item['answer'] ?? '' );
			if ( '' === $question || '' === trim( $answer ) ) {
				continue;
			}
			$html .= '<div class="uxs-faq__item"><h3 class="uxs-faq__question">' . esc_html( $question ) . '</h3>'
				. self::img( (array) $item ) . '<div class="uxs-faq__answer">' . $answer . '</div></div>';
		}
		if ( '' === $html ) {
			return $content;
		}
		self::style();
		return '<div class="wp-block-uxstudio-faq uxs-faq">' . $html . '</div>';
	}

	public static function render_howto( array $attributes, string $content = '' ): string {
		$steps = '';
		foreach ( (array) ( $attributes['steps'] ?? array() ) as $step ) {
			$text = self::rich( $step['text'] ?? '' );
			if ( '' === trim( $text ) ) {
				continue;
			}
			$title  = self::plain( $step['title'] ?? '' );
			$steps .= '<li class="uxs-howto__step">' . ( '' !== $title ? '<strong>' . esc_html( $title ) . '</strong>' : '' )
				. '<div>' . $text . '</div>' . self::img( (array) $step ) . '</li>';
		}
		if ( '' === $steps ) {
			return $content;
		}
		self::style();
		$name        = self::plain( $attributes['name'] ?? '' );
		$description = self::rich( $attributes['description'] ?? '' );
		return '<div class="wp-block-uxstudio-howto uxs-howto">'
			. ( '' !== $name ? '<h2 class="uxs-howto__title">' . esc_html( $name ) . '</h2>' : '' )
			. ( '' !== $description ? '<p>' . $description . '</p>' : '' )
			. '<ol>' . $steps . '</ol></div>';
	}

	public static function render_toc( array $attributes, string $content = '' ): string {
		$post     = get_post();
		$max      = max( 2, min( 6, (int) ( $attributes['maxLevel'] ?? 3 ) ) );
		$headings = $post ? array_filter( self::headings( (string) $post->post_content ), static fn ( array $h ): bool => $h['level'] <= $max ) : array();
		if ( ! $headings ) {
			return $content;
		}
		self::style();
		$tag   = empty( $attributes['ordered'] ) ? 'ul' : 'ol';
		$title = self::plain( $attributes['title'] ?? '' );
		$items = '';
		foreach ( $headings as $heading ) {
			$items .= '<li class="uxs-toc__l' . $heading['level'] . '"><a href="#' . esc_attr( $heading['anchor'] ) . '">' . esc_html( $heading['text'] ) . '</a></li>';
		}
		return '<nav class="wp-block-uxstudio-toc uxs-toc">' . ( '' !== $title ? '<p class="uxs-toc__title">' . esc_html( $title ) . '</p>' : '' )
			. "<{$tag}>{$items}</{$tag}></nav>";
	}

	/**
	 * Headings h2 to h6 with their anchors, in document order.
	 *
	 * @return array<int, array{level:int,text:string,anchor:string}>
	 */
	public static function headings( string $html ): array {
		$out  = array();
		$used = array();
		preg_match_all( '#<h([2-6])\b([^>]*)>(.*?)</h\1>#is', $html, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$heading = self::heading( $match, $used );
			if ( $heading ) {
				$out[] = $heading;
			}
		}
		return $out;
	}

	private static function heading( array $match, array &$used ): ?array {
		$text = trim( html_entity_decode( wp_strip_all_tags( $match[3] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $text ) {
			return null;
		}
		if ( preg_match( '/(?:^|\s)id=["\']([^"\']+)["\']/i', $match[2], $id ) ) {
			$anchor = $id[1];
		} else {
			$slug   = sanitize_title( $text );
			$slug   = '' !== $slug ? $slug : 'section';
			$anchor = $slug;
			for ( $i = 2; isset( $used[ $anchor ] ); $i++ ) {
				$anchor = $slug . '-' . $i;
			}
		}
		$used[ $anchor ] = true;
		return array(
			'level'  => (int) $match[1],
			'text'   => $text,
			'anchor' => $anchor,
		);
	}

	/**
	 * the_content: give headings an id on pages with a table of contents.
	 *
	 * @param string $content Rendered content.
	 */
	public static function add_anchors( $content ): string {
		$content = (string) $content;
		$post    = get_post();
		if ( ! $post || ! has_block( 'uxstudio/toc', $post ) ) {
			return $content;
		}
		$used = array();
		return (string) preg_replace_callback(
			'#<h([2-6])\b([^>]*)>(.*?)</h\1>#is',
			static function ( array $m ) use ( &$used ): string {
				$had     = preg_match( '/(?:^|\s)id=/i', $m[2] );
				$heading = self::heading( $m, $used );
				return ! $heading || $had ? $m[0] : '<h' . $m[1] . ' id="' . esc_attr( $heading['anchor'] ) . '"' . $m[2] . '>' . $m[3] . '</h' . $m[1] . '>';
			},
			$content
		);
	}

	public static function render_schema( array $attributes, string $content = '' ): string {
		$type = Builder::type_name( (string) ( $attributes['schemaType'] ?? '' ) );
		$data = (array) ( $attributes['data'] ?? array() );
		$html = '';
		if ( '' !== $type ) {
			$html = self::visible( $type, $data, null );
		} elseif ( ! empty( $attributes['schemaId'] ) ) {
			$html = self::stored( (string) $attributes['schemaId'], get_post() );
		}
		return '' !== $html ? $html : $content;
	}

	/**
	 * [uxstudio_schema id="..." post_id="..."]: the visible form of a stored schema.
	 *
	 * @param array|string $atts Attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'      => '',
				'post_id' => 0,
			),
			(array) $atts,
			'uxstudio_schema'
		);
		$post = get_post( (int) $atts['post_id'] ?: null );
		// Another post's data is shown only when everybody may see that post.
		if ( $post && (int) $atts['post_id'] && ( ! is_post_publicly_viewable( $post ) || '' !== (string) $post->post_password ) ) {
			return '';
		}
		return self::stored( (string) $atts['id'], $post );
	}

	/** A schema stored with a post, else a template, by id ('' = the first one of the post). */
	private static function stored( string $id, $post ): string {
		$id      = sanitize_key( $id );
		$context = $post ? Context::for_post( (int) $post->ID ) : null;
		if ( $post && '' !== (string) $post->post_password && post_password_required( $post ) ) {
			return '';
		}
		foreach ( $post ? (array) Meta::get( 'post', (int) $post->ID )['schema'] : array() as $i => $item ) {
			if ( '' === $id || $id === ( $item['id'] ?: 'o' . $i ) ) {
				return self::visible( (string) $item['type'], (array) $item['data'], $context );
			}
		}
		foreach ( Templates::compiled( 'templates' ) as $template ) {
			if ( $template['id'] === $id ) {
				return self::visible( (string) $template['type'], (array) $template['data'], $context );
			}
		}
		return '';
	}

	/** Visible listing of the filled fields. */
	public static function visible( string $type, array $data, ?Context $context ): string {
		$definition = Registry::get( $type );
		$title      = '';
		$rows       = '';
		foreach ( Builder::values( $type, $data, $context ) as $entry ) {
			$field = $entry['field'];
			$value = $entry['value'];
			if ( in_array( $field['key'], array( 'name', 'headline', 'title' ), true ) && '' === $title ) {
				$title = (string) $value;
				continue;
			}
			$rows .= '<dt>' . esc_html( $field['label'] ) . '</dt><dd>' . self::cell( $field, $value ) . '</dd>';
		}
		if ( ! $definition ) {
			foreach ( $data as $key => $value ) {
				if ( is_scalar( $value ) && '' !== (string) $value ) {
					$rows .= '<dt>' . esc_html( (string) $key ) . '</dt><dd>' . esc_html( (string) $value ) . '</dd>';
				}
			}
		}
		if ( '' === $title && '' === $rows ) {
			return '';
		}
		self::style();
		return '<div class="wp-block-uxstudio-schema uxs-schema uxs-schema--' . esc_attr( strtolower( $type ) ) . '">'
			. ( '' !== $title ? '<h3>' . esc_html( $title ) . '</h3>' : '' )
			. ( '' !== $rows ? '<dl>' . $rows . '</dl>' : '' ) . '</div>';
	}

	/** @param mixed $value Value from Builder::values(). */
	private static function cell( array $field, $value ): string {
		switch ( $field['type'] ) {
			case 'image':
				return '<img src="' . esc_url( $value ) . '" alt="" loading="lazy" />';
			case 'url':
				return '<a href="' . esc_url( $value ) . '">' . esc_html( $value ) . '</a>';
			case 'textarea':
				return wp_kses_post( $value );
			case 'select':
				return esc_html( (string) ( $field['options'][ $value ] ?? $value ) );
			case 'list':
				return '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $value ) ) . '</li></ul>';
			case 'notes':
				return '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', array_column( $value['itemListElement'], 'name' ) ) ) . '</li></ul>';
			case 'items':
				$out = '';
				foreach ( $value as $item ) {
					unset( $item['@type'] );
					$parts = array();
					foreach ( $item as $part ) {
						$text = is_array( $part ) ? (string) ( $part['text'] ?? '' ) : (string) $part;
						if ( '' !== $text ) {
							$parts[] = preg_match( '#^https?://#', $text ) ? '<a href="' . esc_url( $text ) . '">' . esc_html( $text ) . '</a>' : wp_kses_post( $text );
						}
					}
					$out .= '<li>' . implode( '<br />', $parts ) . '</li>';
				}
				return '<ol>' . $out . '</ol>';
			default:
				return esc_html( (string) $value );
		}
	}

	/**
	 * What the blocks of the content contribute to the graph.
	 *
	 * @return array<int, array{id:string,type:string,data:array}>
	 */
	public static function schema_entries( \WP_Post $post ): array {
		$content = (string) $post->post_content;
		if ( ! str_contains( $content, '<!-- wp:uxstudio/' ) ) {
			return array();
		}
		$out   = array();
		$walk  = static function ( array $blocks ) use ( &$walk, &$out, $post ): void {
			foreach ( $blocks as $block ) {
				$a = (array) ( $block['attrs'] ?? array() );
				$n = 'b' . ( count( $out ) + 1 );
				switch ( $block['blockName'] ?? '' ) {
					case 'uxstudio/faq':
						$questions = array();
						foreach ( (array) ( $a['items'] ?? array() ) as $item ) {
							$questions[] = array(
								'name'   => (string) ( $item['question'] ?? '' ),
								'answer' => (string) ( $item['answer'] ?? '' ),
							);
						}
						$out[] = array(
							'id'   => $n,
							'type' => 'FAQPage',
							'data' => array( 'questions' => $questions ),
						);
						break;
					case 'uxstudio/howto':
						$steps = array();
						foreach ( (array) ( $a['steps'] ?? array() ) as $step ) {
							$steps[] = array(
								'name'  => (string) ( $step['title'] ?? '' ),
								'text'  => (string) ( $step['text'] ?? '' ),
								'image' => (string) ( $step['imageUrl'] ?? '' ),
							);
						}
						$out[] = array(
							'id'   => $n,
							'type' => 'HowTo',
							'data' => array(
								'name'        => (string) ( $a['name'] ?? '' ) ?: get_the_title( $post ),
								'description' => (string) ( $a['description'] ?? '' ),
								'totalTime'   => (string) ( $a['totalTime'] ?? '' ),
								'steps'       => $steps,
							),
						);
						break;
					case 'uxstudio/schema':
						// A reference to a stored schema is already in the graph.
						if ( ! empty( $a['schemaType'] ) ) {
							$out[] = array(
								'id'   => $n,
								'type' => (string) $a['schemaType'],
								'data' => (array) ( $a['data'] ?? array() ),
							);
						}
						break;
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'] );
				}
			}
		};
		$walk( parse_blocks( $content ) );
		return $out;
	}
}
