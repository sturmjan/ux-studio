<?php
/**
 * A small, lossless HTML scanner: everything the links and images features do is one pass over the string.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

defined( 'ABSPATH' ) || exit;

/**
 * Own scanner instead of WP_HTML_Tag_Processor: anchor texts and unlinking need to work with whole elements, and
 * untouched bytes must stay exactly as they were (block validity). Comments (block delimiters) and the content of
 * raw elements are never split into tags. Broken markup stays text.
 */
final class Html {

	private const ATTRS = '(?:[^\'">]++|"[^"]*+"|\'[^\']*+\')*+';

	private const VOID = array( 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' );

	private static function pattern(): string {
		return '~<!--(?>[^-]++|-(?!->))*+(?:-->|$)'
			. '|<(script|style|textarea|title|noscript|template)\b' . self::ATTRS . '>(?>[^<]++|<(?!/\1\b))*+(?:</\1\s*+>|$)'
			. '|</?[a-zA-Z][^\s/>]*+' . self::ATTRS . '>'
			. '|<![^>]*+>~i';
	}

	/**
	 * The whole string cut into tokens; joining their `raw` gives the input back.
	 *
	 * @param string $html Markup.
	 * @return array<int, array{type:string,raw:string,name:string,close:bool}> type: text|tag|comment|raw.
	 *         Null is never returned: a scanner failure gives one text token.
	 */
	public static function tokens( string $html ): array {
		if ( false === preg_match_all( self::pattern(), $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return array( self::token( 'raw', $html ) );
		}
		$out = array();
		$at  = 0;
		foreach ( $matches as $match ) {
			list( $raw, $offset ) = $match[0];
			if ( $offset > $at ) {
				$out[] = self::token( 'text', substr( $html, $at, $offset - $at ) );
			}
			if ( str_starts_with( $raw, '<!--' ) ) {
				$out[] = self::token( 'comment', $raw );
			} elseif ( isset( $match[1] ) && '' !== $match[1][0] ) {
				$out[] = self::token( 'raw', $raw, strtolower( $match[1][0] ) );
			} elseif ( preg_match( '~^<(/?)([a-zA-Z][^\s/>]*+)~', $raw, $m ) ) {
				$out[] = self::token( 'tag', $raw, strtolower( $m[2] ), '/' === $m[1] );
			} else {
				$out[] = self::token( 'raw', $raw );
			}
			$at = $offset + strlen( $raw );
		}
		if ( $at < strlen( $html ) ) {
			$out[] = self::token( 'text', substr( $html, $at ) );
		}
		return $out;
	}

	private static function token( string $type, string $raw, string $name = '', bool $close = false ): array {
		return array( 'type' => $type, 'raw' => $raw, 'name' => $name, 'close' => $close );
	}

	public static function join( array $tokens ): string {
		return implode( '', array_column( $tokens, 'raw' ) );
	}

	public static function is_void( string $name ): bool {
		return in_array( $name, self::VOID, true );
	}

	/**
	 * Attributes of one opening tag.
	 *
	 * @param string $tag Raw tag.
	 * @return array<string, array{value:string,start:int,length:int}> Decoded values and the span of the attribute.
	 */
	public static function attributes( string $tag ): array {
		$out = array();
		if ( ! preg_match( '~^<[a-zA-Z][^\s/>]*+~', $tag, $name ) ) {
			return $out;
		}
		preg_match_all( '~([^\s"\'<>/=]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s"\'=<>`]++)))?~', $tag, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, strlen( $name[0] ) );
		foreach ( $matches as $m ) {
			$key = strtolower( $m[1][0] );
			if ( isset( $out[ $key ] ) ) {
				continue;
			}
			$value = '';
			foreach ( array( 2, 3, 4 ) as $group ) {
				if ( isset( $m[ $group ] ) && -1 !== $m[ $group ][1] ) {
					$value = $m[ $group ][0];
				}
			}
			$out[ $key ] = array(
				'value'  => html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'start'  => (int) $m[0][1],
				'length' => strlen( $m[0][0] ),
			);
		}
		return $out;
	}

	public static function attribute( string $tag, string $name ): ?string {
		return self::attributes( $tag )[ $name ]['value'] ?? null;
	}

	/** Set or add one attribute; the rest of the tag is left untouched. */
	public static function set_attribute( string $tag, string $name, string $value ): string {
		$new   = $name . '="' . htmlspecialchars( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '"';
		$attrs = self::attributes( $tag );
		if ( isset( $attrs[ $name ] ) ) {
			return substr_replace( $tag, $new, $attrs[ $name ]['start'], $attrs[ $name ]['length'] );
		}
		$end  = str_ends_with( $tag, '/>' ) ? 2 : 1;
		$head = substr( $tag, 0, -$end );
		return rtrim( $head ) . ' ' . $new . ( 2 === $end ? ' />' : '>' );
	}

	public static function remove_attribute( string $tag, string $name ): string {
		$attrs = self::attributes( $tag );
		if ( ! isset( $attrs[ $name ] ) ) {
			return $tag;
		}
		$start = $attrs[ $name ]['start'];
		$head  = rtrim( substr( $tag, 0, $start ) );
		$tail  = substr( $tag, $start + $attrs[ $name ]['length'] );
		return $head . ( preg_match( '~^[^\s/>]~', $tail ) ? ' ' : '' ) . $tail;
	}
}
