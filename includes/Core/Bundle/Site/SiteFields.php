<?php
/**
 * Custom fields of one post, term or user: ACF (also with the plugin switched off) and plain meta.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle\Site;

defined( 'ABSPATH' ) || exit;

/**
 * Values come straight from the stored meta, so no filter of a plugin or theme changes them.
 */
final class SiteFields {

	/** Public meta keys that are bookkeeping of plugins, not content. */
	private const NOISE = '/^(rank_math_|slim_seo$|autodescription-|exclude_local_search$|exclude_from_archive$|total_sales$|inline_featured_image$|product_count_|rs_page_bg_color$|slide_template$)/';

	/** Hidden keys of WordPress itself or keys the export reads elsewhere. */
	private const KNOWN_HIDDEN = '/^_(edit_|wp_|thumbnail_id$|oembed_|pingme$|encloseme$|yoast_|yst_|aioseo_|seopress_|genesis_|open_graph_|twitter_|social_image_|tsf_|slim_seo_|ss_old_permalink$|wds_|sq_|menu_item_|elementor|bricks_|price$|regular_price$|sale_price$|sku$|stock|manage_stock$|product_|weight$|length$|width$|height$|visibility$|virtual$|downloadable|tax_|wc_|links_to$|uxstudio_|sale_price_dates|backorders$|sold_individually$|children$|default_attributes$|variation_description$)/';

	/** Names of fields, meta keys, options and settings whose values are secrets. */
	private const SECRET = '/secret|passw|pass_?word|heslo|pwd|(^|[_\-\s])pass($|[_\-\s])|token|api[_-]?key|apikey|access[_-]?key|private|licen[sc]e|salt|credential|webhook|nonce|(^|[_-])auth($|[_-])|(^|[_-])key($|[_-])|_key$/i';
	private const PUBLIC_NAMES = '/(^|_)(site|publishable|public)_?key$/i';

	public static function is_secret( string $name ): bool {
		return 1 === preg_match( self::SECRET, $name ) && 1 !== preg_match( self::PUBLIC_NAMES, $name );
	}

	/** @var array<string, int> Names that were left out because they look like secrets. */
	public array $secrets = array();

	/** @var array<string, array<string, mixed>>|null ACF definitions by field key. */
	private ?array $defs = null;

	/** @var array<string, int> Hidden meta keys that were left out. */
	public array $hidden = array();

	/** @var array<string, array<string, array<string, mixed>>> Owner (post type or taxonomy) => name => definition. */
	public array $used = array();

	/**
	 * ACF field definitions with their sub fields, from the plugin or from its stored posts.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function definitions(): array {
		if ( null !== $this->defs ) {
			return $this->defs;
		}
		$this->defs = array();
		if ( function_exists( 'acf_get_field_groups' ) && function_exists( 'acf_get_fields' ) ) {
			foreach ( acf_get_field_groups() as $group ) {
				foreach ( (array) acf_get_fields( $group ) as $field ) {
					$this->register( (array) $field, false );
				}
			}
		}
		global $wpdb;
		// Also with ACF off, and for groups that only exist in the database.
		$rows = $wpdb->get_results( "SELECT ID, post_parent, post_title, post_name, post_excerpt, post_content FROM {$wpdb->posts} WHERE post_type = 'acf-field' AND post_status = 'publish' ORDER BY menu_order, ID", ARRAY_A );
		$by_parent = array();
		$ids       = array();
		foreach ( (array) $rows as $row ) {
			$by_parent[ (int) $row['post_parent'] ][] = $row;
			$ids[ (int) $row['ID'] ]                  = true;
		}
		foreach ( $by_parent as $parent => $children ) {
			if ( isset( $ids[ $parent ] ) ) {
				continue; // Sub fields are read below their parent.
			}
			foreach ( $children as $row ) {
				if ( ! isset( $this->defs[ $row['post_name'] ] ) ) {
					$this->register( $this->stored_field( $row, $by_parent ), false );
				}
			}
		}
		return $this->defs;
	}

	/**
	 * @param array<string, mixed>                          $row       Stored acf-field post.
	 * @param array<int, array<int, array<string, mixed>>>  $by_parent All field posts by parent.
	 * @return array<string, mixed>
	 */
	private function stored_field( array $row, array $by_parent ): array {
		$settings = @unserialize( (string) $row['post_content'], array( 'allowed_classes' => false ) );
		$field    = array_merge(
			is_array( $settings ) ? $settings : array(),
			array(
				'key'   => (string) $row['post_name'],
				'name'  => (string) $row['post_excerpt'],
				'label' => (string) $row['post_title'],
			)
		);
		$sub = array();
		foreach ( $by_parent[ (int) $row['ID'] ] ?? array() as $child ) {
			$sub[] = $this->stored_field( $child, $by_parent );
		}
		if ( $sub ) {
			$field['sub_fields'] = $sub;
		}
		return $field;
	}

	/**
	 * @param array<string, mixed> $field ACF field array.
	 */
	private function register( array $field, bool $is_sub ): void {
		$key = (string) ( $field['key'] ?? '' );
		if ( '' === $key ) {
			return;
		}
		$def        = self::definition( $field );
		$def['sub_of'] = $is_sub;
		$this->defs[ $key ] = $def;
		foreach ( (array) ( $field['sub_fields'] ?? array() ) as $child ) {
			$this->register( (array) $child, true );
		}
		foreach ( (array) ( $field['layouts'] ?? array() ) as $layout ) {
			foreach ( (array) ( $layout['sub_fields'] ?? array() ) as $child ) {
				$this->register( (array) $child, true );
			}
		}
	}

	/**
	 * The part of a field definition the importer needs.
	 *
	 * @param array<string, mixed> $field ACF field array.
	 * @return array<string, mixed>
	 */
	public static function definition( array $field ): array {
		$def = array(
			'name'  => (string) ( $field['name'] ?? '' ),
			'label' => (string) ( $field['label'] ?? '' ),
			'type'  => (string) ( $field['type'] ?? 'text' ),
		);
		if ( ! empty( $field['sub_fields'] ) ) {
			$def['sub'] = array_map( array( self::class, 'definition' ), array_values( (array) $field['sub_fields'] ) );
		}
		if ( ! empty( $field['layouts'] ) ) {
			$def['layouts'] = array();
			foreach ( (array) $field['layouts'] as $layout ) {
				$def['layouts'][ (string) ( $layout['name'] ?? '' ) ] = array_map( array( self::class, 'definition' ), array_values( (array) ( $layout['sub_fields'] ?? array() ) ) );
			}
		}
		if ( ! empty( $field['choices'] ) ) {
			$def['choices'] = array_map( 'strval', (array) $field['choices'] );
		}
		if ( ! empty( $field['multiple'] ) ) {
			$def['multiple'] = true;
		}
		return $def;
	}

	/**
	 * Fields of one object from its meta.
	 *
	 * @param string                             $owner Post type, `tax:<taxonomy>` or `user`.
	 * @param array<string, array<int, string>>  $meta  All meta: key => stored values.
	 * @return array<string, mixed> Name => value.
	 */
	public function read( string $owner, array $meta ): array {
		$defs = $this->definitions();
		$out  = array();
		$acf  = array(); // Prefixes of ACF containers: their rows are not separate fields.
		foreach ( $meta as $name => $values ) {
			$name = (string) $name;
			$ref  = (string) ( $meta[ '_' . $name ][0] ?? '' );
			if ( 0 === strpos( $ref, 'field_' ) && isset( $defs[ $ref ] ) && empty( $defs[ $ref ]['sub_of'] ) && '_' !== ( $name[0] ?? '' ) ) {
				$def     = $defs[ $ref ];
				$acf[]   = $name . '_';
				if ( 'password' === $def['type'] || self::is_secret( $name ) ) {
					$this->skip( $name );
					continue;
				}
				$out[ $name ]                  = $this->value( $def, $name, $meta );
				$this->used[ $owner ][ $name ] = $def;
			}
		}
		foreach ( $meta as $name => $values ) {
			$name = (string) $name;
			if ( array_key_exists( $name, $out ) || preg_match( self::NOISE, $name ) ) {
				continue;
			}
			if ( '' === $name || '_' === $name[0] ) {
				if ( 0 !== strpos( (string) ( $values[0] ?? '' ), 'field_' ) && ! preg_match( self::KNOWN_HIDDEN, $name ) ) {
					$this->hidden[ $name ] = ( $this->hidden[ $name ] ?? 0 ) + 1;
				}
				continue;
			}
			$def = $defs[ (string) ( $meta[ '_' . $name ][0] ?? '' ) ] ?? null;
			if ( self::is_secret( $name ) || ( $def && 'password' === $def['type'] ) ) {
				$this->skip( $name );
				continue;
			}
			foreach ( $acf as $prefix ) {
				if ( 0 === strpos( $name, $prefix ) && isset( $meta[ '_' . $name ] ) ) {
					continue 2;
				}
			}
			$decoded = array_map( array( self::class, 'decode' ), $values );
			$value   = $this->scrub( 1 === count( $decoded ) ? $decoded[0] : array_values( $decoded ), $name );
			if ( '' !== $value && null !== $value && array() !== $value ) {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	private function skip( string $name ): void {
		$this->secrets[ $name ] = ( $this->secrets[ $name ] ?? 0 ) + 1;
	}

	/**
	 * Takes secrets out of the keys of a nested value.
	 *
	 * @param mixed $value Decoded value.
	 * @return mixed
	 */
	private function scrub( $value, string $path ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && self::is_secret( $key ) ) {
				unset( $value[ $key ] );
				$this->skip( $path . '.' . $key );
			} else {
				$value[ $key ] = $this->scrub( $item, $path . '.' . $key );
			}
		}
		return $value;
	}

	/**
	 * Serialized data becomes an array; objects are never instantiated.
	 *
	 * @return mixed
	 */
	public static function decode( string $value ) {
		if ( ! preg_match( '/^(a|O|s|i|b|d):|^N;$/', $value ) ) {
			return $value;
		}
		$decoded = @unserialize( $value, array( 'allowed_classes' => false ) );
		if ( false === $decoded && 'b:0;' !== $value ) {
			return $value;
		}
		return json_decode( (string) json_encode( $decoded, JSON_INVALID_UTF8_SUBSTITUTE ), true );
	}

	/**
	 * @param array<string, mixed>              $def    Field definition.
	 * @param string                            $prefix Meta key of the value.
	 * @param array<string, array<int, string>> $meta   All meta.
	 * @return mixed
	 */
	private function value( array $def, string $prefix, array $meta ) {
		$type   = (string) $def['type'];
		$stored = self::decode( (string) ( $meta[ $prefix ][0] ?? '' ) );
		if ( 'repeater' === $type ) {
			$rows = array();
			for ( $i = 0; $i < min( 500, (int) $stored ); $i++ ) {
				$rows[] = $this->row( (array) ( $def['sub'] ?? array() ), "{$prefix}_{$i}_", $meta );
			}
			return $rows;
		}
		if ( 'group' === $type ) {
			return $this->row( (array) ( $def['sub'] ?? array() ), "{$prefix}_", $meta );
		}
		if ( 'flexible_content' === $type ) {
			$rows = array();
			foreach ( array_values( (array) $stored ) as $i => $layout ) {
				$rows[] = array( '_layout' => (string) $layout ) + $this->row( (array) ( $def['layouts'][ (string) $layout ] ?? array() ), "{$prefix}_{$i}_", $meta );
			}
			return $rows;
		}
		return $this->scrub( $stored, $prefix );
	}

	/**
	 * @param array<int, array<string, mixed>>  $subs   Sub field definitions.
	 * @param array<string, array<int, string>> $meta   All meta.
	 * @return array<string, mixed>
	 */
	private function row( array $subs, string $prefix, array $meta ): array {
		$row = array();
		foreach ( $subs as $sub ) {
			if ( '' !== $sub['name'] && ( 'password' === $sub['type'] || self::is_secret( $sub['name'] ) ) ) {
				$this->skip( $prefix . $sub['name'] );
			} elseif ( '' !== $sub['name'] ) {
				$row[ $sub['name'] ] = $this->value( $sub, $prefix . $sub['name'], $meta );
			}
		}
		return $row;
	}
}
