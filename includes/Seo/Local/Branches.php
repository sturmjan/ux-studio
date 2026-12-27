<?php
/**
 * Branches: the locations of the Opening Hours module plus what search engines and visitors need on top.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Local;

use UxStudio\Modules\OpeningHours\Module as OpeningHours;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Head\MetaPart;
use UxStudio\Seo\Rest\LocalController;
use UxStudio\Seo\Schema\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Name, hours, phone, coordinates and the address line stay in the Opening Hours location. The extra fields are
 * meta `_uxstudio_seo_branch` of the same location. A branch gets a public address by choosing a page.
 *
 * Everything a public request needs is compiled into the option `uxstudio_seo_branches`; which pages show a
 * branch is in the runtime, so other pages read nothing.
 */
final class Branches {

	public const META   = '_uxstudio_seo_branch';
	public const OPTION = 'uxstudio_seo_branches';

	/** A bigger list is not autoloaded (budget of autoloaded options). */
	private const AUTOLOAD_LIMIT = 2048;

	private const LIMIT = 200;

	private const FIELDS = array( 'street', 'city', 'region', 'zip', 'country', 'email', 'type', 'price_range' );

	private const DAYS = array(
		'mon' => 'Monday',
		'tue' => 'Tuesday',
		'wed' => 'Wednesday',
		'thu' => 'Thursday',
		'fri' => 'Friday',
		'sat' => 'Saturday',
		'sun' => 'Sunday',
	);

	private static bool $dirty = false;

	public static function boot(): void {
		add_filter( 'uxstudio_seo_runtime', array( self::class, 'runtime' ), 10, 2 );
		add_filter( 'uxstudio_seo_schema_local_business', array( self::class, 'schema' ), 20 );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		foreach ( Config::enabled() ? array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) : array() as $hook ) {
			add_action( $hook, array( self::class, 'on_meta' ), 10, 3 );
		}
		foreach ( Config::enabled() ? array( 'save_post', 'deleted_post', 'trashed_post' ) : array() as $hook ) {
			add_action( $hook, array( self::class, 'on_post' ) );
		}
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'on_settings' ), 20 );
	}

	public static function rest(): void {
		( new LocalController() )->register_routes();
	}

	public static function on_meta( $meta_id, $post_id, $key ): void {
		if ( str_starts_with( (string) $key, '_uxstudio_oh_' ) || self::META === $key ) {
			self::touch();
		}
	}

	public static function on_post( $post_id ): void {
		$type = get_post_type( (int) $post_id );
		if ( OpeningHours::CPT === $type || ( 'page' === $type && self::all() ) ) {
			self::touch();
		}
	}

	public static function on_settings( string $section ): void {
		if ( 'general' === $section && Config::enabled() ) {
			self::compile();
		}
	}

	private static function touch(): void {
		if ( ! self::$dirty ) {
			self::$dirty = true;
			add_action( 'shutdown', array( self::class, 'compile' ) );
		}
	}

	/** Extra fields of one location. */
	public static function extra( int $id ): array {
		$value = get_post_meta( $id, self::META, true );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Validate and store the extra fields.
	 *
	 * @param int   $id    Location id.
	 * @param array $input Raw values.
	 */
	public static function save_extra( int $id, array $input ): void {
		$clean = array();
		foreach ( self::FIELDS as $key ) {
			$value = mb_substr( sanitize_text_field( (string) ( $input[ $key ] ?? '' ) ), 0, 200 );
			if ( 'type' === $key && 'LocalBusiness' !== $value && 'Restaurant' !== $value && ! in_array( $value, Registry::LOCAL_TYPES, true ) ) {
				$value = '';
			}
			if ( 'email' === $key && '' !== $value && ! is_email( $value ) ) {
				$value = '';
			}
			if ( '' !== $value ) {
				$clean[ $key ] = $value;
			}
		}
		foreach ( array( 'page_id', 'image_id' ) as $key ) {
			if ( (int) ( $input[ $key ] ?? 0 ) > 0 ) {
				$clean[ $key ] = (int) $input[ $key ];
			}
		}
		if ( $clean ) {
			update_post_meta( $id, self::META, wp_slash( $clean ) );
		} else {
			delete_post_meta( $id, self::META );
		}
		self::compile();
	}

	/** Build the compiled list from the locations (admin only). */
	public static function compile(): void {
		self::$dirty = false;
		$out         = array();
		$posts       = get_posts(
			array(
				'post_type'      => OpeningHours::CPT,
				'post_status'    => 'publish',
				'posts_per_page' => self::LIMIT,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		foreach ( $posts as $post ) {
			$id    = (int) $post->ID;
			$extra = self::extra( $id );
			$hours = json_decode( (string) get_post_meta( $id, '_uxstudio_oh_hours', true ), true );
			$page  = (int) ( $extra['page_id'] ?? 0 );
			$image = $extra['image_id'] ?? 0 ? wp_get_attachment_image_src( (int) $extra['image_id'], 'large' ) : false;
			$entry = array(
				'name'    => (string) $post->post_title,
				'address' => (string) get_post_meta( $id, '_uxstudio_oh_address', true ),
				'phone'   => (string) get_post_meta( $id, '_uxstudio_oh_phone', true ),
				'lat'     => (string) get_post_meta( $id, '_uxstudio_oh_lat', true ),
				'lng'     => (string) get_post_meta( $id, '_uxstudio_oh_lng', true ),
				'hours'   => array_filter( OpeningHours::sanitize_hours( is_array( $hours ) ? $hours : array() ) ),
				'page_id' => $page,
				'url'     => $page > 0 && 'publish' === get_post_status( $page ) ? (string) get_permalink( $page ) : '',
				'image'   => $image ? (string) $image[0] : '',
			) + array_intersect_key( $extra, array_flip( self::FIELDS ) );
			$out[ $id ] = array_filter( $entry );
		}
		update_option( self::OPTION, $out, strlen( (string) maybe_serialize( $out ) ) <= self::AUTOLOAD_LIMIT );
		Config::compile();
		do_action( 'uxstudio_seo_branches_compiled' );
	}

	/** @return array<int, array<string, mixed>> */
	public static function all(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/** Street and town of a branch as one line; the address line of the location when the parts are empty. */
	public static function address_line( array $branch ): string {
		$town = trim( ( $branch['zip'] ?? '' ) . ' ' . ( $branch['city'] ?? '' ) );
		$line = implode( ', ', array_filter( array( $branch['street'] ?? '', $town, $branch['region'] ?? '', $branch['country'] ?? '' ), 'strlen' ) );
		return '' !== $town ? $line : (string) ( $branch['address'] ?? $line );
	}

	/**
	 * @param array $runtime Runtime.
	 * @param array $stored  Saved settings.
	 * @return array
	 */
	public static function runtime( $runtime, $stored ): array {
		$runtime = (array) $runtime;
		$local   = array_intersect_key( (array) ( $stored['local'] ?? array() ), array_flip( array( 'map_provider', 'geocoder', 'schema_home', 'kml' ) ) );
		foreach ( self::all() as $id => $branch ) {
			if ( ! empty( $branch['page_id'] ) ) {
				$local['pages'][ (int) $branch['page_id'] ][] = (int) $id;
			}
		}
		if ( $local ) {
			$runtime['local'] = $local;
		}
		return $runtime;
	}

	/** Branches a page view describes: those of the page, all on the front page. */
	public static function on_page( Context $context ): array {
		$pages = (array) Config::runtime( 'local.pages', array() );
		if ( 'home' === $context->kind && Config::runtime( 'local.schema_home', true ) ) {
			return self::all();
		}
		$ids = $context->object instanceof \WP_Post ? (array) ( $pages[ (int) $context->object->ID ] ?? array() ) : array();
		return $ids ? array_intersect_key( self::all(), array_flip( $ids ) ) : array();
	}

	/**
	 * LocalBusiness nodes; a node the Opening Hours module already added for the same branch is completed.
	 *
	 * @param array $items Nodes of others.
	 * @return array
	 */
	public static function schema( $items ): array {
		$items = (array) $items;
		foreach ( self::on_page( MetaPart::resolver()->context() ) as $id => $branch ) {
			$node  = self::node( (int) $id, $branch );
			$found = false;
			foreach ( $items as $i => $item ) {
				if ( ( $item['@id'] ?? '' ) === $node['@id'] ) {
					// Ours knows the address in parts and the business type.
					$items[ $i ] = array_merge( (array) $item, $node );
					$found       = true;
				}
			}
			if ( ! $found ) {
				$items[] = $node;
			}
		}
		return $items;
	}

	public static function node( int $id, array $branch ): array {
		$node = array(
			'@type' => (string) ( $branch['type'] ?? 'LocalBusiness' ),
			'@id'   => home_url( '/#uxstudio-oh-' . $id ),
			'name'  => (string) ( $branch['name'] ?? '' ),
		);
		$address = array_filter(
			array(
				'streetAddress'   => (string) ( $branch['street'] ?? ( empty( $branch['city'] ) ? ( $branch['address'] ?? '' ) : '' ) ),
				'addressLocality' => (string) ( $branch['city'] ?? '' ),
				'addressRegion'   => (string) ( $branch['region'] ?? '' ),
				'postalCode'      => (string) ( $branch['zip'] ?? '' ),
				'addressCountry'  => (string) ( $branch['country'] ?? '' ),
			),
			'strlen'
		);
		if ( $address ) {
			$node['address'] = array( '@type' => 'PostalAddress' ) + $address;
		}
		foreach ( array( 'phone' => 'telephone', 'email' => 'email', 'url' => 'url', 'image' => 'image', 'price_range' => 'priceRange' ) as $key => $property ) {
			if ( ! empty( $branch[ $key ] ) ) {
				$node[ $property ] = (string) $branch[ $key ];
			}
		}
		if ( self::has_position( $branch ) ) {
			$node['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => (float) $branch['lat'],
				'longitude' => (float) $branch['lng'],
			);
		}
		$spec = array();
		foreach ( self::DAYS as $key => $day ) {
			foreach ( (array) ( $branch['hours'][ $key ] ?? array() ) as $range ) {
				$spec[] = array(
					'@type'     => 'OpeningHoursSpecification',
					'dayOfWeek' => $day,
					'opens'     => (string) $range['open'],
					'closes'    => (string) $range['close'],
				);
			}
		}
		if ( $spec ) {
			$node['openingHoursSpecification'] = $spec;
		}
		return $node;
	}

	public static function has_position( array $branch ): bool {
		return is_numeric( $branch['lat'] ?? null ) && is_numeric( $branch['lng'] ?? null );
	}
}
