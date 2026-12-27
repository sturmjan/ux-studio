<?php
/**
 * E-mail report of the statistics: tables and inline styles only, no external image or service.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats;

use UxStudio\Seo\Config;
use UxStudio\Seo\Queue;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Mail {

	public const JOB = 'stats_report';

	private const MAX_RECIPIENTS = 10;

	public static function register(): void {
		Queue::handler( self::JOB, array( self::class, 'job' ), 1 );
	}

	/** @return string[] Valid, unique addresses. */
	public static function recipients( array $list ): array {
		$out = array();
		foreach ( $list as $address ) {
			$address = trim( (string) $address );
			if ( '' !== $address && is_email( $address ) ) {
				$out[ strtolower( $address ) ] = $address;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_RECIPIENTS );
	}

	/** Weekly reports compare weeks, monthly ones 28 days. */
	public static function period(): int {
		return 'monthly' === Config::get( 'stats.report_frequency', 'off' ) ? 28 : 7;
	}

	public static function due( ?int $now = null ): bool {
		$frequency = (string) Config::get( 'stats.report_frequency', 'off' );
		if ( ! in_array( $frequency, array( 'weekly', 'monthly' ), true ) ) {
			return false;
		}
		$days = 'weekly' === $frequency ? 7 : 30;
		// An hour of slack, the daily event does not run at exactly the same time.
		return ( $now ?? time() ) - (int) State::get( 'last_report', 0 ) >= $days * 86400 - 3600;
	}

	public static function schedule_if_due(): void {
		if ( self::due() ) {
			Queue::push( self::JOB, 'all', array(), 600 );
		}
	}

	public static function subject(): string {
		/* translators: %s: site name. */
		return sprintf( __( 'Search statistics of %s', 'ux-studio' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
	}

	/** Whole HTML message, '' when there are no data yet. */
	public static function html( int $period ): string {
		$data = Reports::overview( $period );
		return empty( $data['empty'] ) ? self::render( $data ) : '';
	}

	/** @param array<string, mixed> $data Result of Reports::overview(). */
	public static function render( array $data ): string {
		$td    = 'padding:8px 10px;border-bottom:1px solid #e5e7eb;font:14px Arial,sans-serif;color:#111827;';
		$head  = 'padding:8px 10px;border-bottom:2px solid #d1d5db;font:bold 12px Arial,sans-serif;color:#4b5563;text-align:left;';
		$h2    = '<tr><td style="padding:24px 24px 8px;font:bold 16px Arial,sans-serif;color:#111827">%s</td></tr>';
		$table = '<tr><td style="padding:0 24px"><table role="presentation" width="100%%" cellpadding="0" cellspacing="0" style="border-collapse:collapse">%s</table></td></tr>';

		$cards  = '';
		$labels = array(
			'clicks'      => __( 'Clicks', 'ux-studio' ),
			'impressions' => __( 'Impressions', 'ux-studio' ),
			'ctr'         => __( 'Click-through rate', 'ux-studio' ),
			'position'    => __( 'Average position', 'ux-studio' ),
		);
		foreach ( $labels as $key => $label ) {
			$now   = (float) $data['current'][ $key ];
			$prev  = (float) $data['previous'][ $key ];
			$delta = round( $now - $prev, 2 );
			// Nothing to compare with: a dash, not the current value shown as growth.
			$known = $data['compare']['search'] ?? true;
			$delta = $known ? $delta : 0.0;
			// A lower position number is better.
			$good   = 'position' === $key ? $delta < 0 : $delta > 0;
			$color  = 0.0 === $delta ? '#6b7280' : ( $good ? '#15803d' : '#b91c1c' );
			$number = 'ctr' === $key || 'position' === $key ? number_format_i18n( $now, 'ctr' === $key ? 2 : 1 ) : number_format_i18n( $now );
			$cards .= '<td width="25%" style="padding:10px;border:1px solid #e5e7eb;text-align:center;font:12px Arial,sans-serif;color:#4b5563">' . esc_html( $label )
				. '<div style="font:bold 20px Arial,sans-serif;color:#111827;padding:6px 0">' . esc_html( $number . ( 'ctr' === $key ? ' %' : '' ) ) . '</div>'
				. '<div style="color:' . $color . '">' . esc_html( $known ? ( $delta > 0 ? '+' : '' ) . number_format_i18n( $delta, 'ctr' === $key || 'position' === $key ? 2 : 0 ) : '- (' . __( 'no data for the period before', 'ux-studio' ) . ')' ) . '</div></td>';
		}

		// Bars made of table cells: mail programs do not draw SVG.
		$current = array_values( array_filter( $data['series'], static fn ( array $p ): bool => $p['current'] ) );
		$max     = max( 1, ...array_merge( array( 0 ), array_column( $current, 'clicks' ) ) );
		$bars    = '';
		foreach ( $current as $point ) {
			$height = max( 1, (int) round( 80 * $point['clicks'] / $max ) );
			$bars  .= '<td valign="bottom" style="padding:0 1px;height:80px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td title="' . esc_attr( $point['day'] . ': ' . $point['clicks'] ) . '" style="height:' . $height . 'px;background:#2563eb;font-size:0;line-height:0">&nbsp;</td></tr></table></td>';
		}

		$known = $data['compare']['search'] ?? true;
		$list  = static function ( array $items, string $first ) use ( $td, $head, $table, $known ): string {
			$rows = '<tr><th style="' . $head . '">' . esc_html( $first ) . '</th><th style="' . $head . '">' . esc_html__( 'Clicks', 'ux-studio' ) . '</th><th style="' . $head . '">' . esc_html__( 'Change', 'ux-studio' ) . '</th></tr>';
			foreach ( $items as $item ) {
				$diff  = $item['clicks'] - $item['prev_clicks'];
				$rows .= '<tr><td style="' . $td . 'word-break:break-all">' . esc_html( $item['value'] ) . '</td><td style="' . $td . '">' . (int) $item['clicks'] . '</td><td style="' . $td . 'color:' . ( $diff < 0 ? '#b91c1c' : '#15803d' ) . '">' . ( $known ? ( $diff > 0 ? '+' : '' ) . (int) $diff : '-' ) . '</td></tr>';
			}
			if ( ! $items ) {
				$rows .= '<tr><td colspan="3" style="' . $td . '">' . esc_html__( 'Nothing to show.', 'ux-studio' ) . '</td></tr>';
			}
			return sprintf( $table, $rows );
		};

		/* translators: 1: first day, 2: last day. */
		$range = sprintf( __( '%1$s to %2$s, compared with the period before', 'ux-studio' ), $data['from'], $data['to'] );
		$body  = '<tr><td style="padding:24px 24px 4px;font:bold 20px Arial,sans-serif;color:#111827">' . esc_html( self::subject() ) . '</td></tr>'
			. '<tr><td style="padding:0 24px 16px;font:13px Arial,sans-serif;color:#4b5563">' . esc_html( $range ) . '</td></tr>'
			. '<tr><td style="padding:0 24px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>' . $cards . '</tr></table></td></tr>'
			. sprintf( $h2, esc_html__( 'Clicks per day', 'ux-studio' ) )
			. sprintf( $table, '<tr>' . $bars . '</tr>' )
			. sprintf( $h2, esc_html__( 'Winning pages', 'ux-studio' ) )
			. $list( $data['winners'], __( 'Page', 'ux-studio' ) )
			. sprintf( $h2, esc_html__( 'Losing pages', 'ux-studio' ) )
			. $list( $data['losers'], __( 'Page', 'ux-studio' ) )
			. '<tr><td style="padding:24px;font:12px Arial,sans-serif;color:#6b7280">' . esc_html__( 'Sent by UX1 Studio from data of Google Search Console.', 'ux-studio' ) . '</td></tr>';

		return '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body style="margin:0;background:#f3f4f6">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:16px">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff">' . $body . '</table>'
			. '</td></tr></table></body></html>';
	}

	/**
	 * @param string[] $to Addresses, validated here.
	 * @return true|WP_Error
	 */
	public static function send( array $to ) {
		$to = self::recipients( $to );
		if ( ! $to ) {
			return new WP_Error( 'uxstudio_seo_no_recipient', __( 'No valid e-mail address.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$html = self::html( self::period() );
		if ( '' === $html ) {
			return new WP_Error( 'uxstudio_seo_no_data', __( 'There are no statistics to report yet.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		$ok = true;
		// One message each, so recipients do not see each other.
		foreach ( $to as $address ) {
			$ok = wp_mail( $address, self::subject(), $html, array( 'Content-Type: text/html; charset=UTF-8' ) ) && $ok;
		}
		return $ok ? true : new WP_Error( 'uxstudio_seo_mail', __( 'WordPress could not send the e-mail. Check the mail settings of the site.', 'ux-studio' ), array( 'status' => 502 ) );
	}

	public static function job(): bool {
		if ( ! self::due() ) {
			return true;
		}
		// Marked first: a failing mail server must not make the report repeat every few minutes.
		State::set( 'last_report', time() );
		$result = self::send( (array) Config::get( 'stats.report_recipients', array() ) );
		if ( is_wp_error( $result ) ) {
			State::error( 'report', $result->get_error_message() );
		}
		return true;
	}
}
