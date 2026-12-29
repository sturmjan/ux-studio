<?php
/**
 * Sender name of outgoing e-mail.
 *
 * @package UxStudio
 */

namespace UxStudio\Core;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress signs every message "WordPress" unless somebody says otherwise. Replace that one default with the name of
 * the site. A name chosen by a form action, the SMTP module or another plugin stays as it is.
 */
final class MailSender {

	/**
	 * Hooked late: after the SMTP module (999) and other plugins have had their say.
	 */
	public static function register(): void {
		add_filter( 'wp_mail_from_name', array( self::class, 'from_name' ), 1000 );
	}

	/**
	 * @param mixed $name Sender name so far.
	 */
	public static function from_name( $name ): string {
		$name = (string) $name;
		if ( '' !== $name && 'WordPress' !== $name ) {
			return $name;
		}
		$site = self::site_name();
		return '' !== $site ? $site : $name;
	}

	/**
	 * Site name as plain text, safe for a mail header ("" when the site has none).
	 */
	public static function site_name(): string {
		$name = wp_specialchars_decode( (string) get_option( 'blogname', '' ), ENT_QUOTES );
		return trim( (string) preg_replace( '/[\r\n"<>]+/', ' ', $name ) );
	}
}
