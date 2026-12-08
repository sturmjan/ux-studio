<?php
/**
 * Per-module settings persistence with schema-based sanitization.
 *
 * @package UxStudio
 */

namespace UxStudio\Core;

defined( 'ABSPATH' ) || exit;

/**
 * One option row per module (uxstudio_<module_id>), values validated against
 * the module's settings schema before writing.
 */
final class Settings {

	private string $option;

	/** @var array|null Lazy-loaded values. */
	private ?array $values = null;

	/**
	 * @param string $option Option name (already prefixed uxstudio_).
	 */
	public function __construct( string $option ) {
		$this->option = $option;
	}

	/**
	 * Read one value.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 */
	public function get( string $key, $default = null ) {
		if ( null === $this->values ) {
			$this->values = (array) get_option( $this->option, array() );
		}
		return $this->values[ $key ] ?? $default;
	}

	/**
	 * Forget the values read so far, so the next read asks the options again (a filter on the option may have changed it).
	 */
	public function flush(): void {
		$this->values = null;
	}

	/** All stored values. */
	public function all(): array {
		if ( null === $this->values ) {
			$this->values = (array) get_option( $this->option, array() );
		}
		return $this->values;
	}

	/**
	 * Validate against schema and persist. Unknown keys are dropped.
	 *
	 * @param array $input  Raw input (from REST).
	 * @param array $schema Module settings schema (see BaseModule::settings_schema).
	 */
	public function save( array $input, array $schema ): array {
		$clean        = self::clean( $input, $schema );
		$this->values = array_merge( $this->all(), $clean );
		update_option( $this->option, $this->values, self::should_autoload( $this->values ) );
		return $this->values;
	}

	/**
	 * Sanitize input against a schema without storing anything (what save()
	 * would write). Keys the schema does not know are dropped. Used by the
	 * migration wizard to preview and verify values.
	 *
	 * @param array $input  Raw input.
	 * @param array $schema Module settings schema.
	 * @return array<string, mixed>
	 */
	public static function clean( array $input, array $schema ): array {
		$clean = array();
		foreach ( $schema as $field ) {
			$key = $field['key'];
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$clean[ $key ] = self::sanitize_field( $input[ $key ], $field );
		}
		return $clean;
	}

	/**
	 * Module settings are read on every request by their (enabled) module, so
	 * small blobs are autoloaded; unusually large ones stay out of alloptions.
	 *
	 * @param mixed $value Option value.
	 */
	public static function should_autoload( $value ): bool {
		return strlen( (string) maybe_serialize( $value ) ) < 10 * KB_IN_BYTES;
	}

	/**
	 * Sanitize one value by declared field type.
	 *
	 * @param mixed $value Raw value.
	 * @param array $field Schema field definition.
	 */
	private static function sanitize_field( $value, array $field ) {
		switch ( $field['type'] ) {
			case 'toggle':
			case 'reveal':
				return (bool) $value;
			case 'number':
				return is_numeric( $value ) ? +$value : 0;
			case 'select':
			case 'image_choice':
				// Compare as strings: option keys may be ints (e.g. page IDs) while
				// the submitted value arrives as a string from JSON.
				$allowed = array_map( 'strval', array_keys( $field['options'] ?? array() ) );
				$value   = is_scalar( $value ) ? (string) $value : '';
				return in_array( $value, $allowed, true ) ? $value : (string) ( $field['default'] ?? '' );
			case 'multiselect':
				$allowed = array_map( 'strval', array_keys( $field['options'] ?? array() ) );
				return array_values( array_intersect( array_map( 'strval', (array) $value ), $allowed ) );
			case 'widget_rules':
				// Who sees which dashboard widget: a map id => {hidden, roles}, roles limited to the ones the site has.
				return \UxStudio\Modules\DashboardWidgets\WidgetRules::sanitize( $value, array_map( 'strval', array_keys( $field['options'] ?? array() ) ) ?: null );
			case 'repeater':
				// A list of items, each one sanitized by the sub-fields the schema declares (`item_fields`).
				$out = array();
				foreach ( array_slice( array_values( (array) $value ), 0, (int) ( $field['max_items'] ?? 50 ) ) as $item ) {
					if ( is_array( $item ) ) {
						$out[] = self::clean( $item, (array) ( $field['item_fields'] ?? array() ) ) + self::defaults_of( (array) ( $field['item_fields'] ?? array() ) );
					}
				}
				return $out;
			case 'color':
				return (string) sanitize_hex_color( (string) $value );
			case 'richtext':
				return wp_kses_post( (string) $value );
			case 'textarea':
				return sanitize_textarea_field( (string) $value );
			case 'css':
				return CssSanitizer::clean( $value );
			case 'media':
				return absint( $value );
			case 'datetime':
				// A date and time of the site as the browser's datetime-local input writes it: YYYY-MM-DDTHH:MM, or empty.
				return preg_match( '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::\d{2})?$/', trim( (string) $value ), $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && (int) $m[4] < 24 && (int) $m[5] < 60
					? sprintf( '%s-%s-%sT%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5] )
					: '';
			case 'text':
			default:
				return sanitize_text_field( (string) $value );
		}
	}

	/**
	 * Default values of a list of schema fields (what an item of a repeater gets for a missing sub-field).
	 *
	 * @param array $fields Schema fields.
	 * @return array<string, mixed>
	 */
	private static function defaults_of( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$out[ $field['key'] ] = $field['default'] ?? ( in_array( $field['type'], array( 'toggle', 'reveal' ), true ) ? false : '' );
		}
		return $out;
	}
}
