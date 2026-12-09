<?php
/**
 * Third-Party Login module - sign in via Google/Facebook/Apple/Seznam through
 * UX1 Network app as an OAuth proxy.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ThirdPartyLogin;

use UxStudio\Core\CentralApp\Gateway;
use UxStudio\Core\CentralApp\LoginSecret;
use UxStudio\Core\ClientIp;
use UxStudio\Core\Security;
use UxStudio\Modules\BaseModule;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Narrower re-implementation of the legacy third-party-login module: OAuth
 * credentials live in UX1 Network app, not here. This module renders the
 * login buttons that kick off the flow and exposes the public REST callback
 * UX1 Network app redirects back to.
 *
 * HANDSHAKE PROTOCOL. UX1 Network app implements exactly one third-party-login
 * protocol (`BaseAuthController`), and this module speaks it:
 *
 *   1. WP -> CA   GET {CA}/?page={provider}_auth&action=init
 *                 &site_url&return_url&mode&nonce&ts[&user_id]&sig
 *   2. CA -> IdP  the provider's own OAuth dance (credentials never touch WP)
 *   3. CA -> WP   GET {return_url}?provider&mode&{provider}_sub&email
 *                 &nonce&ts[&user_id]&sig
 *
 * `sig` is HMAC-SHA256 over the ksort()ed, http_build_query()-encoded params
 * (minus `sig`) with the per-site shared secret; both directions use the same
 * routine. `nonce` is single-use, lives in a transient, and carries the mode,
 * provider and initiating user so the callback cannot be swapped for another.
 *
 * On top of the OAuth-proxy core this module adds:
 *  - ROLE GATING: only users whose role is in `allowed_roles` may log in or be
 *    created via a provider (fail-closed: empty list = nobody).
 *  - opt-in AUTO-CREATE of a WordPress user on first login, with a configurable
 *    default role (off by default; administrator can NEVER be auto-assigned).
 *  - LINK/UNLINK self-service: a logged-in user connects/disconnects a provider
 *    identity, stored as user meta, via authenticated REST routes.
 *
 * The HMAC secret shared with UX1 Network app is UX1 Network app's own
 * (`sites.google_login_secret`). A site paired through the onboarding wizard
 * fetches it from there (Core\CentralApp\LoginSecret, signed with the node key),
 * so nothing has to be typed in and a "regenerate" on the UX1 Network app side
 * can't leave a stale copy behind. The URL and secret fields below remain only
 * as an override for a site that is not paired (or uses another UX1 Network app).
 * Whatever is typed in never sits in the plain settings option; it goes through
 * Security::store_secret() and is never echoed back via REST (only a boolean
 * "has_hmac_secret" is exposed).
 */
final class Module extends BaseModule {

	public const SECRET_HMAC = 'uxstudio_secret_third_party_login_hmac';

	/** Providers this module understands. Order drives the login-form buttons. */
	public const PROVIDERS = array( 'google', 'facebook', 'apple', 'seznam' );

	/** Roles allowed while the list has never been saved. */
	public const DEFAULT_ROLES = array( 'administrator' );

	/** Query var that starts a login handshake from the front end. */
	public const INIT_QUERY_VAR = 'uxstudio_tpl';

	/** Transient prefix for the single-use handshake nonce. */
	public const NONCE_TRANSIENT_PREFIX = 'uxstudio_tpl_nonce_';

	/** How long a started handshake may stay unfinished (seconds). */
	public const NONCE_TTL = 900;

	/** Replay window UX1 Network app is allowed to sign within (seconds). */
	public const MAX_AGE = 300;

	/**
	 * Cookie (name prefix) binding a handshake to the browser that started
	 * it: its random value is stored hashed next to the nonce and must come
	 * back with the callback, so a callback URL minted in an attacker's
	 * browser can't log a victim into the attacker's account (login CSRF).
	 */
	public const BROWSER_COOKIE_PREFIX = 'uxstudio_tpl_b_';

	/** Anonymous handshake starts allowed per IP per window. */
	private const START_RATE_LIMIT = 10;

	/** Rate-limit window (seconds) for anonymous handshake starts. */
	private const START_RATE_WINDOW = 600;

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		// Above the form, under the "Welcome back" heading of the login customiser (that one is a login_message
		// filter at priority 10), like the social buttons of UX1 Network app's own login screen.
		add_filter( 'login_message', array( $this, 'add_login_buttons' ), 20 );
		add_action( 'template_redirect', array( $this, 'maybe_start_handshake' ) );
		add_action( 'login_init', array( $this, 'maybe_start_handshake' ) );
		add_filter( 'uxstudio_rest_public_routes', array( $this, 'allow_public_callback_route' ) );

		// "Link your account" admin notice + login-screen error messages.
		( new Notice( $this ) )->boot();

		// "Connected accounts" at the top of profile.php and user-edit.php.
		( new Profile( $this ) )->boot();
	}

	/**
	 * Whether the "link your account" admin notice is on (bool or legacy 1/'1').
	 */
	public function notice_enabled(): bool {
		$value = $this->settings->get( 'notice_enabled', true );
		return is_string( $value ) ? in_array( $value, array( '1', 'true', 'on' ), true ) : (bool) $value;
	}

	/**
	 * Custom notice text ('' = use the default).
	 */
	public function notice_text(): string {
		return (string) $this->settings->get( 'notice_text', '' );
	}

	/**
	 * Keep the callback reachable when Security Optimization restricts the REST
	 * API to logged-in users: the visitor arriving here is anonymous by
	 * definition - logging them in is the point. The route is protected by the
	 * HMAC signature and the single-use nonce, not by the session.
	 *
	 * @param array<int, string> $routes Route prefixes already exempted.
	 * @return array<int, string>
	 */
	public function allow_public_callback_route( $routes ): array {
		$routes   = is_array( $routes ) ? $routes : array();
		$routes[] = '/uxstudio/v1/third-party-login/callback';
		return $routes;
	}

	/**
	 * Register the module REST controller.
	 */
	public function register_rest_routes(): void {
		( new RestController( $this ) )->register_routes();
	}

	/**
	 * REST controller class.
	 */
	public function rest_controller(): ?string {
		return RestController::class;
	}

	/**
	 * Admin manages settings for this module; the login itself is for
	 * anonymous visitors and handled separately by the public REST callback.
	 */
	public function capability(): string {
		return 'manage_options';
	}

	/**
	 * Settings schema for the generic renderer / embedded Settings tab.
	 *
	 * Role option lists are built from the live role registry so the admin can
	 * only pick roles that actually exist on the site.
	 */
	public function settings_schema(): array {
		$all_roles = $this->role_names();

		// Auto-create must never be able to grant administrator.
		$create_roles = $all_roles;
		unset( $create_roles['administrator'] );

		return array(
			array(
				'key'     => 'central_app_url',
				'type'    => 'text',
				'label'   => __( 'UX1 Network app URL', 'ux-studio' ),
				'help'    => __( 'Leave blank to use the UX1 Network app this site is connected to (Content Sync). Fill in only to use a different one, e.g. https://ux1.cz/app/.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'hmac_secret',
				'type'    => 'text',
				'label'   => __( 'HMAC secret', 'ux-studio' ),
				'help'    => __( 'Not needed on a site connected to UX1 Network app: the secret is fetched from there automatically. Fill in only for a site that is not connected (site detail in UX1 Network app, "Third-party login"). Stored encrypted. Leave blank to keep the current secret.', 'ux-studio' ),
				'default' => '',
			),
			array(
				'key'     => 'enabled_providers',
				'type'    => 'multiselect',
				'label'   => __( 'Enabled providers', 'ux-studio' ),
				'help'    => __( 'A provider also has to be configured centrally and enabled for this site in UX1 Network app.', 'ux-studio' ),
				'options' => array(
					'google'   => __( 'Google', 'ux-studio' ),
					'facebook' => __( 'Facebook', 'ux-studio' ),
					'apple'    => __( 'Apple', 'ux-studio' ),
					'seznam'   => __( 'Seznam', 'ux-studio' ),
				),
				'default' => array(),
			),
			array(
				'key'     => 'allowed_roles',
				'type'    => 'multiselect',
				'label'   => __( 'Allowed roles', 'ux-studio' ),
				'help'    => __( 'Only users whose role is selected here may log in (or be auto-created) via a provider. Administrator is on to begin with, so you can connect your own account at once; the other roles are switched on by hand. With no role selected nobody can sign in this way.', 'ux-studio' ),
				'options' => $all_roles,
				'default' => self::DEFAULT_ROLES,
			),
			array(
				'key'     => 'auto_create_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Auto-create accounts on first login', 'ux-studio' ),
				'help'    => __( 'When on, an unknown verified provider identity creates a new WordPress user. When off, unknown identities are rejected and users must link a provider from their profile after logging in.', 'ux-studio' ),
				'default' => false,
			),
			array(
				'key'     => 'auto_create_role',
				'type'    => 'select',
				'label'   => __( 'Default role for auto-created accounts', 'ux-studio' ),
				'help'    => __( 'Role assigned to auto-created users. Administrator is intentionally not selectable. This role should also be in "Allowed roles", otherwise the new account cannot log in.', 'ux-studio' ),
				'options' => $create_roles,
				'default' => 'subscriber',
			),
			array(
				'key'     => 'notice_enabled',
				'type'    => 'toggle',
				'label'   => __( 'Show "link your account" notice', 'ux-studio' ),
				'help'    => __( 'Shows a dismissible notice in wp-admin to allowed users who have not linked any external account yet.', 'ux-studio' ),
				'default' => true,
			),
			array(
				'key'     => 'notice_text',
				'type'    => 'textarea',
				'label'   => __( 'Notice text', 'ux-studio' ),
				'help'    => __( 'Leave blank for the default text.', 'ux-studio' ),
				'default' => '',
			),
		);
	}

	/**
	 * Intercept the hmac_secret field before it reaches the plain settings
	 * option; everything else goes through the normal schema-based save.
	 *
	 * @param array $input Raw input.
	 */
	public function save_settings( array $input ): array {
		if ( array_key_exists( 'hmac_secret', $input ) && '' !== (string) $input['hmac_secret'] ) {
			Security::store_secret( self::SECRET_HMAC, (string) $input['hmac_secret'] );
		}
		unset( $input['hmac_secret'] );

		return parent::save_settings( $input );
	}

	/**
	 * Never leak the secret back to the client; expose only whether it's set.
	 */
	public function settings_values(): array {
		$values                    = parent::settings_values();
		$values['hmac_secret']     = '';
		$values['has_hmac_secret'] = '' !== Security::get_secret( self::SECRET_HMAC );
		return $values;
	}

	/**
	 * Enabled provider keys (subset of self::PROVIDERS).
	 *
	 * @return array<int, string>
	 */
	public function enabled_providers(): array {
		return array_values(
			array_intersect(
				self::PROVIDERS,
				array_map( 'strval', (array) $this->settings->get( 'enabled_providers', array() ) )
			)
		);
	}

	/**
	 * UX1 Network app base URL: the one typed into this module, otherwise the one the site is connected to
	 * (Content Sync). May be empty.
	 */
	public function central_app_url(): string {
		$own = trim( (string) $this->settings->get( 'central_app_url', '' ) );
		if ( '' !== $own ) {
			return $own;
		}
		list( $paired_url ) = Gateway::credentials();
		return trim( $paired_url );
	}

	/**
	 * Does the secret come from UX1 Network app this site is connected to? Yes when the site is paired and
	 * this module does not point at a different UX1 Network app than the pairing does.
	 */
	public function uses_central_secret(): bool {
		if ( ! Gateway::is_active() ) {
			return false;
		}
		$own = trim( (string) $this->settings->get( 'central_app_url', '' ) );
		if ( '' === $own ) {
			return true;
		}
		list( $paired_url ) = Gateway::credentials();
		return untrailingslashit( strtolower( $own ) ) === untrailingslashit( strtolower( trim( $paired_url ) ) );
	}

	/**
	 * The secret that signs the handshake.
	 *
	 * A connected site takes it from UX1 Network app (the source of truth; a typed-in copy would go stale
	 * after a "regenerate" there) and falls back to a typed-in one only when UX1 Network app cannot be asked.
	 * A site that is not connected uses the typed-in one.
	 *
	 * @param bool $refresh Ask UX1 Network app again instead of using the cached copy.
	 * @return string '' when there is no secret.
	 */
	public function login_secret( bool $refresh = false ): string {
		if ( $this->uses_central_secret() ) {
			$secret = LoginSecret::get( $refresh );
			if ( is_string( $secret ) && '' !== $secret ) {
				return $secret;
			}
		}
		return Security::get_secret( self::SECRET_HMAC );
	}

	/**
	 * Whether a secret is available, without a request: a typed-in one, or a connected site that can fetch it.
	 */
	public function has_secret(): bool {
		return '' !== Security::get_secret( self::SECRET_HMAC ) || $this->uses_central_secret();
	}

	/**
	 * Roles allowed to authenticate via a provider.
	 *
	 * @return array<int, string>
	 */
	public function allowed_roles(): array {
		// Not saved yet (the module was just switched on): the administrator may connect an account at once, every
		// other role is switched on by hand. A saved list - also an emptied one - is never changed.
		if ( ! array_key_exists( 'allowed_roles', $this->settings->all() ) ) {
			return self::DEFAULT_ROLES;
		}
		return array_map( 'strval', (array) $this->settings->get( 'allowed_roles', array() ) );
	}

	/**
	 * Third-party login is set up (a provider is on) but no role may use it, so nobody can sign in.
	 */
	public function roles_missing(): bool {
		return array() !== $this->enabled_providers() && array() === $this->allowed_roles();
	}

	/**
	 * Whether auto-create on first login is enabled.
	 */
	public function auto_create_enabled(): bool {
		return (bool) $this->settings->get( 'auto_create_enabled', false );
	}

	/**
	 * Resolved default role for auto-created accounts. Never administrator;
	 * falls back to 'subscriber' (or '' if that role is absent).
	 */
	public function auto_create_role(): string {
		$role = sanitize_key( (string) $this->settings->get( 'auto_create_role', 'subscriber' ) );
		if ( 'administrator' === $role || '' === $role || ! get_role( $role ) ) {
			$role = get_role( 'subscriber' ) ? 'subscriber' : '';
		}
		return $role;
	}

	/**
	 * Role gate: is this user allowed to authenticate via a provider?
	 * Fail-closed: an empty allow-list denies everyone.
	 *
	 * @param WP_User $user User to test.
	 */
	public function is_user_allowed( WP_User $user ): bool {
		return self::any_role_allowed( (array) $user->roles, $this->allowed_roles() );
	}

	/**
	 * Role gate for a role that is not assigned to a user yet (used before an account is created).
	 *
	 * @param string $role Role id.
	 */
	public function is_role_allowed( string $role ): bool {
		return self::any_role_allowed( array( $role ), $this->allowed_roles() );
	}

	/**
	 * Fail-closed role check: true when at least one role is on the allow-list; an empty list denies everyone.
	 *
	 * @param array<int, mixed> $roles   Roles of the user.
	 * @param array<int, mixed> $allowed Allowed roles.
	 */
	public static function any_role_allowed( array $roles, array $allowed ): bool {
		if ( empty( $allowed ) ) {
			return false;
		}
		foreach ( $roles as $role ) {
			if ( in_array( (string) $role, array_map( 'strval', $allowed ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * User-meta key storing the provider `sub` (stable subject id) for a user.
	 *
	 * @param string $provider Provider id.
	 */
	public function sub_meta_key( string $provider ): string {
		return 'uxstudio_tpl_' . $provider . '_sub';
	}

	/**
	 * User-meta key storing the email recorded at link/create time.
	 *
	 * @param string $provider Provider id.
	 */
	public function email_meta_key( string $provider ): string {
		return 'uxstudio_tpl_' . $provider . '_email';
	}

	/**
	 * User-meta key storing the link timestamp.
	 *
	 * @param string $provider Provider id.
	 */
	public function linked_at_meta_key( string $provider ): string {
		return 'uxstudio_tpl_' . $provider . '_linked_at';
	}

	/**
	 * Query parameter UX1 Network app puts the provider subject id in.
	 *
	 * @param string $provider Provider id.
	 */
	public function sub_param( string $provider ): string {
		return $provider . '_sub';
	}

	/**
	 * Human-readable provider labels.
	 *
	 * @return array<string, string>
	 */
	public function provider_labels(): array {
		return array(
			'google'   => __( 'Google', 'ux-studio' ),
			'facebook' => __( 'Facebook', 'ux-studio' ),
			'apple'    => __( 'Apple', 'ux-studio' ),
			'seznam'   => __( 'Seznam', 'ux-studio' ),
		);
	}

	/**
	 * Public REST endpoint UX1 Network app redirects back to.
	 */
	public function callback_url(): string {
		return rest_url( 'uxstudio/v1/third-party-login/callback' );
	}

	// ---------------------------------------------------------------------
	//  Handshake signing - must stay byte-identical to UX1 Network app's
	//  signer, otherwise every request is rejected as a bad signature.
	// ---------------------------------------------------------------------

	/**
	 * HMAC-SHA256 over the ksort()ed params (minus `sig`).
	 *
	 * @param array  $params Parameters to sign.
	 * @param string $secret Shared secret.
	 */
	public static function sign( array $params, string $secret ): string {
		unset( $params['sig'] );
		ksort( $params );
		return hash_hmac( 'sha256', http_build_query( $params ), $secret );
	}

	/**
	 * Constant-time signature check plus the replay window on `ts`.
	 *
	 * @param array  $params Parameters as received (including `sig` and `ts`).
	 * @param string $secret Shared secret.
	 */
	public static function verify( array $params, string $secret ): bool {
		if ( empty( $params['sig'] ) || empty( $params['ts'] ) ) {
			return false;
		}
		$ts = (int) $params['ts'];
		if ( $ts <= 0 || abs( time() - $ts ) > self::MAX_AGE ) {
			return false;
		}
		return hash_equals( self::sign( $params, $secret ), (string) $params['sig'] );
	}

	// ---------------------------------------------------------------------
	//  Handshake start
	// ---------------------------------------------------------------------

	/**
	 * Front-end entry point: `?uxstudio_tpl=login&provider=google` starts a
	 * login handshake. The indirection exists so the login form can render a
	 * plain link without minting a nonce for every page view.
	 */
	public function maybe_start_handshake(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public entry point, no state is changed here.
		if ( ! isset( $_GET[ self::INIT_QUERY_VAR ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'login' !== sanitize_key( wp_unslash( $_GET[ self::INIT_QUERY_VAR ] ) ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$provider = isset( $_GET['provider'] ) ? sanitize_key( wp_unslash( $_GET['provider'] ) ) : '';

		if ( ! in_array( $provider, $this->enabled_providers(), true ) ) {
			wp_safe_redirect( add_query_arg( 'uxstudio_tpl_error', 'provider', wp_login_url() ) );
			exit;
		}
		// No role may sign in this way: do not even leave for the provider.
		if ( array() === $this->allowed_roles() ) {
			wp_safe_redirect( add_query_arg( 'uxstudio_tpl_error', 'role', wp_login_url() ) );
			exit;
		}

		// Every start stores a transient; cap anonymous starts per IP so the
		// public link can't be used to flood the options table.
		if ( ! $this->allow_start() ) {
			wp_safe_redirect( add_query_arg( 'uxstudio_tpl_error', 'rate', wp_login_url() ) );
			exit;
		}

		$url = $this->handshake_url( $provider, 'login' );
		if ( '' === $url ) {
			wp_safe_redirect( add_query_arg( 'uxstudio_tpl_error', 'config', wp_login_url() ) );
			exit;
		}

		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- UX1 Network app is an external, admin-configured host.
		exit;
	}

	/**
	 * Build (and arm) a signed UX1 Network app handshake URL.
	 *
	 * Side effect: stores the single-use nonce, so call this only when the
	 * user is actually being sent to UX1 Network app. Returns '' when the
	 * module is not configured or `link` is requested without a user.
	 *
	 * @param string $provider Provider id (assumed to be enabled).
	 * @param string $mode     'login' or 'link'.
	 * @param int    $user_id  Initiating user for 'link' mode.
	 */
	public function handshake_url( string $provider, string $mode, int $user_id = 0 ): string {
		if ( ! in_array( $mode, array( 'login', 'link' ), true ) ) {
			return '';
		}
		if ( 'link' === $mode && $user_id <= 0 ) {
			return '';
		}
		$app_url = $this->central_app_url();
		// Fresh from UX1 Network app on every start: the browser is about to leave for there, and a secret
		// regenerated in the meantime would end the visit on its error page. Starts are rate limited per IP.
		$secret = '' === $app_url ? '' : $this->login_secret( true );
		if ( '' === $app_url || '' === $secret ) {
			return '';
		}

		$nonce   = wp_generate_password( 32, false, false );
		$browser = wp_generate_password( 32, false, false );
		set_transient(
			self::NONCE_TRANSIENT_PREFIX . $nonce,
			array(
				'mode'     => $mode,
				'provider' => $provider,
				'user_id'  => $user_id,
				'issued'   => time(),
				'browser'  => hash( 'sha256', $browser ),
			),
			self::NONCE_TTL
		);
		$this->set_browser_cookie( $nonce, $browser, time() + self::NONCE_TTL );

		$params = array(
			'site_url'   => home_url(),
			'return_url' => $this->callback_url(),
			'mode'       => $mode,
			'nonce'      => $nonce,
			'ts'         => (string) time(),
		);
		if ( 'link' === $mode ) {
			$params['user_id'] = (string) $user_id;
		}
		$params['sig'] = self::sign( $params, $secret );

		$init_url = untrailingslashit( esc_url_raw( $app_url ) ) . '/?page=' . rawurlencode( $provider ) . '_auth&action=init';

		return $init_url . '&' . http_build_query( $params );
	}

	/**
	 * Read (and burn) a handshake nonce. Returns null when it is unknown,
	 * expired or already used.
	 *
	 * @param string $nonce Nonce from the callback.
	 * @return array{mode:string,provider:string,user_id:int,issued:int,browser:string}|null
	 */
	public function consume_nonce( string $nonce ): ?array {
		$key  = self::NONCE_TRANSIENT_PREFIX . sanitize_key( $nonce );
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			return null;
		}
		delete_transient( $key );

		return array(
			'mode'     => isset( $data['mode'] ) ? (string) $data['mode'] : '',
			'provider' => isset( $data['provider'] ) ? (string) $data['provider'] : '',
			'user_id'  => isset( $data['user_id'] ) ? (int) $data['user_id'] : 0,
			'issued'   => isset( $data['issued'] ) ? (int) $data['issued'] : 0,
			'browser'  => isset( $data['browser'] ) ? (string) $data['browser'] : '',
		);
	}

	/**
	 * Whether the callback comes from the browser that started the handshake
	 * (see BROWSER_COOKIE_PREFIX). Always clears the cookie.
	 *
	 * @param string $nonce      Handshake nonce.
	 * @param array  $nonce_data Data returned by consume_nonce().
	 */
	public function verify_browser( string $nonce, array $nonce_data ): bool {
		$name  = $this->browser_cookie_name( $nonce );
		$value = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		$this->set_browser_cookie( $nonce, '', time() - YEAR_IN_SECONDS );

		$expected = (string) ( $nonce_data['browser'] ?? '' );
		return '' !== $expected && '' !== $value && hash_equals( $expected, hash( 'sha256', $value ) );
	}

	/**
	 * Per-handshake cookie name (parallel handshakes in two tabs don't clash).
	 *
	 * @param string $nonce Handshake nonce.
	 */
	private function browser_cookie_name( string $nonce ): string {
		return self::BROWSER_COOKIE_PREFIX . substr( hash( 'sha256', $nonce ), 0, 16 );
	}

	/**
	 * Set (or, with a past expiry, clear) the browser-binding cookie.
	 * SameSite=Lax: still sent on the top-level GET redirect back from the
	 * UX1 Network app, never on cross-site subrequests.
	 *
	 * @param string $nonce   Handshake nonce.
	 * @param string $value   Random value ('' to clear).
	 * @param int    $expires Expiry timestamp.
	 */
	private function set_browser_cookie( string $nonce, string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			$this->browser_cookie_name( $nonce ),
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Sliding-window limit on anonymous handshake starts, keyed by a salted
	 * hash of the client IP.
	 */
	private function allow_start(): bool {
		$key   = 'uxstudio_tpl_rl_' . md5( ClientIp::get( 'auto' ) . wp_salt() );
		$count = (int) get_transient( $key );
		if ( $count >= self::START_RATE_LIMIT ) {
			return false;
		}
		set_transient( $key, $count + 1, self::START_RATE_WINDOW );
		return true;
	}

	/**
	 * URL that starts a login handshake for a provider (no nonce minted yet).
	 *
	 * @param string $provider Provider id.
	 */
	public function login_start_url( string $provider ): string {
		return add_query_arg(
			array(
				self::INIT_QUERY_VAR => 'login',
				'provider'           => $provider,
			),
			home_url( '/' )
		);
	}

	/**
	 * login_message filter: add the provider buttons and a divider ("or sign in") above the login form.
	 *
	 * @param mixed $message Message WordPress and earlier filters have built so far.
	 * @return mixed
	 */
	public function add_login_buttons( $message ) {
		$message = is_string( $message ) ? $message : '';

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading the screen WordPress is showing, nothing is changed.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : 'login';
		$mail   = isset( $_GET['checkemail'] );
		// phpcs:enable
		if ( ! self::is_login_screen( $action, $mail ) ) {
			return $message;
		}

		return $message . $this->login_buttons_html();
	}

	/**
	 * Is this the plain sign-in screen? Not the lost-password, reset, registration or "check your e-mail" ones:
	 * a provider button has no business there.
	 *
	 * @param string $action `action` the login page was asked for ('login' when none).
	 * @param bool   $check_email The "check your e-mail" confirmation is shown.
	 */
	public static function is_login_screen( string $action, bool $check_email ): bool {
		return ( '' === $action || 'login' === $action ) && ! $check_email;
	}

	/**
	 * The buttons for every enabled provider and the divider under them, with their CSS. '' when the module
	 * is not configured or no provider is on.
	 */
	public function login_buttons_html(): string {
		// Not configured (no UX1 Network app address, no secret) or no role may sign in: a button would only end in an error.
		if ( '' === $this->central_app_url() || ! $this->has_secret() || array() === $this->allowed_roles() ) {
			return '';
		}
		$enabled = $this->enabled_providers();
		if ( empty( $enabled ) ) {
			return '';
		}

		$labels = $this->provider_labels();

		// The CSS travels with the buttons, so it exists only where they do (the login customiser prints its
		// own inline <style> the same way, so this adds nothing a strict CSP would not already need).
		$html = '<style id="uxstudio-tpl-login">' . self::button_css() . '</style><div class="uxstudio-tpl"><div class="uxstudio-tpl__grid">';
		foreach ( self::PROVIDERS as $provider ) {
			if ( ! in_array( $provider, $enabled, true ) ) {
				continue;
			}

			$label = (string) ( $labels[ $provider ] ?? $provider );
			$html .= self::button_html(
				$provider,
				$label,
				sprintf(
					/* translators: %s = provider name */
					__( 'Sign in with %s', 'ux-studio' ),
					$label
				),
				$this->login_start_url( $provider )
			);
		}
		$html .= '</div><div class="uxstudio-tpl__or" role="separator"><span>' . esc_html__( 'or sign in', 'ux-studio' ) . '</span></div></div>';

		return $html;
	}

	/**
	 * One login button: the provider's logo and name, in the style of UX1 Network app's own login screen.
	 * The visible text is just the provider; the full "Sign in with ..." sentence is the accessible name.
	 *
	 * @param string $provider Provider id.
	 * @param string $label    Visible provider name.
	 * @param string $aria     Accessible name ("Sign in with Google").
	 * @param string $url      Where the button leads.
	 */
	public static function button_html( string $provider, string $label, string $aria, string $url ): string {
		return sprintf(
			'<a class="uxstudio-tpl__btn uxstudio-tpl__btn--%1$s" href="%2$s" aria-label="%3$s">%4$s<span>%5$s</span></a>',
			esc_attr( sanitize_key( $provider ) ),
			esc_url( $url ),
			esc_attr( $aria ),
			self::provider_icon( $provider ),
			esc_html( $label )
		);
	}

	/**
	 * The provider's logo as inline SVG (constant markup, brand colours; no request, nothing to cache).
	 *
	 * @param string $provider Provider id.
	 */
	public static function provider_icon( string $provider ): string {
		$open = '<svg class="uxstudio-tpl__icon" width="16" height="16" aria-hidden="true" focusable="false"';
		switch ( $provider ) {
			case 'google':
				return $open . ' viewBox="0 0 28 28" fill="none"><path d="M27.9851 14.2618C27.9851 13.1146 27.8899 12.2775 27.6837 11.4094H14.2788V16.5871H22.1472C21.9886 17.8738 21.132 19.8116 19.2283 21.1137L19.2016 21.287L23.44 24.4956L23.7336 24.5242C26.4304 22.0904 27.9851 18.5093 27.9851 14.2618Z" fill="#4285F4"/><path d="M14.279 27.904C18.1338 27.904 21.37 26.6637 23.7338 24.5245L19.2285 21.114C18.0228 21.9356 16.4047 22.5092 14.279 22.5092C10.5034 22.5092 7.29894 20.0754 6.15663 16.7114L5.9892 16.7253L1.58205 20.0583L1.52441 20.2149C3.87224 24.7725 8.69486 27.904 14.279 27.904Z" fill="#34A853"/><path d="M6.15656 16.7113C5.85516 15.8432 5.68072 14.913 5.68072 13.9519C5.68072 12.9907 5.85516 12.0606 6.14071 11.1925L6.13272 11.0076L1.67035 7.62109L1.52435 7.68896C0.556704 9.58024 0.00146484 11.7041 0.00146484 13.9519C0.00146484 16.1997 0.556704 18.3234 1.52435 20.2147L6.15656 16.7113Z" fill="#FBBC05"/><path d="M14.279 5.3947C16.9599 5.3947 18.7683 6.52635 19.7995 7.47204L23.8289 3.6275C21.3542 1.37969 18.1338 0 14.279 0C8.69485 0 3.87223 3.1314 1.52441 7.68899L6.14077 11.1925C7.29893 7.82856 10.5034 5.3947 14.279 5.3947Z" fill="#EB4335"/></svg>';
			case 'facebook':
				return $open . ' viewBox="0 0 24 24" fill="#1877F2"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>';
			case 'apple':
				return $open . ' viewBox="0 0 24 24" fill="currentColor"><path d="M17.05 20.28c-.98.95-2.05.8-3.08.35-1.09-.46-2.09-.48-3.24 0-1.44.62-2.2.44-3.06-.35C2.79 15.25 3.51 7.59 9.05 7.31c1.35.07 2.29.74 3.08.8 1.18-.24 2.31-.93 3.57-.84 1.51.12 2.65.72 3.4 1.8-3.12 1.87-2.38 5.98.48 7.13-.57 1.5-1.31 2.99-2.54 4.08zM12.03 7.25c-.15-2.23 1.66-4.07 3.74-4.25.29 2.58-2.34 4.5-3.74 4.25z"/></svg>';
			case 'seznam':
				return $open . ' viewBox="0 0 24 24"><rect width="24" height="24" rx="5" fill="#CC0000"/><path fill="#fff" d="M12.2 18.4c-2.5 0-4.3-1-5-2.9l2.5-1c.4 1 1.3 1.6 2.5 1.6 1.1 0 1.8-.4 1.8-1.1 0-.6-.5-.9-1.6-1.2l-1.8-.4c-2-.5-3-1.5-3-3.2 0-2 1.8-3.4 4.4-3.4 2.3 0 4 1 4.6 2.7l-2.4 1c-.4-.9-1.2-1.4-2.2-1.4-1 0-1.6.4-1.6 1 0 .5.4.8 1.4 1l1.8.5c2.1.5 3.2 1.5 3.2 3.2 0 2.2-1.9 3.6-4.6 3.6z"/></svg>';
		}
		return '';
	}

	/**
	 * Styles of the buttons: two columns, white with a thin border, like UX1 Network app's login screen, and
	 * the same 10 px radius and 44 px height as the inputs of the Split login layout. Written so the WordPress
	 * `.button` rules and a login customiser cannot turn them back into the default blue.
	 */
	public static function button_css(): string {
		return '.login .uxstudio-tpl{margin:20px 0 0;clear:both}'
			. '.login .uxstudio-tpl__grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}'
			. '.login .uxstudio-tpl__or{display:flex;align-items:center;gap:12px;margin:24px 0 20px;font-size:12px;line-height:1;color:rgba(0,0,0,.5)}'
			. '.login .uxstudio-tpl__or::before,.login .uxstudio-tpl__or::after{content:"";flex:1;border-top:1px solid rgba(0,0,0,.12)}'
			. '@media (max-width:360px){.login .uxstudio-tpl__grid{grid-template-columns:minmax(0,1fr)}}'
			. '.login .uxstudio-tpl .uxstudio-tpl__btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;box-sizing:border-box;height:44px;min-width:0;padding:0 14px;border:1px solid rgba(0,0,0,.15);border-radius:10px;background:#fff;color:#111827;font-size:14px;font-weight:500;line-height:1;text-decoration:none;box-shadow:none;transition:background-color .15s,border-color .15s}'
			. '.login .uxstudio-tpl .uxstudio-tpl__btn:hover{background:rgba(17,24,39,.04);border-color:rgba(0,0,0,.25);color:#111827}'
			. '.login .uxstudio-tpl .uxstudio-tpl__btn:focus-visible{outline:none;border-color:#6366f1;box-shadow:0 0 0 3px rgba(99,102,241,.25)}'
			. '.login .uxstudio-tpl .uxstudio-tpl__icon{flex:none;width:16px;height:16px}';
	}

	/**
	 * Role registry as id => display-name.
	 *
	 * @return array<string, string>
	 */
	private function role_names(): array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return array();
		}
		return array_map( 'strval', wp_roles()->get_names() );
	}
}
