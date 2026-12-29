<?php
/**
 * The connected sources other than Instagram (which keeps its own, older storage).
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\InstagramFeed;

use UxStudio\Core\Security;

defined( 'ABSPATH' ) || exit;

/**
 * One option holds the sources keyed by source key; tokens are stored encrypted, one option per source.
 */
final class SourceStore {

	private const OPTION = 'uxstudio_social_sources';
	private const SECRET = 'uxstudio_secret_social_';

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		$raw = get_option( self::OPTION, array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * @param string $key Source key.
	 */
	public static function get( string $key ): ?array {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Key of a source: the network and a short hash of the address or account id.
	 *
	 * @param string $network Network.
	 * @param string $ref     Handle, id or path.
	 */
	public static function key( string $network, string $ref ): string {
		return $network . '-' . substr( md5( strtolower( $ref ) ), 0, 10 );
	}

	/**
	 * @param string $key    Source key.
	 * @param array  $source Fields to store.
	 */
	public static function save( string $key, array $source ): void {
		$all         = self::fresh();
		$all[ $key ] = $source;
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Store a source only if it is still there; a long synchronisation must not bring back a removed one.
	 *
	 * @param string $key    Source key.
	 * @param array  $source Fields to store.
	 */
	public static function update( string $key, array $source ): bool {
		if ( ! isset( self::fresh()[ $key ] ) ) {
			return false;
		}
		self::save( $key, $source );
		return true;
	}

	/**
	 * The stored sources, past this request's cache: another request may have changed them meanwhile.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function fresh(): array {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return self::all();
	}

	/**
	 * @param string $key Source key.
	 */
	public static function delete( string $key ): void {
		$all = self::fresh();
		unset( $all[ $key ] );
		update_option( self::OPTION, $all, false );
		delete_option( self::SECRET . $key );
		delete_option( self::SECRET . $key . '_refresh' );
	}

	/**
	 * @param string $key     Source key.
	 * @param string $access  Access token.
	 * @param string $refresh Refresh token, '' when the network gives none.
	 */
	public static function store_tokens( string $key, string $access, string $refresh = '' ): void {
		Security::store_secret( self::SECRET . $key, $access );
		if ( '' !== $refresh ) {
			Security::store_secret( self::SECRET . $key . '_refresh', $refresh );
		}
	}

	/**
	 * @param string $key Source key.
	 */
	public static function access_token( string $key ): string {
		return Security::get_secret( self::SECRET . $key );
	}

	/**
	 * @param string $key Source key.
	 */
	public static function refresh_token( string $key ): string {
		return Security::get_secret( self::SECRET . $key . '_refresh' );
	}
}
