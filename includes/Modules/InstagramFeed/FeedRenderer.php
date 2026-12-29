<?php
/**
 * Social feed display: config normalization and HTML output, shared by the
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

	public const THEMES       = array( 'grid', 'masonry', 'carousel', 'slider', 'highlight', 'showcase', 'list', 'single' );
	public const POST_STYLES  = array( 'card', 'post', 'video', 'caption', 'overlay', 'user', 'handle', 'badge', 'clean' );
	public const HEADERS      = array( 'none', 'profile', 'centered', 'cover', 'title' );
	public const SCHEMES      = array( 'transparent', 'light', 'outline', 'soft', 'deep', 'dark', 'dark_outline' );
	public const ASPECTS      = array( 'square', 'portrait', 'original' );
	public const SORTS        = array( 'newest', 'oldest', 'likes', 'comments', 'random' );
	public const CLICKS       = array( 'popup', 'new_tab', 'same_tab', 'none' );
	public const POPUP_STYLES = array( 'slider', 'feed' );
	public const FONTS        = array( 'inherit', 'system', 'serif', 'rounded', 'mono', 'custom' );
	public const LANGUAGES    = array( 'auto', 'cs_CZ', 'en_US' );
	public const TABS         = array( 'none', 'sources', 'views' );

	/** Colour overrides of the chosen scheme: config key => CSS variable. */
	private const COLORS = array(
		'c_bg'          => '--ig-bg',
		'c_text'        => '--ig-text',
		'c_card'        => '--ig-card',
		'c_card_text'   => '--ig-card-text',
		'c_muted'       => '--ig-muted',
		'c_border'      => '--ig-border',
		'c_button'      => '--ig-btn',
		'c_button_text' => '--ig-btn-text',
		'c_overlay'     => '--ig-overlay',
		'c_popup_bg'    => '--ig-popup-bg',
		'c_popup_text'  => '--ig-popup-text',
		'c_arrow_bg'    => '--ig-arrow-bg',
		'c_arrow'       => '--ig-arrow',
	);

	/** On/off options that are on unless a saved config says otherwise. */
	private const ON_BY_DEFAULT = array( 'arrows', 'loop', 'show_user', 'show_date', 'show_icon', 'popup_user', 'popup_caption', 'popup_date', 'show_action', 'video_autoplay' );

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

		// Feeds saved before there were other networks show Instagram only; an empty list means all of them.
		$sources = $data['sources'] ?? 'instagram';
		$sources = is_array( $sources ) ? implode( ',', $sources ) : (string) $sources;

		$config = array(
			'sources'          => implode( ',', array_filter( explode( ',', (string) preg_replace( '/[^a-z0-9,\-]/', '', $sources ) ) ) ),
			'tabs'             => self::choice( $data, 'tabs', self::TABS, 'none' ),
			'height'           => self::clamp( $data['height'] ?? 0, 0, 2000 ),
			'show_title'       => ! array_key_exists( 'show_title', $data ) || ! empty( $data['show_title'] ),
			'show_views'       => ! array_key_exists( 'show_views', $data ) || ! empty( $data['show_views'] ),
			'theme'            => self::choice( $data, 'theme', self::THEMES, 'grid' ),
			'post_style'       => self::choice( $data, 'post_style', self::POST_STYLES, $old_style ),
			'header'           => self::choice( $data, 'header', self::HEADERS, 'none' ),
			'header_title'     => mb_substr( sanitize_text_field( (string) ( $data['header_title'] ?? '' ) ), 0, 120 ),
			'color_scheme'     => self::choice( $data, 'color_scheme', self::SCHEMES, 'transparent' ),
			'accent'           => $accent ? $accent : '#0095f6',
			'font'             => self::choice( $data, 'font', self::FONTS, 'inherit' ),
			'font_custom'      => mb_substr( (string) preg_replace( '/[^\p{L}0-9 \-]/u', '', (string) ( $data['font_custom'] ?? '' ) ), 0, 60 ),
			'font_size'        => self::clamp( $data['font_size'] ?? 0, 0, 24 ),
			'aspect'           => self::choice( $data, 'aspect', self::ASPECTS, 'square' ),
			'radius'           => self::clamp( $data['radius'] ?? 6, 0, 40 ),
			'gap_px'           => self::clamp( $data['gap_px'] ?? 8, 0, 100 ),
			'max_width'        => self::clamp( $data['max_width'] ?? 0, 0, 2400 ),
			'item_limit'       => self::clamp( $data['item_limit'] ?? 12, 1, 200 ),
			'cols_mode'        => 'auto' === ( $data['cols_mode'] ?? '' ) ? 'auto' : 'manual',
			'cols_desktop'     => self::clamp( $data['cols_desktop'] ?? 4, 1, 12 ),
			'cols_tablet'      => self::clamp( $data['cols_tablet'] ?? 3, 1, 12 ),
			'cols_mobile'      => self::clamp( $data['cols_mobile'] ?? 2, 1, 12 ),
			'sort'             => self::choice( $data, 'sort', self::SORTS, 'newest' ),
			'click'            => self::choice( $data, 'click', self::CLICKS, '_self' === $link_target ? 'same_tab' : 'new_tab' ),
			'popup_style'      => self::choice( $data, 'popup_style', self::POPUP_STYLES, 'slider' ),
			'language'         => self::choice( $data, 'language', self::LANGUAGES, 'auto' ),
			'date_style'       => 'relative' === ( $data['date_style'] ?? '' ) ? 'relative' : 'absolute',
			'scroll_by'        => 'page' === ( $data['scroll_by'] ?? '' ) ? 'page' : 'item',
			'link_target'      => $link_target,
			'load_more'        => ! empty( $data['load_more'] ),
			'dots'             => ! empty( $data['dots'] ),
			'analytics'        => ! empty( $data['analytics'] ),
			'autoplay'         => self::clamp( $data['autoplay'] ?? 0, 0, 30 ),
			'show_likes'       => ! empty( $data['show_likes'] ),
			'show_comments'    => ! empty( $data[ array_key_exists( 'show_comments', $data ) ? 'show_comments' : 'show_likes' ] ),
			'show_share'       => ! empty( $data['show_share'] ),
			'show_caption'     => ! empty( $data['show_caption'] ),
			'show_follow'      => ! empty( $data['show_follow'] ),
			'follow_text'      => mb_substr( sanitize_text_field( (string) ( $data['follow_text'] ?? '' ) ), 0, 60 ),
			'caption_length'   => self::clamp( $data['caption_length'] ?? 120, 0, 1000 ),
			'custom_css'       => self::sanitize_custom_css( is_string( $data['custom_css'] ?? null ) ? $data['custom_css'] : '' ),
			'custom_js'        => self::sanitize_custom_js( is_string( $data['custom_js'] ?? null ) ? $data['custom_js'] : '' ),
			'media_types'      => $types,
			'include_hashtags' => self::tags_to_string( $data['include_hashtags'] ?? '' ),
			'exclude_hashtags' => self::tags_to_string( $data['exclude_hashtags'] ?? '' ),
		);

		// Feeds saved before this option showed no counts they had switched off.
		$config['popup_stats'] = array_key_exists( 'popup_stats', $data ) ? ! empty( $data['popup_stats'] ) : ( $config['show_likes'] || $config['show_comments'] );

		foreach ( self::ON_BY_DEFAULT as $key ) {
			$config[ $key ] = ! array_key_exists( $key, $data ) || ! empty( $data[ $key ] );
		}
		foreach ( array_keys( self::COLORS ) as $key ) {
			$color          = sanitize_hex_color( (string) ( $data[ $key ] ?? '' ) );
			$config[ $key ] = $color ? $color : '';
		}

		return $config;
	}

	/**
	 * The frontend stylesheet.
	 */
	public static function stylesheet(): string {
		return (string) file_get_contents( __DIR__ . '/assets/feed.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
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
	 * Feed markup.
	 *
	 * @param array $config  Normalized feed config.
	 * @param array $items   Posts with keys source, profile, image, video, embed, permalink, title, caption, type,
	 *                       time, likes, comments, views, duration.
	 * @param array $sources Profiles by source key: network, username, name, avatar, banner, url, posts,
	 *                       followers, follows, views. The first one fills the header.
	 */
	public static function render( array $config, array $items, array $sources ): string {
		$uid   = 'uxstudio-ig-' . ( ++self::$instance );
		$theme = (string) $config['theme'];
		$style = (string) $config['post_style'];

		if ( 'single' === $theme ) {
			$items = array_slice( $items, 0, 1 );
		}

		$is_track  = self::is_track( $config );
		$load_more = self::reveals_more( $config ) && count( $items ) > $config['item_limit'];
		$mixed     = count( $sources ) > 1;

		$classes = array(
			'uxstudio-ig',
			'uxstudio-ig--' . $theme,
			'uxstudio-ig--style-' . $style,
			'uxstudio-ig--scheme-' . $config['color_scheme'],
			'uxstudio-ig--aspect-' . $config['aspect'],
		);
		if ( 'auto' === $config['cols_mode'] && ! in_array( $theme, array( 'slider', 'list', 'single' ), true ) ) {
			$classes[] = 'uxstudio-ig--auto';
		}
		if ( $config['height'] > 0 && ! $is_track ) {
			$classes[] = 'uxstudio-ig--scroll';
		}

		$flags = array(
			'autoplay'   => (int) $config['autoplay'],
			'loop'       => (int) $config['loop'],
			'dots'       => (int) ( $is_track && $config['dots'] ),
			'scroll'     => $config['scroll_by'],
			'ga'         => (int) $config['analytics'],
			'popup'      => $config['popup_style'],
			'video'      => (int) $config['video_autoplay'],
			'popup-user' => (int) $config['popup_user'],
		);

		$html = '<div id="' . esc_attr( $uid ) . '" class="' . esc_attr( implode( ' ', $classes ) ) . '" style="' . esc_attr( self::variables( $config ) ) . '"';
		foreach ( $flags as $name => $value ) {
			$html .= ' data-' . $name . '="' . esc_attr( (string) $value ) . '"';
		}
		$html .= ' data-label-close="' . esc_attr__( 'Close', 'ux-studio' ) . '"'
			. ' data-label-prev="' . esc_attr__( 'Previous', 'ux-studio' ) . '"'
			. ' data-label-next="' . esc_attr__( 'Next', 'ux-studio' ) . '"'
			. ' data-label-copied="' . esc_attr__( 'Link copied', 'ux-studio' ) . '">';

		$html .= self::header( $config, (array) reset( $sources ) );
		$html .= self::tabs( $config, $sources );

		$html .= '<div class="uxstudio-ig__viewport">';
		$html .= '<div class="uxstudio-ig__list">';
		foreach ( array_values( $items ) as $index => $item ) {
			$html .= self::item( $config, $item, $mixed, $load_more && $index >= $config['item_limit'] );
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
		if ( $config['show_follow'] && ! in_array( $config['header'], array( 'profile', 'centered', 'cover' ), true ) ) {
			$buttons = '';
			$named   = count( array_unique( array_column( $sources, 'network' ) ) ) > 1;
			$seen    = array();
			foreach ( $sources as $profile ) {
				// A channel and its playlist need one button, the channel's.
				if ( ! isset( $seen[ $profile['network'] ] ) ) {
					$buttons .= self::follow_button( $config, $profile, $named );
					$seen[ $profile['network'] ] = true;
				}
			}
			if ( '' !== $buttons ) {
				$html .= '<div class="uxstudio-ig__follow-wrap">' . $buttons . '</div>';
			}
		}

		if ( '' !== $config['custom_css'] ) {
			$html .= '<style>#' . esc_attr( $uid ) . '{' . $config['custom_css'] . '}</style>';
		}

		$html .= '</div>';

		if ( '' !== $config['custom_js'] ) {
			// Saved only by users allowed to add scripts (unfiltered_html).
			$html .= '<script>(function(feed){' . "\n" . $config['custom_js'] . "\n" . '}(document.getElementById(' . wp_json_encode( $uid ) . ')));</script>';
		}

		return $html;
	}

	/**
	 * Switches above the posts: by source, or between posts and a plain photo grid.
	 *
	 * @param array $config  Config.
	 * @param array $sources Profiles by source key.
	 */
	private static function tabs( array $config, array $sources ): string {
		$tabs = array();
		if ( 'sources' === $config['tabs'] && count( $sources ) > 1 ) {
			$tabs[''] = __( 'All', 'ux-studio' );
			$networks = array_count_values( array_column( $sources, 'network' ) );
			foreach ( $sources as $key => $profile ) {
				$label        = Networks::label( (string) $profile['network'] );
				$tabs[ $key ] = $networks[ $profile['network'] ] > 1 && '' !== (string) $profile['username'] ? (string) $profile['username'] : $label;
			}
		} elseif ( 'views' === $config['tabs'] && ! self::is_track( $config ) ) {
			$tabs = array(
				''       => __( 'Posts', 'ux-studio' ),
				'photos' => __( 'Photos', 'ux-studio' ),
			);
		}
		if ( ! $tabs ) {
			return '';
		}

		$attribute = 'sources' === $config['tabs'] ? 'data-ig-source' : 'data-ig-view';
		$html      = '<div class="uxstudio-ig__tabs" role="group">';
		foreach ( $tabs as $value => $label ) {
			$html .= '<button type="button" class="uxstudio-ig__tab" ' . $attribute . '="' . esc_attr( (string) $value ) . '" aria-pressed="' . ( '' === $value ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
		}
		return $html . '</div>';
	}

	/**
	 * Inline CSS variables of one feed.
	 *
	 * @param array $config Config.
	 */
	private static function variables( array $config ): string {
		$cols = in_array( $config['theme'], array( 'slider', 'list', 'single' ), true )
			? array( 1, 1, 1 )
			: array( (int) $config['cols_desktop'], (int) $config['cols_tablet'], (int) $config['cols_mobile'] );
		if ( 'highlight' === $config['theme'] ) {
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
		foreach ( self::COLORS as $key => $variable ) {
			if ( '' !== $config[ $key ] ) {
				$vars .= $variable . ':' . $config[ $key ] . ';';
			}
		}

		$fonts = array(
			'system'  => '-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif',
			'serif'   => 'Georgia,"Times New Roman",serif',
			'rounded' => 'ui-rounded,"SF Pro Rounded","Nunito",system-ui,sans-serif',
			'mono'    => 'ui-monospace,Menlo,Consolas,monospace',
			'custom'  => '' !== $config['font_custom'] ? '"' . $config['font_custom'] . '",sans-serif' : '',
		);
		if ( ! empty( $fonts[ $config['font'] ] ) ) {
			$vars .= 'font-family:' . $fonts[ $config['font'] ] . ';';
		}
		if ( $config['font_size'] > 0 ) {
			$vars .= sprintf( 'font-size:%dpx;', max( 10, (int) $config['font_size'] ) );
		}
		if ( $config['height'] > 0 ) {
			$vars .= sprintf( '--ig-height:%dpx;', max( 200, (int) $config['height'] ) );
		}
		if ( $config['max_width'] > 0 ) {
			$vars .= sprintf( 'max-width:%dpx;margin-inline:auto;', (int) $config['max_width'] );
		}
		return $vars;
	}

	/**
	 * Block above the posts.
	 *
	 * @param array $config  Config.
	 * @param array $profile Profile of the first source, empty when there is none.
	 */
	private static function header( array $config, array $profile ): string {
		$type    = (string) $config['header'];
		$network = (string) ( $profile['network'] ?? 'instagram' );
		if ( 'none' === $type ) {
			return '';
		}
		if ( 'title' === $type ) {
			$title = '' !== $config['header_title'] ? $config['header_title'] : __( 'Latest posts', 'ux-studio' );
			return '<div class="uxstudio-ig__header uxstudio-ig__header--title"><h3 class="uxstudio-ig__title">' . self::icon( $network ) . esc_html( $title ) . '</h3></div>';
		}
		if ( '' === (string) ( $profile['username'] ?? '' ) ) {
			return '';
		}

		$html = '<div class="uxstudio-ig__header uxstudio-ig__header--' . esc_attr( $type ) . '">';
		if ( 'centered' === $type && '' !== $config['header_title'] ) {
			$html .= '<h3 class="uxstudio-ig__title">' . esc_html( $config['header_title'] ) . '</h3>';
		}
		if ( 'cover' === $type ) {
			$html .= '<span class="uxstudio-ig__cover">' . ( '' !== (string) $profile['banner'] ? '<img src="' . self::url( (string) $profile['banner'] ) . '" alt="" loading="lazy" />' : '' ) . '</span>';
		}
		$html .= '<span class="uxstudio-ig__ring">' . self::avatar( $profile, 'uxstudio-ig__avatar uxstudio-ig__avatar--big' ) . '</span>';
		$html .= '<span class="uxstudio-ig__who"><strong>' . esc_html( (string) $profile['username'] ) . '</strong>';
		if ( '' !== (string) $profile['name'] ) {
			$html .= '<span>' . esc_html( (string) $profile['name'] ) . '</span>';
		}
		$html .= '</span>';

		$counts = array(
			'posts'     => 'youtube' === $network || 'tiktok' === $network ? __( 'videos', 'ux-studio' ) : __( 'posts', 'ux-studio' ),
			'followers' => 'youtube' === $network ? __( 'subscribers', 'ux-studio' ) : __( 'followers', 'ux-studio' ),
			'follows'   => __( 'following', 'ux-studio' ),
			'views'     => __( 'views', 'ux-studio' ),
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
			$html .= '<span class="uxstudio-ig__actions">' . self::follow_button( $config, $profile, false );
			if ( 'cover' === $type && '' !== (string) $profile['url'] ) {
				$html .= '<button type="button" class="uxstudio-ig__button uxstudio-ig__button--ghost" data-ig-share="' . esc_url( (string) $profile['url'] ) . '">' . self::icon( 'share' ) . esc_html_x( 'Share', 'button that shares a link', 'ux-studio' ) . '</button>';
			}
			$html .= '</span>';
		}
		return $html . '</div>';
	}

	/**
	 * One post.
	 *
	 * @param array $config Config.
	 * @param array $item   Post.
	 * @param bool  $mixed  Whether the feed combines several sources.
	 * @param bool  $hidden Waiting behind "Load more".
	 */
	private static function item( array $config, array $item, bool $mixed, bool $hidden ): string {
		$style   = (string) $config['post_style'];
		$profile = (array) $item['profile'];
		$network = (string) $profile['network'];
		$caption = trim( (string) $item['caption'] );
		$title   = trim( (string) $item['title'] );
		$date    = self::date( $config, (int) $item['time'] );
		$link    = esc_url( (string) $item['permalink'] );
		$user    = (string) $profile['username'];
		$image   = (string) $item['image'];
		/* translators: %s: name of a social network */
		$view_on = sprintf( __( 'View on %s', 'ux-studio' ), Networks::label( $network ) );

		$html = '<article class="uxstudio-ig__item' . ( 'youtube' === $network ? ' uxstudio-ig__item--youtube' : '' ) . ( '' === $image ? ' uxstudio-ig__item--text' : '' ) . '" data-source="' . esc_attr( (string) $item['source'] ) . '"' . ( $hidden ? ' hidden' : '' ) . '>';

		if ( ( 'card' === $style || 'post' === $style ) && ( $config['show_user'] || $config['show_date'] || $config['show_icon'] ) ) {
			$html .= '<div class="uxstudio-ig__top">';
			if ( $config['show_user'] && '' !== $user ) {
				$html .= '<span class="uxstudio-ig__ring">' . self::avatar( $profile, 'uxstudio-ig__avatar' ) . '</span>';
			}
			$html .= '<span class="uxstudio-ig__who">';
			if ( $config['show_user'] ) {
				$html .= '<strong>' . esc_html( $user ) . '</strong>';
			}
			if ( $config['show_date'] && '' !== $date ) {
				$html .= '<span>' . esc_html( $date ) . '</span>';
			}
			$html .= '</span>';
			if ( $config['show_icon'] ) {
				$html .= '<a class="uxstudio-ig__iglink" href="' . $link . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $view_on ) . '">' . self::icon( $network ) . '</a>';
			}
			$html .= '</div>';
		}

		// A post reads like on the network: the text first, the picture under it.
		if ( 'post' === $style && $config['show_caption'] && '' !== $caption ) {
			$html .= '<div class="uxstudio-ig__body uxstudio-ig__body--lead">' . self::caption( $caption, (int) $config['caption_length'], $network ) . '</div>';
		}

		$click = (string) $config['click'];
		$data  = ' data-caption="' . esc_attr( $config['popup_caption'] ? $caption : '' ) . '"'
			. ' data-title="' . esc_attr( $config['popup_caption'] ? $title : '' ) . '"'
			. ' data-date="' . esc_attr( $config['popup_date'] ? $date : '' ) . '"'
			. ' data-likes="' . esc_attr( $config['popup_stats'] && null !== $item['likes'] ? self::short_number( (int) $item['likes'] ) : '' ) . '"'
			. ' data-comments="' . esc_attr( $config['popup_stats'] && null !== $item['comments'] ? self::short_number( (int) $item['comments'] ) : '' ) . '"'
			. ' data-user="' . esc_attr( $user ) . '" data-avatar="' . self::url( (string) $profile['avatar'] ) . '" data-network="' . esc_attr( $network ) . '"'
			. ' data-open="' . esc_attr( $config['show_action'] ? $view_on : '' ) . '"'
			. ' data-image="' . self::url( $image ) . '" data-video="' . self::url( (string) $item['video'] ) . '" data-embed="' . esc_url( (string) $item['embed'] ) . '" data-link="' . $link . '"';

		// A single embedded video plays where it stands.
		$inline = 'single' === $config['theme'] && '' !== (string) $item['embed'] && 'popup' === $click;

		// A text-only post has no picture to click; the other styles put its text where the picture would be.
		if ( '' !== $image || 'post' !== $style ) {
			if ( 'none' === $click ) {
				$html .= '<span class="uxstudio-ig__media">';
				$close = '</span>';
			} else {
				$target = 'same_tab' === $click ? '' : ' target="_blank" rel="noopener noreferrer"';
				$hook   = '';
				if ( 'popup' === $click ) {
					$hook = ( $inline ? ' data-ig-inline' : ' data-ig-popup' ) . $data;
				}
				$html .= '<a class="uxstudio-ig__media" href="' . $link . '"' . $target . $hook . '>';
				$close = '</a>';
			}

			if ( '' !== $image ) {
				$html .= '<img class="uxstudio-ig__image" src="' . self::url( $image ) . '" loading="lazy" alt="' . esc_attr( mb_substr( '' !== $title ? $title : $caption, 0, 120 ) ) . '" />';
			} else {
				$html .= '<span class="uxstudio-ig__textcard">' . esc_html( self::shorten( $caption, 160 ) ) . '</span>';
			}
			$is_video = in_array( (string) $item['type'], array( 'VIDEO', 'REELS' ), true );
			if ( 'badge' === $style ) {
				$html .= '<span class="uxstudio-ig__badge">' . self::icon( $network ) . '</span>';
			} elseif ( $is_video ) {
				$html .= '<span class="uxstudio-ig__badge' . ( 'video' === $style || 'single' === $config['theme'] ? ' uxstudio-ig__badge--center' : '' ) . '">' . self::icon( 'play' ) . '</span>';
			} elseif ( 'CAROUSEL_ALBUM' === (string) $item['type'] ) {
				$html .= '<span class="uxstudio-ig__badge">' . self::icon( 'album' ) . '</span>';
			}
			if ( $is_video && ! empty( $item['duration'] ) ) {
				$seconds = (int) $item['duration'];
				$html   .= '<span class="uxstudio-ig__duration">' . esc_html( $seconds >= 3600 ? gmdate( 'G:i:s', $seconds ) : sprintf( '%d:%02d', intdiv( $seconds, 60 ), $seconds % 60 ) ) . '</span>';
			}
			// With several sources a picture says where it is from.
			if ( $mixed && 'badge' !== $style && 'card' !== $style && 'post' !== $style ) {
				$html .= '<span class="uxstudio-ig__net">' . self::icon( $network ) . '</span>';
			}

			if ( ( 'user' === $style || 'handle' === $style ) && '' !== $user ) {
				$html .= '<span class="uxstudio-ig__strip">';
				$html .= 'user' === $style ? self::avatar( $profile, 'uxstudio-ig__avatar' ) . '<span class="uxstudio-ig__who"><strong>' . esc_html( $user ) . '</strong>'
					. ( $config['show_date'] && '' !== $date ? '<span>' . esc_html( $date ) . '</span>' : '' ) . '</span>' : self::icon( $network ) . '<span>@' . esc_html( $user ) . '</span>';
				$html .= '</span>';
			}

			if ( in_array( $style, array( 'overlay', 'user', 'handle', 'badge' ), true ) ) {
				$stats = self::stats( $config, $item, '' );
				$text  = 'overlay' === $style && $config['show_caption'] ? ( '' !== $title ? $title : $caption ) : '';
				if ( '' !== $stats || '' !== $text || ( 'overlay' === $style && $config['show_icon'] ) ) {
					$html .= '<span class="uxstudio-ig__overlay">';
					if ( '' !== $stats ) {
						$html .= '<span class="uxstudio-ig__stats">' . $stats . '</span>';
					} elseif ( '' === $text ) {
						$html .= self::icon( $network );
					}
					if ( '' !== $text ) {
						$html .= '<span class="uxstudio-ig__overlay-text">' . esc_html( self::shorten( $text, (int) $config['caption_length'] ) ) . '</span>';
					}
					$html .= '</span>';
				}
			}
			$html .= $close;
		}

		if ( 'video' === $style ) {
			$body = '';
			if ( $config['show_title'] ) {
				$heading = '' !== $title ? $title : self::shorten( $caption, 90 );
				if ( '' !== $heading ) {
					$body .= '<a class="uxstudio-ig__heading" href="' . $link . '" target="_blank" rel="noopener noreferrer">' . esc_html( $heading ) . '</a>';
				}
			}
			$meta = array();
			if ( $config['show_views'] && null !== $item['views'] ) {
				/* translators: %s: number of views */
				$meta[] = sprintf( __( '%s views', 'ux-studio' ), self::short_number( (int) $item['views'] ) );
			}
			if ( $config['show_date'] && '' !== $date ) {
				$meta[] = $date;
			}
			if ( $meta ) {
				$body .= '<span class="uxstudio-ig__date">' . esc_html( implode( ' · ', $meta ) ) . '</span>';
			}
			if ( $config['show_caption'] && '' !== $caption && $caption !== $title ) {
				$body .= self::caption( $caption, (int) $config['caption_length'], $network );
			}
			$stats = self::stats( $config, $item, (string) $item['permalink'] );
			if ( '' !== $stats ) {
				$body .= '<div class="uxstudio-ig__stats">' . $stats . '</div>';
			}
			if ( '' !== $body ) {
				$html .= '<div class="uxstudio-ig__body">' . $body . '</div>';
			}
		}

		if ( 'card' === $style || 'caption' === $style || 'post' === $style ) {
			$body  = '';
			$stats = self::stats( $config, $item, (string) $item['permalink'] );
			if ( '' !== $stats ) {
				$body .= '<div class="uxstudio-ig__stats">' . $stats . '</div>';
			}
			// A text post already shows its text in the card's picture place.
			if ( 'post' !== $style && $config['show_caption'] && '' !== $caption && '' !== $image ) {
				$body .= self::caption( $caption, (int) $config['caption_length'], $network );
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
	 * Caption with links and, when it is longer than the budget, a "more" button.
	 *
	 * @param string $caption Full text.
	 * @param int    $max     Visible characters (0 = everything).
	 * @param string $network Network the text comes from.
	 */
	private static function caption( string $caption, int $max, string $network ): string {
		if ( 0 === $max || mb_strlen( $caption ) <= $max ) {
			return '<div class="uxstudio-ig__caption">' . self::rich( $caption, $network ) . '</div>';
		}
		return '<div class="uxstudio-ig__caption"><span data-ig-short>' . self::rich( rtrim( self::shorten( $caption, $max ), '…' ), $network ) . '…</span>'
			. '<span data-ig-full hidden>' . self::rich( $caption, $network ) . '</span> '
			. '<button type="button" class="uxstudio-ig__textbutton" data-ig-expand>' . esc_html__( 'more', 'ux-studio' ) . '</button></div>';
	}

	/**
	 * Cut a text without leaving half of a #hashtag or @mention behind.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters (0 = everything).
	 */
	private static function shorten( string $text, int $max ): string {
		if ( 0 === $max || mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max );
		if ( preg_match( '/[\p{L}0-9_.]/u', mb_substr( $text, $max, 1 ) ) ) {
			$cut = (string) preg_replace( '/[#@][\p{L}0-9_.]*$/u', '', $cut );
		}
		return rtrim( $cut ) . '…';
	}

	/**
	 * Escaped text whose #hashtags and @mentions link to their network.
	 *
	 * @param string $text    Plain text.
	 * @param string $network Network.
	 */
	private static function rich( string $text, string $network ): string {
		$parts = preg_split( '/((?<![\p{L}0-9_])[#@][\p{L}0-9_]+(?:\.[\p{L}0-9_]+)*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$html  = '';
		foreach ( is_array( $parts ) ? $parts : array( $text ) as $index => $part ) {
			$url = 1 === $index % 2 ? Networks::token_url( $network, $part ) : '';
			if ( '' !== $url ) {
				$html .= '<a class="uxstudio-ig__tag" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $part ) . '</a>';
			} else {
				$html .= esc_html( $part );
			}
		}
		return $html;
	}

	/**
	 * Publication date as the feed wants it.
	 *
	 * @param array $config Config.
	 * @param int   $time   Unix time, 0 when unknown.
	 */
	private static function date( array $config, int $time ): string {
		if ( ! $time ) {
			return '';
		}
		// Calendar days in the site's time zone, not blocks of 24 hours.
		$days = (int) round( ( strtotime( (string) wp_date( 'Y-m-d' ) ) - strtotime( (string) wp_date( 'Y-m-d', $time ) ) ) / 86400 );
		if ( 'relative' === $config['date_style'] && $days >= 0 && $days < 7 ) {
			if ( 0 === $days ) {
				return __( 'Today', 'ux-studio' );
			}
			/* translators: %d: number of days, 2 or more */
			return 1 === $days ? __( 'Yesterday', 'ux-studio' ) : sprintf( __( '%d days ago', 'ux-studio' ), $days );
		}
		return (string) date_i18n( (string) get_option( 'date_format' ), $time );
	}

	/**
	 * Counters; a number Instagram did not send is left out. With a permalink the
	 * icons are buttons that work: like and comment open the post, share copies it.
	 *
	 * @param array  $config Config.
	 * @param array  $item   Media.
	 * @param string $link   Post address, '' for a plain read-out.
	 */
	private static function stats( array $config, array $item, string $link ): string {
		$html    = '';
		$network = Networks::label( (string) $item['profile']['network'] );
		foreach ( array(
			/* translators: %s: name of a social network */
			'likes'    => array( 'show_likes', 'heart', sprintf( __( 'Like on %s', 'ux-studio' ), $network ) ),
			/* translators: %s: name of a social network */
			'comments' => array( 'show_comments', 'comment', sprintf( __( 'Comment on %s', 'ux-studio' ), $network ) ),
		) as $key => $spec ) {
			if ( ! $config[ $spec[0] ] ) {
				continue;
			}
			$count = null !== $item[ $key ] ? esc_html( self::short_number( (int) $item[ $key ] ) ) : '';
			// A network that sends no number gets no icon either, except Instagram which may hide the number only.
			if ( '' !== $link && ( '' !== $count || 'Instagram' === $network ) ) {
				$html .= '<a class="uxstudio-ig__stat" href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $spec[2] ) . '">' . self::icon( $spec[1] ) . $count . '</a>';
			} elseif ( '' !== $count ) {
				$html .= '<span class="uxstudio-ig__stat">' . self::icon( $spec[1] ) . $count . '</span>';
			}
		}
		if ( '' !== $link && $config['show_share'] ) {
			$html .= '<button type="button" class="uxstudio-ig__stat uxstudio-ig__textbutton" data-ig-share="' . esc_url( $link ) . '" aria-label="' . esc_attr_x( 'Share', 'button that shares a link', 'ux-studio' ) . '">' . self::icon( 'share' ) . '</button>';
		}
		return $html;
	}

	/**
	 * Link to the profile.
	 *
	 * @param array $config  Config.
	 * @param array $profile Profile.
	 * @param bool  $named   Say which network, for feeds with several.
	 */
	private static function follow_button( array $config, array $profile, bool $named ): string {
		if ( '' === (string) ( $profile['url'] ?? '' ) ) {
			return '';
		}
		$network = (string) $profile['network'];
		$text    = '' !== $config['follow_text'] ? $config['follow_text'] : Networks::follow_text( $network );
		return '<a class="uxstudio-ig__button uxstudio-ig__follow uxstudio-ig__follow--' . esc_attr( $network ) . '" target="_blank" rel="noopener noreferrer" href="'
			. esc_url( (string) $profile['url'] ) . '">' . self::icon( $network ) . esc_html( $named ? $text . ' · ' . Networks::label( $network ) : $text ) . '</a>';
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
			'share'     => '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
			'play'      => '<path d="m7 4 13 8-13 8Z"/>',
			'album'     => '<rect x="8" y="8" width="13" height="13" rx="2"/><path d="M4 16a2 2 0 0 1-1-2V5a2 2 0 0 1 2-2h9a2 2 0 0 1 2 1"/>',
			'prev'      => '<path d="m15 18-6-6 6-6"/>',
			'next'      => '<path d="m9 18 6-6-6-6"/>',
		);
		return '<svg class="uxstudio-ig__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ( $paths[ $name ] ?? Networks::icon_path( $name ) ) . '</svg>';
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
	 * Per-feed script: stored as typed, only kept from closing its own tag. Who
	 * may save it is decided by the module.
	 *
	 * @param string $js Raw script.
	 */
	private static function sanitize_custom_js( string $js ): string {
		return trim( (string) preg_replace( array( '/<\/(script)/i', '/<!--/' ), array( '<\/$1', '<\!--' ), mb_substr( $js, 0, 20000 ) ) );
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
