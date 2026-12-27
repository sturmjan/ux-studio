<?php
/**
 * The most used filters of the old plugins, fed into ours.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * A bridge is added only when somebody really hooked the old name (checked once, after theme and plugins loaded). A
 * callback that expects objects of the old plugin and fails keeps the value unchanged.
 */
final class Filters {

	/** Old filter => [ our filter, shape, key inside our value ]. */
	public const MAP = array(
		'rank_math/frontend/title'                   => array( 'uxstudio_seo_title', 'value', '' ),
		'rank_math/frontend/description'             => array( 'uxstudio_seo_description', 'value', '' ),
		'rank_math/frontend/canonical'               => array( 'uxstudio_seo_canonical', 'value', '' ),
		'rank_math/frontend/robots'                  => array( 'uxstudio_seo_robots', 'robots_list', '' ),
		'rank_math/frontend/breadcrumb/items'        => array( 'uxstudio_seo_breadcrumbs', 'trail_list', '' ),
		'rank_math/opengraph/facebook/og_title'      => array( 'uxstudio_seo_og', 'key', 'title' ),
		'rank_math/opengraph/facebook/og_description' => array( 'uxstudio_seo_og', 'key', 'description' ),
		'rank_math/opengraph/facebook/og_url'        => array( 'uxstudio_seo_og', 'key', 'url' ),
		'rank_math/opengraph/facebook/og_image'      => array( 'uxstudio_seo_og', 'image', 'image' ),
		'rank_math/opengraph/twitter/twitter_title'  => array( 'uxstudio_seo_x', 'key', 'title' ),
		'rank_math/opengraph/twitter/twitter_description' => array( 'uxstudio_seo_x', 'key', 'description' ),
		'rank_math/json_ld'                          => array( 'uxstudio_seo_schema_graph', 'value', '' ),
		'aioseo_title'                               => array( 'uxstudio_seo_title', 'value', '' ),
		'seopress_titles_title'                      => array( 'uxstudio_seo_title', 'value', '' ),
		'seopress_titles_desc'                       => array( 'uxstudio_seo_description', 'value', '' ),
		'aioseo_description'                         => array( 'uxstudio_seo_description', 'value', '' ),
		'wpseo_title'                                => array( 'uxstudio_seo_title', 'value', '' ),
		'wpseo_metadesc'                             => array( 'uxstudio_seo_description', 'value', '' ),
		'wpseo_canonical'                            => array( 'uxstudio_seo_canonical', 'value', '' ),
		'wpseo_robots'                               => array( 'uxstudio_seo_robots', 'robots_text', '' ),
		'wpseo_breadcrumb_links'                     => array( 'uxstudio_seo_breadcrumbs', 'trail_yoast', '' ),
		'wpseo_opengraph_title'                      => array( 'uxstudio_seo_og', 'key', 'title' ),
		'wpseo_opengraph_desc'                       => array( 'uxstudio_seo_og', 'key', 'description' ),
		'wpseo_opengraph_url'                        => array( 'uxstudio_seo_og', 'key', 'url' ),
		'wpseo_opengraph_image'                      => array( 'uxstudio_seo_og', 'image', 'image' ),
		'wpseo_twitter_title'                        => array( 'uxstudio_seo_x', 'key', 'title' ),
		'wpseo_twitter_description'                  => array( 'uxstudio_seo_x', 'key', 'description' ),
		'wpseo_schema_graph'                         => array( 'uxstudio_seo_schema_graph', 'value', '' ),
	);

	/** Add the bridges that are needed. */
	public static function bridge(): void {
		foreach ( self::MAP as $old => $target ) {
			if ( ! has_filter( $old ) ) {
				continue;
			}
			add_filter(
				$target[0],
				static function ( $value ) use ( $old, $target ) {
					try {
						return self::apply( $old, $target[1], $target[2], $value );
					} catch ( \Throwable $e ) {
						return $value;
					}
				},
				20
			);
		}
	}

	/**
	 * @param mixed $value Our value.
	 * @return mixed Our value after the old filter.
	 */
	public static function apply( string $old, string $shape, string $key, $value ) {
		switch ( $shape ) {
			case 'value':
				return apply_filters( $old, $value, null );
			case 'key':
				if ( isset( $value[ $key ] ) ) {
					$value[ $key ] = (string) apply_filters( $old, $value[ $key ], null );
				}
				return $value;
			case 'image':
				$url = (string) ( $value[ $key ]['url'] ?? '' );
				$new = (string) apply_filters( $old, $url, null );
				if ( $new !== $url ) {
					$value[ $key ] = '' === $new ? null : array( 'url' => $new, 'width' => 0, 'height' => 0, 'alt' => '', 'type' => '' );
				}
				return $value;
			case 'robots_list':
				$list = array(
					'index'  => ! empty( $value['index'] ) ? 'index' : 'noindex',
					'follow' => ! empty( $value['follow'] ) ? 'follow' : 'nofollow',
				);
				foreach ( array( 'noarchive', 'noimageindex', 'nosnippet' ) as $flag ) {
					if ( ! empty( $value[ $flag ] ) ) {
						$list[ $flag ] = $flag;
					}
				}
				return self::robots( $value, (array) apply_filters( $old, $list ) );
			case 'robots_text':
				$words = array( ! empty( $value['index'] ) ? 'index' : 'noindex', ! empty( $value['follow'] ) ? 'follow' : 'nofollow' );
				foreach ( array( 'noarchive', 'noimageindex', 'nosnippet' ) as $flag ) {
					if ( ! empty( $value[ $flag ] ) ) {
						$words[] = $flag;
					}
				}
				return self::robots( $value, explode( ',', (string) apply_filters( $old, implode( ', ', $words ), null ) ) );
			case 'trail_list':
				$list = array_map( static fn ( $i ): array => array( (string) $i['label'], (string) $i['url'] ), (array) $value );
				return array_map(
					static fn ( $i ): array => array( 'label' => (string) ( $i[0] ?? '' ), 'url' => (string) ( $i[1] ?? '' ) ),
					array_values( (array) apply_filters( $old, $list, null ) )
				);
			case 'trail_yoast':
				$list = array_map( static fn ( $i ): array => array( 'text' => (string) $i['label'], 'url' => (string) $i['url'] ), (array) $value );
				return array_map(
					static fn ( $i ): array => array( 'label' => (string) ( $i['text'] ?? '' ), 'url' => (string) ( $i['url'] ?? '' ) ),
					array_values( (array) apply_filters( $old, $list ) )
				);
		}
		return $value;
	}

	/**
	 * @param array    $value Our directives.
	 * @param string[] $words Directives after the old filter.
	 */
	private static function robots( array $value, array $words ): array {
		$words           = array_map( 'trim', array_map( 'strval', $words ) );
		$value['index']  = ! in_array( 'noindex', $words, true );
		$value['follow'] = ! in_array( 'nofollow', $words, true );
		foreach ( array( 'noarchive', 'noimageindex', 'nosnippet' ) as $flag ) {
			$value[ $flag ] = in_array( $flag, $words, true );
		}
		return $value;
	}
}
