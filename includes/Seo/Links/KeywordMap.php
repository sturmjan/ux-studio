<?php
/**
 * Stored keyword map and its compiled cache.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

use UxStudio\Seo\Clean;
use UxStudio\Seo\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Rows live in `uxstudio_seo_keywords` (not autoloaded). The compiled regex lives in its own option, autoloaded only
 * while it is small, so that the autoload budget of the module holds.
 */
final class KeywordMap {

	public const OPTION   = 'uxstudio_seo_keywords';
	public const COMPILED = 'uxstudio_seo_keywords_compiled';

	private const AUTOLOAD_LIMIT = 1536;

	public static function rows(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/** Validate, save, recompile. */
	public static function save( array $rows ): array {
		$clean = array();
		$seen  = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$phrase = Clean::template( $row['phrase'] ?? '', 100 );
			$url    = trim( (string) ( $row['url'] ?? '' ) );
			$url    = str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ? (string) preg_replace( '/[\s<>"]/', '', $url ) : Clean::url( $url );
			$key    = mb_strtolower( $phrase );
			if ( mb_strlen( $phrase ) < 2 || '' === $url || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$forms        = is_string( $row['forms'] ?? null ) ? explode( ',', $row['forms'] ) : (array) ( $row['forms'] ?? array() );
			$clean[]      = array(
				'phrase' => $phrase,
				'url'    => $url,
				'forms'  => array_slice( array_values( array_filter( array_map( static fn ( $f ): string => Clean::template( $f, 100 ), $forms ), 'strlen' ) ), 0, 20 ),
			);
			if ( count( $clean ) >= Keywords::MAX_ROWS ) {
				break;
			}
		}
		update_option( self::OPTION, $clean, false );
		self::compile();
		return $clean;
	}

	public static function compile(): void {
		$compiled = Keywords::compile( self::rows(), (bool) Config::get( 'links.keywords_inflect', false ) );
		delete_option( self::COMPILED );
		add_option( self::COMPILED, $compiled, '', strlen( (string) maybe_serialize( $compiled ) ) <= self::AUTOLOAD_LIMIT );
	}

	public static function compiled(): array {
		return (array) get_option( self::COMPILED, array() );
	}

	/** @return array{max_total:int,max_per_url:int} */
	public static function limits(): array {
		return array(
			'max_total'   => max( 1, (int) Config::runtime( 'links.kw_max', 3 ) ),
			'max_per_url' => max( 1, (int) Config::runtime( 'links.kw_per_url', 1 ) ),
		);
	}
}
