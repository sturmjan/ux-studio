<?php
/**
 * Turns the model's search query into what the search can use: keywords without stop words and time words, each with
 * its synonyms from the site's own vocabulary, as word stems; and scores a result by how many of the keywords it holds.
 *
 * Pure logic (no database), tested in tests/ai-query.php.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

defined( 'ABSPATH' ) || exit;

final class QueryPlanner {

	/** Words that say nothing about the topic (compared without diacritics). */
	private const STOP = array(
		'a', 'ale', 'aby', 'ani', 'ano', 'ne', 'co', 'coz', 'jak', 'jaka', 'jake', 'jaky', 'jaci', 'ktery', 'ktera', 'ktere', 'kde', 'kdy', 'kam', 'proc',
		'kolik', 'kolika', 'do', 'od', 'na', 'po', 'pro', 'pri', 'pod', 'nad', 'za', 'ze', 'se', 'si', 's', 'v', 've', 'z', 'k', 'ke', 'o', 'u', 'i',
		'je', 'jsou', 'jsem', 'jsme', 'jste', 'byl', 'byla', 'bylo', 'byt', 'bude', 'budou', 'neni', 'nejsou', 'ma', 'maji', 'mam', 'mate', 'muze', 'muzu',
		'mohu', 'to', 'ten', 'ta', 'te', 'tom', 'tomto', 'tato', 'tento', 'toto', 'tam', 'tady', 'zda', 'nebo', 'jestli', 'neco', 'nejaky', 'nejaka',
		'nejake', 'mi', 'me', 'prosim', 'ahoj', 'dobry', 'dekuji', 'rad', 'rada', 'chci', 'chtel', 'chtela', 'potrebuji', 'zajima', 'zjistit', 'vedet',
		// Time and state words: they say WHEN the visitor asks, not WHAT about.
		'dnes', 'dneska', 'zitra', 'vcera', 'ted', 'nyni', 'prave', 'momentalne', 'aktualne', 'ted', 'stav', 'stavu', 'situace', 'doba', 'dobu', 'doby', 'hodin', 'hodiny',
		'otevreno', 'otevren', 'zavreno', 'zavren',
	);

	/** Prefixes of whole families of such words (aktuální, aktuálně, otevírací, otevřeno, dnešní, provozu...). */
	private const STOP_PREFIX = array( 'aktualn', 'otevir', 'otevre', 'otevri', 'dnesn', 'provoz', 'momentaln', 'zavir', 'zavre' );

	/** Accent-insensitive form (the database collation is too, the PHP side has to be as well). */
	public static function fold( string $text ): string {
		$text = mb_strtolower( $text );
		return strtr(
			$text,
			array(
				'á' => 'a', 'ä' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'ë' => 'e', 'í' => 'i', 'ň' => 'n', 'ó' => 'o', 'ö' => 'o',
				'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ü' => 'u', 'ý' => 'y', 'ž' => 'z',
			)
		);
	}

	/** @return string[] Words of 2+ letters (or numbers) of the text, lower case, original diacritics. */
	private static function words( string $text ): array {
		$out = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $text ) ) ?: array() as $word ) {
			if ( '' !== $word ) {
				$out[] = $word;
			}
		}
		return $out;
	}

	private static function is_stop( string $word ): bool {
		$folded = self::fold( $word );
		if ( in_array( $folded, self::STOP, true ) ) {
			return true;
		}
		foreach ( self::STOP_PREFIX as $prefix ) {
			if ( 0 === strpos( $folded, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Keywords of a query: stop words, time words and 1-2 letter words removed. When nothing is left (a query made only
	 * of such words) the original words of 3+ letters stay, so the search never runs on nothing.
	 *
	 * @return string[]
	 */
	public static function keywords( string $query ): array {
		$all  = self::words( $query );
		$keep = array();
		foreach ( $all as $word ) {
			if ( mb_strlen( $word ) >= 3 && ! self::is_stop( $word ) ) {
				$keep[] = $word;
			} elseif ( ctype_digit( $word ) && '' !== $word ) {
				$keep[] = $word; // "2 dny", "3 dny": numbers carry meaning.
			}
		}
		if ( empty( $keep ) ) {
			foreach ( $all as $word ) {
				if ( mb_strlen( $word ) >= 3 ) {
					$keep[] = $word;
				}
			}
		}
		return array_values( array_unique( $keep ) );
	}

	/** Declension-tolerant stem (accent-insensitive): "běžky" -> "bezk", "běžkujeme" -> "bezkuj", "půjčovna" -> "pujcovn". */
	public static function stem( string $word ): string {
		$word = self::fold( $word );
		$len  = mb_strlen( $word );
		if ( $len >= 6 ) {
			return mb_substr( $word, 0, $len - 2 );
		}
		return $len >= 4 ? mb_substr( $word, 0, $len - 1 ) : $word;
	}

	/**
	 * "běžky, běžkování, běžkujeme, běžecké tratě" (one group per line) -> list of groups, each a list of members.
	 *
	 * @return array<int, string[]>
	 */
	public static function parse_synonyms( string $text ): array {
		$groups = array();
		foreach ( preg_split( '/\R/u', $text ) ?: array() as $line ) {
			$members = array_values( array_filter( array_map( 'trim', explode( ',', $line ) ), static fn( string $m ): bool => '' !== $m ) );
			if ( count( $members ) >= 2 ) {
				$groups[] = $members;
			}
		}
		return $groups;
	}

	private static function same_root( string $a, string $b ): bool {
		if ( '' === $a || '' === $b ) {
			return false;
		}
		$short = mb_strlen( $a ) <= mb_strlen( $b ) ? $a : $b;
		$long  = $short === $a ? $b : $a;
		return mb_strlen( $short ) >= 3 && 0 === strpos( $long, $short );
	}

	/**
	 * Plan of a search.
	 *
	 * 'terms' - one entry per keyword, each a list of alternative stems (the keyword's own and those of its synonyms);
	 * a result "matches a term" when it holds any of them.
	 * 'stems' - all stems, flat (for the LIKE search).
	 * 'text'  - keywords and synonym words as one string (for FULLTEXT and for the vector search).
	 *
	 * @param array<int, string[]> $groups Synonym groups, see parse_synonyms().
	 * @return array{terms: array<int, string[]>, stems: string[], text: string, keywords: string[]}
	 */
	public static function plan( string $query, array $groups = array() ): array {
		$keywords = self::keywords( $query );
		$terms    = array();
		$text     = $keywords;

		foreach ( $keywords as $word ) {
			$own   = self::stem( $word );
			$alts  = array( $own );
			foreach ( $groups as $members ) {
				$hit = false;
				foreach ( $members as $member ) {
					foreach ( self::words( $member ) as $member_word ) {
						if ( self::same_root( $own, self::stem( $member_word ) ) ) {
							$hit = true;
							break 2;
						}
					}
				}
				if ( ! $hit ) {
					continue;
				}
				foreach ( $members as $member ) {
					foreach ( self::words( $member ) as $member_word ) {
						if ( mb_strlen( $member_word ) >= 3 ) {
							$alts[] = self::stem( $member_word );
							$text[] = $member_word;
						}
					}
				}
			}
			$terms[] = array_values( array_unique( $alts ) );
		}

		$stems = array();
		foreach ( $terms as $alts ) {
			foreach ( $alts as $stem ) {
				$stems[] = $stem;
			}
		}

		return array(
			'terms'    => $terms,
			'stems'    => array_values( array_unique( $stems ) ),
			'text'     => implode( ' ', array_values( array_unique( $text ) ) ),
			'keywords' => $keywords,
		);
	}

	/**
	 * How many keywords of the plan a text holds (title counts a little more), 0..N (+0.5 per title hit).
	 *
	 * @param array<int, string[]> $terms Terms of plan().
	 */
	public static function matched( array $terms, string $title, string $body ): float {
		$title = self::fold( $title );
		$body  = self::fold( $body );
		$score = 0.0;
		foreach ( $terms as $alts ) {
			$in_title = false;
			$in_body  = false;
			foreach ( $alts as $stem ) {
				if ( '' === $stem ) {
					continue;
				}
				if ( false !== strpos( $title, $stem ) ) {
					$in_title = true;
				}
				if ( false !== strpos( $body, $stem ) ) {
					$in_body = true;
				}
			}
			if ( $in_title || $in_body ) {
				$score += 1.0 + ( $in_title ? 0.5 : 0.0 );
			}
		}
		return $score;
	}

	/** Number of keywords (terms) the text holds at all, ignoring the title bonus. */
	public static function matched_terms( array $terms, string $title, string $body ): int {
		$haystack = self::fold( $title . ' ' . $body );
		$count    = 0;
		foreach ( $terms as $alts ) {
			foreach ( $alts as $stem ) {
				if ( '' !== $stem && false !== strpos( $haystack, $stem ) ) {
					++$count;
					break;
				}
			}
		}
		return $count;
	}
}
