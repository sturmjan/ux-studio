<?php
/**
 * CSP guidance: tell the administrator when to take the next step, and when
 * Enforce blocks something new.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\SecurityOptimization;

defined( 'ABSPATH' ) || exit;

/**
 * Nothing here ever changes the mode. It only notices that
 *  - the inventory looks complete (next step: Policy test),
 *  - the test ran clean (next step: Enforce; same conditions as CspGate),
 *  - Enforce blocked a source it has not told anybody about.
 */
final class CspGuidance {

	/** Inventory: minimum running time and the quiet period without a new source. */
	public const MIN_DAYS   = 14;
	public const QUIET_DAYS = 7;

	/** A busy site may never go quiet - ask for a review after this long anyway. */
	public const MAX_DAYS = 30;

	/** A blocked source needs this many distinct visitors before it is reported. */
	private const MIN_REPORTERS = 2;

	private const BLOCKED_DIRECTIVES = array( 'script-src', 'connect-src', 'frame-src', 'worker-src', 'form-action' );

	private const OPTION = 'uxstudio_csp_guidance';

	/** Blocked-source e-mail at most this often. */
	private const BLOCKED_WINDOW = 6 * HOUR_IN_SECONDS;

	/**
	 * Has the inventory stopped finding new things?
	 *
	 * Sources of one service (or one registrable domain) used for the same
	 * purpose count once: a.clarity.ms and b.clarity.ms are not two findings.
	 *
	 * @param array<int,array<string,mixed>> $rows  Presented inventory rows.
	 * @param int                            $since Start of the inventory.
	 * @param int                            $now   Current time.
	 * @return array{ready:bool,quiet:bool,days:int,quiet_days:int,groups:int}
	 */
	public static function inventory_progress( array $rows, int $since, int $now ): array {
		$first = array();
		foreach ( $rows as $row ) {
			$service = (string) ( $row['service'] ?? '' );
			$key     = (string) $row['directive'] . ' ' . ( '' !== $service ? $service : CspRisk::registrable_domain( (string) $row['blocked_host'] ) );
			$seen    = (int) strtotime( (string) $row['first_seen'] . ' UTC' );

			$first[ $key ] = isset( $first[ $key ] ) ? min( $first[ $key ], $seen ) : $seen;
		}

		// Even a source seen once counts: the audit allows a reported source for a
		// day, so hits say little, and a rarely used payment gateway must not be
		// called "nothing new". A noisy site is covered by MAX_DAYS.
		$groups = count( $first );
		$newest = max( array_merge( array( $since ), array_values( $first ) ) );

		$days       = $since > 0 ? (int) floor( ( $now - $since ) / DAY_IN_SECONDS ) : 0;
		$quiet_days = $since > 0 ? (int) floor( ( $now - $newest ) / DAY_IN_SECONDS ) : 0;
		$quiet      = $quiet_days >= self::QUIET_DAYS;

		return array(
			'ready'      => $groups > 0 && $days >= self::MIN_DAYS && ( $quiet || $days >= self::MAX_DAYS ),
			'quiet'      => $quiet,
			'days'       => $days,
			'quiet_days' => $quiet_days,
			'groups'     => $groups,
		);
	}

	/**
	 * Rows Enforce is blocking for real visitors and the policy still does not
	 * allow. High-risk rows are included: their own e-mail (CspMaintenance) goes
	 * out only when a source is seen for the first time.
	 *
	 * @param array<int,array<string,mixed>> $rows    Presented inventory rows.
	 * @param int                            $since   Start of Enforce.
	 * @param callable(string,string):bool   $allowed Does the policy allow (directive, host) by now?
	 * @return array<int,array<string,mixed>>
	 */
	public static function blocked_rows( array $rows, int $since, callable $allowed ): array {
		return array_values(
			array_filter(
				$rows,
				static fn( array $row ): bool => 'open' === $row['status']
					&& 'e' === ( $row['policy_last'] ?? '' )
					&& (int) strtotime( (string) ( $row['candidate_seen'] ?? '' ) . ' UTC' ) >= $since
					&& in_array( $row['directive'], self::BLOCKED_DIRECTIVES, true )
					&& '' !== (string) $row['source']
					&& (int) $row['reporters'] >= self::MIN_REPORTERS
					&& ( 1 === preg_match( '#^wss?:#i', (string) $row['source'] ) || ! $allowed( (string) $row['directive'], (string) $row['blocked_host'] ) )
			)
		);
	}

	/**
	 * What the dashboard widget and the CSP tab should say right now.
	 *
	 * @return array{stage:string,days:int,quiet:bool,blocked:array<int,array<string,mixed>>,url:string}
	 */
	public static function current(): array {
		$settings = (array) get_option( 'uxstudio_security_optimization', array() );
		$mode     = (string) ( $settings['csp_mode'] ?? 'off' );
		$state    = CspPolicy::state();
		$out      = array(
			'stage'   => '',
			'days'    => $state['since'] > 0 ? (int) floor( ( time() - $state['since'] ) / DAY_IN_SECONDS ) : 0,
			'quiet'   => true,
			'blocked' => array(),
			'url'     => self::url(),
		);
		if ( CspPolicy::disabled_by_constant() || $mode !== $state['mode'] || $state['since'] <= 0 ) {
			return $out;
		}

		if ( 'audit' === $mode ) {
			$progress = self::inventory_progress( self::rows(), $state['since'], time() );
			if ( $progress['ready'] ) {
				$out['stage'] = 'inventory';
				$out['quiet'] = $progress['quiet'];
				$out['url']   = self::url( 'report-only' );
			}
		} elseif ( 'report-only' === $mode && CspGate::ready() ) {
			$out['stage'] = 'enforce';
			$out['url']   = self::url( 'enforce' );
		} elseif ( 'enforce' === $mode ) {
			$policy  = new CspPolicy(
				static function ( string $key, $fallback = null ) use ( $settings ) {
					return $settings[ $key ] ?? $fallback;
				}
			);
			$blocked = self::blocked_rows( self::rows(), $state['since'], array( $policy, 'candidate_allows' ) );
			if ( ! empty( $blocked ) ) {
				$out['stage']   = 'blocked';
				$out['blocked'] = $blocked;
			}
		}
		return $out;
	}

	/**
	 * Hourly: e-mail a finished stage once per mode period, and each newly
	 * blocked source once.
	 */
	public static function run(): void {
		$current = self::current();
		if ( '' === $current['stage'] ) {
			return;
		}

		$since = CspPolicy::state()['since'];
		$sent  = (array) get_option( self::OPTION, array() );
		if ( (int) ( $sent['since'] ?? -1 ) !== $since ) {
			$sent = array(
				'since'      => $since,
				'stages'     => array(),
				'blocked'    => array(),
				'blocked_at' => 0,
			);
		}

		$rows = array();
		if ( 'blocked' === $current['stage'] ) {
			$rows = array_values( array_filter( $current['blocked'], static fn( array $row ): bool => ! in_array( $row['id'], (array) $sent['blocked'], true ) ) );
			$rows = array_slice( $rows, 0, CspMaintenance::MAIL_ROWS );
			if ( empty( $rows ) || time() - (int) $sent['blocked_at'] < self::BLOCKED_WINDOW ) {
				return;
			}
		} elseif ( in_array( $current['stage'], (array) $sent['stages'], true ) ) {
			return;
		}

		$message = self::message( $current );
		if ( ! CspMaintenance::mail( $message['subject'], $message['paragraphs'], $rows, $current['url'], $message['button'] ) ) {
			return; // Try again next hour.
		}

		if ( 'blocked' === $current['stage'] ) {
			$sent['blocked']    = array_merge( (array) $sent['blocked'], array_column( $rows, 'id' ) );
			$sent['blocked_at'] = time();
		} else {
			$sent['stages'][] = $current['stage'];
		}
		update_option( self::OPTION, $sent, false );
	}

	/**
	 * Texts shared by the e-mail and the widget.
	 *
	 * @param array{stage:string,days:int,quiet:bool} $current See current().
	 * @return array{subject:string,title:string,paragraphs:array<int,string>,button:string}
	 */
	public static function message( array $current ): array {
		$site = (string) get_bloginfo( 'name' );

		switch ( $current['stage'] ) {
			case 'inventory':
				return array(
					/* translators: %s: site name */
					'subject'    => sprintf( __( '[%s] CSP: the list of sources is ready for your review', 'ux-studio' ), $site ),
					'title'      => __( 'The list of sources is ready for review', 'ux-studio' ),
					'paragraphs' => array(
						$current['quiet']
							/* translators: 1: days the inventory has run, 2: days without a new source */
							? sprintf( __( 'We have been watching what the website loads for %1$d days and nothing new has appeared for at least %2$d days, so the list is very likely complete.', 'ux-studio' ), $current['days'], self::QUIET_DAYS )
							/* translators: %d: days the inventory has run */
							: sprintf( __( 'We have been watching what the website loads for %d days. New sources still appear now and then, but the main ones are known, so it is time to review the list.', 'ux-studio' ), $current['days'] ),
						__( 'Next step: review the list, approve what belongs to the website ("Approve all safe" helps) and switch to Policy test.', 'ux-studio' ),
						__( 'What happens then: still nothing is blocked. Browsers only report what blocking would stop. After at least 7 days without such a report you will get another message.', 'ux-studio' ),
						__( 'Risk of this step: none for visitors.', 'ux-studio' ),
					),
					'button'     => __( 'Review and start the test', 'ux-studio' ),
				);

			case 'enforce':
				return array(
					/* translators: %s: site name */
					'subject'    => sprintf( __( '[%s] CSP: you can turn blocking on', 'ux-studio' ), $site ),
					'title'      => __( 'The test passed - you can turn blocking on', 'ux-studio' ),
					'paragraphs' => array(
						/* translators: %d: days the policy test has run */
						sprintf( __( 'The policy has been tested for %d days. In the last 7 days no visitor reported anything that blocking would stop, so problems are not expected.', 'ux-studio' ), $current['days'] ),
						__( 'What happens after turning it on: the browser loads scripts, frames and data connections only from the approved sources. A script injected by an attacker from another address is stopped.', 'ux-studio' ),
						__( 'Risks: something used rarely and therefore not seen yet (a payment method, a form, a seasonal widget), or a service or plugin you add later, is blocked until you approve its source.', 'ux-studio' ),
						__( 'Safety net: if several new scripts are blocked within the first 72 hours, CSP returns to the test mode by itself (when that setting is on). You can switch back at any time, or add UXSTUDIO_CSP_DISABLE to wp-config.php. You will be told about newly blocked scripts.', 'ux-studio' ),
					),
					'button'     => __( 'Turn blocking on', 'ux-studio' ),
				);

			default:
				return array(
					/* translators: %s: site name */
					'subject'    => sprintf( __( '[%s] CSP blocked a new source - please check it', 'ux-studio' ), $site ),
					'title'      => __( 'A new source was blocked - please check it', 'ux-studio' ),
					'paragraphs' => array(
						__( 'Visitors\' browsers tried to load a source that is not approved, and it was blocked.', 'ux-studio' ),
						__( 'If you or your web developer added it (new plugin, chat, analytics, payment), approve it in the list and it will work again.', 'ux-studio' ),
						__( 'If nobody added it, treat it as a possible hack: do not approve it. Check recently changed plugins, theme files, tag manager and administrator accounts, remove the injected code, update everything and change passwords.', 'ux-studio' ),
					),
					'button'     => __( 'Check the blocked source', 'ux-studio' ),
				);
		}
	}

	/**
	 * CSP tab; with $next the mode dialog opens (the change still has to be
	 * confirmed). The query argument survives the login redirect, the hash
	 * does not.
	 */
	public static function url( string $next = '' ): string {
		$query = '' === $next ? '' : '&uxs_csp_next=' . rawurlencode( $next );
		return admin_url( 'admin.php?page=ux-studio' . $query . '#/module?id=security-optimization&tab=csp' );
	}

	/**
	 * A visitor of the e-mail link who had to log in first arrives without
	 * the hash part of the address - put it back before the app reads it.
	 */
	public static function restore_deep_link(): void {
		if ( ! isset( $_GET['uxs_csp_next'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		echo '<script>if(!location.hash){location.hash="#/module?id=security-optimization&tab=csp";}</script>';
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows(): array {
		return CspLogger::get_violations(
			array(
				'orderby'  => 'last_seen',
				'per_page' => 500,
			)
		);
	}
}
