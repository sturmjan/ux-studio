<?php
/**
 * Recency of search results: date line for the model, boost of newer posts, "newest first" ordering.
 *
 * Pure logic (no database), so it can be tested without WordPress - see tests/ai-recency.php.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

defined( 'ABSPATH' ) || exit;

final class ContentRecency {

	public const LEVEL_OFF    = 'off';
	public const LEVEL_NORMAL = 'normal';
	public const LEVEL_STRONG = 'strong';

	/** A result older than this is flagged as possibly out of date (the prompt tells the model to warn). */
	public const STALE_DAYS = 14;

	/** "One season": with newest=true dated results older than this are dropped when a newer one exists. */
	public const SEASON_DAYS = 365;

	/**
	 * Boost of a fresh result and factor of one older than a year, per level.
	 *
	 * @return array{0:float,1:float}
	 */
	public static function factors( string $level ): array {
		switch ( $level ) {
			case self::LEVEL_STRONG:
				return array( 2.0, 0.6 );
			case self::LEVEL_OFF:
				return array( 1.0, 1.0 );
			default:
				return array( 1.5, 0.8 );
		}
	}

	/** Pages are reference material, not news: no date, no boost. */
	public static function is_dated_type( string $post_type ): bool {
		$undated = (array) apply_filters( 'uxstudio_ai_assistant_undated_post_types', array( 'page', 'listing' ) );
		return ! in_array( $post_type, $undated, true );
	}

	public static function age_days( string $mysql_date, int $now ): ?float {
		$ts = '' === $mysql_date ? 0 : (int) strtotime( $mysql_date );
		return $ts > 0 ? max( 0, $now - $ts ) / 86400 : null;
	}

	/** "2. 12. 2026" for Czech sites, the site's own date format otherwise. */
	public static function format_date( string $mysql_date ): string {
		$ts = strtotime( $mysql_date );
		if ( ! $ts ) {
			return '';
		}
		$format = 0 === strpos( get_locale(), 'cs' ) ? 'j. n. Y' : (string) get_option( 'date_format', 'Y-m-d' );
		return wp_date( $format, $ts );
	}

	/** First line for the model: "Publikováno 2. 12. 2026" (+ the edit date when it differs), empty for pages. */
	public static function date_line( string $post_type, string $post_date, string $post_modified, ?string $valid_until = null, ?int $now = null ): string {
		if ( '' === $post_date || ! self::is_dated_type( $post_type ) ) {
			return '';
		}
		$cs   = 0 === strpos( get_locale(), 'cs' );
		$line = ( $cs ? 'Publikováno ' : 'Published ' ) . self::format_date( $post_date );
		$mod  = self::format_date( $post_modified );
		if ( '' !== $mod && substr( $post_modified, 0, 10 ) !== substr( $post_date, 0, 10 ) ) {
			$line .= ( $cs ? ', upraveno ' : ', updated ' ) . $mod;
		}
		if ( null !== $valid_until && '' !== $valid_until ) {
			$until = self::format_date( $valid_until );
			if ( self::is_expired( $valid_until, $now ?? (int) current_time( 'timestamp' ) ) ) {
				$line .= $cs ? " - UPLYNULO (platilo do {$until}, už neplatí)" : " - EXPIRED (was valid until {$until}, no longer applies)";
			} else {
				$line .= ( $cs ? ', platí do ' : ', valid until ' ) . $until;
			}
		}
		return $line;
	}

	/** True when the last day a post applies (Y-m-d) lies before today. */
	public static function is_expired( ?string $valid_until, int $now ): bool {
		if ( null === $valid_until || '' === $valid_until ) {
			return false;
		}
		$end = strtotime( substr( $valid_until, 0, 10 ) . ' 23:59:59' );
		return $end && $end < $now;
	}

	/**
	 * The last day a news post applies (Y-m-d), or null. In this order: the field "uxstudio_ai_valid_until" ($meta,
	 * Y-m-d), else the latest date or range found in the TITLE and the FIRST PARAGRAPH of the text ("5.-6.12.",
	 * "5. 12.", "5. 12. - 6. 12. 2026", "od 5.12. do 6.12.", "do 6. 12."; "od 5. 12." alone is a start and is not
	 * counted). A date without a year takes the year of the post (the next one when that would put it a month
	 * before the post, so "10.-11.1." of a December post is January).
	 */
	public static function valid_until( string $title, string $content, string $meta, string $post_date ): ?string {
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', trim( $meta ), $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return $m[1] . '-' . $m[2] . '-' . $m[3];
		}

		$found = array();
		$year  = (int) substr( $post_date, 0, 4 );
		$add   = static function ( int $d, int $mo, int $y ) use ( &$found, $year, $post_date ): void {
			$explicit = $y > 0;
			$y        = $explicit ? $y : $year;
			if ( $y < 2000 || ! checkdate( $mo, $d, $y ) ) {
				return;
			}
			$date = sprintf( '%04d-%02d-%02d', $y, $mo, $d );
			if ( ! $explicit && '' !== $post_date && strtotime( $date ) < strtotime( substr( $post_date, 0, 10 ) ) - 30 * 86400 ) {
				$date = sprintf( '%04d-%02d-%02d', $y + 1, $mo, $d );
				if ( ! checkdate( $mo, $d, $y + 1 ) ) {
					return;
				}
			}
			$found[] = $date;
		};

		// The title and the first paragraph of the text (not the whole page: a price list is full of dates). The
		// lead is usually where "(5.-6.12.)" stands.
		$lead = '';
		foreach ( preg_split( '/\R/u', $content ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' !== $line && 0 !== strpos( $line, '#' ) ) {
				$lead = mb_substr( $line, 0, 500 );
				break;
			}
		}
		$title = $title . "\n" . $lead;

		$title = (string) preg_replace( '/[\x{2013}\x{2014}]/u', '-', $title );
		// "od 1. 12." (from) says when it starts, not when it ends.
		$title = (string) preg_replace( '/\bod\s+\d{1,2}\.\s*\d{1,2}\.(?:\s*\d{4})?/ui', ' ', $title );
		// "5.-6.12." / "5. - 6. 12. 2026" - the month (and year) is shared.
		if ( preg_match_all( '/(\d{1,2})\.\s*-\s*(\d{1,2})\.\s*(\d{1,2})\.(?:\s*(\d{4}))?/u', $title, $ranges, PREG_SET_ORDER ) ) {
			foreach ( $ranges as $r ) {
				$add( (int) $r[2], (int) $r[3], (int) ( $r[4] ?? 0 ) );
			}
		}
		// Full dates "5.12." / "5. 12. 2026" (also both ends of "5.12.-6.12.").
		if ( preg_match_all( '/(?<!\d)(\d{1,2})\.\s*(\d{1,2})\.(?:\s*(\d{4}))?/u', $title, $dates, PREG_SET_ORDER ) ) {
			foreach ( $dates as $d ) {
				$add( (int) $d[1], (int) $d[2], (int) ( $d[3] ?? 0 ) );
			}
		}
		if ( empty( $found ) ) {
			return null;
		}
		rsort( $found );
		return $found[0];
	}

	/**
	 * The one newest post of the topic: among dated rows of the last $days days the best match (score in
	 * 'relevance'), a tie goes to the newer one. When nothing is that fresh, the newest dated row (its date tells the
	 * model it is old). A current post is preferred, but an expired recent one is never lost: it beats an old current one and goes along (marked) when it is newer than the pick.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows with post_type, post_date, relevance, optional valid_until.
	 * @return array<int, array<string, mixed>> Zero or one row.
	 */
	public static function latest_of_topic( array $rows, int $now, int $days = 60 ): array {
		$dated = array();
		foreach ( $rows as $row ) {
			$age = self::is_dated_type( (string) ( $row['post_type'] ?? '' ) ) ? self::age_days( (string) ( $row['post_date'] ?? '' ), $now ) : null;
			if ( null !== $age ) {
				$row['_age'] = $age;
				$dated[]     = $row;
			}
		}
		if ( empty( $dated ) ) {
			return array_slice( $rows, 0, 1 );
		}
		$expired_of = static fn( array $r ): bool => self::is_expired( isset( $r['valid_until'] ) ? (string) $r['valid_until'] : null, $now );
		$recent     = array_values( array_filter( $dated, static fn( array $r ): bool => $r['_age'] <= $days ) );
		$live       = array_values( array_filter( $recent, static fn( array $r ): bool => ! $expired_of( $r ) ) );
		// A current post of the last $days days is preferred; when there is none, an expired recent post still beats an
		// old current one (it is the newest word on the topic and says UPLYNULO), and only then the newest of all.
		$pool = ! empty( $live ) ? $live : $recent;
		if ( ! empty( $pool ) ) {
			usort( $pool, static fn( array $a, array $b ): int => ( (float) ( $b['relevance'] ?? 0 ) <=> (float) ( $a['relevance'] ?? 0 ) ) ?: ( $a['_age'] <=> $b['_age'] ) );
		} else {
			$pool = $dated;
			usort( $pool, static fn( array $a, array $b ): int => $a['_age'] <=> $b['_age'] );
		}
		$pick = $pool[0];
		$out  = array( $pick );
		// The expired post that is newer than the pick goes along (marked), so the model knows what already ended.
		if ( ! $expired_of( $pick ) ) {
			$newer = array_values( array_filter( $recent, static fn( array $r ): bool => $expired_of( $r ) && $r['_age'] < $pick['_age'] ) );
			if ( ! empty( $newer ) ) {
				usort( $newer, static fn( array $a, array $b ): int => ( (float) ( $b['relevance'] ?? 0 ) <=> (float) ( $a['relevance'] ?? 0 ) ) ?: ( $a['_age'] <=> $b['_age'] ) );
				$out[] = $newer[0];
			}
		}
		foreach ( $out as $i => $row ) {
			unset( $out[ $i ]['_age'] );
		}
		return $out;
	}

	/** "Aktualizováno 2. 12. 2026" for FAQ and knowledge-base entries (no post type, always dated). */
	public static function updated_line( string $mysql_date ): string {
		$formatted = self::format_date( $mysql_date );
		if ( '' === $formatted ) {
			return '';
		}
		return ( 0 === strpos( get_locale(), 'cs' ) ? 'Aktualizováno ' : 'Updated ' ) . $formatted;
	}

	/**
	 * Re-ranks search rows. Dated types get a boost for newer posts and a push down once older than a year
	 * (strength by $level); pages are untouched. With $newest the dated rows go strictly newest first, pages after
	 * them, and dated rows older than a season are dropped as long as a newer one remains.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows with post_type, post_date and (optional) relevance.
	 * @return array<int, array<string, mixed>>
	 */
	public static function rank( array $rows, bool $newest, string $level, int $now ): array {
		if ( count( $rows ) < 2 ) {
			return $rows;
		}
		list( $fresh, $old ) = self::factors( $level );

		$max_rel = 0.0;
		foreach ( $rows as $row ) {
			$max_rel = max( $max_rel, (float) ( $row['relevance'] ?? 0 ) );
		}

		$meta = array();
		foreach ( $rows as $i => $row ) {
			$dated = self::is_dated_type( (string) ( $row['post_type'] ?? '' ) );
			$age   = $dated ? self::age_days( (string) ( $row['post_date'] ?? '' ), $now ) : null;
			$base  = isset( $row['relevance'] ) && $max_rel > 0 ? (float) $row['relevance'] / $max_rel : 0.4; // LIKE hits have no score.
			$boost = 1.0;
			if ( null !== $age ) {
				$boost = $age <= self::SEASON_DAYS ? $fresh - ( $fresh - 1.0 ) * ( $age / self::SEASON_DAYS ) : $old;
			}
			$expired    = self::is_expired( isset( $row['valid_until'] ) ? (string) $row['valid_until'] : null, $now );
			$meta[ $i ] = array(
				'dated'   => $dated && null !== $age,
				'age'     => $age,
				'expired' => $expired,
				'score'   => $base * $boost * ( $expired ? 0.4 : 1.0 ),
			);
		}

		$order = array_keys( $rows );
		if ( $newest ) {
			$has_recent = false;
			foreach ( $meta as $m ) {
				if ( $m['dated'] && $m['age'] <= self::SEASON_DAYS ) {
					$has_recent = true;
					break;
				}
			}
			if ( $has_recent ) {
				$order = array_values(
					array_filter(
						$order,
						static function ( $i ) use ( $meta ): bool {
							return ! ( $meta[ $i ]['dated'] && $meta[ $i ]['age'] > self::SEASON_DAYS );
						}
					)
				);
			}
		}

		usort(
			$order,
			static function ( $a, $b ) use ( $meta, $newest ): int {
				if ( $newest ) {
					if ( $meta[ $a ]['dated'] !== $meta[ $b ]['dated'] ) {
						return $meta[ $a ]['dated'] ? -1 : 1;
					}
					// Newest first, expired or not: an ended post is still the newest word and carries UPLYNULO.
					if ( $meta[ $a ]['dated'] && $meta[ $a ]['age'] !== $meta[ $b ]['age'] ) {
						return $meta[ $a ]['age'] <=> $meta[ $b ]['age'];
					}
				}
				return ( $meta[ $b ]['score'] <=> $meta[ $a ]['score'] ) ?: ( $a <=> $b );
			}
		);

		$out  = array();
		$seen = array();
		foreach ( $order as $i ) {
			// "What events are coming": a recurring event is stored as several copies with one title; five copies of
			// the same row push every other event out of the limit. In newest mode the first (newest) copy stands.
			if ( $newest && ! empty( $meta[ $i ]['dated'] ) && ! empty( $rows[ $i ]['post_title'] ) ) {
				$key = mb_strtolower( trim( (string) $rows[ $i ]['post_title'] ) );
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
			}
			$out[] = $rows[ $i ];
		}
		return $out;
	}

	/**
	 * Reduces a tool result row to a record of what the answer was built from: title, address, date, whether the
	 * source may be out of date. Stored with the assistant message (admin sees which post the chat used).
	 *
	 * @param array<string, mixed> $item Result item as sent to the model (title, url, date).
	 * @return array<string, mixed>
	 */
	public static function source_record( array $item, int $now ): array {
		$date = (string) ( $item['date'] ?? '' );
		$age  = '' !== $date ? self::age_days( $date, $now ) : null;
		$expired = ! empty( $item['expired'] );
		return array(
			'title'   => (string) ( $item['title'] ?? '' ),
			'url'     => (string) ( $item['url'] ?? '' ),
			'date'    => $date,
			'dated'   => isset( $item['type'] ) && '' !== $date,
			'expired' => $expired,
			'stale'   => $expired || ( isset( $item['type'] ) && null !== $age && $age > self::STALE_DAYS ),
		);
	}

	/**
	 * Which of the results an answer was built from are worth showing as its sources. The model looks at several
	 * candidates and uses one; listing all of them (four old posts next to the one that answered) misleads the admin.
	 * Rule: when any current post (dated, not older than STALE_DAYS, not expired) is among them, only the current ones
	 * are shown; older ones only when no current one exists. The same title is one entry (the newest). At most $max.
	 *
	 * @param array<int, array<string, mixed>> $sources Records of source_record(), best match first.
	 * @return array<int, array<string, mixed>>
	 */
	public static function select_sources( array $sources, int $max = 3 ): array {
		$by_title = array();
		foreach ( $sources as $source ) {
			$key = mb_strtolower( trim( (string) ( $source['title'] ?? '' ) ) );
			if ( '' === $key ) {
				$key = (string) ( $source['url'] ?? '' );
			}
			if ( ! isset( $by_title[ $key ] ) || (string) ( $source['date'] ?? '' ) > (string) ( $by_title[ $key ]['date'] ?? '' ) ) {
				$by_title[ $key ] = $source;
			}
		}
		$unique  = array_values( $by_title );
		$current = array_values( array_filter( $unique, static fn( array $s ): bool => ! empty( $s['dated'] ) && empty( $s['stale'] ) ) );
		$pool    = ! empty( $current ) ? $current : $unique;
		return array_slice( $pool, 0, max( 1, $max ) );
	}
}
