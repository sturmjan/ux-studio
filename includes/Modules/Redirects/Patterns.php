<?php
/**
 * Non-exact match types (contains, starts, ends, regex): normalisation of the source and matching.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

use UxStudio\Core\SafeRegex;

defined( 'ABSPATH' ) || exit;

/**
 * These rules live in the compiled engine state, never in a query per request.
 *
 * A pattern is compared with the path only, unless it names a query itself (contains "?", "=" or "&"),
 * so campaign tags (utm_*) never break a match. Regular expressions keep their older behaviour: they see
 * path and query as one text.
 */
final class Patterns {

	/** Text match types (besides "exact" and "regex"). */
	public const TEXT_TYPES = array( 'contains', 'starts', 'ends' );

	/** Whether a match type compares a piece of text. */
	public static function is_text( string $type ): bool {
		return in_array( $type, self::TEXT_TYPES, true );
	}

	/**
	 * Stored form of a text pattern: decoded, a full URL reduced to its path, lower case unless the rule is case
	 * sensitive, "starts" with a leading slash, "ends" without a trailing slash.
	 *
	 * @param string $raw            Source as typed.
	 * @param string $type           contains|starts|ends.
	 * @param bool   $case_sensitive Keep the letter case.
	 */
	public static function normalize( string $raw, string $type, bool $case_sensitive = false ): string {
		$value = trim( $raw );
		if ( 1 === preg_match( '~^https?://~i', $value ) ) {
			$parts = wp_parse_url( $value );
			if ( ! is_array( $parts ) ) {
				return '';
			}
			$path = (string) ( $parts['path'] ?? '/' );
			if ( strtolower( (string) ( $parts['host'] ?? '' ) ) === Url::home_host() ) {
				$path = Url::strip_home_path( $path );
			}
			$value = $path . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		}
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', rawurldecode( $value ) );
		if ( 'starts' === $type && '' !== $value && '/' !== $value[0] ) {
			$value = '/' . $value;
		}
		if ( 'ends' === $type && '/' !== $value ) {
			$value = rtrim( $value, '/' );
		}
		return $case_sensitive ? $value : mb_strtolower( $value, 'UTF-8' );
	}

	/**
	 * A pattern that would take over (nearly) the whole site.
	 *
	 * @param string $pattern Normalised pattern.
	 */
	public static function too_broad( string $pattern ): bool {
		return mb_strlen( $pattern, 'UTF-8' ) < 2 || '' === trim( $pattern, '/?=&.' );
	}

	/**
	 * Whether a non-exact rule matches a request.
	 *
	 * @param array<string, mixed> $rule    Rule (match_type, source_key, case_sensitive).
	 * @param string               $path    Normalised path.
	 * @param string               $query   Normalised query.
	 * @param string|null          $path_cs Path with its letter case kept.
	 * @param array<int, string>   $matches Regex captures (out).
	 */
	public static function matches( array $rule, string $path, string $query, ?string $path_cs = null, ?array &$matches = null ): bool {
		$matches   = array();
		$type      = (string) $rule['match_type'];
		$pattern   = (string) $rule['source_key'];
		$sensitive = ! empty( $rule['case_sensitive'] );
		$path      = $sensitive ? ( $path_cs ?? $path ) : $path;

		if ( 'regex' === $type ) {
			return SafeRegex::match( Repository::delimit( $pattern, $sensitive ), Url::key( $path, $query ), $matches );
		}
		if ( '' === $pattern || Url::is_reserved( mb_strtolower( $path, 'UTF-8' ) ) ) {
			return false;
		}
		$subject = false !== strpbrk( $pattern, '?=&' ) ? Url::key( $path, $query ) : $path;
		if ( ! $sensitive ) {
			$subject = mb_strtolower( $subject, 'UTF-8' );
		}
		switch ( $type ) {
			case 'contains':
				return str_contains( $subject, $pattern );
			case 'starts':
				return str_starts_with( $subject, $pattern );
			case 'ends':
				return str_ends_with( $subject, $pattern );
		}
		return false;
	}
}
