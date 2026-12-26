<?php
/**
 * Data of one video, asked from its service (oEmbed) or read from the media library.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Video;

defined( 'ABSPATH' ) || exit;

/**
 * Runs in the queue only. The addresses asked are built here from a validated id, on a fixed list of hosts, so no
 * user supplied address is ever requested.
 */
final class Metadata {

	private const OEMBED = array(
		'youtube'     => 'https://www.youtube.com/oembed?format=json&url=',
		'vimeo'       => 'https://vimeo.com/api/oembed.json?url=',
		'dailymotion' => 'https://www.dailymotion.com/services/oembed?format=json&url=',
		'videopress'  => 'https://public-api.wordpress.com/rest/v1.1/videos/',
	);

	/** Address that is asked about a video, '' for files. */
	public static function request_url( string $provider, string $id ): string {
		if ( ! isset( self::OEMBED[ $provider ] ) || ! preg_match( '/^[A-Za-z0-9_\-]{5,20}$/', $id ) ) {
			return '';
		}
		return self::OEMBED[ $provider ] . ( 'videopress' === $provider ? $id : rawurlencode( Detector::watch_url( $provider, $id ) ) );
	}

	/**
	 * @param array $video Item of Detector::find().
	 * @return array<string, mixed>|null Null when the service did not answer (try again later).
	 */
	public static function fetch( array $video ): ?array {
		if ( 'file' === $video['provider'] ) {
			return self::file( $video );
		}
		$url = self::request_url( $video['provider'], $video['id'] );
		if ( '' === $url ) {
			return array();
		}
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 8,
				'redirection'         => 2,
				'limit_response_size' => 131072,
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			// Removed or private videos answer with 4xx: nothing to describe, and nothing to retry.
			return $code >= 500 || 429 === $code ? null : array();
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return is_array( $data ) ? self::read( $video, $data ) : array();
	}

	/**
	 * Fields of the VideoObject from the answer of a service.
	 *
	 * @return array<string, mixed>
	 */
	public static function read( array $video, array $data ): array {
		$provider = $video['provider'];
		$text     = static fn ( $v, int $max ): string => is_scalar( $v ) ? mb_substr( trim( wp_strip_all_tags( (string) $v ) ), 0, $max ) : '';
		$address  = static fn ( $v ): string => is_string( $v ) && preg_match( '#^https://[^\s<>"\']+$#i', $v ) ? $v : '';

		$seconds = (int) ( $data['duration'] ?? 0 );
		if ( 'videopress' === $provider ) {
			$seconds = (int) round( $seconds / 1000 );
		}
		$thumbnail = $address( $data['thumbnail_url'] ?? ( $data['poster'] ?? '' ) );
		if ( '' === $thumbnail && 'youtube' === $provider ) {
			$thumbnail = 'https://i.ytimg.com/vi/' . $video['id'] . '/hqdefault.jpg';
		}
		$date = strtotime( $text( $data['upload_date'] ?? '', 40 ) );
		return array_filter(
			array(
				'name'        => $text( $data['title'] ?? '', 200 ),
				'description' => $text( $data['description'] ?? '', 2000 ),
				'thumbnail'   => $thumbnail,
				'duration'    => max( 0, $seconds ),
				'uploaded'    => false !== $date ? gmdate( 'c', $date ) : '',
				'embed'       => Detector::embed_url( $provider, $video['id'] ),
			)
		);
	}

	/** A file of this site: length from the media library, picture from the poster. */
	private static function file( array $video ): array {
		$url = $video['url'];
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( str_starts_with( $url, '/' ) ) {
			$url = preg_replace( '#^(https?://[^/]+).*$#', '$1', home_url( '/' ) ) . $url;
		}
		$out = array(
			'content'   => $url,
			'thumbnail' => $video['poster'],
		);
		$id  = (int) attachment_url_to_postid( $url );
		if ( $id ) {
			$meta            = (array) wp_get_attachment_metadata( $id );
			$out['duration'] = (int) ( $meta['length'] ?? 0 );
			$out['name']     = (string) get_the_title( $id );
			$date            = strtotime( (string) get_post_field( 'post_date_gmt', $id ) . ' UTC' );
			$out['uploaded'] = false !== $date ? gmdate( 'c', $date ) : '';
			if ( '' === $out['thumbnail'] ) {
				$out['thumbnail'] = (string) get_the_post_thumbnail_url( $id, 'full' );
			}
		}
		return array_filter( $out );
	}

	/** ISO 8601 duration of a number of seconds. */
	public static function duration( int $seconds ): string {
		if ( $seconds <= 0 ) {
			return '';
		}
		$h = intdiv( $seconds, 3600 );
		$m = intdiv( $seconds % 3600, 60 );
		$s = $seconds % 60;
		return 'PT' . ( $h ? $h . 'H' : '' ) . ( $m ? $m . 'M' : '' ) . ( $s ? $s . 'S' : '' );
	}
}
