<?php
/**
 * One public address, the site's own or somebody else's.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats\Analysis;

use UxStudio\Core\PinnedHttp;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The address comes from a person, so every request, every redirect hop included, goes through PinnedHttp:
 * the host is resolved once, only public addresses pass and the connection is pinned to the checked one.
 */
final class PageCheck {

	private const HOPS = 5;
	private const SIZE = 2097152;

	/**
	 * @return array{response:array,url:string,hops:string[]}|WP_Error
	 */
	private static function fetch( string $url, int $size = self::SIZE ) {
		$hops = array();
		for ( $i = 0; $i <= self::HOPS; $i++ ) {
			$response = PinnedHttp::request(
				'GET',
				$url,
				array(
					'timeout'             => 12,
					'limit_response_size' => $size,
					'uxs_max_hops'        => 0,
					'user-agent'          => 'UX1 Studio SEO analyzer',
				),
				array( PinnedHttp::class, 'is_public_ip' )
			);
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$code     = (int) wp_remote_retrieve_response_code( $response );
			$location = wp_remote_retrieve_header( $response, 'location' );
			$location = is_array( $location ) ? (string) reset( $location ) : (string) $location;
			if ( $code < 300 || $code >= 400 || '' === $location ) {
				return array( 'response' => $response, 'url' => $url, 'hops' => $hops );
			}
			$hops[] = $url;
			$url    = PinnedHttp::absolute( $location, $url );
		}
		return new WP_Error( 'uxstudio_seo_redirect_loop', __( 'Too many redirects.', 'ux-studio' ), array( 'status' => 400 ) );
	}

	/** Address as typed, with https when no scheme is given; '' when it is not a web address. */
	public static function clean_url( string $url ): string {
		$url = trim( $url );
		if ( '' !== $url && ! preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) || empty( $parts['host'] ) || isset( $parts['user'] ) || strlen( $url ) > 2000 ) {
			return '';
		}
		return $url;
	}

	/** @return array{url:string,results:array}|WP_Error */
	public static function run( string $input ) {
		$url = self::clean_url( $input );
		if ( '' === $url ) {
			return new WP_Error( 'uxstudio_seo_bad_url', __( 'Enter a public http or https address.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$page = self::fetch( $url );
		if ( is_wp_error( $page ) ) {
			return new WP_Error( $page->get_error_code(), $page->get_error_message(), array( 'status' => 400 ) );
		}
		$response = $page['response'];
		$final    = $page['url'];
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$header   = wp_remote_retrieve_header( $response, 'x-robots-tag' );
		$header   = strtolower( is_array( $header ) ? implode( ',', $header ) : (string) $header );
		$html     = Html::parse( (string) wp_remote_retrieve_body( $response ) );

		$parts  = wp_parse_url( $final );
		$origin = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		$results   = array();
		$results[] = Checks::result( 'status_code', 200 === $code ? 'pass' : 'fail', 0, array(), (string) $code );
		$hops      = count( $page['hops'] );
		$results[] = Checks::result( 'redirects', $hops > 1 ? 'fail' : ( $hops ? 'warn' : 'pass' ), $hops, array_map( static fn ( string $u ): array => array( 'label' => $u ), $page['hops'] ) );
		$results[] = Checks::result( 'https', 'https' === strtolower( (string) $parts['scheme'] ) ? 'pass' : 'fail' );
		$results   = array_merge( $results, self::page_results( $html, $final, $header ) );
		$results   = array_merge( $results, self::origin_results( $origin ) );
		return array( 'url' => $final, 'results' => $results );
	}

	/**
	 * Tests of the HTML of a page.
	 *
	 * @param array<string, mixed> $html Html::parse().
	 */
	public static function page_results( array $html, string $url, string $robots_header = '' ): array {
		$title = mb_strlen( $html['title'] );
		$desc  = mb_strlen( $html['description'] );
		$out   = array(
			Checks::result( 'title', 0 === $title ? 'fail' : ( $title < 30 || $title > 60 ? 'warn' : 'pass' ), $title, array(), $html['title'] ),
			Checks::result( 'description', 0 === $desc ? 'fail' : ( $desc < 70 || $desc > 160 ? 'warn' : 'pass' ), $desc, array(), $html['description'] ),
			Checks::result( 'h1', 1 === $html['h1'] ? 'pass' : ( $html['h1'] ? 'warn' : 'fail' ), $html['h1'] ),
			Checks::result( 'noindex', str_contains( $html['robots'] . ',' . $robots_header, 'noindex' ) ? 'fail' : 'pass' ),
		);
		$same  = '' !== $html['canonical'] && untrailingslashit( PinnedHttp::absolute( $html['canonical'], $url ) ) === untrailingslashit( $url );
		$out[] = Checks::result( 'canonical', $same ? 'pass' : 'warn', 0, array(), $html['canonical'] );
		$out[] = Checks::result( 'schema', $html['schema_bad'] ? 'fail' : ( $html['schema'] ? 'pass' : 'warn' ), count( $html['schema'] ), array(), implode( ', ', $html['schema'] ) );
		$out[] = Checks::result( 'thin_content', $html['words'] >= 300 ? 'pass' : 'warn', $html['words'] );
		$out[] = Checks::result( 'image_alt', $html['no_alt'] ? 'warn' : 'pass', count( $html['no_alt'] ), array_map( static fn ( string $s ): array => array( 'label' => $s ), $html['no_alt'] ) );
		$out[] = Checks::result( 'viewport', $html['viewport'] ? 'pass' : 'fail' );
		$out[] = Checks::result( 'language', '' !== $html['lang'] ? 'pass' : 'warn', 0, array(), $html['lang'] );
		$out[] = Checks::result( 'open_graph', isset( $html['og']['og:title'], $html['og']['og:image'] ) ? 'pass' : 'warn' );
		return $out;
	}

	private static function origin_results( string $origin ): array {
		$robots  = self::fetch( $origin . '/robots.txt', 100000 );
		$body    = '';
		if ( ! is_wp_error( $robots ) && 200 === (int) wp_remote_retrieve_response_code( $robots['response'] ) ) {
			$body = (string) wp_remote_retrieve_body( $robots['response'] );
		}
		$out = array( Checks::result( 'robots_txt', '' === $body ? 'warn' : ( self::blocks_all( $body ) ? 'fail' : 'pass' ) ) );

		$sitemap = preg_match( '/^\s*sitemap:\s*(https?:\/\/\S+)/mi', $body, $m ) ? $m[1] : $origin . '/sitemap.xml';
		$found   = self::fetch( $sitemap, 4096 );
		$ok      = ! is_wp_error( $found ) && 200 === (int) wp_remote_retrieve_response_code( $found['response'] ) && preg_match( '/<(sitemapindex|urlset)\b/', (string) wp_remote_retrieve_body( $found['response'] ) );
		$out[]   = Checks::result( 'sitemap', $ok ? 'pass' : 'warn', 0, array(), $sitemap );
		return $out;
	}

	/** Does the group for all robots forbid the whole site? */
	public static function blocks_all( string $robots ): bool {
		$star  = false;
		$agent = false;
		$block = false;
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $robots ) as $line ) {
			$line = trim( (string) preg_replace( '/#.*/', '', $line ) );
			if ( ! preg_match( '/^([a-z\-]+)\s*:\s*(.*)$/i', $line, $m ) ) {
				continue;
			}
			$key = strtolower( $m[1] );
			if ( 'user-agent' === $key ) {
				// Consecutive user-agent lines form one group.
				$star  = ( $agent && $star ) || '*' === $m[2];
				$agent = true;
				continue;
			}
			$agent = false;
			if ( $star && 'disallow' === $key && '/' === $m[2] ) {
				$block = true;
			} elseif ( $star && 'allow' === $key && '/' === $m[2] ) {
				return false;
			}
		}
		return $block;
	}
}
