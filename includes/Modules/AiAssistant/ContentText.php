<?php
/**
 * Page text for the chat: clean text for the index and relevant snippets for answers.
 *
 * Pure (no WordPress calls), so tests/ai-content-text.php runs it on its own.
 *
 * - clean(): turns post HTML into plain text that keeps the STRUCTURE: table cells are separated by " | ", rows,
 *   paragraphs, list items and headings by a line break, shortcodes are dropped. (wp_strip_all_tags() glued the cells
 *   of a price table into "1 den (9-17)740 Kč560 Kč".)
 * - snippet(): a long page is never handed to the model whole (a price list of 17,000 characters drowns the one row
 *   the visitor asks about). It returns the lines that match the question, with their neighbours (table header,
 *   previous row), within a budget.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiAssistant;

defined( 'ABSPATH' ) || exit;

final class ContentText {

	/** Default budget of one snippet (characters). */
	public const SNIPPET_CHARS = 2000;

	/** Groups of word stems that mean the same thing on a typical business site. */
	private const SYNONYMS = array(
		array( 'celoden', 'jednoden', '1 den', 'den (' ),
		array( 'pokladn', 'kase', 'kasa', 'kasy' ),
		array( 'jízdn', 'jizdn', 'vstupn', 'vstupenk', 'jízdenk', 'jizdenk', 'skipas', 'lístek', 'listek' ),
		array( 'večern', 'vecern', 'večer' ),
		array( 'dospěl', 'dospel', 'dospěl' ),
		array( 'dět', 'dit', 'dětsk', 'detsk' ),
	);

	/**
	 * Plain text with line breaks between blocks and " | " between table cells.
	 */
	public static function clean( string $html ): string {
		// Shortcodes ([mapster_wp_map id=1], [/caption]) are not content.
		$html = (string) preg_replace( '/\[\/?[a-z][a-z0-9_-]*(?:\s[^\]\[]*)?\]/i', ' ', $html );
		$html = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html );
		// Headings stay recognisable ("## Title"): they say which section a table belongs to ("on the box office" or "online").
		$html = (string) preg_replace_callback(
			'#<h([1-6])\b[^>]*>(.*?)</h\1\s*>#is',
			static fn( array $m ): string => "\n" . str_repeat( '#', min( 3, (int) $m[1] ) ) . ' ' . trim( strip_tags( $m[2] ) ) . "\n",
			$html
		);
		$html = (string) preg_replace( '#</t[dh]\s*>#i', ' | ', $html );
		$html = (string) preg_replace( '#<br\s*/?>|</(tr|p|li|h[1-6]|div|section|article|ul|ol|table|blockquote|figcaption|dt|dd)\s*>#i', "\n", $html );
		$text = strip_tags( $html );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( "\xc2\xa0", ' ', $text );

		$lines = array();
		foreach ( preg_split( '/\R/u', $text ) ?: array() as $line ) {
			$line = trim( (string) preg_replace( '/[ \t]+/u', ' ', $line ) );
			$line = trim( (string) preg_replace( '/(?:\s*\|\s*)+$/u', '', $line ) ); // The trailing separator of a row.
			$line = trim( (string) preg_replace( '/^(?:\|\s*)+/u', '', $line ) );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}
		return implode( "\n", $lines );
	}

	/**
	 * Word stems of a question (declension-tolerant: the last two letters are cut off), words of 3+ letters and numbers.
	 *
	 * @return string[]
	 */
	public static function stems( string $query ): array {
		$stems = array();
		foreach ( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $query ) ) ?: array() as $word ) {
			$len = mb_strlen( $word );
			if ( $len < 3 && ! ( $len > 0 && ctype_digit( $word ) ) ) {
				continue;
			}
			$stems[ $word ] = $len >= 6 ? mb_substr( $word, 0, $len - 2 ) : ( $len >= 4 ? mb_substr( $word, 0, $len - 1 ) : $word );
		}
		// A few everyday equivalents, so "celodenní skipas" finds "1 den" and "na pokladně" finds "na kase".
		foreach ( self::SYNONYMS as $group ) {
			foreach ( $group as $member ) {
				foreach ( $stems as $stem ) {
					if ( 0 === strpos( $stem, $member ) || 0 === strpos( $member, $stem ) && mb_strlen( $stem ) >= 5 ) {
						$stems = array_merge( $stems, $group );
						break 2;
					}
				}
			}
		}
		return array_values( array_unique( $stems ) );
	}

	/**
	 * The part of a page that answers the question, within $max characters; a page that fits is returned whole.
	 *
	 * The page is cut into units: a TABLE (consecutive lines with " | ", with the heading lines above it) and single
	 * lines of prose. A unit scores the stems of the question it holds, each weighted by how rare it is on the page
	 * ("skipas" is on every line and says nothing, "večerní" is on three). A question about money ("kolik stojí",
	 * "cena") also favours tables that hold amounts: the row asked for rarely names the thing the visitor says
	 * ("celodenní skipas" is the row "1 den (9-17)"), so the whole table goes to the model and it picks the row.
	 * The best units are taken until the budget is used and printed in page order.
	 */
	public static function snippet( string $text, string $query, int $max = self::SNIPPET_CHARS ): string {
		$text = trim( $text );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}

		$units = self::units( self::segments( $text ) );
		$stems = self::stems( $query );
		$money = self::asks_for_money( $query );

		// How many units each stem is in: rare stems weigh more.
		$total  = max( 1, count( $units ) );
		$weight = array();
		foreach ( $stems as $stem ) {
			$df = 0;
			foreach ( $units as $unit ) {
				if ( false !== mb_strpos( $unit['lower'], $stem ) ) {
					++$df;
				}
			}
			$weight[ $stem ] = $df > 0 ? log( 1 + $total / $df ) : 0.0;
		}

		$scored = array();
		foreach ( $units as $i => $unit ) {
			$score = 0.0;
			foreach ( $stems as $stem ) {
				if ( false !== mb_strpos( $unit['lower'], $stem ) ) {
					$score += $weight[ $stem ];
				}
			}
			if ( $money && $unit['table'] && $unit['amounts'] ) {
				// Money question: a price table beats prose that merely repeats the words (it is the answer, the prose is
				// a remark about it); a table that matches nothing still comes after the ones that do.
				$score += $score > 0 ? 4.0 : 1.5;
			}
			if ( $score > 0 ) {
				$scored[ $i ] = $score;
			}
		}
		if ( ! $scored ) {
			return self::cut( $text, $max );
		}

		uksort( $scored, static fn( int $x, int $y ): int => $scored[ $y ] <=> $scored[ $x ] ?: $x <=> $y );
		$picked = array();
		$used   = 0;
		foreach ( array_keys( $scored ) as $i ) {
			$cost = mb_strlen( $units[ $i ]['text'] ) + 1;
			if ( $used + $cost > $max ) {
				if ( ! $picked ) {
					$picked[ $i ] = self::cut( $units[ $i ]['text'], $max );
					$used         = $max;
				}
				continue;
			}
			$picked[ $i ] = $units[ $i ]['text'];
			$used        += $cost;
		}
		ksort( $picked );

		// A heading that a picked table already carries is not printed again as a line of its own.
		$carried = array();
		foreach ( array_keys( $picked ) as $i ) {
			foreach ( $units[ $i ]['ctx'] ?? array() as $ctx_line ) {
				$carried[ $ctx_line ] = true;
			}
		}
		$out  = array();
		$prev = null;
		foreach ( $picked as $i => $unit_text ) {
			if ( isset( $carried[ $unit_text ] ) && ! isset( $units[ $i ]['ctx'] ) ) {
				continue;
			}
			if ( null !== $prev && $i > $prev + 1 ) {
				$out[] = '…';
			}
			$out[] = $unit_text;
			$prev  = $i;
		}
		return implode( "\n", $out );
	}

	/** Does the question ask for a price or an amount? */
	public static function asks_for_money( string $query ): bool {
		return 1 === preg_match( '/(kolik\s+(stoj|je|činí|platím|zaplat)|\bcen[aáěyuo]|\bceník|\bcenik|\bstojí|zaplat|\bkč\b|korun|\beur\b|\bprice|\bcost|how\s+much|\bfee)/iu', $query );
	}

	/**
	 * Units of the page: a table (with up to two short heading lines above it) or one line of prose.
	 *
	 * @param string[] $lines Lines.
	 * @return array<int, array{text:string,lower:string,table:bool,amounts:bool,ctx?:string[]}>
	 */
	private static function units( array $lines ): array {
		$units = array();
		$stack = array(); // Level => the heading line that is open at that level.
		$n     = count( $lines );
		$i     = 0;
		while ( $i < $n ) {
			if ( false === strpos( $lines[ $i ], ' | ' ) ) {
				if ( 1 === preg_match( '/^(#{1,3}) /', $lines[ $i ], $m ) ) {
					$level = strlen( $m[1] );
					foreach ( array_keys( $stack ) as $deeper ) {
						if ( $deeper >= $level ) {
							unset( $stack[ $deeper ] );
						}
					}
					$stack[ $level ] = $lines[ $i ];
				}
				$units[] = self::unit( array( $lines[ $i ] ), false );
				++$i;
				continue;
			}
			$block = array();
			while ( $i < $n && false !== strpos( $lines[ $i ], ' | ' ) && count( $block ) < 60 ) {
				$block[] = $lines[ $i ];
				++$i;
			}
			// What the table is: the headings that are open here ("## Skipasy zakoupené na kase") and, for text without
			// headings, the short lines right above it.
			$head = array_values( $stack );
			if ( ! $head ) {
				while ( $units && count( $head ) < 2 ) {
					$last = $units[ count( $units ) - 1 ];
					if ( $last['table'] || mb_strlen( $last['text'] ) > 90 ) {
						break;
					}
					array_unshift( $head, $last['text'] );
					array_pop( $units );
				}
			}
			$unit        = self::unit( array_merge( $head, $block ), true );
			$unit['ctx'] = $head;
			$units[]     = $unit;
		}
		return $units;
	}

	/**
	 * @param string[] $parts Lines of the unit.
	 * @return array{text:string,lower:string,table:bool,amounts:bool}
	 */
	private static function unit( array $parts, bool $table ): array {
		$text = implode( "\n", $parts );
		return array(
			'text'    => $text,
			'lower'   => mb_strtolower( $text ),
			'table'   => $table,
			'amounts' => 1 === preg_match( '/\d[\d\s.,]*\s?(kč|czk|eur|€|,-)/iu', $text ),
		);
	}

	/**
	 * Lines of the text; a very long line (text indexed before line breaks were kept) is split into sentence-sized pieces.
	 *
	 * @return string[]
	 */
	private static function segments( string $text ): array {
		$out = array();
		foreach ( preg_split( '/\R/u', $text ) ?: array() as $line ) {
			if ( mb_strlen( $line ) <= 400 ) {
				$out[] = $line;
				continue;
			}
			foreach ( preg_split( '/(?<=[.!?])\s+|\s\|\s/u', $line ) ?: array() as $piece ) {
				$piece = trim( $piece );
				while ( mb_strlen( $piece ) > 400 ) {
					$out[] = mb_substr( $piece, 0, 400 );
					$piece = mb_substr( $piece, 400 );
				}
				if ( '' !== $piece ) {
					$out[] = $piece;
				}
			}
		}
		return $out;
	}

	private static function cut( string $text, int $max ): string {
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max ) . '…' : $text;
	}
}
