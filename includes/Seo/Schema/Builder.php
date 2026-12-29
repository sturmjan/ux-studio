<?php
/**
 * Turns type + data into a JSON-LD node and validates it.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Schema;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Variables;

defined( 'ABSPATH' ) || exit;

/**
 * Strings may hold template variables, resolved against the Context. Empty values are never printed. A type that
 * is not in the registry is a custom type: every key of the data becomes a property.
 */
final class Builder {

	/** Tags kept in the text of answers and steps (Google allows these). */
	private const TEXT_TAGS = array(
		'p'      => array(),
		'br'     => array(),
		'ul'     => array(),
		'ol'     => array(),
		'li'     => array(),
		'b'      => array(),
		'strong' => array(),
		'i'      => array(),
		'em'     => array(),
		'h2'     => array(),
		'h3'     => array(),
		'h4'     => array(),
		'a'      => array( 'href' => array() ),
	);

	/** A valid type name. */
	public static function type_name( string $type ): string {
		return (string) preg_replace( '/[^A-Za-z0-9]/', '', $type );
	}

	/**
	 * @param string       $type    Registry or custom type.
	 * @param array        $data    Data by field key; `extra` holds free properties.
	 * @param Context|null $context Source of variable values (null: no replacement, no defaults).
	 * @return array<string, mixed>|null Node without @id and @context, null when nothing is left.
	 */
	public static function node( string $type, array $data, ?Context $context ): ?array {
		$type = self::type_name( $type );
		if ( '' === $type || 'None' === $type ) {
			return null;
		}
		$definition = Registry::get( $type );
		$node       = array( '@type' => $type );
		if ( ! $definition ) {
			$node += self::free( $data, $context );
			return count( $node ) > 1 ? $node : null;
		}

		$seen = array();
		foreach ( $definition['fields'] as $field ) {
			$value = self::field_value( $field, $data, $context );
			if ( null === $value ) {
				continue;
			}
			$path                   = (string) ( $field['to'] ?? $field['key'] );
			$seen[ $path ]          = true;
			self::set( $node, explode( '.', $path ), $value, $definition['objects'], '' );
		}
		self::prune( $node, $definition['objects'], '' );

		if ( ! empty( $data['extra'] ) && is_array( $data['extra'] ) ) {
			$node += self::free( $data['extra'], $context );
		}
		return count( $node ) > 1 || $definition['page'] ? $node : null;
	}

	/**
	 * Filled fields of a registry type, for the visible output.
	 *
	 * @return array<int, array{field:array,value:mixed}>
	 */
	public static function values( string $type, array $data, ?Context $context ): array {
		$out        = array();
		$definition = Registry::get( self::type_name( $type ) );
		foreach ( $definition['fields'] ?? array() as $field ) {
			$value = self::field_value( $field, $data, $context );
			if ( null !== $value ) {
				$out[] = array(
					'field' => $field,
					'value' => $value,
				);
			}
		}
		return $out;
	}

	/**
	 * Errors (required by Google, broken values) and warnings (recommended).
	 *
	 * @return array{errors:array<int,array{field:string,message:string}>,warnings:array<int,array{field:string,message:string}>}
	 */
	public static function validate( string $type, array $data, ?Context $context = null ): array {
		$errors     = array();
		$warnings   = array();
		$type       = self::type_name( $type );
		$definition = Registry::get( $type );
		$add        = static function ( array &$list, string $field, string $message ): void {
			$list[] = array(
				'field'   => $field,
				'message' => $message,
			);
		};

		if ( '' === $type ) {
			$add( $errors, 'type', __( 'Choose a type.', 'ux-studio' ) );
		} elseif ( ! $definition ) {
			if ( ! self::node( $type, $data, $context ) ) {
				$add( $errors, 'extra', __( 'Add at least one property.', 'ux-studio' ) );
			}
			$add( $warnings, 'type', __( 'Custom type: Google rules cannot be checked.', 'ux-studio' ) );
		} else {
			self::validate_fields( $definition['fields'], $data, $context, '', $errors, $warnings );
			foreach ( $definition['any_of'] as $group ) {
				$labels = array();
				$found  = false;
				foreach ( $definition['fields'] as $field ) {
					if ( in_array( $field['key'], $group, true ) ) {
						$labels[] = $field['label'];
						$found    = $found || null !== self::field_value( $field, $data, $context );
					}
				}
				if ( ! $found ) {
					/* translators: %s: list of field names. */
					$add( $errors, (string) $group[0], sprintf( __( 'Fill at least one of: %s', 'ux-studio' ), implode( ', ', $labels ) ) );
				}
			}
		}
		return array(
			'errors'   => $errors,
			'warnings' => $warnings,
		);
	}

	private static function validate_fields( array $fields, array $data, ?Context $context, string $prefix, array &$errors, array &$warnings ): void {
		foreach ( $fields as $field ) {
			$id    = $prefix . $field['key'];
			$raw   = $data[ $field['key'] ] ?? ( $field['default'] ?? '' );
			$value = self::field_value( $field, $data, $context );
			// Left out on purpose, not a mistake of the data.
			if ( self::hidden_author( $field, $data ) ) {
				continue;
			}

			if ( 'items' === $field['type'] ) {
				$items = array_values( array_filter( (array) ( $data[ $field['key'] ] ?? array() ), 'is_array' ) );
				foreach ( $items as $index => $item ) {
					self::validate_fields( $field['fields'], $item, $context, $id . '.' . $index . '.', $errors, $warnings );
				}
			}

			$problem = '';
			if ( null === $value ) {
				$text = is_string( $raw ) ? trim( $raw ) : '';
				// Variables that cannot be resolved without a page are not a problem of the data.
				if ( '' !== $text && str_contains( $text, '%' ) && ( ! $context || 'other' === $context->kind ) ) {
					continue;
				}
				if ( '' !== $text && ! str_contains( $text, '%' ) && in_array( $field['type'], array( 'url', 'image', 'date', 'datetime', 'duration', 'number' ), true ) ) {
					/* translators: %s: field name. */
					$problem = sprintf( __( '%s has an invalid value.', 'ux-studio' ), $field['label'] );
				}
				if ( '' === $problem && 'optional' === $field['level'] ) {
					continue;
				}
				$entry = array(
					'field'   => $id,
					/* translators: %s: field name. */
					'message' => $problem ? $problem : sprintf( 'required' === $field['level'] ? __( '%s is required.', 'ux-studio' ) : __( '%s is recommended.', 'ux-studio' ), $field['label'] ),
				);
				if ( $problem || 'required' === $field['level'] ) {
					$errors[] = $entry;
				} else {
					$warnings[] = $entry;
				}
			}
		}
	}

	/**
	 * Is this a field that would be filled with the author of the content while the author is not published?
	 * A name typed by hand is not.
	 */
	private static function hidden_author( array $field, array $data ): bool {
		if ( '%name%' !== ( $field['default'] ?? '' ) ) {
			return false;
		}
		$raw = $data[ $field['key'] ] ?? '';
		$raw = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';
		return in_array( $raw, array( '', '%name%', '%%name%%' ), true ) && ! Config::author_public();
	}

	/**
	 * Resolved and checked value of one field, null when there is none.
	 *
	 * @return mixed
	 */
	private static function field_value( array $field, array $data, ?Context $context ) {
		if ( self::hidden_author( $field, $data ) ) {
			return null;
		}
		$raw = $data[ $field['key'] ] ?? '';
		if ( ( '' === $raw || array() === $raw ) && isset( $field['default'] ) && null !== $context ) {
			$raw = $field['default'];
		}
		switch ( $field['type'] ) {
			case 'items':
				$out = array();
				foreach ( (array) $raw as $item ) {
					if ( ! is_array( $item ) ) {
						continue;
					}
					$node    = array( '@type' => $field['item'] );
					$objects = array( 'acceptedAnswer' => array( 'Answer', array( 'text' ) ) );
					foreach ( $field['fields'] as $sub ) {
						$value = self::field_value( $sub, $item, $context );
						if ( null !== $value ) {
							self::set( $node, explode( '.', (string) ( $sub['to'] ?? $sub['key'] ) ), $value, $objects, '' );
						} elseif ( 'required' === $sub['level'] ) {
							continue 2; // An incomplete item would make the whole block invalid.
						}
					}
					$out[] = $node;
				}
				return $out ? $out : null;

			case 'list':
			case 'notes':
				$lines = is_array( $raw ) ? $raw : (array) preg_split( '/\r\n|\r|\n/', (string) $raw );
				$lines = array_values( array_filter( array_map( static fn ( $l ): string => self::text( is_scalar( $l ) ? (string) $l : '', $context, false ), $lines ), 'strlen' ) );
				if ( ! $lines ) {
					return null;
				}
				if ( 'list' === $field['type'] ) {
					return $lines;
				}
				return array(
					'@type'           => 'ItemList',
					'itemListElement' => array_map(
						static fn ( int $i, string $line ): array => array(
							'@type'    => 'ListItem',
							'position' => $i + 1,
							'name'     => $line,
						),
						array_keys( $lines ),
						$lines
					),
				);
		}

		if ( ! is_scalar( $raw ) ) {
			return null;
		}
		$value = self::text( (string) $raw, $context, 'textarea' === $field['type'] );
		if ( '' === $value ) {
			return null;
		}
		switch ( $field['type'] ) {
			case 'url':
			case 'image':
				return preg_match( '#^https?://[^\s<>"]+$#i', $value ) ? $value : null;
			case 'date':
				return preg_match( '/^\d{4}-\d{2}-\d{2}/', $value ) && false !== strtotime( $value ) ? $value : null;
			case 'datetime':
				return preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?(Z|[+\-]\d{2}:?\d{2})?)?$/', $value ) && false !== strtotime( $value ) ? str_replace( ' ', 'T', $value ) : null;
			case 'duration':
				return preg_match( '/^P(?=.)(\d+Y)?(\d+M)?(\d+W)?(\d+D)?(T(?=\d)(\d+H)?(\d+M)?(\d+S)?)?$/', $value ) ? $value : null;
			case 'number':
				$number = str_replace( array( ' ', ',' ), array( '', '.' ), $value );
				return is_numeric( $number ) ? $number + 0 : null;
			case 'select':
				return isset( $field['options'][ $value ] ) ? $value : null;
			default:
				return $value;
		}
	}

	/**
	 * Replace variables; rich text keeps the few tags Google allows, everything else is plain text.
	 */
	private static function text( string $value, ?Context $context, bool $rich ): string {
		if ( null !== $context && str_contains( $value, '%' ) ) {
			// A value made of variables only is replaced as a whole; line breaks of long text are kept otherwise.
			$value = str_contains( $value, "\n" )
				? implode( "\n", array_map( static fn ( string $line ): string => str_contains( $line, '%' ) ? Variables::replace( $line, $context ) : $line, explode( "\n", $value ) ) )
				: Variables::replace( $value, $context );
		} elseif ( null === $context && preg_match( '/^\s*%[a-z_]+(\([^)]*\))?%\s*$/i', $value ) ) {
			return '';
		}
		$value = $rich ? wp_kses( $value, self::TEXT_TAGS ) : wp_strip_all_tags( $value );
		return trim( $value );
	}

	/**
	 * Set a nested property, creating typed objects on the way.
	 *
	 * @param array    $node    Node, by reference.
	 * @param string[] $path    Path segments.
	 * @param mixed    $value   Value.
	 * @param array    $objects path => [ type, needs ].
	 * @param string   $prefix  Path walked so far.
	 */
	private static function set( array &$node, array $path, $value, array $objects, string $prefix ): void {
		$key = array_shift( $path );
		if ( ! $path ) {
			if ( '@type' === $key ) {
				$value = self::type_name( (string) $value );
				if ( '' === $value ) {
					return;
				}
			}
			$node[ $key ] = $value;
			return;
		}
		$prefix = '' === $prefix ? $key : $prefix . '.' . $key;
		if ( ! isset( $node[ $key ] ) || ! is_array( $node[ $key ] ) ) {
			$node[ $key ] = array( '@type' => $objects[ $prefix ][0] ?? 'Thing' );
		}
		self::set( $node[ $key ], $path, $value, $objects, $prefix );
	}

	/** Remove nested objects that got nothing essential. */
	private static function prune( array &$node, array $objects, string $prefix ): void {
		foreach ( $node as $key => &$value ) {
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( ! isset( $objects[ $path ] ) || ! is_array( $value ) ) {
				continue;
			}
			self::prune( $value, $objects, $path );
			$needs = $objects[ $path ][1];
			if ( count( $value ) < 2 || ( $needs && ! array_intersect( $needs, array_keys( $value ) ) ) ) {
				unset( $node[ $key ] );
			}
		}
	}

	/**
	 * Free properties of custom types and `extra`: scalar values or nested objects (with their own @type).
	 *
	 * @return array<string, mixed>
	 */
	private static function free( array $data, ?Context $context, int $depth = 0 ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			$key = is_int( $key ) ? $key : (string) preg_replace( '/[^A-Za-z0-9_@:.\-]/', '', (string) $key );
			// The node's own identity cannot be overridden from free properties.
			if ( '' === $key || '@context' === $key || ( 0 === $depth && ( '@type' === $key || '@id' === $key || 'extra' === $key ) ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$value = $depth < 5 ? self::free( $value, $context, $depth + 1 ) : array();
			} elseif ( is_string( $value ) ) {
				$value = self::text( $value, $context, false );
			}
			if ( '' === $value || array() === $value || null === $value ) {
				continue;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}
}
