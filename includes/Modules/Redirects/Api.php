<?php
/**
 * Public PHP API of the module, used outside it (post editor panel, other modules, themes).
 * Callers are responsible for capability checks; the REST routes and admin actions do their own.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

defined( 'ABSPATH' ) || exit;

final class Api {

	/**
	 * Whether the current user may manage redirects from outside the module.
	 */
	public static function can_manage(): bool {
		return current_user_can( (string) apply_filters( 'uxstudio_redirects_capability', 'manage_options' ) );
	}

	/**
	 * Site-relative path of a post's address ('' when it has none or it is the homepage).
	 *
	 * @param int $post_id Post id.
	 */
	public static function post_path( int $post_id ): string {
		$permalink = (string) get_permalink( $post_id );
		if ( '' === $permalink ) {
			return '';
		}
		$path = Url::target_key( $permalink );
		return '/' === $path ? '' : $path;
	}

	/**
	 * Rules around a post: `from` = redirects of the post's own address, `to` = redirects that lead to it.
	 *
	 * @param int $post_id Post id.
	 * @return array{post_id:int, path:string, from:array<int, array<string, mixed>>, to:array<int, array<string, mixed>>}
	 */
	public static function rules_for_post( int $post_id ): array {
		global $wpdb;
		$path = self::post_path( $post_id );
		$from = array();
		$to   = array();
		if ( '' !== $path ) {
			$parts = explode( '?', $path, 2 );
			foreach ( Repository::find_exact_rules( $parts[0], $parts[1] ?? '', false ) as $rule ) {
				$from[] = Repository::format( $rule );
			}
		}
		$table = Repository::table();
		$hash  = '' !== $path ? Url::hash( 'target', $path ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE target_post_id = %d OR (%s <> '' AND target_hash = %s) ORDER BY id DESC LIMIT 100", $post_id, $hash, $hash ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $rule ) {
			$to[] = Repository::format( $rule );
		}
		return array(
			'post_id' => $post_id,
			'path'    => $path,
			'from'    => $from,
			'to'      => $to,
		);
	}

	/**
	 * Create (or update the same source's) redirect. Accepts everything Repository::save() does, plus
	 * `from_post` (the source is that post's address) and `to_post` (the target is that post).
	 *
	 * @param array<string, mixed> $rule    Rule.
	 * @param string               $conflict update|skip|error.
	 * @return array{status:string, id:int|null, source:string, target_url:string, errors:array<int, array{code:string,message:string}>, warnings:array<int, array{code:string,message:string}>}
	 */
	public static function create( array $rule, string $conflict = 'error' ): array {
		if ( ! empty( $rule['from_post'] ) ) {
			$rule['source']     = self::post_path( (int) $rule['from_post'] );
			$rule['match_type'] = 'exact';
		}
		if ( ! empty( $rule['to_post'] ) ) {
			$rule['target_post_id'] = (int) $rule['to_post'];
		}
		unset( $rule['from_post'], $rule['to_post'], $rule['id'] );
		return Repository::save( $rule, $conflict );
	}

	/**
	 * Delete a rule (to the trash unless permanent).
	 *
	 * @param int  $rule_id   Rule id.
	 * @param bool $permanent Skip the trash.
	 */
	public static function delete( int $rule_id, bool $permanent = false ): bool {
		return ( $permanent ? Repository::delete( array( $rule_id ) ) : Trash::move( array( $rule_id ) ) ) > 0;
	}
}
