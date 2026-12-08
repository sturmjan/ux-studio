<?php
/**
 * Current Claude models, kept up to date without a plugin release.
 *
 * The shared AI core ships a fixed model list; model ids move on every few months. This catalog asks Anthropic's
 * `GET /v1/models` (with the site's own key) once a day, keeps the newest model of each family (Opus, Sonnet, Haiku)
 * and serves it to the settings screen and the generators. Without a key, offline or on any error the built-in list
 * below is used, so the dropdown is never empty.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

use Ux1\AiCore\Http\HttpException;
use Ux1\AiCore\Provider\ClaudeProvider;
use UxStudio\Core\Security;

defined( 'ABSPATH' ) || exit;

final class ModelCatalog {

	public const CRON_HOOK = 'uxstudio_ai_refresh_models';
	/** One-off refresh queued by an admin page load when the list is stale. */
	private const NOW_HOOK = 'uxstudio_ai_refresh_models_now';

	private const OPTION          = 'uxstudio_ai_claude_models';
	private const MIGRATED_OPTION = 'uxstudio_ai_models_migrated';
	private const MIGRATED_TO     = '5.5';
	private const MAX_AGE         = DAY_IN_SECONDS;
	private const MODELS_URL      = 'https://api.anthropic.com/v1/models?limit=1000';

	/** Family => label suffix, in display order (best first). */
	private const FAMILIES = array(
		'opus'   => 'best',
		'sonnet' => 'balanced',
		'haiku'  => 'fast, cheap',
	);

	/** Built-in list (Claude 5.5), used until the first successful refresh and whenever the API is unreachable. */
	private const BUILT_IN = array(
		'claude-opus-5-5'   => 'Claude Opus 5.5 (best)',
		'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (balanced)',
		'claude-haiku-5-5'  => 'Claude Haiku 5.5 (fast, cheap)',
	);

	/** Ids that earlier versions offered, mapped to their family so a stored choice moves to the current model. */
	private const LEGACY = array(
		'claude-opus-4-8'           => 'opus',
		'claude-sonnet-5'           => 'sonnet',
		'claude-haiku-4-5-20251001' => 'haiku',
	);

	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'refresh' ) );
		add_action( self::NOW_HOOK, array( self::class, 'refresh' ) );
		add_action( 'admin_init', array( self::class, 'maybe_schedule' ) );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::NOW_HOOK );
	}

	/**
	 * @return array<string, string> Model id => label.
	 */
	public static function claude_models(): array {
		$stored = get_option( self::OPTION, array() );
		$models = is_array( $stored ) && ! empty( $stored['models'] ) && is_array( $stored['models'] ) ? $stored['models'] : array();
		return $models ? $models : self::BUILT_IN;
	}

	/** Unix time of the last successful refresh, 0 when the built-in list is in use. */
	public static function refreshed_at(): int {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) ? (int) ( $stored['fetched_at'] ?? 0 ) : 0;
	}

	/** Admin page load: queue a refresh in the background when the list is older than a day, and move stored choices once. */
	public static function maybe_schedule(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( time() - self::refreshed_at() > self::MAX_AGE && ProviderFactory::has_api_key( 'claude' ) && ! wp_next_scheduled( self::NOW_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::NOW_HOOK );
		}
		self::migrate_stored_choice();
	}

	/**
	 * Fetches the model list. Returns false (and keeps the previous list) without a key or on any error.
	 */
	public static function refresh(): bool {
		$key = Security::get_secret( ProviderFactory::secret_option( 'claude' ) );
		if ( '' === $key ) {
			return false;
		}

		try {
			$response = ( new WpHttpClient() )->request(
				'GET',
				self::MODELS_URL,
				array(
					'x-api-key'         => $key,
					'anthropic-version' => ClaudeProvider::API_VERSION,
				),
				null,
				15
			);
		} catch ( HttpException $e ) {
			return false;
		}
		if ( 200 !== $response->status ) {
			return false;
		}

		$models = self::newest_per_family( (array) ( $response->json()['data'] ?? array() ) );
		if ( ! $models ) {
			return false;
		}

		update_option(
			self::OPTION,
			array(
				'models'     => $models,
				'fetched_at' => time(),
			),
			false
		);
		self::migrate_stored_choice();
		return true;
	}

	/**
	 * @param array<int, mixed> $data Items of the API response ("id", "display_name", "created_at").
	 * @return array<string, string>
	 */
	public static function newest_per_family( array $data ): array {
		$best = array();
		foreach ( $data as $item ) {
			$id = is_array( $item ) ? (string) ( $item['id'] ?? '' ) : '';
			if ( ! preg_match( '/^claude-(opus|sonnet|haiku)-[a-z0-9.-]+$/i', $id, $m ) ) {
				continue;
			}
			$family  = strtolower( $m[1] );
			$created = (string) ( $item['created_at'] ?? '' );
			// Same creation date: prefer the alias without a date suffix, then the higher id.
			if ( ! isset( $best[ $family ] ) || strcmp( $created . '|' . $id, $best[ $family ]['sort'] ) > 0 ) {
				$name            = trim( (string) ( $item['display_name'] ?? '' ) );
				$best[ $family ] = array(
					'id'    => $id,
					'label' => '' !== $name ? $name : $id,
					'sort'  => $created . '|' . $id,
				);
			}
		}

		$out = array();
		foreach ( self::FAMILIES as $family => $suffix ) {
			if ( isset( $best[ $family ] ) ) {
				$out[ $best[ $family ]['id'] ] = $best[ $family ]['label'] . ' (' . $suffix . ')';
			}
		}
		return $out;
	}

	/**
	 * A stored model id that an older version offered moves to the current model of the same family (once per
	 * catalog generation). A model the user picked on purpose and that is still valid is never touched.
	 */
	private static function migrate_stored_choice(): void {
		$settings = get_option( 'uxstudio_ai_assistant', array() );
		if ( ! is_array( $settings ) ) {
			return;
		}
		$current = (string) ( $settings['claude_model'] ?? '' );
		$models  = self::claude_models();
		if ( get_option( self::MIGRATED_OPTION ) === self::MIGRATED_TO . ':' . array_key_first( $models ) ) {
			return;
		}
		if ( isset( self::LEGACY[ $current ] ) && ! isset( $models[ $current ] ) ) {
			foreach ( array_keys( $models ) as $id ) {
				if ( str_contains( $id, self::LEGACY[ $current ] ) ) {
					$settings['claude_model'] = $id;
					update_option( 'uxstudio_ai_assistant', $settings );
					break;
				}
			}
		}
		update_option( self::MIGRATED_OPTION, self::MIGRATED_TO . ':' . array_key_first( $models ), false );
	}
}
