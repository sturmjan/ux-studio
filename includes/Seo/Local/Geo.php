<?php
/**
 * KML file, geo sitemap and the lookup of a typed place.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Local;

use UxStudio\Core\ClientIp;
use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Sitemap\Xml;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * The lookup is public, off by default, rate limited and cached; it only ever talks to one fixed server.
 */
final class Geo {

	public const FILE     = 'locations.kml';
	private const SERVICE = 'https://nominatim.openstreetmap.org/search';
	private const PER_IP  = 10;
	/** Lookups of the whole site a day: visitors from many addresses must not turn the site into a proxy. */
	private const PER_DAY = 1000;

	public static function boot(): void {
		add_action( 'parse_request', array( self::class, 'serve' ), 1 );
		add_filter( 'uxstudio_seo_sitemaps', array( self::class, 'sitemaps' ) );
		add_action( 'rest_api_init', array( self::class, 'route' ) );
		add_action( 'uxstudio_seo_branches_compiled', array( self::class, 'invalidate' ) );
	}

	public static function invalidate(): void {
		do_action( 'uxstudio_seo_sitemap_invalidate', 'geo', 0 );
	}

	private static function kml_on(): bool {
		return (bool) Config::runtime( 'local.kml', true );
	}

	/** @param array $sitemaps Sitemaps of other parts. */
	public static function sitemaps( $sitemaps ): array {
		$sitemaps = (array) $sitemaps;
		if ( self::kml_on() ) {
			$sitemaps['geo'] = array(
				'count'   => static fn (): int => Branches::all() ? 1 : 0,
				'entries' => static fn (): array => array( array( 'loc' => home_url( '/' . self::FILE ) ) ),
			);
		}
		return $sitemaps;
	}

	public static function kml( array $branches ): string {
		$out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<kml xmlns="http://www.opengis.net/kml/2.2">' . "\n<Document>\n"
			. "\t<name>" . Xml::escape( html_entity_decode( wp_strip_all_tags( get_bloginfo( 'name' ) ), ENT_QUOTES, 'UTF-8' ) ) . "</name>\n";
		foreach ( $branches as $branch ) {
			if ( ! Branches::has_position( $branch ) ) {
				continue;
			}
			$out .= "\t<Placemark>\n\t\t<name>" . Xml::escape( (string) $branch['name'] ) . "</name>\n\t\t<address>" . Xml::escape( Branches::address_line( $branch ) ) . "</address>\n"
				. ( ! empty( $branch['url'] ) ? "\t\t<description>" . Xml::escape( (string) $branch['url'] ) . "</description>\n" : '' )
				. "\t\t<Point><coordinates>" . (float) $branch['lng'] . ',' . (float) $branch['lat'] . "</coordinates></Point>\n\t</Placemark>\n";
		}
		return $out . "</Document>\n</kml>\n";
	}

	public static function serve(): void {
		$path = (string) parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$home = rtrim( (string) parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( $path !== $home . '/' . self::FILE || ! self::kml_on() || ! Coexist::output_allowed() || ! Branches::all() ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/vnd.google-earth.kml+xml; charset=UTF-8' );
		echo self::kml( Branches::all() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in kml().
		exit;
	}

	public static function route(): void {
		if ( 'nominatim' !== Config::runtime( 'local.geocoder', 'off' ) ) {
			return;
		}
		register_rest_route(
			'uxstudio/v1',
			'/seo/local/geocode',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true', // Visitors search; limited below.
				'args'                => array(
					'q' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 100,
					),
				),
				'callback'            => static function ( WP_REST_Request $request ) {
					$result = self::lookup( (string) $request->get_param( 'q' ) );
					return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'data' => $result ) );
				},
			)
		);
	}

	/**
	 * Coordinates of a typed place.
	 *
	 * @return array{lat:float,lng:float}|null|WP_Error
	 */
	public static function lookup( string $query ) {
		$query = mb_substr( trim( sanitize_text_field( $query ) ), 0, 100 );
		if ( mb_strlen( $query ) < 2 ) {
			return null;
		}
		$key    = 'uxs_geo_' . md5( mb_strtolower( $query ) );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return is_array( $cached ) && $cached ? $cached : null;
		}
		$limit = 'uxs_geo_ip_' . md5( (string) ClientIp::get() );
		$used  = (int) get_transient( $limit );
		$day   = 'uxs_geo_day_' . gmdate( 'Ymd' );
		$today = (int) get_transient( $day );
		// The service asks for at most one request a second from one site.
		if ( $used >= self::PER_IP || $today >= self::PER_DAY || get_transient( 'uxs_geo_busy' ) ) {
			return new WP_Error( 'uxstudio_rate_limited', __( 'Too many requests, slow down.', 'ux-studio' ), array( 'status' => 429 ) );
		}
		set_transient( $limit, $used + 1, MINUTE_IN_SECONDS );
		set_transient( 'uxs_geo_busy', 1, 1 );
		set_transient( $day, $today + 1, 86400 );
		$response = wp_safe_remote_get(
			self::SERVICE . '?format=jsonv2&limit=1&q=' . rawurlencode( $query ),
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 65536,
				'user-agent'          => 'UX1 Studio; ' . home_url( '/' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			// A short pause for the same question when the service fails or refuses.
			set_transient( $key, array(), 5 * MINUTE_IN_SECONDS );
			return null;
		}
		$found  = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$result = is_array( $found ) && isset( $found[0]['lat'], $found[0]['lon'] ) && is_numeric( $found[0]['lat'] ) && is_numeric( $found[0]['lon'] )
			? array(
				'lat' => (float) $found[0]['lat'],
				'lng' => (float) $found[0]['lon'],
			)
			: array();
		set_transient( $key, $result, 30 * 86400 );
		return $result ? $result : null;
	}
}
