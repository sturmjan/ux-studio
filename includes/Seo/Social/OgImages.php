<?php
/**
 * Derivative sharing images of pages: source, generation, checks and clean-up.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Resolver;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * build() runs on save or in the queue, never on a page view. It writes uploads/uxstudio-seo/og/<name>-<hash>.jpg
 * and remembers it; the filter uxstudio_seo_og_image then offers the file as long as the source it was made from
 * is still the one the page would use. Otherwise the original is shared.
 */
final class OgImages {

	public const DIR        = 'uxstudio-seo/og';
	public const TRASH      = 'uxstudio_seo_og_trash';
	public const GRACE_DAYS = 30;

	/** True while the source is being determined, so the filter leaves it alone. */
	private static bool $raw = false;

	/** Filter uxstudio_seo_og_image. */
	public static function filter( $image, $context ) {
		if ( self::$raw || ! $context instanceof Context ) {
			return $image;
		}
		$ref = Store::ref( $context );
		if ( '' === $ref ) {
			return $image;
		}
		$data = Store::get( $ref, Store::IMAGE );
		$url  = is_array( $image ) ? (string) ( $image['url'] ?? '' ) : '';
		if ( empty( $data['url'] ) || (string) ( $data['from'] ?? '' ) !== $url || ( '' === $url && 'template' !== ( $data['kind'] ?? '' ) ) ) {
			return $image;
		}
		return array(
			'url'    => (string) $data['url'],
			'width'  => (int) $data['width'],
			'height' => (int) $data['height'],
			'type'   => (string) $data['type'],
			'alt'    => (string) ( $data['alt'] ?? '' ),
		);
	}

	/** Filter uxstudio_seo_x: the square variant on the small card. */
	public static function filter_x( $x, $context ) {
		if ( ! $context instanceof Context || 'summary' !== ( $x['card'] ?? '' ) || empty( $x['image']['url'] ) ) {
			return $x;
		}
		$data = Store::get( Store::ref( $context ), Store::IMAGE );
		if ( ! empty( $data['square']['url'] ) && $x['image']['url'] === ( $data['url'] ?? '' ) ) {
			$x['image'] = array_merge(
				$x['image'],
				array(
					'url'    => $data['square']['url'],
					'width'  => Derivative::HEIGHT,
					'height' => Derivative::HEIGHT,
				)
			);
		}
		return $x;
	}

	/** Image the page would share without derivatives, null when there is none. */
	private static function original( Context $context ): ?array {
		self::$raw = true;
		try {
			return ( new Resolver( $context ) )->image();
		} finally {
			self::$raw = false;
		}
	}

	private static function meta( Context $context ): array {
		return '' !== $context->meta_type() ? Meta::get( $context->meta_type(), $context->id ) : Meta::get( 'post', 0 );
	}

	/** Settings of the generator. */
	public static function template_settings(): array {
		return array_merge( Template::DEFAULTS, array( 'enabled' => false ), (array) Config::get( 'social.template', array() ) );
	}

	/** Layout to draw for the page, '' for none. */
	private static function layout( array $meta, string $source, array $settings ): string {
		$chosen = (string) $meta['og']['template'];
		if ( 'off' === $chosen ) {
			return '';
		}
		if ( in_array( $chosen, Template::LAYOUTS, true ) ) {
			return $chosen;
		}
		return ! empty( $settings['enabled'] ) && ! in_array( $source, array( 'own', 'featured', 'term' ), true ) ? (string) $settings['layout'] : '';
	}

	/**
	 * Which source applies, and why.
	 *
	 * @return array{source:string,reason:string,image:?array,layout:string}
	 */
	public static function source( Context $context ): array {
		$meta     = self::meta( $context );
		$image    = self::original( $context );
		$url      = (string) ( $image['url'] ?? '' );
		$own_id   = (int) $meta['og']['image_id'];
		$attached = Image::own_attachment( $context );
		$default  = Config::runtime( 'social.default_image' );

		if ( '' === $url ) {
			$source = 'none';
			$reason = __( 'The page has no image and the site has no default one.', 'ux-studio' );
		} elseif ( $own_id > 0 || '' !== (string) $meta['og']['image_url'] ) {
			$source = 'own';
			$reason = __( 'The image chosen for this page.', 'ux-studio' );
		} elseif ( $attached > 0 && $context->object instanceof \WP_Term ) {
			$source = 'term';
			$reason = __( 'The image of the category.', 'ux-studio' );
		} elseif ( $attached > 0 ) {
			$source = 'featured';
			$reason = $context->object instanceof \WP_Post && 'product' === $context->object->post_type
				? __( 'The product image.', 'ux-studio' )
				: __( 'The featured image.', 'ux-studio' );
		} elseif ( is_array( $default ) && $url === ( $default['url'] ?? '' ) ) {
			$source = 'default';
			$reason = __( 'The default image of the site, because the page has none of its own.', 'ux-studio' );
		} else {
			$content = $context->object instanceof \WP_Post && str_contains( (string) $context->object->post_content, $url );
			$source  = $content ? 'content' : 'type';
			$reason  = $content
				? __( 'The first image in the content, because nothing else is set.', 'ux-studio' )
				: __( 'The default image of this content type.', 'ux-studio' );
		}
		$layout = self::layout( $meta, $source, self::template_settings() );
		if ( '' !== $layout && ! in_array( $source, array( 'own', 'featured', 'term' ), true ) ) {
			$source = 'template';
			$reason = __( 'Generated from the template, because the page has no image of its own.', 'ux-studio' );
		}
		return compact( 'source', 'reason', 'image', 'layout' );
	}

	public static function directory(): array {
		$uploads = wp_upload_dir();
		return array(
			'path' => rtrim( (string) $uploads['basedir'], '/\\' ) . '/' . self::DIR,
			'url'  => rtrim( (string) $uploads['baseurl'], '/' ) . '/' . self::DIR,
		);
	}

	/** Local file of an image, '' for images on other servers. */
	public static function local_file( ?array $image ): string {
		if ( ! $image ) {
			return '';
		}
		$id = (int) ( $image['id'] ?? 0 );
		if ( $id > 0 ) {
			$file = (string) get_attached_file( $id );
			if ( is_file( $file ) ) {
				return $file;
			}
		}
		$uploads = wp_upload_dir();
		$url     = (string) preg_replace( '/[?#].*$/', '', (string) ( $image['url'] ?? '' ) );
		$base    = rtrim( (string) $uploads['baseurl'], '/' ) . '/';
		if ( '' === $url || ! str_starts_with( $url, $base ) ) {
			return '';
		}
		$relative = rawurldecode( substr( $url, strlen( $base ) ) );
		if ( str_contains( $relative, '..' ) ) {
			return '';
		}
		$file = rtrim( (string) $uploads['basedir'], '/\\' ) . '/' . $relative;
		return is_file( $file ) ? $file : '';
	}

	private static function attachment_file( int $id ): string {
		$file = $id > 0 ? (string) get_attached_file( $id ) : '';
		return '' !== $file && is_file( $file ) ? $file : '';
	}

	/**
	 * Everything the template drawing needs, for a page.
	 *
	 * @param array $settings Template settings (saved or unsaved for a preview).
	 */
	public static function spec( Context $context, array $settings, string $photo, ?array $focal ): array {
		$og = ( new Resolver( $context ) )->og();
		return array_merge(
			array_intersect_key( $settings, Template::DEFAULTS ),
			array(
				'title'     => (string) $og['title'],
				'site_name' => '' !== (string) $settings['site_name'] ? (string) $settings['site_name'] : (string) $og['site_name'],
				'photo'     => $photo,
				'focal'     => $focal,
				'logo'      => self::attachment_file( (int) ( $settings['logo_id'] ?? 0 ) ),
				'watermark' => self::attachment_file( (int) ( $settings['watermark_id'] ?? 0 ) ),
				'font'      => Fonts::path( (int) ( $settings['font_id'] ?? 0 ) ),
			)
		);
	}

	/**
	 * Make (or keep) the derivative of a page.
	 *
	 * @return array Stored data, empty when the page needs none.
	 */
	public static function build( string $ref, bool $force = false ): array|WP_Error {
		$context = Store::context( $ref );
		if ( '' === Store::ref( $context ) ) {
			return array();
		}
		$ref  = Store::ref( $context );
		$old  = Store::get( $ref, Store::IMAGE );
		$meta = self::meta( $context );
		if ( '' !== $context->meta_type() ) {
			Image::refresh_cache( $context, (int) $meta['og']['image_id'] );
		}
		$source   = self::source( $context );
		$image    = $source['image'];
		$layout   = $source['layout'];
		$file     = self::local_file( $image );
		$settings = self::template_settings();
		$focal    = $meta['og']['focal'];

		if ( '' === $layout && '' === $file ) {
			self::forget( $ref, $old );
			return array();
		}

		$spec  = '' !== $layout ? self::spec( $context, array_merge( $settings, array( 'layout' => $layout ) ), $file, $focal ) : array();
		$files = array_filter( array( $file, $spec['logo'] ?? '', $spec['watermark'] ?? '', $spec['font'] ?? '' ) );
		$square = (bool) Config::get( 'social.square', false );
		$signature = sha1(
			(string) wp_json_encode(
				array(
					1,
					$spec,
					$focal,
					$square,
					$image['url'] ?? '',
					array_map( static fn ( string $f ): array => array( $f, (int) filemtime( $f ), (int) filesize( $f ) ), array_values( $files ) ),
				)
			)
		);
		if ( ! $force && ( $old['sig'] ?? '' ) === $signature && is_file( self::directory()['path'] . '/' . ( $old['file'] ?? '-' ) ) ) {
			return $old;
		}

		if ( '' !== $layout ) {
			$canvas = Template::render( $spec );
			if ( is_wp_error( $canvas ) ) {
				return $canvas;
			}
			$made = Derivative::encode( $canvas ) + array(
				'width'  => Derivative::WIDTH,
				'height' => Derivative::HEIGHT,
			);
			imagedestroy( $canvas );
		} else {
			$made = Derivative::make( $file, Derivative::WIDTH, Derivative::HEIGHT, $focal );
			if ( is_wp_error( $made ) ) {
				return $made;
			}
		}

		$name    = str_replace( ':', '-', $ref );
		$written = self::write( $name, $made );
		if ( is_wp_error( $written ) ) {
			return $written;
		}
		$data = array(
			'url'    => $written['url'],
			'file'   => $written['file'],
			'width'  => $made['width'],
			'height' => $made['height'],
			'type'   => $made['mime'],
			'alt'    => (string) ( $image['alt'] ?? '' ),
			'bytes'  => strlen( $made['data'] ),
			'kind'   => '' !== $layout ? 'template' : 'crop',
			'from'   => (string) ( $image['url'] ?? '' ),
			'sig'    => $signature,
		);
		if ( $square && '' !== $file ) {
			$one = Derivative::make( $file, Derivative::HEIGHT, Derivative::HEIGHT, $focal );
			if ( ! is_wp_error( $one ) ) {
				$one = self::write( $name . '-square', $one );
				if ( ! is_wp_error( $one ) ) {
					$data['square'] = $one;
				}
			}
		}

		self::trash( array_diff( self::files( $old ), self::files( $data ) ) );
		self::keep( self::files( $data ) );
		Store::set( $ref, Store::IMAGE, $data );
		return $data;
	}

	/** @return string[] File names of a record. */
	private static function files( array $data ): array {
		return array_values( array_filter( array( $data['file'] ?? '', $data['square']['file'] ?? '' ) ) );
	}

	/** @return array{url:string,file:string}|WP_Error */
	private static function write( string $name, array $made ) {
		$dir   = self::directory();
		$error = new WP_Error( 'uxstudio_seo_og_write', __( 'The image could not be saved to the uploads folder.', 'ux-studio' ) );
		if ( ! wp_mkdir_p( $dir['path'] ) ) {
			return $error;
		}
		if ( ! is_file( $dir['path'] . '/index.html' ) ) {
			file_put_contents( $dir['path'] . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$file = sanitize_file_name( $name . '-' . substr( sha1( $made['data'] ), 0, 10 ) . '.' . $made['ext'] );
		if ( false === file_put_contents( $dir['path'] . '/' . $file, $made['data'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return $error;
		}
		return array(
			'url'  => $dir['url'] . '/' . $file,
			'file' => $file,
		);
	}

	/** Drop the record of a page; its files go after the grace period. */
	public static function forget( string $ref, ?array $old = null ): void {
		$old = $old ?? Store::get( $ref, Store::IMAGE );
		if ( ! $old ) {
			return;
		}
		self::trash( self::files( $old ) );
		Store::set( $ref, Store::IMAGE, array() );
	}

	/** @param string[] $files Names that are not used any more (networks may still fetch them for a while). */
	private static function trash( array $files ): void {
		if ( ! $files ) {
			return;
		}
		$list = (array) get_option( self::TRASH, array() );
		foreach ( $files as $file ) {
			$list[ $file ] = time();
		}
		update_option( self::TRASH, $list, false );
		Queue::push( 'og_cleanup', 'all', array(), DAY_IN_SECONDS );
	}

	/** @param string[] $files Names that are in use again. */
	private static function keep( array $files ): void {
		$list = (array) get_option( self::TRASH, array() );
		$next = array_diff_key( $list, array_flip( $files ) );
		if ( count( $next ) !== count( $list ) ) {
			update_option( self::TRASH, $next, false );
		}
	}

	/** Delete files that have not been used for the grace period. */
	public static function cleanup( ?int $now = null ): int {
		$now     = $now ?? time();
		$list    = (array) get_option( self::TRASH, array() );
		$dir     = self::directory()['path'];
		$deleted = 0;
		foreach ( $list as $file => $time ) {
			if ( (int) $time > $now - self::GRACE_DAYS * DAY_IN_SECONDS ) {
				continue;
			}
			$path = $dir . '/' . basename( (string) $file );
			if ( is_file( $path ) && unlink( $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				++$deleted;
			}
			unset( $list[ $file ] );
		}
		update_option( self::TRASH, $list, false );
		if ( $list ) {
			Queue::push( 'og_cleanup', 'all', array(), DAY_IN_SECONDS );
		}
		return $deleted;
	}

	/**
	 * Size, ratio and weight of the image that will be shared.
	 *
	 * @return array<int, array{code:string,level:string,text:string}>
	 */
	public static function checks( ?array $image, int $bytes = 0 ): array {
		$out = array();
		$add = static function ( string $code, string $level, string $text ) use ( &$out ): void {
			$out[] = compact( 'code', 'level', 'text' );
		};
		if ( ! $image ) {
			$add( 'missing', 'error', __( 'There is no image to share.', 'ux-studio' ) );
			return $out;
		}
		$w = (int) $image['width'];
		$h = (int) $image['height'];
		if ( $w <= 0 || $h <= 0 ) {
			$add( 'unknown_size', 'warning', __( 'The size of the image is not known.', 'ux-studio' ) );
		} else {
			if ( $w < 600 || $h < 315 ) {
				$add( 'too_small', 'error', __( 'The image is too small for a large preview (at least 600×315, best 1200×630).', 'ux-studio' ) );
			} elseif ( $w < Derivative::WIDTH || $h < Derivative::HEIGHT ) {
				$add( 'small', 'warning', __( 'The image is smaller than the recommended 1200×630.', 'ux-studio' ) );
			}
			if ( abs( $w / $h - Derivative::WIDTH / Derivative::HEIGHT ) > 0.06 ) {
				$add( 'ratio', 'warning', __( 'The ratio differs from 1.91:1, networks will crop the image.', 'ux-studio' ) );
			}
		}
		if ( $bytes > 8 * 1048576 ) {
			$add( 'too_heavy', 'error', __( 'The file is over 8 MB, Facebook refuses it.', 'ux-studio' ) );
		} elseif ( $bytes > Derivative::MAX_BYTES ) {
			$add( 'heavy', 'warning', __( 'The file is over 300 KB, some apps skip the preview.', 'ux-studio' ) );
		}
		return $out;
	}

	/** Can anybody fetch the address (no login, no cookies)? Only on demand from the admin. */
	public static function reachable( string $url ): array {
		$response = wp_safe_remote_head(
			$url,
			array(
				'timeout'     => 8,
				'redirection' => 3,
				'cookies'     => array(),
			)
		);
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		return array(
			'ok'   => 200 === $code,
			'http' => $code,
		);
	}

	/** Everything the panel shows about the image of a page. */
	public static function explain( string $ref, bool $check_reachable = false ): array {
		$context = Store::context( $ref );
		$source  = self::source( $context );
		$used    = ( new Resolver( $context ) )->image();
		$data    = Store::get( $ref, Store::IMAGE );
		$is_copy = $used && ( $data['url'] ?? '' ) === $used['url'];
		$file    = $is_copy ? self::directory()['path'] . '/' . $data['file'] : self::local_file( $used );
		$bytes   = '' !== $file && is_file( $file ) ? (int) filesize( $file ) : 0;
		return array(
			'source'    => $source['source'],
			'reason'    => $source['reason'],
			'original'  => $source['image'],
			'image'     => $used,
			'generated' => $is_copy,
			'bytes'     => $bytes,
			'checks'    => self::checks( $used, $bytes ),
			'reachable' => $check_reachable && $used ? self::reachable( $used['url'] ) : null,
		);
	}
}
