<?php
/**
 * Turnstile keys from UX1 Network app for a site that is connected but has none yet.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\SecurityOptimization;

use UxStudio\Core\ActivityLog;
use UxStudio\Core\Onboarding\CentralApp;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The keys of UX1 Network app are fetched when the settings are saved with the key source "ca", and that source is
 * set only by the wizard step or by the first connection (see Module::adopt_automatic_captcha()). A site connected
 * earlier, or one whose CAPTCHA is "Automatic" with an empty key source, stayed on the Shield without a word.
 *
 * Therefore, on an admin page load of an administrator, once the site is connected, its CAPTCHA is on and "Automatic"
 * (or Turnstile with the Network app as the source) and there is no key pair of its own, the keys are fetched once.
 *
 *  - The admin's own keys are never touched (see should_try()).
 *  - A failure is remembered (option ERROR), shown as an admin notice with a retry button, written to the activity
 *    log and retried at most once an hour. Meanwhile the CAPTCHA resolves to the Shield, so nobody is locked out.
 *  - Connecting the site again (from the wizard or Content Sync) after a failure ends that hour at once.
 *  - Saving the Security settings clears the failure and the wait (the save path tries the keys itself).
 */
final class CaptchaKeysAutoProvision {

	/** Site option: array{time:int,message:string} - the last failed attempt. Gone after a success or a settings save. */
	public const ERROR = 'uxstudio_captcha_auto_keys_error';

	/** Transient: an attempt is running or has failed recently, do not start another one. */
	public const WAIT = 'uxstudio_captcha_auto_keys_wait';

	public const RETRY_ACTION = 'uxstudio_captcha_keys_retry';

	/** Seconds to wait after a failed attempt. */
	public const RETRY_AFTER = HOUR_IN_SECONDS;

	/** Seconds an attempt holds the lock (a second request must not provision in parallel). */
	private const LOCK_FOR = 120;

	private Module $module;

	public function __construct( Module $module ) {
		$this->module = $module;
	}

	/** Hook the automatic attempt, the failure notice and the retry button (admin only). */
	public function boot(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_init', array( $this, 'maybe_run' ), 20 );
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
		add_action( 'admin_post_' . self::RETRY_ACTION, array( $this, 'handle_retry' ) );
	}

	/**
	 * Pure decision: should the keys be fetched now?
	 *
	 * @param array{setting:string,connected:bool,has_keys:bool}             $state   Module::captcha_state().
	 * @param array{enabled:bool,source:string,site_key:string,has_secret:bool} $context Module::captcha_auto_context().
	 * @param bool                                                           $waiting A failed or running attempt is still within the wait.
	 */
	public static function should_try( array $state, array $context, bool $waiting ): bool {
		if ( $waiting || ! $context['enabled'] || ! $state['connected'] || $state['has_keys'] ) {
			return false;
		}
		// Only a choice that is ready for the keys of the Network app: "Automatic", or Turnstile whose source is the Network app.
		$fits = 'auto' === $state['setting'] || ( 'turnstile' === $state['setting'] && 'ca' === $context['source'] );
		if ( ! $fits ) {
			return false;
		}
		// Half of a key pair of the admin's own (typed in, not from the Network app) is theirs: leave it.
		$own_half = 'ca' !== $context['source'] && ( '' !== trim( $context['site_key'] ) || $context['has_secret'] );
		return ! $own_half;
	}

	/**
	 * Pure decision: has the administrator connected the site again since the failure? Then the reason for it
	 * (typically "the site is not registered") is probably gone and the hour of waiting must not apply.
	 *
	 * @param mixed $error    Value of the ERROR option.
	 * @param int   $prepared Unix time the connection was last prepared (CentralApp::PREPARED_OPTION).
	 */
	public static function connected_since_failure( $error, int $prepared ): bool {
		return is_array( $error ) && isset( $error['time'] ) && $prepared > (int) $error['time'];
	}

	/** admin_init: try once when the site qualifies. */
	public function maybe_run(): void {
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$waiting = false !== get_transient( self::WAIT )
			&& ! self::connected_since_failure( get_option( self::ERROR, null ), (int) get_option( CentralApp::PREPARED_OPTION, 0 ) );
		if ( ! self::should_try( $this->module->captcha_state(), $this->module->captcha_auto_context(), $waiting ) ) {
			return;
		}
		$this->attempt( 'automatic' );
	}

	/**
	 * Fetch and store the keys.
	 *
	 * @param string $trigger automatic | retry (for the activity log).
	 * @return true|WP_Error
	 */
	private function attempt( string $trigger ) {
		set_transient( self::WAIT, time(), self::LOCK_FOR );
		// The old failure must not let a parallel request past the lock.
		delete_option( self::ERROR );
		$keys = TurnstileCaProvisioner::provision( $this->module );
		if ( is_wp_error( $keys ) ) {
			$message = $keys->get_error_message();
			update_option( self::ERROR, array( 'time' => time(), 'message' => $message ), false );
			set_transient( self::WAIT, time(), self::RETRY_AFTER );
			ActivityLog::log( 'security-optimization', 'captcha_auto_keys_failed', 'turnstile', 0, array( 'trigger' => $trigger, 'error' => $message ) );
			return $keys;
		}
		$this->module->store_captcha_keys( (string) $keys['site_key'], (string) $keys['secret_key'], 'ca' );
		self::forget_failure();
		ActivityLog::log( 'security-optimization', 'captcha_auto_keys_fetched', 'turnstile', 0, array( 'trigger' => $trigger ) );
		return true;
	}

	/** The failure and the wait are history (keys arrived, or the settings were saved and the save path tries on its own). */
	public static function forget_failure(): void {
		delete_option( self::ERROR );
		delete_transient( self::WAIT );
	}

	/** The failure to show, or null when there is none or it no longer applies (connection gone, keys present, CAPTCHA off). */
	private function current_error(): ?array {
		$error = get_option( self::ERROR, null );
		if ( ! is_array( $error ) || ! isset( $error['message'] ) ) {
			return null;
		}
		$state = $this->module->captcha_state();
		if ( ! $state['connected'] || $state['has_keys'] || ! $this->module->captcha_auto_context()['enabled'] ) {
			return null;
		}
		return array(
			'time'    => (int) ( $error['time'] ?? 0 ),
			'message' => (string) $error['message'],
		);
	}

	/** Admin notice: the keys could not be fetched, the login runs on the Shield. */
	public function render_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$error = $this->current_error();
		if ( null === $error ) {
			return;
		}
		$notice = isset( $_GET['uxstudio_captcha_retry'] ) ? sanitize_key( wp_unslash( (string) $_GET['uxstudio_captcha_retry'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<div class="notice notice-error" id="uxstudio-captcha-keys-notice">
			<p>
				<strong><?php esc_html_e( 'UX1 Studio CAPTCHA:', 'ux-studio' ); ?></strong>
				<?php esc_html_e( 'The site is connected to UX1 Network app, but the CAPTCHA keys could not be fetched, so the login runs on the Shield (nobody is locked out).', 'ux-studio' ); ?>
				<?php echo esc_html( sprintf( /* translators: %s: the error text */ __( 'Reason: %s', 'ux-studio' ), $error['message'] ) ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 .75em">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::RETRY_ACTION ); ?>" />
				<?php wp_nonce_field( self::RETRY_ACTION ); ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Try again', 'ux-studio' ); ?></button>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=ux-studio#/module?id=security-optimization' ) ); ?>"><?php esc_html_e( 'Open Security settings', 'ux-studio' ); ?></a>
				<?php if ( 'failed' === $notice ) : ?>
					<span><?php esc_html_e( 'It did not work again.', 'ux-studio' ); ?></span>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	/** POST admin-post: the retry button. */
	public function handle_retry(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'ux-studio' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::RETRY_ACTION );
		$result = $this->attempt( 'retry' );
		$back   = wp_get_referer();
		wp_safe_redirect( add_query_arg( 'uxstudio_captcha_retry', is_wp_error( $result ) ? 'failed' : 'ok', $back ? remove_query_arg( 'uxstudio_captcha_retry', $back ) : admin_url() ) );
		exit;
	}
}
