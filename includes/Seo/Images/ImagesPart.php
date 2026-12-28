<?php
/**
 * The images part: missing alt, title and caption are filled while the page is rendered. No SQL, nothing is saved.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Images;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Links\Html;
use UxStudio\Seo\Part;
use UxStudio\Seo\Rest\ImagesController;
use UxStudio\Seo\Variables;

defined( 'ABSPATH' ) || exit;

final class ImagesPart implements Part {

	/** @var array{filename:string,image_title:string} Image the variables currently speak about. */
	private static array $image = array(
		'filename'    => '',
		'image_title' => '',
	);

	public static function boot(): void {
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'schema' ), 10, 2 );
		add_filter( 'uxstudio_seo_runtime', array( self::class, 'runtime' ), 10, 2 );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		self::register_variables();

		if ( is_admin() || ! Coexist::output_allowed() ) {
			return;
		}
		add_filter( 'wp_content_img_tag', array( self::class, 'content_tag' ), 20, 3 );
		add_filter( 'wp_get_attachment_image_attributes', array( self::class, 'attachment_attributes' ), 20, 2 );
		add_filter( 'render_block_core/image', array( self::class, 'caption' ), 20 );
		add_filter( 'get_avatar_data', array( self::class, 'avatar' ), 20, 2 );
	}

	public static function rest(): void {
		( new ImagesController() )->register_routes();
	}

	public static function register_variables(): void {
		Variables::register( 'filename', static fn (): string => self::$image['filename'], __( 'File name of the image', 'ux-studio' ) );
		Variables::register( 'image_title', static fn (): string => self::$image['image_title'], __( 'Title of the image', 'ux-studio' ) );
	}

	/** Context of the page the image is shown on. */
	private static function context(): Context {
		$post = get_post();
		return $post instanceof \WP_Post ? new Context( 'post', (int) $post->ID, (string) $post->post_type, 1, $post ) : new Context( 'other' );
	}

	/**
	 * Text of one attribute from its format.
	 *
	 * @param string $key alt|title|caption.
	 */
	public static function text( string $key, string $src, int $attachment_id ): string {
		$attachment  = $attachment_id > 0 ? get_post( $attachment_id ) : null;
		self::$image = array(
			'filename'    => Attributes::filename_text( $src ),
			'image_title' => $attachment ? (string) $attachment->post_title : '',
		);
		$format = (string) Config::runtime( 'images.' . $key . '_format', '%filename%' );
		$value  = trim( Variables::replace( $format, self::context() ) );
		return Attributes::letter_case( $value, (string) Config::runtime( 'images.' . $key . '_case', 'none' ) );
	}

	/** The alt stored in the media library wins over the format. Attachment meta is already primed by core. */
	private static function alt_text( string $src, int $attachment_id ): string {
		$own = $attachment_id > 0 ? trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ) : '';
		return '' !== $own ? $own : self::text( 'alt', $src, $attachment_id );
	}

	public static function content_tag( $tag, $context = '', $attachment_id = 0 ): string {
		$tag = (string) $tag;
		$alt = Config::runtime( 'images.alt', true );
		$ttl = Config::runtime( 'images.title', false );
		if ( ! $alt && ! $ttl ) {
			return $tag;
		}
		$id  = (int) $attachment_id;
		$src = (string) Html::attribute( $tag, 'src' );
		return Attributes::fill_tag(
			$tag,
			$alt ? static fn (): string => self::alt_text( $src, $id ) : null,
			$ttl ? static fn (): string => self::text( 'title', $src, $id ) : null,
			(bool) Config::runtime( 'images.keep_empty', true )
		);
	}

	public static function attachment_attributes( $attr, $attachment = null ): array {
		$attr = (array) $attr;
		$id   = (int) ( $attachment->ID ?? 0 );
		$src  = (string) ( $attr['src'] ?? '' );
		// An empty alt stored in the library is a decision; an empty one with nothing stored is just missing.
		$chosen = $id > 0 && Config::runtime( 'images.keep_empty', true ) && metadata_exists( 'post', $id, '_wp_attachment_image_alt' );
		if ( Config::runtime( 'images.alt', true ) && '' === trim( (string) ( $attr['alt'] ?? '' ) ) && ! $chosen ) {
			$attr['alt'] = self::alt_text( $src, $id );
		}
		if ( Config::runtime( 'images.title', false ) && '' === trim( (string) ( $attr['title'] ?? '' ) ) ) {
			$title = self::text( 'title', $src, $id );
			if ( '' !== $title ) {
				$attr['title'] = $title;
			}
		}
		return $attr;
	}

	/** Image block without a caption. */
	public static function caption( $html ): string {
		$html = (string) $html;
		if ( ! Config::runtime( 'images.caption', false ) || false !== stripos( $html, '<figcaption' ) ) {
			return $html;
		}
		$end = strripos( $html, '</figure>' );
		if ( false === $end || ! preg_match( '/<img\b[^>]*>/i', $html, $img ) ) {
			return $html;
		}
		$id   = preg_match( '/\bwp-image-(\d+)/', $img[0], $m ) ? (int) $m[1] : 0;
		$text = self::text( 'caption', (string) Html::attribute( $img[0], 'src' ), $id );
		return '' === $text ? $html : substr_replace( $html, '<figcaption class="wp-element-caption">' . esc_html( $text ) . '</figcaption>', $end, 0 );
	}

	public static function avatar( $args, $id_or_email = null ): array {
		$args = (array) $args;
		if ( ! Config::runtime( 'images.avatars', false ) || '' !== trim( (string) ( $args['alt'] ?? '' ) ) ) {
			return $args;
		}
		$name = '';
		if ( $id_or_email instanceof \WP_Comment ) {
			$name = (string) $id_or_email->comment_author;
		} elseif ( $id_or_email instanceof \WP_Post ) {
			$name = (string) get_the_author_meta( 'display_name', (int) $id_or_email->post_author );
		} elseif ( $id_or_email instanceof \WP_User ) {
			$name = (string) $id_or_email->display_name;
		} elseif ( is_numeric( $id_or_email ) ) {
			$name = (string) get_the_author_meta( 'display_name', (int) $id_or_email );
		}
		// Never the e-mail address.
		$args['alt'] = '' !== $name && ! str_contains( $name, '@' ) ? $name : __( 'Profile picture', 'ux-studio' );
		return $args;
	}

	public static function runtime( $runtime, $stored ): array {
		$own = (array) ( $stored['images'] ?? array() );
		if ( $own ) {
			$runtime['images'] = $own;
		}
		return (array) $runtime;
	}

	public static function schema( $fields, $section ): array {
		if ( 'images' !== $section ) {
			return (array) $fields;
		}
		$cases = array(
			'none'     => __( 'Leave as it is', 'ux-studio' ),
			'lower'    => __( 'all lower case', 'ux-studio' ),
			'upper'    => __( 'ALL UPPER CASE', 'ux-studio' ),
			'title'    => __( 'Capitalize Every Word', 'ux-studio' ),
			'sentence' => __( 'Capitalize the first letter', 'ux-studio' ),
		);
		$toggle = static fn ( string $key, string $label, bool $default ): array => array( 'key' => $key, 'type' => 'toggle', 'label' => $label, 'default' => $default );
		$format = static fn ( string $key, string $label ): array => array( 'key' => $key, 'type' => 'template', 'label' => $label, 'default' => '%filename%' );
		$case   = static fn ( string $key, string $label ): array => array( 'key' => $key, 'type' => 'select', 'label' => $label, 'options' => $cases, 'default' => 'none' );
		return array(
			$toggle( 'alt', __( 'Fill in missing alternative texts', 'ux-studio' ), true ),
			$format( 'alt_format', __( 'Alternative text format (%filename%, %image_title%, %title%, %sitename%)', 'ux-studio' ) ),
			$case( 'alt_case', __( 'Letter case of alternative texts', 'ux-studio' ) ),
			$toggle( 'keep_empty', __( 'Keep an empty alternative text as decorative (the block editor writes one for images without a description)', 'ux-studio' ), true ),
			$toggle( 'title', __( 'Fill in missing image titles', 'ux-studio' ), false ),
			$format( 'title_format', __( 'Image title format', 'ux-studio' ) ),
			$case( 'title_case', __( 'Letter case of image titles', 'ux-studio' ) ),
			$toggle( 'caption', __( 'Add a caption to image blocks without one', 'ux-studio' ), false ),
			$format( 'caption_format', __( 'Caption format', 'ux-studio' ) ),
			$case( 'caption_case', __( 'Letter case of captions', 'ux-studio' ) ),
			$toggle( 'avatars', __( 'Describe avatars with the name of the person', 'ux-studio' ), false ),
		);
	}
}
