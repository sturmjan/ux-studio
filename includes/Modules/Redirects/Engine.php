<?php
/**
 * Front-end redirect engine.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

use UxStudio\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Runs late on `init` (priority 99: after custom post types and taxonomies
 * are registered, so post-bound targets resolve to their pretty permalink,
 * but still before WordPress resolves the request), so a rule wins even
 * when the old URL would now render something. Only plain front-end GET/HEAD
 * requests are touched - never admin, REST, AJAX, cron, login or POSTs (a
 * 301 on a POST would drop the body).
 *
 * SEO behaviour:
 * - 301/308 = permanent (ranking is passed), 302/307 = temporary;
 * - 410 = the content is gone for good (faster de-indexing than 404),
 *   rendered with the theme's 404 template and `noindex`;
 * - the visitor's query string (utm_*, gclid…) is carried over unless the
 *   rule matched on a specific query;
 * - permanent redirects get a bounded browser cache (default 1 h) so a wrong
 *   rule can still be fixed - browsers cache a bare 301 forever.
 */
final class Engine {

	/** Status of a rule without a target (410 or 451). */
	private int $status = 410;

	/** Whether this request was answered by a rule (read by other modules). */
	private static bool $handled = false;

	private Settings $settings;

	/**
	 * @param Settings $settings Module settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Whether a rule handled the current request (redirect, 410 or 451).
	 */
	public static function handled(): bool {
		return self::$handled;
	}

	/**
	 * Mark the request as answered (the 404 fallback), so no other module redirects it again.
	 */
	public static function mark_handled(): void {
		self::$handled = true;
	}

	/**
	 * Hook into the request.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_redirect' ), 99 );
	}

	/**
	 * Match the request and act on it.
	 */
	public function maybe_redirect(): void {
		if ( ! self::is_front_get() ) {
			return;
		}

		$request = Url::request();
		$match   = Repository::match( $request['path'], $request['query'], null, $request['path_cs'] );
		if ( ! $match ) {
			return;
		}

		$rule = $match['rule'];
		$code = (int) $rule['code'];

		if ( (bool) $this->settings->get( 'track_hits', true ) ) {
			// Written at the end of the request (see Repository::queue_hit), never before the redirect is sent.
			Repository::queue_hit( (int) $rule['id'] );
		}

		if ( in_array( $code, Repository::NO_TARGET, true ) ) {
			self::$handled = true;
			$this->status  = $code;
			add_action( 'wp', array( $this, 'send_gone' ), 0 );
			return;
		}

		$target = $match['target'];
		if ( '' === $target ) {
			return;
		}

		// Carry the visitor's query over (campaign tags) unless the rule
		// matched on its own query or the target already defines one.
		$rule_has_query = str_contains( (string) $rule['source_key'], '?' );
		$raw_query      = (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_QUERY ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed through wp_redirect's sanitiser.
		// The rule's own query mode wins over the module setting: "pass" always carries the query, "ignore" and "exact"
		// never do, "default" follows the setting.
		$pass  = self::passes_query( (string) ( $rule['query_mode'] ?? '' ), (bool) $this->settings->get( 'pass_query', true ) );
		$plain = $target;
		if ( '' !== $raw_query && ! $rule_has_query && 'regex' !== $rule['match_type'] && $pass ) {
			$target .= ( str_contains( $target, '?' ) ? '&' : '?' ) . $raw_query;
		}

		// A pattern or regex rule may catch its own target (captures, or the carried query): that would never end.
		if ( 'exact' !== $rule['match_type'] && self::loops_back( $rule, $target ) ) {
			if ( $plain === $target || self::loops_back( $rule, $plain ) ) {
				return;
			}
			$target = $plain;
		}

		// Last-line loop guard: never redirect a URL to itself.
		// (A case sensitive rule may send /Foo to /foo, so it compares the letters as typed.)
		$sensitive  = ! empty( $rule['case_sensitive'] ) && 'exact' === $rule['match_type'];
		$target_key = Url::target_key( $target, $sensitive );
		if ( '' !== $target_key && Url::key( $sensitive ? $request['path_cs'] : $request['path'], $request['query'] ) === $target_key ) {
			return;
		}

		self::$handled = true;

		if ( '' !== (string) ( $rule['cond_key'] ?? '' ) ) {
			// The answer depends on who asks (login, cookie, referrer ...): neither a browser nor a shared cache
			// may serve it to somebody else or keep it after the visitor changes.
			nocache_headers();
		} elseif ( in_array( $code, array( 301, 308 ), true ) ) {
			$ttl = max( 0, (int) $this->settings->get( 'permanent_cache_ttl', HOUR_IN_SECONDS ) );
			header( 'Cache-Control: ' . ( $ttl > 0 ? 'public, max-age=' . $ttl : 'no-cache' ) );
		} else {
			nocache_headers();
		}

		add_filter( 'x_redirect_by', static fn (): string => 'UX1 Studio Redirects' );
		wp_redirect( $target, $code ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- admin-defined targets may be on another domain.
		exit;
	}

	/**
	 * Whether the request for an internal target would be answered by the same rule again.
	 *
	 * @param array<string, mixed> $rule   Matched rule.
	 * @param string               $target Where it sends the visitor.
	 */
	public static function loops_back( array $rule, string $target ): bool {
		if ( ! Url::is_internal( $target ) ) {
			return false;
		}
		$parts    = explode( '?', Url::target_key( $target ), 2 );
		$parts_cs = explode( '?', Url::target_key( $target, true ), 2 );
		$next     = Repository::match( $parts[0], $parts[1] ?? '', null, $parts_cs[0] );
		return $next && (int) $next['rule']['id'] === (int) $rule['id'];
	}

	/**
	 * Whether the visitor's query string is appended to the target: the rule's own query mode wins over the module
	 * setting ("pass" always, "ignore" and "exact" never, default / empty follows the setting).
	 *
	 * @param string $query_mode Stored query mode of the rule ('' = default).
	 * @param bool   $setting    The module setting "Keep the query string".
	 */
	public static function passes_query( string $query_mode, bool $setting ): bool {
		return 'pass' === $query_mode || ( '' === $query_mode && $setting );
	}

	/**
	 * 410 Gone / 451 Unavailable For Legal Reasons through the theme's 404 template.
	 */
	public function send_gone(): void {
		global $wp_query;
		$wp_query->set_404();
		status_header( $this->status );
		nocache_headers();
		header( 'X-Robots-Tag: noindex' );
	}

	/**
	 * Plain front-end GET/HEAD request served by index.php.
	 */
	public static function is_front_get(): bool {
		global $pagenow;
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		if ( 'index.php' !== $pagenow ) {
			return false;
		}
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return false;
		}
		// REST_REQUEST is defined only later (parse_request) - catch REST by path.
		$request = Url::request();
		$prefix  = '/' . trim( rest_get_url_prefix(), '/' );
		return ! ( $request['path'] === $prefix || str_starts_with( $request['path'], $prefix . '/' ) || isset( $_GET['rest_route'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
}
