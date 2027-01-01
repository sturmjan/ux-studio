<?php
/**
 * Protection against a distributed scraper: thousands of addresses, one or two
 * requests each, ordinary browser User-Agents. Neither the per-IP limit nor the
 * signatures can see it, so the signal is how many NEW visitors without a pass
 * cookie arrive per minute. While that wave lasts, such a visitor gets a tiny
 * page whose script sets a signed cookie and reloads; a scraper that only
 * downloads HTML never reaches the expensive page.
 *
 * Pure functions only (no WordPress calls), so they can be tested on their own.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\BotThrottle;

defined( 'ABSPATH' ) || exit;

/**
 * Pass cookie and interstitial of the wave protection.
 */
final class WaveGuard {

	public const COOKIE = 'uxs_pass';
	public const TTL    = 86400;

	public static function token( string $secret, string $user_agent, int $now ): string {
		$expires = $now + self::TTL;
		return $expires . '.' . hash_hmac( 'sha256', $expires . '|' . $user_agent, $secret );
	}

	public static function valid( string $token, string $secret, string $user_agent, int $now ): bool {
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return false;
		}
		$expires = (int) $parts[0];
		if ( $expires < $now || $expires > $now + self::TTL ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $parts[0] . '|' . $user_agent, $secret ), $parts[1] );
	}

	/**
	 * Requests read by programs, which cannot run the script: feeds, sitemaps,
	 * robots.txt, REST, AJAX, payment callbacks and the configured paths.
	 *
	 * @param string              $uri      REQUEST_URI.
	 * @param array<string,mixed> $query    Query parameters.
	 * @param string[]            $prefixes Paths the administrator excluded.
	 * @param bool                $shop     Whether WooCommerce, which answers its own callbacks, is active.
	 */
	public static function skipped_request( string $uri, array $query, array $prefixes, bool $shop = false ): bool {
		$path = (string) parse_url( $uri, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( preg_match( '#(\.xml|\.xsl|\.txt)$|/(feed|wp-json)(/|$)#i', $path ) ) {
			return true;
		}
		// Only parameters that never end in an ordinary page: anything else could be appended to get around the check.
		$programs = $shop ? array( 'feed', 'rest_route', 'robots', 'wc-ajax', 'wc-api' ) : array( 'feed', 'rest_route', 'robots' );
		if ( array_intersect( $programs, array_keys( $query ) ) || in_array( $query['sitemap'] ?? '', array( 'index', 'posts', 'taxonomies', 'users' ), true ) ) {
			return true;
		}
		foreach ( $prefixes as $prefix ) {
			if ( '' !== $prefix && 0 === strpos( false !== strpos( $prefix, '?' ) ? $uri : $path, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The interstitial. The token is written reversed so that it cannot be picked
	 * up by simply copying the source.
	 */
	public static function page( string $token, bool $secure, string $nonce, string $lang, string $wait, string $no_script, string $no_cookie ): string {
		$e     = static function ( string $s ): string {
			return htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
		};
		$data  = json_encode( strrev( $token ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$flags = '; path=/; max-age=' . self::TTL . '; SameSite=Lax' . ( $secure ? '; Secure' : '' );
		$fail  = json_encode( $no_cookie, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode

		return '<!doctype html><html lang="' . $e( $lang ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<meta name="robots" content="noindex,nofollow"><title>' . $e( $wait ) . '</title>'
			. '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font:16px/1.5 system-ui,sans-serif;color:#333;background:#fff;text-align:center;padding:24px;box-sizing:border-box}</style></head>'
			. '<body><p id="m">' . $e( $wait ) . '</p><noscript><p>' . $e( $no_script ) . '</p></noscript>'
			. '<script nonce="' . $e( $nonce ) . '">(function(){var v=' . $data . '.split("").reverse().join("");'
			. 'document.cookie="' . self::COOKIE . '="+v+"' . $flags . '";var n=0;try{var t=Date.now(),a=(sessionStorage.getItem("uxsw")||"").split(",").filter(function(x){return t-x<60000});n=a.length;a.push(t);sessionStorage.setItem("uxsw",a.join(","))}catch(e){}'
			. 'if(document.cookie.indexOf("' . self::COOKIE . '="+v)>-1&&n<3){location.reload()}else{document.getElementById("m").textContent=' . $fail . '}})();</script></body></html>';
	}

	public static function send( string $html, string $nonce ): void {
		if ( ! headers_sent() ) {
			http_response_code( 503 );
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'Cache-Control: no-store, private' );
			header( 'Retry-After: 30' );
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-UXS-BotThrottle: challenge' );
			header( "Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'" );
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static document, dynamic parts escaped in page().
	}
}
