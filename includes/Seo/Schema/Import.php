<?php
/**
 * Reads structured data of another page into entries of the schema editor.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Schema;

use UxStudio\Core\PinnedHttp;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Source: an address, pasted HTML or pasted JSON-LD. Nothing is stored here; the editor gets the entries back.
 * A known type keeps only the fields of the registry with values that pass their check, everything else of it is
 * named as left out. An unknown type becomes a custom schema with cleaned free properties.
 */
final class Import {

	public const MAX_BYTES   = 1048576;
	private const MAX_ITEMS  = 10;
	private const MAX_ROWS   = 50;
	private const MAX_TEXT   = 5000;
	private const MAX_DEPTH  = 32;
	private const PER_WINDOW = 20;

	/** Parts of the page the plugin builds itself. */
	private const SKIP = array( 'WebSite', 'WebPage', 'BreadcrumbList', 'ImageObject', 'SiteNavigationElement', 'SearchAction', 'ListItem' );

	/**
	 * @return array{items:array<int,array<string,mixed>>,ignored:string[]}|WP_Error
	 */
	public static function from_url( string $url ) {
		$url = trim( $url );
		if ( ! preg_match( '#^https?://[^\s<>"]+$#i', $url ) ) {
			return new WP_Error( 'uxstudio_seo_import_url', __( 'Enter a full address starting with http:// or https://.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		// Each attempt makes the server connect somewhere: keep it slow.
		$key  = 'uxs_schema_import_' . get_current_user_id();
		$used = (int) get_transient( $key );
		if ( $used >= self::PER_WINDOW ) {
			return new WP_Error( 'uxstudio_rate_limited', __( 'Too many requests, slow down.', 'ux-studio' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $used + 1, 600 );

		$response = PinnedHttp::request(
			'GET',
			$url,
			array(
				'timeout'             => 8,
				'limit_response_size' => self::MAX_BYTES,
				'reject_unsafe_urls'  => true,
				'user-agent'          => 'UX1 Studio; ' . home_url( '/' ),
			),
			array( PinnedHttp::class, 'is_public_ip' )
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			// One message for everything, so the answer says nothing about what is behind an address.
			return new WP_Error( 'uxstudio_seo_import_fetch', __( 'The page could not be read.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		return self::from_code( (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * @param string $code HTML or JSON-LD.
	 * @return array{items:array<int,array<string,mixed>>,ignored:string[]}|WP_Error
	 */
	public static function from_code( string $code ) {
		if ( strlen( $code ) > self::MAX_BYTES ) {
			return new WP_Error( 'uxstudio_seo_import_size', __( 'The content is too large.', 'ux-studio' ), array( 'status' => 413 ) );
		}
		$code   = trim( $code );
		$blocks = '' !== $code && ( '{' === $code[0] || '[' === $code[0] ) ? array( $code ) : self::scripts( $code );
		$nodes  = array();
		foreach ( $blocks as $block ) {
			$decoded = json_decode( trim( $block ), true, self::MAX_DEPTH );
			if ( is_array( $decoded ) ) {
				self::collect( $decoded, $nodes );
			}
		}
		$by_id = array();
		foreach ( $nodes as $node ) {
			if ( isset( $node['@id'] ) && is_string( $node['@id'] ) && count( $node ) > 1 ) {
				$by_id[ $node['@id'] ] = $node;
			}
		}

		$items   = array();
		$ignored = array();
		// Nodes another node points to (author, publisher, image) are values of it, not schemas of the page.
		$referenced = self::referenced( $nodes );
		foreach ( $nodes as $node ) {
			$type = self::type_of( $node );
			if ( '' === $type ) {
				continue;
			}
			if ( in_array( $type, self::SKIP, true ) || isset( $referenced[ (string) ( is_string( $node['@id'] ?? null ) ? $node['@id'] : '' ) ] ) ) {
				$ignored[] = $type;
				continue;
			}
			$item = null !== Registry::get( $type ) ? self::known( $type, $node, $by_id ) : self::custom( $type, $node, $by_id );
			if ( $item ) {
				$items[] = $item;
			}
			if ( count( $items ) >= self::MAX_ITEMS ) {
				break;
			}
		}
		if ( ! $items ) {
			return new WP_Error( 'uxstudio_seo_import_empty', __( 'No structured data to import was found.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		return array(
			'items'   => $items,
			'ignored' => array_values( array_unique( $ignored ) ),
		);
	}

	/** @return string[] Bodies of the JSON-LD scripts. Plain string search: no backtracking on hostile input. */
	private static function scripts( string $html ): array {
		$out    = array();
		$offset = 0;
		while ( count( $out ) < 20 ) {
			$start = stripos( $html, '<script', $offset );
			if ( false === $start ) {
				break;
			}
			$open = strpos( $html, '>', $start );
			if ( false === $open ) {
				break;
			}
			$end = stripos( $html, '</script', $open );
			if ( false === $end ) {
				break;
			}
			if ( false !== stripos( substr( $html, $start, $open - $start ), 'application/ld+json' ) ) {
				$out[] = substr( $html, $open + 1, $end - $open - 1 );
			}
			$offset = $end + 8;
		}
		return $out;
	}

	/** Flatten lists and @graph into nodes. */
	private static function collect( array $value, array &$nodes ): void {
		if ( count( $nodes ) >= 200 ) {
			return;
		}
		if ( array_is_list( $value ) ) {
			foreach ( $value as $child ) {
				if ( is_array( $child ) ) {
					self::collect( $child, $nodes );
				}
			}
			return;
		}
		if ( isset( $value['@graph'] ) && is_array( $value['@graph'] ) ) {
			self::collect( $value['@graph'], $nodes );
			return;
		}
		$nodes[] = $value;
	}

	/** @return array<string, true> @id values used as values of other nodes. */
	private static function referenced( array $nodes ): array {
		$out  = array();
		$walk = static function ( array $value, int $depth ) use ( &$walk, &$out ): void {
			foreach ( $value as $key => $child ) {
				if ( ! is_array( $child ) || $depth > 6 || 'mainEntityOfPage' === $key || 'isPartOf' === $key ) {
					continue;
				}
				if ( isset( $child['@id'] ) && is_string( $child['@id'] ) && 1 === count( $child ) ) {
					$out[ $child['@id'] ] = true;
					continue;
				}
				$walk( $child, $depth + 1 );
			}
		};
		foreach ( $nodes as $node ) {
			$walk( $node, 0 );
		}
		return $out;
	}

	private static function type_of( array $node ): string {
		$type = $node['@type'] ?? '';
		$type = is_array( $type ) ? (string) ( reset( $type ) ?: '' ) : (string) ( is_string( $type ) ? $type : '' );
		return mb_substr( Builder::type_name( (string) preg_replace( '#^.*[/:]#', '', $type ) ), 0, 60 );
	}

	/** A reference replaced by the node it points to. */
	private static function deref( $value, array $by_id ) {
		if ( is_array( $value ) && isset( $value['@id'] ) && is_string( $value['@id'] ) && 1 === count( $value ) ) {
			return $by_id[ $value['@id'] ] ?? $value;
		}
		return $value;
	}

	/** Value at a property path; lists along the way give their first member. */
	private static function read( array $node, array $path, array $by_id ) {
		$value = $node;
		foreach ( $path as $key ) {
			$value = self::deref( $value, $by_id );
			if ( is_array( $value ) && array_is_list( $value ) && $value ) {
				$value = self::deref( $value[0], $by_id );
			}
			if ( ! is_array( $value ) || ! isset( $value[ $key ] ) ) {
				return null;
			}
			$value = $value[ $key ];
		}
		return $value;
	}

	/** One plain value out of a scalar, an object or a list. */
	private static function scalar( $value, string $field_type, array $by_id ): string {
		$value = self::deref( $value, $by_id );
		if ( is_array( $value ) && array_is_list( $value ) ) {
			$value = self::deref( $value[0] ?? '', $by_id );
		}
		if ( is_array( $value ) ) {
			$keys = in_array( $field_type, array( 'url', 'image' ), true ) ? array( 'url', 'contentUrl', '@id' ) : array( 'name', 'text', '@value' );
			foreach ( $keys as $key ) {
				if ( isset( $value[ $key ] ) && is_scalar( $value[ $key ] ) ) {
					return self::clean( (string) $value[ $key ], $field_type );
				}
			}
			return '';
		}
		return is_scalar( $value ) && ! is_bool( $value ) ? self::clean( (string) $value, $field_type ) : '';
	}

	private static function clean( string $value, string $field_type ): string {
		$value = wp_check_invalid_utf8( $value );
		if ( 'textarea' !== $field_type ) {
			$value = (string) preg_replace( '/\s+/', ' ', $value );
		}
		return mb_substr( trim( wp_strip_all_tags( $value ) ), 0, self::MAX_TEXT );
	}

	/** The value as the registry accepts it, '' when it does not. */
	private static function accepted( array $field, string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		if ( 'select' === $field['type'] ) {
			foreach ( array_keys( (array) ( $field['options'] ?? array() ) ) as $option ) {
				$option = (string) $option;
				$short  = substr( (string) strrchr( '/' . $option, '/' ), 1 );
				if ( '' !== $option && ( 0 === strcasecmp( $option, str_replace( 'http://', 'https://', $value ) ) || 0 === strcasecmp( $short, $value ) ) ) {
					return $option;
				}
			}
			return '';
		}
		$valid = match ( $field['type'] ) {
			'url', 'image' => 1 === preg_match( '#^https?://[^\s<>"]+$#i', $value ),
			'date'         => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', $value ),
			'datetime'     => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+\-]\d{2}:?\d{2})?)?$/', $value ),
			'duration'     => 1 === preg_match( '/^P(?=.)(\d+Y)?(\d+M)?(\d+W)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+S)?)?$/', $value ),
			'number'       => is_numeric( str_replace( array( ' ', ',' ), array( '', '.' ), $value ) ),
			default        => true,
		};
		return $valid ? $value : '';
	}

	/** @return string Lines of a list or an ItemList. */
	private static function lines( $value, array $by_id ): string {
		$value = self::deref( $value, $by_id );
		if ( is_array( $value ) && isset( $value['itemListElement'] ) ) {
			$value = $value['itemListElement'];
		}
		$value = is_array( $value ) && array_is_list( $value ) ? $value : array( $value );
		$out   = array();
		foreach ( array_slice( $value, 0, self::MAX_ROWS ) as $line ) {
			$line = self::scalar( $line, 'text', $by_id );
			if ( '' !== $line ) {
				$out[] = $line;
			}
		}
		return implode( "\n", $out );
	}

	/** @return array<string, mixed>|null */
	private static function known( string $type, array $node, array $by_id ): ?array {
		$definition = Registry::get( $type );
		$data       = array();
		$used       = array( '@type' => true, '@id' => true, '@context' => true, 'mainEntityOfPage' => true, 'isPartOf' => true, 'inLanguage' => true );
		$skipped    = array();
		foreach ( $definition['fields'] as $field ) {
			$path                = explode( '.', (string) ( $field['to'] ?? $field['key'] ) );
			$value               = self::read( $node, $path, $by_id );
			$used[ $path[0] ]    = true;
			if ( null === $value ) {
				continue;
			}
			if ( 'items' === $field['type'] ) {
				$rows = self::rows( $value, $field, $by_id );
				if ( $rows ) {
					$data[ $field['key'] ] = $rows;
				}
				continue;
			}
			if ( 'list' === $field['type'] || 'notes' === $field['type'] ) {
				$text = self::lines( $value, $by_id );
			} else {
				$text = self::accepted( $field, self::scalar( $value, $field['type'], $by_id ) );
			}
			if ( '' === $text ) {
				$skipped[] = implode( '.', $path );
				continue;
			}
			$data[ $field['key'] ] = $text;
		}
		foreach ( array_keys( $node ) as $key ) {
			if ( ! isset( $used[ $key ] ) ) {
				$skipped[] = mb_substr( (string) $key, 0, 60 );
			}
		}
		if ( ! $data && ! $definition['page'] ) {
			return null;
		}
		$issues = Builder::validate( $type, $data, null );
		return array(
			'type'     => $type,
			'data'     => $data,
			'skipped'  => array_values( array_unique( $skipped ) ),
			'warnings' => array_column( array_merge( $issues['errors'], $issues['warnings'] ), 'message' ),
		);
	}

	/** @return array<int, array<string, string>> */
	private static function rows( $value, array $field, array $by_id ): array {
		$value = self::deref( $value, $by_id );
		if ( is_array( $value ) && isset( $value['itemListElement'] ) ) {
			$value = $value['itemListElement'];
		}
		$value = is_array( $value ) && array_is_list( $value ) ? $value : array( $value );
		$rows  = array();
		foreach ( array_slice( $value, 0, self::MAX_ROWS ) as $member ) {
			$member = self::deref( $member, $by_id );
			// Instructions are often plain strings.
			if ( is_string( $member ) ) {
				$member = array( 'text' => $member );
			}
			if ( ! is_array( $member ) ) {
				continue;
			}
			$row = array();
			foreach ( $field['fields'] as $sub ) {
				$found = self::read( $member, explode( '.', (string) ( $sub['to'] ?? $sub['key'] ) ), $by_id );
				$text  = null === $found ? '' : self::accepted( $sub, self::scalar( $found, $sub['type'], $by_id ) );
				if ( '' !== $text ) {
					$row[ $sub['key'] ] = $text;
				}
			}
			if ( $row ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/** @return array<string, mixed>|null */
	private static function custom( string $type, array $node, array $by_id ): ?array {
		unset( $node['@type'], $node['@id'], $node['@context'], $node['mainEntityOfPage'], $node['isPartOf'] );
		$data = self::free( $node, $by_id, 0 );
		return $data ? array(
			'type'     => $type,
			'data'     => $data,
			'skipped'  => array(),
			'warnings' => array( __( 'Custom type: Google rules cannot be checked.', 'ux-studio' ) ),
		) : null;
	}

	/** Cleaned free properties: bounded depth and size, references resolved, no identifiers. */
	private static function free( array $data, array $by_id, int $depth ): array {
		$out = array();
		foreach ( array_slice( $data, 0, self::MAX_ROWS, true ) as $key => $value ) {
			$key = is_int( $key ) ? $key : mb_substr( (string) preg_replace( '/[^A-Za-z0-9_@:.\-]/', '', $key ), 0, 60 );
			if ( '' === $key || '@id' === $key || '@context' === $key ) {
				continue;
			}
			$value = self::deref( $value, $by_id );
			if ( is_array( $value ) ) {
				$value = $depth < 3 ? self::free( $value, $by_id, $depth + 1 ) : array();
			} elseif ( is_string( $value ) ) {
				$value = self::clean( $value, 'text' );
			}
			if ( '' !== $value && array() !== $value && null !== $value ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}
}
