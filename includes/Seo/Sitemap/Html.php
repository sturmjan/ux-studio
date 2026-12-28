<?php
/**
 * HTML sitemap: shortcode [uxstudio_sitemap] and block uxstudio/sitemap.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Sitemap;

use UxStudio\Seo\ServerBlock;

defined( 'ABSPATH' ) || exit;

/**
 * Lists of pages, posts and other types (keyset batches, capped by "limit" per list).
 */
final class Html {

	private const BATCH = 200;
	private const MAX   = 2000;

	public static function boot(): void {
		add_shortcode( 'uxstudio_sitemap', array( self::class, 'render' ) );
		// The sitemap shortcodes of the old plugins (Compat).
		add_filter( 'uxstudio_seo_html_sitemap', array( self::class, 'stand_in' ) );
		add_action( 'init', array( self::class, 'block' ) );
	}

	public static function block(): void {
		ServerBlock::register( 'uxstudio/sitemap', __( 'HTML sitemap', 'ux-studio' ), __( 'List of the content of the site.', 'ux-studio' ), 'list-view', array( self::class, 'render' ) );
	}

	public static function stand_in( string $html ): string {
		return '' !== $html ? $html : self::render();
	}

	/**
	 * @param array|string $atts types, taxonomies (comma separated), limit, dates (yes|no), order (title|date).
	 */
	public static function render( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'types'      => '',
				'taxonomies' => '',
				'limit'      => 500,
				'dates'      => 'no',
				'order'      => 'title',
			),
			(array) $atts
		);
		$names   = static fn ( string $text ): array => array_values( array_filter( array_map( 'sanitize_key', explode( ',', $text ) ) ) );
		$types   = $names( (string) $atts['types'] );
		$taxes   = $names( (string) $atts['taxonomies'] );
		$limit   = max( 1, min( self::MAX, (int) $atts['limit'] ) );
		$sources = Sources::all();
		if ( ! $types && ! $taxes ) {
			foreach ( $sources as $source ) {
				if ( 'post' === $source['kind'] ) {
					$types[] = $source['subtype'];
				}
			}
		}

		$out = '';
		foreach ( $types as $type ) {
			$source = $sources[ $type ] ?? null;
			if ( $source && 'post' === $source['kind'] ) {
				$out .= self::posts( $source, $limit, 'yes' === $atts['dates'], (string) $atts['order'] );
			}
		}
		foreach ( $taxes as $taxonomy ) {
			$source = $sources[ $taxonomy ] ?? null;
			if ( $source && 'term' === $source['kind'] ) {
				$out .= self::terms( $source, $limit );
			}
		}
		return '' !== $out ? '<div class="uxs-sitemap">' . $out . '</div>' : '';
	}

	private static function posts( array $source, int $limit, bool $dates, string $order ): string {
		$items  = array();
		$cursor = 0;
		while ( count( $items ) < $limit ) {
			$stats = Sources::stats( $source, $cursor, 0, min( self::BATCH, $limit - count( $items ) ) );
			if ( ! $stats['count'] ) {
				break;
			}
			$ids = array_column( Sources::rows( $source, $cursor, $stats['last'] ), 'id' );
			if ( function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids, false, false );
			}
			foreach ( $ids as $id ) {
				$post = get_post( $id );
				if ( $post ) {
					$items[ $id ] = array(
						'title'  => (string) get_the_title( $post ),
						'url'    => (string) get_permalink( $post ),
						'parent' => (int) $post->post_parent,
						'date'   => (string) $post->post_date,
					);
				}
			}
			$cursor = $stats['last'];
		}
		if ( ! $items ) {
			return '';
		}
		uasort(
			$items,
			'date' === $order
				? static fn ( array $a, array $b ): int => strcmp( $b['date'], $a['date'] )
				: static fn ( array $a, array $b ): int => strcasecmp( $a['title'], $b['title'] )
		);
		return '<h2>' . esc_html( $source['label'] ) . '</h2>' . self::tree( $items, $dates );
	}

	private static function terms( array $source, int $limit ): string {
		$stats = Sources::stats( $source, 0, 0, $limit );
		if ( ! $stats['count'] ) {
			return '';
		}
		$items = array();
		foreach ( array_column( Sources::rows( $source, 0, $stats['last'] ), 'id' ) as $id ) {
			$term = get_term( $id );
			$url  = $term instanceof \WP_Term ? get_term_link( $term ) : '';
			if ( is_string( $url ) && '' !== $url ) {
				$items[ $id ] = array(
					'title'  => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
					'url'    => $url,
					'parent' => (int) $term->parent,
					'date'   => '',
				);
			}
		}
		uasort( $items, static fn ( array $a, array $b ): int => strcasecmp( $a['title'], $b['title'] ) );
		return '<h2>' . esc_html( $source['label'] ) . '</h2>' . self::tree( $items, false );
	}

	/**
	 * Nested list; an item whose parent is not listed stays on the top level.
	 *
	 * @param array<int, array{title:string,url:string,parent:int,date:string}> $items Items by id.
	 */
	public static function tree( array $items, bool $dates ): string {
		$children = array();
		foreach ( $items as $id => $item ) {
			$parent                = isset( $items[ $item['parent'] ] ) && $item['parent'] !== $id ? $item['parent'] : 0;
			$children[ $parent ][] = $id;
		}
		$walk = static function ( int $parent, int $depth ) use ( &$walk, $children, $items, $dates ): string {
			if ( empty( $children[ $parent ] ) || $depth > 10 ) {
				return '';
			}
			$out = '<ul>';
			foreach ( $children[ $parent ] as $id ) {
				$item = $items[ $id ];
				$out .= '<li><a href="' . esc_url( $item['url'] ) . '">' . esc_html( '' !== $item['title'] ? $item['title'] : $item['url'] ) . '</a>';
				if ( $dates && '' !== $item['date'] ) {
					$out .= ' <time datetime="' . esc_attr( substr( $item['date'], 0, 10 ) ) . '">' . esc_html( wp_date( (string) get_option( 'date_format' ), (int) strtotime( $item['date'] . ' UTC' ), new \DateTimeZone( 'UTC' ) ) ) . '</time>';
				}
				$out .= $walk( $id, $depth + 1 ) . '</li>';
			}
			return $out . '</ul>';
		};
		return $walk( 0, 0 );
	}
}
