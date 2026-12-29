<?php
/**
 * Add-ons of the AI assistant: tools and prompt rules that belong to ONE site (opening hours from a ski-resort
 * system, stock from a warehouse, a booking calendar ...). The plugin stays general; a site adds its own small
 * mu-plugin (or a theme / plugin file) that registers a tool through a filter:
 *
 *   add_filter( 'uxstudio_ai_assistant_addon_tools', function ( array $tools ): array {
 *       $tools['lift_status'] = array(
 *           'description' => 'Which lifts run right now. Use for "is the lift running?".',
 *           'parameters'  => array( 'lift' => array( 'type' => 'string', 'description' => 'Part of the name.' ) ),
 *           'required'    => array(),
 *           'callback'    => function ( array $arguments ): array { return array( ... ); },
 *           'label'       => 'Lift status',
 *       );
 *       return $tools;
 *   } );
 *   add_filter( 'uxstudio_ai_assistant_addon_rules', fn( array $rules ): array => array_merge( $rules, array( 'Rule for the model.' ) ) );
 *
 * The callback gets the arguments of the model and returns an array (or a string, or a WP_Error); it is turned into
 * JSON for the model. A result may carry a "source" (title, url) - it is listed under the answer in the admin as a
 * live source. Tools work only with "tool calling" switched on. See docs/ai-assistant-addons.md.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

defined( 'ABSPATH' ) || exit;

final class AddOns {

	/** Names of the built-in tools: an add-on cannot replace them. */
	private const RESERVED = array( 'search_knowledge', 'search_faq', 'search_content', 'search_products', 'get_product_details' );

	/** A result longer than this many bytes is not sent to the model (it would drown the answer and cost tokens). */
	public const MAX_RESULT_BYTES = 16000;

	/**
	 * The valid add-on tools of the site, by name. Invalid entries are dropped (a typo must not break the chat).
	 *
	 * @return array<string, array{description:string,properties:array<string, mixed>,required:array<int, string>,callback:callable,label:string}>
	 */
	public static function tools(): array {
		$raw = apply_filters( 'uxstudio_ai_assistant_addon_tools', array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$tools = array();
		foreach ( $raw as $name => $def ) {
			$name = is_string( $name ) ? $name : '';
			if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{2,40}$/', $name ) || in_array( $name, self::RESERVED, true ) || ! is_array( $def ) ) {
				continue;
			}
			$description = isset( $def['description'] ) ? trim( (string) $def['description'] ) : '';
			if ( '' === $description || ! isset( $def['callback'] ) || ! is_callable( $def['callback'] ) ) {
				continue;
			}
			$properties = isset( $def['parameters'] ) && is_array( $def['parameters'] ) ? $def['parameters'] : array();
			$required   = isset( $def['required'] ) && is_array( $def['required'] ) ? array_values( array_filter( array_map( 'strval', $def['required'] ) ) ) : array();
			$tools[ $name ] = array(
				'description' => $description,
				'properties'  => $properties,
				'required'    => $required,
				'callback'    => $def['callback'],
				'label'       => isset( $def['label'] ) && '' !== trim( (string) $def['label'] ) ? trim( (string) $def['label'] ) : $name,
			);
		}
		return $tools;
	}

	/**
	 * Tool definitions in the shape ChatTools::get_definitions() hands to the provider (no callback).
	 *
	 * @return array<int, array{name:string,description:string,parameters:array<string, mixed>}>
	 */
	public static function definitions(): array {
		$out = array();
		foreach ( self::tools() as $name => $tool ) {
			$parameters = array(
				'type'       => 'object',
				// An empty "properties" must be a JSON object, not [] - providers reject the array.
				'properties' => empty( $tool['properties'] ) ? new \stdClass() : $tool['properties'],
			);
			if ( ! empty( $tool['required'] ) ) {
				$parameters['required'] = $tool['required'];
			}
			$out[] = array(
				'name'        => $name,
				'description' => $tool['description'],
				'parameters'  => $parameters,
			);
		}
		return $out;
	}

	public static function has( string $name ): bool {
		return isset( self::tools()[ $name ] );
	}

	public static function label( string $name ): string {
		$tools = self::tools();
		return isset( $tools[ $name ] ) ? $tools[ $name ]['label'] : $name;
	}

	/**
	 * Runs an add-on tool.
	 *
	 * @param array<string, mixed> $arguments Arguments as sent by the model (the callback has to sanitise them).
	 * @return array{json:string,source:?array<string, string>} The result for the model and the optional source.
	 */
	public static function run( string $name, array $arguments ): array {
		$tools = self::tools();
		if ( ! isset( $tools[ $name ] ) ) {
			return array( 'json' => self::encode( array( 'error' => 'Unknown tool.' ) ), 'source' => null );
		}
		try {
			$result = call_user_func( $tools[ $name ]['callback'], $arguments );
		} catch ( \Throwable $e ) {
			// The model gets a short neutral error (no file paths or keys); the site owner reads the details in the log.
			if ( function_exists( 'error_log' ) ) {
				error_log( 'UX Studio AI add-on "' . $name . '" failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			return array( 'json' => self::encode( array( 'error' => 'The data is not available right now.' ) ), 'source' => null );
		}
		if ( is_object( $result ) && method_exists( $result, 'get_error_message' ) ) {
			return array( 'json' => self::encode( array( 'error' => (string) $result->get_error_message() ) ), 'source' => null );
		}
		$source = null;
		if ( is_array( $result ) && isset( $result['source'] ) && is_array( $result['source'] ) ) {
			$source = array(
				'title' => (string) ( $result['source']['title'] ?? '' ),
				'url'   => (string) ( $result['source']['url'] ?? '' ),
			);
			unset( $result['source'] );
		}
		$json = self::encode( is_string( $result ) ? array( 'result' => $result ) : $result );
		if ( strlen( $json ) > self::MAX_RESULT_BYTES ) {
			$json = self::encode( array( 'error' => 'The result is too long to be sent. Ask for a narrower part of the data.' ) );
		}
		return array( 'json' => $json, 'source' => $source );
	}

	/**
	 * Rules of the site for the model, one line each (the add-on says WHEN to use its tool).
	 *
	 * @return string The block to append to the system prompt, or ''.
	 */
	public static function rules(): string {
		if ( empty( self::tools() ) ) {
			return '';
		}
		$rules = apply_filters( 'uxstudio_ai_assistant_addon_rules', array() );
		$rules = is_array( $rules ) ? $rules : array( (string) $rules );
		$lines = array();
		foreach ( $rules as $rule ) {
			$rule = trim( (string) $rule );
			if ( '' !== $rule ) {
				$lines[] = '- ' . $rule;
			}
		}
		return empty( $lines ) ? '' : implode( "\n", $lines ) . "\n";
	}

	/** @param mixed $data */
	private static function encode( $data ): string {
		$flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
		$json  = function_exists( 'wp_json_encode' ) ? wp_json_encode( $data, $flags ) : json_encode( $data, $flags );
		return is_string( $json ) ? $json : '{}';
	}
}
