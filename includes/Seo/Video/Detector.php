<?php
/**
 * Finds videos in content. Pure text work, no request and no query.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Video;

defined( 'ABSPATH' ) || exit;

/**
 * A found video is { provider: youtube|vimeo|dailymotion|videopress|file, id, url, poster }. Embed blocks, the
 * video block, the [video] shortcode, iframes, <video> tags and plain addresses are all covered by looking for the
 * addresses themselves.
 */
final class Detector {

	public const MAX = 10;

	private const PROVIDERS = array(
		'youtube'     => '~(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:[^\s"\'<>]*?&(?:amp;)?)?v=|embed/|shorts/|live/|v/)|youtu\.be/)([A-Za-z0-9_\-]{11})(?![A-Za-z0-9_\-])~i',
		'vimeo'       => '~(?<![A-Za-z0-9.\-])(?:player\.vimeo\.com/video/|(?:www\.)?vimeo\.com/(?:channels/[A-Za-z0-9_\-]+/)?)(\d{6,12})(?!\d)~i',
		'dailymotion' => '~(?:dailymotion\.com/(?:embed/)?video/|dai\.ly/)([A-Za-z0-9]{5,20})(?![A-Za-z0-9])~i',
		'videopress'  => '~(?:video(?:\.word)?press\.com/(?:v|embed)/|<!--\s+wp:videopress/video\s+\{[^}]*?"guid":")([A-Za-z0-9]{8})(?![A-Za-z0-9])~i',
	);

	/** @return array<int, array{provider:string,id:string,url:string,poster:string}> In the order they appear. */
	public static function find( string $content ): array {
		if ( '' === $content ) {
			return array();
		}
		// Block attributes escape slashes.
		$content = str_replace( '\/', '/', $content );
		$found   = array();
		foreach ( self::PROVIDERS as $provider => $pattern ) {
			if ( preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches as $m ) {
					$id = $m[1][0];
					$found[ $provider . ':' . $id ] ??= array(
						'at'       => $m[0][1],
						'provider' => $provider,
						'id'       => $id,
						'url'      => self::watch_url( $provider, $id ),
						'poster'   => '',
					);
				}
			}
		}

		// Self hosted files: <video>, <source>, [video] and the video block.
		if ( preg_match_all( '~<video\b([^>]*)>(.*?)</video>|\[video\b([^\]]*)\]~is', $content, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $tags as $tag ) {
				$attributes = ( $tag[1][0] ?? '' ) . ' ' . ( $tag[3][0] ?? '' );
				$poster     = preg_match( '~\bposter\s*=\s*["\']([^"\']+)["\']~i', $attributes, $p ) ? $p[1] : '';
				if ( preg_match( '~\b(?:src|mp4|webm|ogv|m4v|mov)\s*=\s*["\']([^"\']+\.(?:mp4|m4v|webm|ogv|mov)(?:\?[^"\']*)?)["\']~i', $attributes . ' ' . ( $tag[2][0] ?? '' ), $s ) ) {
					self::file( $found, $s[1], $poster, $tag[0][1] );
				}
			}
		}
		// A file address standing on its own line is embedded by WordPress.
		if ( preg_match_all( '~^[ \t]*(?:<p>)?(https?://[^\s<>"\']+\.(?:mp4|m4v|webm|ogv|mov))(?:</p>)?[ \t]*\r?$~im', $content, $lines, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $lines as $line ) {
				self::file( $found, $line[1][0], '', $line[1][1] );
			}
		}

		usort( $found, static fn ( array $a, array $b ): int => $a['at'] <=> $b['at'] );
		return array_map(
			static function ( array $video ): array {
				unset( $video['at'] );
				return $video;
			},
			array_slice( $found, 0, self::MAX )
		);
	}

	private static function file( array &$found, string $url, string $poster, int $at ): void {
		$url = html_entity_decode( $url, ENT_QUOTES, 'UTF-8' );
		if ( ! preg_match( '~^(https?:)?//|^/~i', $url ) ) {
			return;
		}
		$found[ 'file:' . $url ] ??= array(
			'at'       => $at,
			'provider' => 'file',
			'id'       => '',
			'url'      => $url,
			'poster'   => html_entity_decode( $poster, ENT_QUOTES, 'UTF-8' ),
		);
	}

	public static function watch_url( string $provider, string $id ): string {
		switch ( $provider ) {
			case 'youtube':
				return 'https://www.youtube.com/watch?v=' . $id;
			case 'vimeo':
				return 'https://vimeo.com/' . $id;
			case 'dailymotion':
				return 'https://www.dailymotion.com/video/' . $id;
			case 'videopress':
				return 'https://videopress.com/v/' . $id;
		}
		return '';
	}

	public static function embed_url( string $provider, string $id ): string {
		switch ( $provider ) {
			case 'youtube':
				return 'https://www.youtube.com/embed/' . $id;
			case 'vimeo':
				return 'https://player.vimeo.com/video/' . $id;
			case 'dailymotion':
				return 'https://www.dailymotion.com/embed/video/' . $id;
			case 'videopress':
				return 'https://videopress.com/embed/' . $id;
		}
		return '';
	}
}
