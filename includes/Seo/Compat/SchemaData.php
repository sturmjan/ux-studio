<?php
/**
 * Structured data written as JSON-LD properties, turned into the fields of our types.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Schema\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * The output (Schema\Builder) only knows the fields of Schema\Registry: every field names the property it fills (`to`),
 * so the same table is read backwards here. Properties no field takes are kept in `extra`. A type that is not in the
 * registry is printed property by property, its data stay as they are.
 */
final class SchemaData {

	/** Other places a field may be written at, tried after the field's own property. */
	private const ALSO = array(
		'headline'     => array( 'name' ),
		'title'        => array( 'name' ),
		'itemName'     => array( 'name' ),
		'thumbnailUrl' => array( 'thumbnail', 'image' ),
		'uploadDate'   => array( 'datePublished' ),
		'pros'         => array( 'positiveNotes' ),
		'cons'         => array( 'negativeNotes' ),
		'isbn'         => array( 'hasPart.isbn' ),
		'bookEdition'  => array( 'hasPart.bookEdition' ),
		'bookFormat'   => array( 'hasPart.bookFormat' ),
		'url'          => array( 'hasPart.url' ),
		'datePublished' => array( 'hasPart.datePublished' ),
		'author'       => array( 'hasPart.author.name' ),
		'ratingValue'  => array( 'review.reviewRating.ratingValue' ),
	);

	/** Properties the graph sets itself. */
	private const OWN = array( 'metadata', 'isPartOf', 'publisher', 'mainEntityOfPage', 'inLanguage' );

	/**
	 * @param array<string, mixed> $node JSON-LD node.
	 * @return array<string, mixed> Data of the schema row.
	 */
	public static function fields( string $type, array $node ): array {
		$definition = Registry::get( $type );
		if ( ! $definition ) {
			unset( $node['@type'], $node['@context'], $node['@id'], $node['metadata'] );
			return $node;
		}
		$data = array();
		$used = array();
		foreach ( $definition['fields'] as $field ) {
			$to    = (string) ( $field['to'] ?? $field['key'] );
			$paths = array_merge( array( $to, (string) $field['key'] ), self::ALSO[ $field['key'] ] ?? array() );
			foreach ( $paths as $path ) {
				$found = self::dig( $node, $path );
				if ( null === $found ) {
					continue;
				}
				$value = 'items' === $field['type'] ? self::items( $found, $field ) : self::value( $found, $field );
				if ( '' === $value || array() === $value ) {
					continue;
				}
				$data[ $field['key'] ]               = $value;
				$used[ explode( '.', $path )[0] ] = true;
				break;
			}
			// A property a field stands for is not repeated as a free one, whether a value was found or not (isset() is true for false).
			$used[ explode( '.', $to )[0] ] ??= false;
		}
		if ( ! isset( $data['openingHours'] ) && ! empty( $node['openingHoursSpecification'] ) && in_array( 'openingHours', array_column( $definition['fields'], 'key' ), true ) ) {
			$hours = self::hours( (array) $node['openingHoursSpecification'] );
			if ( $hours ) {
				$data['openingHours']              = $hours;
				$used['openingHoursSpecification'] = true;
			}
		}
		$extra = array();
		foreach ( $node as $key => $value ) {
			if ( ! isset( $used[ $key ] ) && '@' !== substr( (string) $key, 0, 1 ) && ! in_array( $key, self::OWN, true ) && '' !== $value && array() !== $value ) {
				$extra[ $key ] = $value;
			}
		}
		if ( $extra ) {
			$data['extra'] = $extra;
		}
		return $data;
	}

	/**
	 * Value at a dotted path; of a list the first entry is followed, a plain string answers for its `name`.
	 *
	 * @return mixed Null when missing.
	 */
	private static function dig( array $node, string $path ) {
		$keys = explode( '.', $path );
		$now  = $node;
		foreach ( $keys as $i => $key ) {
			if ( is_array( $now ) && $now && array_is_list( $now ) ) {
				$now = $now[0];
			}
			if ( ! is_array( $now ) ) {
				return 'name' === $key && count( $keys ) - 1 === $i && $i > 0 && is_string( $now ) ? $now : null;
			}
			if ( ! array_key_exists( $key, $now ) ) {
				return null;
			}
			$now = $now[ $key ];
		}
		return $now;
	}

	/** Text of a property that may be an object ({name}, {url}) or a list of them. */
	private static function scalar( $value, bool $address ): string {
		if ( is_array( $value ) ) {
			if ( ! $value ) {
				return '';
			}
			if ( array_is_list( $value ) ) {
				if ( $address ) {
					return self::scalar( $value[0], true );
				}
				return implode( ', ', array_filter( array_map( static fn ( $v ): string => self::scalar( $v, false ), $value ), 'strlen' ) );
			}
			foreach ( $address ? array( 'url', 'contentUrl', '@id' ) : array( 'name', 'url', '@value', 'text' ) as $key ) {
				if ( isset( $value[ $key ] ) ) {
					return self::scalar( $value[ $key ], $address );
				}
			}
			return '';
		}
		return is_scalar( $value ) && ! is_bool( $value ) ? trim( (string) $value ) : '';
	}

	/** @return string|string[] */
	private static function value( $found, array $field ) {
		$type = (string) $field['type'];
		if ( 'list' === $type || 'notes' === $type ) {
			if ( is_array( $found ) && isset( $found['itemListElement'] ) ) {
				$found = $found['itemListElement'];
			}
			$lines = is_array( $found ) ? ( array_is_list( $found ) ? $found : array( $found ) ) : (array) preg_split( '/\r\n|\r|\n/', (string) $found );
			return array_values( array_filter( array_map( static fn ( $v ): string => self::scalar( $v, false ), $lines ), 'strlen' ) );
		}
		$value = self::scalar( $found, 'image' === $type || 'url' === $type );
		if ( 'select' === $type && '' !== $value ) {
			// "InStock" and "https://schema.org/InStock" are the same choice.
			foreach ( array_keys( (array) ( $field['options'] ?? array() ) ) as $option ) {
				if ( 0 === strcasecmp( basename( (string) $option ), basename( $value ) ) ) {
					return (string) $option;
				}
			}
		}
		return $value;
	}

	/** @return array<int, array<string, mixed>> */
	private static function items( $found, array $field ): array {
		if ( is_string( $found ) ) {
			$found = array_filter( array_map( 'trim', (array) preg_split( '/\r\n|\r|\n/', $found ) ), 'strlen' );
		} elseif ( is_array( $found ) && ! array_is_list( $found ) ) {
			$found = array( $found );
		}
		$out = array();
		foreach ( (array) $found as $item ) {
			// Sections of a recipe or a guide hold their steps one level down.
			if ( is_array( $item ) && ! empty( $item['itemListElement'] ) ) {
				$out = array_merge( $out, self::items( $item['itemListElement'], $field ) );
				continue;
			}
			if ( is_string( $item ) ) {
				$item = array( 'text' => $item, 'name' => $item );
			}
			if ( ! is_array( $item ) ) {
				continue;
			}
			$row = array();
			foreach ( $field['fields'] as $sub ) {
				$value = self::dig( $item, (string) ( $sub['to'] ?? $sub['key'] ) );
				$value = null === $value ? self::dig( $item, (string) $sub['key'] ) : $value;
				if ( null === $value && 'text' === $sub['key'] ) {
					$value = $item['name'] ?? null;
				}
				$value = null === $value ? '' : self::value( $value, $sub );
				if ( '' !== $value && array() !== $value ) {
					$row[ $sub['key'] ] = $value;
				}
			}
			if ( $row ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/** @return string[] "Mo 08:00-17:00" */
	private static function hours( array $specs ): array {
		$out = array();
		foreach ( array_is_list( $specs ) ? $specs : array( $specs ) as $spec ) {
			if ( ! is_array( $spec ) || empty( $spec['opens'] ) || empty( $spec['closes'] ) ) {
				continue;
			}
			foreach ( (array) ( $spec['dayOfWeek'] ?? array() ) as $day ) {
				$out[] = substr( basename( (string) $day ), 0, 2 ) . ' ' . self::scalar( $spec['opens'], false ) . '-' . self::scalar( $spec['closes'], false );
			}
		}
		return $out;
	}
}
