<?php
/**
 * Export of the rules as web server configuration. The text is only handed to the user to copy or download;
 * the module never writes it to the server.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Only active, currently live rules without conditions are exported. Anything that cannot be expressed safely
 * (conditions, control characters, a regex that looks at the query) is listed as a comment instead.
 */
final class Exporter {

	/** Max rules in one export. */
	private const LIMIT = 5000;

	/**
	 * Apache mod_rewrite block for the .htaccess of the WordPress directory.
	 *
	 * @param array<int, array<string, mixed>>|null $rows Rule rows (null = read them).
	 */
	public static function htaccess( ?array $rows = null ): string {
		$out     = array( '# Redirects exported from UX1 Studio. Put this ABOVE the WordPress block.', '<IfModule mod_rewrite.c>', 'RewriteEngine On' );
		$skipped = array();
		foreach ( self::ordered( $rows ?? self::rows() ) as $row ) {
			$item = self::prepare( $row );
			if ( is_string( $item ) ) {
				$skipped[] = '# skipped rule #' . (int) $row['id'] . ': ' . $item;
				continue;
			}
			$code    = $item['code'];
			$pattern = self::apache_arg( $item['pattern'] );
			$flags   = array();
			if ( in_array( $code, Repository::NO_TARGET, true ) ) {
				$target  = '-';
				$flags[] = 410 === $code ? 'G' : 'R=' . $code;
			} else {
				$target  = self::apache_target( $item['target'], $item['regex'] );
				$flags[] = 'R=' . $code;
				$flags[] = 'NE';
				if ( 'ignore' === $item['query_mode'] ) {
					$flags[] = 'QSD';
				}
			}
			$flags[] = 'L';
			if ( ! $item['case_sensitive'] ) {
				$flags[] = 'NC';
			}
			if ( '' !== $item['query'] || $item['bare'] ) {
				$out[] = 'RewriteCond %{QUERY_STRING} ^' . self::apache_arg( preg_quote( $item['query'], '~' ) ) . '$';
			}
			$out[] = 'RewriteRule ' . $pattern . ' ' . $target . ' [' . implode( ',', $flags ) . ']';
		}
		$out[] = '</IfModule>';
		return implode( "\n", array_merge( $out, $skipped ) ) . "\n";
	}

	/**
	 * nginx snippet for the `server` block.
	 *
	 * @param array<int, array<string, mixed>>|null $rows Rule rows (null = read them).
	 */
	public static function nginx( ?array $rows = null ): string {
		$home    = Url::home_path();
		$out     = array( '# Redirects exported from UX1 Studio. Include inside the server block.' );
		$skipped = array();
		foreach ( self::ordered( $rows ?? self::rows() ) as $row ) {
			$item = self::prepare( $row );
			if ( is_string( $item ) ) {
				$skipped[] = '# skipped rule #' . (int) $row['id'] . ': ' . $item;
				continue;
			}
			// nginx sees the whole path, so the WordPress directory goes back in front.
			$pattern = $item['pattern'];
			$prefix  = preg_quote( $home . '/', '~' );
			$pattern = str_starts_with( $pattern, '^' ) ? '^' . $prefix . substr( $pattern, 1 ) : $pattern;
			$test    = '$uri ' . ( $item['case_sensitive'] ? '~' : '~*' ) . ' ' . self::nginx_quote( $pattern );
			if ( in_array( $item['code'], Repository::NO_TARGET, true ) ) {
				$action = 'return ' . $item['code'] . ';';
			} else {
				$target = $item['target'];
				if ( ! $item['regex'] ) {
					$target = str_replace( '$', '%24', $target );
				}
				if ( 'pass' === $item['query_mode'] && ! str_contains( $target, '?' ) ) {
					$target .= '$is_args$args';
				}
				$action = 'return ' . $item['code'] . ' ' . self::nginx_quote( str_replace( ' ', '%20', $target ) ) . ';';
			}
			if ( '' !== $item['query'] || $item['bare'] ) {
				$out[] = 'set $uxs_match "";';
				$out[] = 'if (' . $test . ') { set $uxs_match "p"; }';
				$out[] = 'if ($args = ' . self::nginx_quote( $item['query'] ) . ') { set $uxs_match "${uxs_match}q"; }';
				$out[] = 'if ($uxs_match = "pq") { ' . $action . ' }';
				continue;
			}
			$out[] = 'if (' . $test . ') { ' . $action . ' }';
		}
		return implode( "\n", array_merge( $out, $skipped ) ) . "\n";
	}

	/**
	 * Active, live rules.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows(): array {
		global $wpdb;
		$table = Repository::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE enabled = 1 AND live = 1 ORDER BY position ASC, id ASC LIMIT %d", self::LIMIT ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Exact rules first (query-specific before bare), then patterns in their own order, as the engine does.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function ordered( array $rows ): array {
		$rank = static fn( array $r ): array => array(
			'exact' === $r['match_type'] ? 0 : 1,
			'exact' === $r['match_type'] && str_contains( (string) $r['source_key'], '?' ) ? 0 : 1,
			(int) ( $r['position'] ?? 0 ),
			(int) $r['id'],
		);
		usort( $rows, static fn( array $a, array $b ): int => $rank( $a ) <=> $rank( $b ) );
		return $rows;
	}

	/**
	 * One rule as server-neutral parts, or the reason it cannot be exported. The pattern is relative to the
	 * WordPress directory (no leading slash after "^").
	 *
	 * @param array<string, mixed> $row Rule row.
	 * @return array{pattern:string, query:string, target:string, code:int, case_sensitive:bool, query_mode:string, bare:bool, regex:bool}|string
	 */
	private static function prepare( array $row ) {
		if ( '' !== (string) ( $row['conditions'] ?? '' ) ) {
			return 'it has conditions';
		}
		$type      = (string) $row['match_type'];
		$key       = (string) $row['source_key'];
		$sensitive = ! empty( $row['case_sensitive'] );
		$code      = (int) $row['code'];
		$target    = in_array( $code, Repository::NO_TARGET, true ) ? '' : ( 'regex' === $type ? Url::absolute( (string) $row['target'] ) : Repository::resolve_target( $row ) );
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $key . $target ) ) {
			return 'it contains control characters';
		}
		if ( ! in_array( $code, Repository::NO_TARGET, true ) && '' === $target ) {
			return 'it has no target';
		}
		$query = '';
		if ( 'regex' === $type ) {
			if ( str_contains( $key, '\?' ) ) {
				return 'the regular expression looks at the query string';
			}
			// The module matches "/path"; the server matches without the leading slash.
			if ( str_starts_with( $key, '^/' ) ) {
				$pattern = '^' . substr( $key, 2 );
			} elseif ( str_starts_with( $key, '/' ) ) {
				$pattern = '(?:^|/)' . substr( $key, 1 );
			} else {
				$pattern = $key;
			}
		} else {
			$parts = explode( '?', $sensitive && '' !== (string) ( $row['source_cs'] ?? '' ) ? (string) $row['source_cs'] : $key, 2 );
			$path  = $parts[0];
			$query = $parts[1] ?? '';
			if ( 'exact' !== $type && '' !== $query ) {
				return 'the text looks at the query string';
			}
			switch ( $type ) {
				case 'exact':
					$rest    = ltrim( $path, '/' );
					$pattern = '' === $rest ? '^$' : '^' . preg_quote( $rest, '~' ) . '/?$';
					break;
				case 'starts':
					$pattern = '^' . preg_quote( ltrim( $path, '/' ), '~' );
					break;
				case 'ends':
					$pattern = preg_quote( $path, '~' ) . '/?$';
					break;
				default:
					$pattern = preg_quote( $path, '~' );
			}
		}
		// The same answer as the engine gives to "is the visitor's query carried over?".
		$settings = (array) get_option( 'uxstudio_redirects', array() );
		$mode     = (string) ( $row['query_mode'] ?? '' );
		$pass     = 'regex' !== $type && '' === $query && Engine::passes_query( $mode, (bool) ( $settings['pass_query'] ?? true ) );

		return array(
			'pattern'        => $pattern,
			'query'          => $query,
			'target'         => $target,
			'code'           => $code,
			'case_sensitive' => $sensitive,
			'query_mode'     => $pass ? 'pass' : 'ignore',
			// "Exact" without parameters in the source: only a request without any query.
			'bare'           => 'exact' === $mode && '' === $query,
			'regex'          => 'regex' === $type,
		);
	}

	/** An Apache directive argument: spaces and quotes escaped so it stays one argument. */
	private static function apache_arg( string $value ): string {
		return str_replace( array( ' ', '"' ), array( '\ ', '\"' ), $value );
	}

	/**
	 * Substitution of a RewriteRule: no accidental server variables or back-references.
	 *
	 * @param string $target Absolute target.
	 * @param bool   $regex  Whether $1..$9 are captures.
	 */
	private static function apache_target( string $target, bool $regex ): string {
		$target = str_replace( array( ' ', '"', '%' ), array( '%20', '%22', '\%' ), $target );
		return (string) preg_replace( $regex ? '/\$(?!\d)/' : '/\$/', '\\\\$', $target );
	}

	/** A quoted nginx string. */
	private static function nginx_quote( string $value ): string {
		return '"' . str_replace( '"', '\"', $value ) . '"';
	}
}
