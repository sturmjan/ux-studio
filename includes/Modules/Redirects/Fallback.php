<?php
/**
 * What happens to a 404 no rule covers.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Redirects;

use UxStudio\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Off by default. The separate module "Redirect 404 to Homepage" does the same job for the homepage; when it
 * is switched on, this fallback stays out of its way so a 404 is never handled twice.
 */
final class Fallback {

	/** Module that owns 404s when it is enabled. */
	public const OTHER_MODULE = 'redirect-404-to-homepage';

	private Settings $settings;

	/**
	 * @param Settings $settings Module settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/** Hook after the 404 log, before the homepage module. */
	public function register(): void {
		if ( 'theme' !== (string) $this->settings->get( 'fallback_404', 'theme' ) ) {
			add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 9998 );
		}
	}

	/** Whether the other module is switched on. */
	public static function other_module_active(): bool {
		return in_array( self::OTHER_MODULE, (array) get_option( 'uxstudio_active_modules', array() ), true );
	}

	/**
	 * Target of the fallback for the current request, or '' when nothing should happen.
	 */
	public function target(): string {
		$mode = (string) $this->settings->get( 'fallback_404', 'theme' );
		if ( 'home' === $mode ) {
			$target = home_url( '/' );
		} elseif ( 'custom' === $mode ) {
			$url = trim( (string) $this->settings->get( 'fallback_404_url', '' ) );
			if ( str_starts_with( $url, '/' ) && ! str_starts_with( $url, '//' ) ) {
				$target = home_url( $url );
			} elseif ( 1 === preg_match( '~^https?://~i', $url ) ) {
				$target = $url;
			} else {
				return '';
			}
		} else {
			return '';
		}
		$request = Url::request();
		if ( Url::is_reserved( $request['path'] ) || Url::key( $request['path'], $request['query'] ) === Url::target_key( $target ) ) {
			return '';
		}
		return $target;
	}

	/** Redirect an unmatched 404. */
	public function maybe_redirect(): void {
		if ( ! is_404() || Engine::handled() || ! Engine::is_front_get() || self::other_module_active() ) {
			return;
		}
		$target = $this->target();
		if ( '' === $target ) {
			return;
		}
		Engine::mark_handled();
		$code = 301 === (int) $this->settings->get( 'fallback_404_code', 302 ) ? 301 : 302;
		nocache_headers();
		add_filter( 'x_redirect_by', static fn (): string => 'UX1 Studio Redirects' );
		wp_redirect( $target, $code ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- admin-defined address.
		exit;
	}
}
