<?php
/**
 * robots.txt: parsing, validation and the question "may this bot fetch this address" (RFC 9309).
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions on the text of a robots.txt. Patterns are matched without regular expressions, so a pattern
 * written by a user cannot make the matching slow.
 */
final class RobotsRules {

	private const KNOWN = array( 'user-agent', 'allow', 'disallow', 'sitemap', 'crawl-delay', 'host', 'clean-param', 'noindex' );

	/**
	 * Groups of rules.
	 *
	 * @return array<int, array{agents:string[],rules:array<int, array{type:string,path:string,line:int}>}>
	 */
	public static function parse( string $text ): array {
		$groups = array();
		$open   = false; // Are we still collecting the user agents of the current group?
		foreach ( self::lines( $text ) as $number => $line ) {
			list( $key, $value ) = $line;
			if ( 'user-agent' === $key ) {
				if ( ! $open ) {
					$groups[] = array( 'agents' => array(), 'rules' => array() );
					$open     = true;
				}
				$groups[ count( $groups ) - 1 ]['agents'][] = strtolower( $value );
			} elseif ( ( 'allow' === $key || 'disallow' === $key ) && $groups ) {
				$open = false;
				if ( '' !== $value ) {
					$groups[ count( $groups ) - 1 ]['rules'][] = array( 'type' => $key, 'path' => $value, 'line' => $number );
				}
			}
		}
		return $groups;
	}

	/** @return array<int, array{0:string,1:string}> line number => [ lower case key, value ] */
	private static function lines( string $text ): array {
		$out = array();
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $i => $line ) {
			$line = trim( (string) preg_replace( '/#.*$/', '', (string) $line ) );
			if ( '' === $line ) {
				continue;
			}
			$colon         = strpos( $line, ':' );
			$out[ $i + 1 ] = false === $colon ? array( '', $line ) : array( strtolower( trim( substr( $line, 0, $colon ) ) ), trim( substr( $line, $colon + 1 ) ) );
		}
		return $out;
	}

	/**
	 * Problems of the text.
	 *
	 * @return array<int, array{line:int,level:string,message:string}> level: error|warning
	 */
	public static function validate( string $text ): array {
		$out   = array();
		$add   = static function ( int $line, string $level, string $message ) use ( &$out ): void {
			$out[] = compact( 'line', 'level', 'message' );
		};
		$agent = false;
		$star  = false;
		foreach ( self::lines( $text ) as $number => $line ) {
			list( $key, $value ) = $line;
			if ( '' === $key ) {
				$add( $number, 'error', __( 'The line has no colon, so it is ignored.', 'ux-studio' ) );
			} elseif ( ! in_array( $key, self::KNOWN, true ) ) {
				$add( $number, 'warning', __( 'Unknown directive, crawlers ignore it.', 'ux-studio' ) );
			} elseif ( 'user-agent' === $key ) {
				$agent = true;
				$star  = '*' === $value;
				if ( '' === $value ) {
					$add( $number, 'error', __( 'User-agent needs a name or an asterisk.', 'ux-studio' ) );
				}
			} elseif ( 'sitemap' === $key ) {
				if ( ! preg_match( '#^https?://#i', $value ) ) {
					$add( $number, 'error', __( 'The sitemap address must be complete, starting with http.', 'ux-studio' ) );
				}
			} elseif ( 'allow' === $key || 'disallow' === $key ) {
				if ( ! $agent ) {
					$add( $number, 'error', __( 'A rule stands before any User-agent line, so it is ignored.', 'ux-studio' ) );
				} elseif ( '' !== $value && '/' !== $value[0] && '*' !== $value[0] ) {
					$add( $number, 'error', __( 'A path must start with a slash or an asterisk.', 'ux-studio' ) );
				} elseif ( 'disallow' === $key && '/' === $value && $star ) {
					$add( $number, 'warning', __( 'This blocks the whole site for all crawlers, search engines included.', 'ux-studio' ) );
				}
			} elseif ( 'noindex' === $key ) {
				$add( $number, 'warning', __( 'Search engines do not support noindex in robots.txt.', 'ux-studio' ) );
			}
		}
		if ( strlen( $text ) > 500 * 1024 ) {
			$add( 0, 'error', __( 'The file is longer than 500 KB, the rest is ignored.', 'ux-studio' ) );
		}
		return $out;
	}

	/**
	 * May the bot fetch the address? The most specific group of the bot wins over "*", within it the longest
	 * matching pattern; on a tie Allow wins.
	 *
	 * @param string $text robots.txt.
	 * @param string $bot  Product token or whole user agent.
	 * @param string $url  Full address or path.
	 * @return array{allowed:bool,agent:string,rule:?array{type:string,path:string,line:int}}
	 */
	public static function test( string $text, string $bot, string $url ): array {
		$path  = preg_replace( '#^[a-z]+://[^/?]*#i', '', trim( $url ) );
		$path  = (string) preg_replace( '/#.*$/', '', (string) $path );
		$path  = '/' . ltrim( $path, '/' );
		$bot   = strtolower( trim( $bot ) );
		$best  = '';
		$rules = array();
		$star  = array();
		foreach ( self::parse( $text ) as $group ) {
			foreach ( $group['agents'] as $agent ) {
				if ( '*' === $agent ) {
					$star = array_merge( $star, $group['rules'] );
					continue;
				}
				if ( '' === $agent || ! str_contains( $bot, $agent ) || strlen( $agent ) < strlen( $best ) ) {
					continue;
				}
				if ( strlen( $agent ) > strlen( $best ) ) {
					$best  = $agent;
					$rules = array();
				}
				if ( $agent === $best ) {
					$rules = array_merge( $rules, $group['rules'] );
				}
			}
		}
		if ( '' === $best ) {
			$rules = $star;
		}
		$found = null;
		foreach ( $rules as $rule ) {
			if ( ! self::matches( $rule['path'], $path ) ) {
				continue;
			}
			$longer = null === $found || strlen( $rule['path'] ) > strlen( $found['path'] );
			if ( $longer || ( strlen( $rule['path'] ) === strlen( $found['path'] ) && 'allow' === $rule['type'] ) ) {
				$found = $rule;
			}
		}
		return array(
			'allowed' => '/robots.txt' === $path || null === $found || 'allow' === $found['type'],
			'agent'   => '' !== $best ? $best : ( $star ? '*' : '' ),
			'rule'    => $found,
		);
	}

	/** "*" stands for any text, "$" at the end anchors the end; otherwise a prefix. */
	public static function matches( string $pattern, string $path ): bool {
		$anchored = str_ends_with( $pattern, '$' );
		$parts    = explode( '*', $anchored ? substr( $pattern, 0, -1 ) : $pattern );
		$first    = array_shift( $parts );
		if ( '' !== $first && ! str_starts_with( $path, $first ) ) {
			return false;
		}
		$position = strlen( $first );
		if ( ! $parts ) {
			return ! $anchored || strlen( $path ) === $position;
		}
		$last = $anchored ? array_pop( $parts ) : null;
		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}
			$found = strpos( $path, $part, $position );
			if ( false === $found ) {
				return false;
			}
			$position = $found + strlen( $part );
		}
		if ( null !== $last && '' !== $last ) {
			return strlen( $path ) - strlen( $last ) >= $position && str_ends_with( $path, $last );
		}
		return true;
	}
}
