<?php
/**
 * Closing a form: opening date, closing date, response limit and the message shown instead of the form.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\Forms;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The rules live in the form settings under `closing`. They are enforced on the server twice: when the form is drawn
 * (Module::render_shortcode()) and again when it is submitted (Submissions::submit()), so a cached page or a direct
 * POST cannot get through. Dates are whole days in the time zone of the site, both ends included.
 */
final class Availability {

	public const NOT_OPEN = 'not_open';
	public const ENDED    = 'ended';
	public const FULL     = 'full';

	/** Seconds a submission waits for its turn on a form with a response limit. */
	private const LOCK_TIMEOUT = 10;

	/**
	 * @param mixed $raw Raw `closing` settings.
	 * @return array{opens_on:string,closes_on:string,limit:int|null,message:string}
	 */
	public static function sanitize( $raw ): array {
		$raw   = is_array( $raw ) ? $raw : array();
		$limit = $raw['limit'] ?? null;
		return array(
			'opens_on'  => self::sanitize_date( $raw['opens_on'] ?? '' ),
			'closes_on' => self::sanitize_date( $raw['closes_on'] ?? '' ),
			'limit'     => is_numeric( $limit ) && (int) $limit > 0 ? min( 1000000, (int) $limit ) : null,
			'message'   => mb_substr( sanitize_textarea_field( (string) ( $raw['message'] ?? '' ) ), 0, 1000 ),
		);
	}

	/**
	 * @param mixed $value Raw date.
	 * @return string Y-m-d, or '' when it is not a real date.
	 */
	private static function sanitize_date( $value ): string {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return '';
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $value : '';
	}

	/**
	 * @param array $form Full form array (id, settings).
	 * @return string '' when the form takes responses, else one of the class constants.
	 */
	public static function state( array $form ): string {
		$rules = self::sanitize( $form['settings']['closing'] ?? null );
		$today = current_time( 'Y-m-d' ); // Site time zone; Y-m-d strings compare in date order.

		if ( '' !== $rules['opens_on'] && $today < $rules['opens_on'] ) {
			return self::NOT_OPEN;
		}
		if ( '' !== $rules['closes_on'] && $today > $rules['closes_on'] ) {
			return self::ENDED;
		}
		if ( null !== $rules['limit'] && self::received_count( (int) $form['id'] ) >= $rules['limit'] ) {
			return self::FULL;
		}
		return '';
	}

	/** Responses that take up a place: everything stored except spam and trash. */
	public static function received_count( int $form_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}uxstudio_form_submissions WHERE form_id = %d AND status NOT IN ('spam','trash')", $form_id )
		);
	}

	/** Plain text: the form's own message, else a default for the state. */
	public static function message( array $form, string $state ): string {
		$custom = trim( self::sanitize( $form['settings']['closing'] ?? null )['message'] );
		if ( '' !== $custom ) {
			return $custom;
		}
		return self::NOT_OPEN === $state
			? __( 'This form is not open yet.', 'ux-studio' )
			: __( 'This form is closed.', 'ux-studio' );
	}

	public static function error( array $form, string $state ): WP_Error {
		return new WP_Error( 'uxstudio_forms_closed', self::message( $form, $state ), array( 'status' => 403 ) );
	}

	/** What the page shows instead of the form. Page caches are told to keep out, the form may open (again) any time. */
	public static function closed_html( array $form, string $state ): string {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		do_action( 'litespeed_control_set_nocache', 'uxstudio form closed' );

		return '<div class="uxs-form-closed" role="status" style="padding:14px 18px;border:1px solid #e5e7eb;border-radius:8px;background:#f9fafb;color:#374151;">'
			. nl2br( esc_html( self::message( $form, $state ) ) )
			. '</div>';
	}

	/**
	 * Takes the form's turn before a response is stored, so two requests arriving together cannot both take the last
	 * place: a database lock held around "count, then insert". Forms without a limit need none.
	 *
	 * @return string|WP_Error Lock name to hand to release() ('' = no lock needed), or why nothing may be stored.
	 */
	public static function reserve( array $form ) {
		if ( null === self::sanitize( $form['settings']['closing'] ?? null )['limit'] ) {
			return '';
		}

		global $wpdb;
		// Lock names are server-wide and limited to 64 characters.
		$lock = 'uxs_form_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . (int) $form['id'] );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) ) ) {
			return new WP_Error( 'uxstudio_forms_busy', __( 'The form is busy right now, please try again in a moment.', 'ux-studio' ), array( 'status' => 503 ) );
		}

		$state = self::state( $form );
		if ( '' !== $state ) {
			self::release( $lock );
			return self::error( $form, $state );
		}
		return $lock;
	}

	public static function release( string $lock ): void {
		if ( '' === $lock ) {
			return;
		}
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}
