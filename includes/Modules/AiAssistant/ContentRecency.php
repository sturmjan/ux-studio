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
	public static function date_line( string $post_type, string $post_date, string $post_modified ): string {
		if ( '' === $post_date || ! self::is_dated_type( $post_type ) ) {
			return '';
		}
		$cs   = 0 === strpos( get_locale(), 'cs' );
		$line = ( $cs ? 'Publikováno ' : 'Published ' ) . self::format_date( $post_date );
		$mod  = self::format_date( $post_modified );
		if ( '' !== $mod && substr( $post_modified, 0, 10 ) !== substr( $post_date, 0, 10 ) ) {
			$line .= ( $cs ? ', upraveno ' : ', updated ' ) . $mod;
		}
		return $line;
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
			$meta[ $i ] = array(
				'dated' => $dated && null !== $age,
				'age'   => $age,
				'score' => $base * $boost,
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
					if ( $meta[ $a ]['dated'] && $meta[ $a ]['age'] !== $meta[ $b ]['age'] ) {
						return $meta[ $a ]['age'] <=> $meta[ $b ]['age'];
					}
				}
				return ( $meta[ $b ]['score'] <=> $meta[ $a ]['score'] ) ?: ( $a <=> $b );
			}
		);

		$out = array();
		foreach ( $order as $i ) {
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
		return array(
			'title' => (string) ( $item['title'] ?? '' ),
			'url'   => (string) ( $item['url'] ?? '' ),
			'date'  => $date,
			'stale' => isset( $item['type'] ) && null !== $age && $age > self::STALE_DAYS,
		);
	}
}
