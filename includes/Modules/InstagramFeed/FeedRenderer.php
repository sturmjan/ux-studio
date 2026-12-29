<?php
/**
 * Instagram feed display: config normalization and HTML output, shared by the
 * frontend shortcode and the live preview in the feed editor.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\InstagramFeed;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a feed config plus media rows and account profile into markup. It does
 * not read the database; the module passes the data in.
 */
final class FeedRenderer {

	public const THEMES      = array( 'grid', 'masonry', 'carousel', 'slider', 'highlight', 'showcase' );
	public const POST_STYLES = array( 'card', 'overlay', 'caption', 'clean' );
	public const HEADERS     = array( 'none', 'profile', 'centered', 'title' );
	public const SCHEMES     = array( 'light', 'soft', 'outline', 'dark', 'transparent' );
	public const ASPECTS     = array( 'square', 'portrait', 'original' );
	public const SORTS       = array( 'newest', 'oldest', 'likes', 'comments', 'random' );
	public const CLICKS      = array( 'popup', 'new_tab', 'same_tab', 'none' );

	/** Most posts one feed can reveal through "Load more". */
	public const LOAD_MORE_MAX = 100;

	/** Per-request counter for unique element ids. */
	private static int $instance = 0;

	/**
	 * Normalize + clamp a raw display config. Missing keys fall back to what a
	 * feed saved by an older version looked like.
	 *
	 * @param array $data Raw config.
	 * @return array<string, mixed>
	 */
	public static function normalize( array $data ): array {
		$types = $data['media_types'] ?? '';
		if ( is_array( $types ) ) {
			$types = implode( ',', $types );
		}
		$types = (string) preg_replace( '/[^A-Z,_]/', '', strtoupper( (string) $types ) );
		if ( '' === $types ) {
			$types = 'IMAGE,VIDEO,CAROUSEL_ALBUM';
		}

		$link_target = '_self' === ( $data['link_target'] ?? '_blank' ) ? '_self' : '_blank';

		$old_style = 'clean';
		if ( ! empty( $data['show_caption'] ) ) {
			$old_style = 'caption';
		} elseif ( ! empty( $data['show_likes'] ) ) {
			$old_style = 'overlay';
		}

		// Older versions drew "slider" with several columns, like today's carousel.
		if ( 'slider' === ( $data['theme'] ?? '' ) && ! array_key_exists( 'post_style', $data ) ) {
			$data['theme'] = 'carousel';
		}

		$accent = sanitize_hex_color( (string) ( $data['accent'] ?? '' ) );

		return array(
			'theme'            => self::choice( $data, 'theme', self::THEMES, 'grid' ),
			'post_style'       => self::choice( $data, 'post_style', self::POST_STYLES, $old_style ),
			'header'           => self::choice( $data, 'header', self::HEADERS, 'none' ),
			'header_title'     => mb_substr( sanitize_text_field( (string) ( $data['header_title'] ?? '' ) ), 0, 120 ),
			'color_scheme'     => self::choice( $data, 'color_scheme', self::SCHEMES, 'transparent' ),
			'accent'           => $accent ? $accent : '#0095f6',
			'aspect'           => self::choice( $data, 'aspect', self::ASPECTS, 'square' ),
			'radius'           => self::clamp( $data['radius'] ?? 6, 0, 40 ),
			'gap_px'           => self::clamp( $data['gap_px'] ?? 8, 0, 100 ),
			'max_width'        => self::clamp( $data['max_width'] ?? 0, 0, 2400 ),
			'item_limit'       => self::clamp( $data['item_limit'] ?? 12, 1, 200 ),
			'cols_desktop'     => self::clamp( $data['cols_desktop'] ?? 4, 1, 12 ),
			'cols_tablet'      => self::clamp( $data['cols_tablet'] ?? 3, 1, 12 ),
			'cols_mobile'      => self::clamp( $data['cols_mobile'] ?? 2, 1, 12 ),
			'sort'             => self::choice( $data, 'sort', self::SORTS, 'newest' ),
			'click'            => self::choice( $data, 'click', self::CLICKS, '_self' === $link_target ? 'same_tab' : 'new_tab' ),
			'link_target'      => $link_target,
			'load_more'        => ! empty( $data['load_more'] ),
			'arrows'           => ! array_key_exists( 'arrows', $data ) || ! empty( $data['arrows'] ),
			'autoplay'         => self::clamp( $data['autoplay'] ?? 0, 0, 30 ),
			'show_user'        => ! array_key_exists( 'show_user', $data ) || ! empty( $data['show_user'] ),
			'show_date'        => ! array_key_exists( 'show_date', $data ) || ! empty( $data['show_date'] ),
			'show_icon'        => ! array_key_exists( 'show_icon', $data ) || ! empty( $data['show_icon'] ),
			'show_likes'       => ! empty( $data['show_likes'] ),
			'show_comments'    => ! empty( $data[ array_key_exists( 'show_comments', $data ) ? 'show_comments' : 'show_likes' ] ),
			'show_caption'     => ! empty( $data['show_caption'] ),
			'show_follow'      => ! empty( $data['show_follow'] ),
			'follow_text'      => mb_substr( sanitize_text_field( (string) ( $data['follow_text'] ?? '' ) ), 0, 60 ),
			'caption_length'   => self::clamp( $data['caption_length'] ?? 120, 0, 1000 ),
			'custom_css'       => self::sanitize_custom_css( is_string( $data['custom_css'] ?? null ) ? $data['custom_css'] : '' ),
			'media_types'      => $types,
			'include_hashtags' => self::tags_to_string( $data['include_hashtags'] ?? '' ),
			'exclude_hashtags' => self::tags_to_string( $data['exclude_hashtags'] ?? '' ),
		);
	}

	/**
	 * Layouts that slide sideways.
	 *
	 * @param array $config Normalized config.
	 */
	private static function is_track( array $config ): bool {
		return in_array( $config['theme'], array( 'carousel', 'slider', 'showcase' ), true );
	}

	/**
	 * Whether posts beyond the limit wait behind "Load more".
	 *
	 * @param array $config Normalized config.
	 */
	public static function reveals_more( array $config ): bool {
		return $config['load_more'] && ! self::is_track( $config );
	}

	/**
	 * The frontend stylesheet.
	 */
	public static function stylesheet(): string {
		return (string) file_get_contents( __DIR__ . '/assets/feed.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
	}

	/**
	 * Feed markup.
	 *
	 * @param array $config  Normalized feed config.
	 * @param array $items   Rows with keys image, video, permalink, caption, type, time, likes, comments.
	 * @param array $profile Keys username, name, avatar, followers, follows, posts.
	 */
	public static function render( array $config, array $items, array $profile ): string {
		$uid   = 'uxstudio-ig-' . ( ++self::$instance );
		$theme = (string) $config['theme'];
		$style = (string) $config['post_style'];

		$is_track  = self::is_track( $config );
		$load_more = self::reveals_more( $config ) && count( $items ) > $config['item_limit'];

		$cols = 'slider' === $theme
			? array( 1, 1, 1 )
			: array( (int) $config['cols_desktop'], (int) $config['cols_tablet'], (int) $config['cols_mobile'] );
		if ( 'highlight' === $theme ) {
			// The big first post spans two columns.
			$cols = array_map( static fn ( int $n ): int => max( 2, $n ), $cols );
		}

		$vars = sprintf(
			'--ig-cols-d:%d;--ig-cols-t:%d;--ig-cols-m:%d;--ig-gap:%dpx;--ig-radius:%dpx;--ig-accent:%s;',
			$cols[0],
			$cols[1],
			$cols[2],
			(int) $config['gap_px'],
			(int) $config['radius'],
			$config['accent']
		);
		if ( $config['max_width'] > 0 ) {
			$vars .= sprintf( 'max-width:%dpx;margin-inline:auto;', (int) $config['max_width'] );
		}

		$classes = array(
			'uxstudio-ig',
			'uxstudio-ig--' . $theme,
			'uxstudio-ig--style-' . $style,
			'uxstudio-ig--scheme-' . $config['color_scheme'],
			'uxstudio-ig--aspect-' . $config['aspect'],
		);

		$html = '<div id="' . esc_attr( $uid ) . '" class="' . esc_attr( implode( ' ', $classes ) ) . '" style="' . esc_attr( $vars ) . '"'
			. ' data-autoplay="' . (int) $config['autoplay'] . '"'
			. ' data-user="' . esc_attr( (string) $profile['username'] ) . '"'
			. ' data-avatar="' . self::url( (string) $profile['avatar'] ) . '"'
			. ' data-label-close="' . esc_attr__( 'Close', 'ux-studio' ) . '"'
			. ' data-label-prev="' . esc_attr__( 'Previous', 'ux-studio' ) . '"'
			. ' data-label-next="' . esc_attr__( 'Next', 'ux-studio' ) . '"'
			. ' data-label-open="' . esc_attr__( 'View on Instagram', 'ux-studio' ) . '">';

		$html .= self::header( $config, $profile );

		$html .= '<div class="uxstudio-ig__viewport">';
		$html .= '<div class="uxstudio-ig__list">';
		foreach ( array_values( $items ) as $index => $item ) {
			$html .= self::item( $config, $item, $profile, $load_more && $index >= $config['item_limit'] );
		}
		$html .= '</div>';
		if ( $is_track && $config['arrows'] ) {
			$html .= '<button type="button" class="uxstudio-ig__arrow uxstudio-ig__arrow--prev" data-ig-move="-1" aria-label="' . esc_attr__( 'Previous', 'ux-studio' ) . '">' . self::icon( 'prev' ) . '</button>';
			$html .= '<button type="button" class="uxstudio-ig__arrow uxstudio-ig__arrow--next" data-ig-move="1" aria-label="' . esc_attr__( 'Next', 'ux-studio' ) . '">' . self::icon( 'next' ) . '</button>';
		}
		$html .= '</div>';

		if ( $load_more ) {
			$html .= '<div class="uxstudio-ig__more-wrap"><button type="button" class="uxstudio-ig__button uxstudio-ig__button--ghost" data-ig-more="' . (int) $config['item_limit'] . '">'
				. esc_html__( 'Load more', 'ux-studio' ) . '</button></div>';
		}

		// The profile headers carry their own button.
		if ( $config['show_follow'] && ! in_array( $config['header'], array( 'profile', 'centered' ), true ) && '' !== (string) $profile['username'] ) {
			$html .= '<div class="uxstudio-ig__follow-wrap">' . self::follow_button( $config, $profile ) . '</div>';
		}

		if ( '' !== $config['custom_css'] ) {
			$html .= '<style>#' . esc_attr( $uid ) . '{' . $config['custom_css'] . '}</style>';
		}

		return $html . '</div>';
	}

	/**
	 * Block above the posts.
	 *
	 * @param array $config  Config.
	 * @param array $profile Profile.
	 */
	private static function header( array $config, array $profile ): string {
		$type = (string) $config['header'];
		if ( 'none' === $type ) {
			return '';
		}
		if ( 'title' === $type ) {
			$title = '' !== $config['header_title'] ? $config['header_title'] : __( 'Latest posts', 'ux-studio' );
			return '<div class="uxstudio-ig__header uxstudio-ig__header--title"><h3 class="uxstudio-ig__title">' . esc_html( $title ) . '</h3></div>';
		}
		if ( '' === (string) $profile['username'] ) {
			return '';
		}

		$html = '<div class="uxstudio-ig__header uxstudio-ig__header--' . esc_attr( $type ) . '">';
		$html .= self::avatar( $profile, 'uxstudio-ig__avatar uxstudio-ig__avatar--big' );
		$html .= '<span class="uxstudio-ig__who"><strong>' . esc_html( (string) $profile['username'] ) . '</strong>';
		if ( '' !== (string) $profile['name'] ) {
			$html .= '<span>' . esc_html( (string) $profile['name'] ) . '</span>';
		}
		$html .= '</span>';

		$counts = array(
			'posts'     => __( 'posts', 'ux-studio' ),
			'followers' => __( 'followers', 'ux-studio' ),
			'follows'   => __( 'following', 'ux-studio' ),
		);
		$stats = '';
		foreach ( $counts as $key => $label ) {
			if ( null !== $profile[ $key ] ) {
				$stats .= '<span><strong>' . esc_html( self::short_number( (int) $profile[ $key ] ) ) . '</strong>' . esc_html( $label ) . '</span>';
			}
		}
		if ( '' !== $stats ) {
			$html .= '<span class="uxstudio-ig__counts">' . $stats . '</span>';
		}
		if ( $config['show_follow'] ) {
			$html .= self::follow_button( $config, $profile );
		}
		return $html . '</div>';
	}

	/**
	 * One post.
	 *
	 * @param array $config  Config.
	 * @param array $item    Media.
	 * @param array $profile Profile.
	 * @param bool  $hidden  Waiting behind "Load more".
	 */
	private static function item( array $config, array $item, array $profile, bool $hidden ): string {
		$style   = (string) $config['post_style'];
		$caption = (string) $item['caption'];
		$short   = self::truncate( $caption, (int) $config['caption_length'] );
		$time    = (int) $item['time'];
		$date    = $time ? date_i18n( (string) get_option( 'date_format' ), $time ) : '';

		$html = '<article class="uxstudio-ig__item"' . ( $hidden ? ' hidden' : '' ) . '>';

		if ( 'card' === $style && ( $config['show_user'] || $config['show_date'] || $config['show_icon'] ) ) {
			$html .= '<div class="uxstudio-ig__top">';
			if ( $config['show_user'] && '' !== (string) $profile['username'] ) {
				$html .= self::avatar( $profile, 'uxstudio-ig__avatar' );
			}
			$html .= '<span class="uxstudio-ig__who">';
			if ( $config['show_user'] ) {
				$html .= '<strong>' . esc_html( (string) $profile['username'] ) . '</strong>';
			}
			if ( $config['show_date'] && '' !== $date ) {
				$html .= '<span>' . esc_html( $date ) . '</span>';
			}
			$html .= '</span>';
			if ( $config['show_icon'] ) {
				$html .= '<a class="uxstudio-ig__iglink" href="' . esc_url( (string) $item['permalink'] ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr__( 'View on Instagram', 'ux-studio' ) . '">' . self::icon( 'instagram' ) . '</a>';
			}
			$html .= '</div>';
		}

		$click = (string) $config['click'];
		$data  = ' data-caption="' . esc_attr( $caption ) . '" data-date="' . esc_attr( $date ) . '" data-image="' . self::url( (string) $item['image'] ) . '"'
			. ' data-video="' . self::url( (string) $item['video'] ) . '" data-link="' . esc_url( (string) $item['permalink'] ) . '"';

		if ( 'none' === $click ) {
			$html .= '<span class="uxstudio-ig__media">';
			$close = '</span>';
		} else {
			$target = 'same_tab' === $click ? '' : ' target="_blank" rel="noopener noreferrer"';
			$html  .= '<a class="uxstudio-ig__media" href="' . esc_url( (string) $item['permalink'] ) . '"' . $target . ( 'popup' === $click ? ' data-ig-popup' . $data : '' ) . '>';
			$close  = '</a>';
		}

		if ( '' !== (string) $item['image'] ) {
			$html .= '<img class="uxstudio-ig__image" src="' . self::url( (string) $item['image'] ) . '" loading="lazy" alt="' . esc_attr( self::truncate( $caption, 120 ) ) . '" />';
		}
		if ( in_array( (string) $item['type'], array( 'VIDEO', 'REELS' ), true ) ) {
			$html .= '<span class="uxstudio-ig__badge">' . self::icon( 'play' ) . '</span>';
		} elseif ( 'CAROUSEL_ALBUM' === (string) $item['type'] ) {
			$html .= '<span class="uxstudio-ig__badge">' . self::icon( 'album' ) . '</span>';
		}

		$stats = self::stats( $config, $item );

		if ( 'overlay' === $style ) {
			$text = $config['show_caption'] ? $short : '';
			if ( '' !== $stats || '' !== $text || $config['show_icon'] ) {
				$html .= '<span class="uxstudio-ig__overlay">';
				if ( '' !== $stats ) {
					$html .= '<span class="uxstudio-ig__stats">' . $stats . '</span>';
				} elseif ( '' === $text ) {
					$html .= self::icon( 'instagram' );
				}
				if ( '' !== $text ) {
					$html .= '<span class="uxstudio-ig__overlay-text">' . esc_html( $text ) . '</span>';
				}
				$html .= '</span>';
			}
		}
		$html .= $close;

		if ( 'card' === $style || 'caption' === $style ) {
			$body = '';
			if ( '' !== $stats ) {
				$body .= '<span class="uxstudio-ig__stats">' . $stats . '</span>';
			}
			if ( $config['show_caption'] && '' !== $short ) {
				$body .= '<span class="uxstudio-ig__caption">' . esc_html( $short ) . '</span>';
			}
			if ( 'caption' === $style && $config['show_date'] && '' !== $date ) {
				$body .= '<span class="uxstudio-ig__date">' . esc_html( $date ) . '</span>';
			}
			if ( '' !== $body ) {
				$html .= '<div class="uxstudio-ig__body">' . $body . '</div>';
			}
		}

		return $html . '</article>';
	}

	/**
	 * Like and comment counters; a number Instagram did not send is left out.
	 *
	 * @param array $config Config.
	 * @param array $item   Media.
	 */
	private static function stats( array $config, array $item ): string {
		$html = '';
		foreach ( array(
			'likes'    => array( 'show_likes', 'heart' ),
			'comments' => array( 'show_comments', 'comment' ),
		) as $key => $spec ) {
			if ( $config[ $spec[0] ] && null !== $item[ $key ] ) {
				$html .= '<span class="uxstudio-ig__stat">' . self::icon( $spec[1] ) . esc_html( self::short_number( (int) $item[ $key ] ) ) . '</span>';
			}
		}
		return $html;
	}

	/**
	 * Link to the profile.
	 *
	 * @param array $config  Config.
	 * @param array $profile Profile.
	 */
	private static function follow_button( array $config, array $profile ): string {
		$text = '' !== $config['follow_text'] ? $config['follow_text'] : __( 'Follow', 'ux-studio' );
		return '<a class="uxstudio-ig__button uxstudio-ig__follow" target="_blank" rel="noopener noreferrer" href="'
			. esc_url( 'https://www.instagram.com/' . $profile['username'] ) . '">' . self::icon( 'instagram' ) . esc_html( $text ) . '</a>';
	}

	/**
	 * Profile picture, or the initial when there is none.
	 *
	 * @param array  $profile Profile.
	 * @param string $classes CSS classes.
	 */
	private static function avatar( array $profile, string $classes ): string {
		if ( '' !== (string) $profile['avatar'] ) {
			return '<img class="' . esc_attr( $classes ) . '" src="' . self::url( (string) $profile['avatar'] ) . '" alt="" loading="lazy" />';
		}
		return '<span class="' . esc_attr( $classes ) . '" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( (string) $profile['username'], 0, 1 ) ) ) . '</span>';
	}

	/**
	 * Escaped address; also lets through the generated sample pictures of the preview.
	 *
	 * @param string $url Address.
	 */
	private static function url( string $url ): string {
		return 0 === strpos( $url, 'data:image/svg+xml;base64,' ) ? esc_attr( $url ) : esc_url( $url );
	}

	/**
	 * Inline line icon.
	 *
	 * @param string $name Icon key.
	 */
	private static function icon( string $name ): string {
		$paths = array(
			'heart'     => '<path d="M19 14c1.5-1.5 3-3.2 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.8 0-3 .5-4.5 2-1.5-1.5-2.7-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4 3 5.5l7 7Z"/>',
			'comment'   => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
			'instagram' => '<rect x="2" y="2" width="20" height="20" rx="5"/><path d="M16 11.4a4 4 0 1 1-7.9 1.2 4 4 0 0 1 7.9-1.2Z"/><path d="M17.5 6.5h.01"/>',
			'play'      => '<path d="m7 4 13 8-13 8Z"/>',
			'album'     => '<rect x="8" y="8" width="13" height="13" rx="2"/><path d="M4 16a2 2 0 0 1-1-2V5a2 2 0 0 1 2-2h9a2 2 0 0 1 2 1"/>',
			'prev'      => '<path d="m15 18-6-6 6-6"/>',
			'next'      => '<path d="m9 18 6-6-6-6"/>',
		);
		return '<svg class="uxstudio-ig__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[ $name ] . '</svg>';
	}

	/**
	 * 12 400 -> 12.4K.
	 *
	 * @param int $number Count.
	 */
	private static function short_number( int $number ): string {
		if ( $number >= 1000000 ) {
			return number_format_i18n( $number / 1000000, 1 ) . 'M';
		}
		if ( $number >= 10000 ) {
			return number_format_i18n( $number / 1000, 1 ) . 'K';
		}
		return number_format_i18n( $number );
	}

	/**
	 * Truncate a caption to a character budget.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max length (0 = unlimited).
	 */
	private static function truncate( string $text, int $max ): string {
		$text = trim( $text );
		if ( '' === $text || 0 === $max || mb_strlen( $text ) <= $max ) {
			return $text;
		}
		return rtrim( mb_substr( $text, 0, $max ) ) . '…';
	}

	/**
	 * Per-feed custom CSS: declarations only, no tags, rule blocks or @import.
	 *
	 * @param string $css Raw CSS declarations.
	 */
	private static function sanitize_custom_css( string $css ): string {
		$css = wp_strip_all_tags( $css );
		$css = str_replace( array( '{', '}', '<', '>', '\\' ), '', $css );
		$css = (string) preg_replace( '/@import|expression\s*\(|javascript:|behavior\s*:/i', '', $css );
		return trim( $css );
	}

	/**
	 * Sanitize a comma list of hashtags for storage.
	 *
	 * @param mixed $raw Raw value (string or array).
	 */
	private static function tags_to_string( $raw ): string {
		if ( is_array( $raw ) ) {
			$raw = implode( ',', $raw );
		}
		$parts = array_filter( array_map( static fn ( $t ) => ltrim( trim( (string) $t ), '#' ), explode( ',', sanitize_text_field( (string) $raw ) ) ) );
		return implode( ',', $parts );
	}

	/**
	 * A value from a fixed list.
	 *
	 * @param array  $data     Raw config.
	 * @param string $key      Key.
	 * @param array  $allowed  Allowed values.
	 * @param string $fallback Default.
	 */
	private static function choice( array $data, string $key, array $allowed, string $fallback ): string {
		$value = $data[ $key ] ?? null;
		return is_string( $value ) && in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	/**
	 * Clamp a value to an int range.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $min   Minimum.
	 * @param int   $max   Maximum.
	 */
	private static function clamp( $value, int $min, int $max ): int {
		return max( $min, min( $max, (int) $value ) );
	}
}
