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

	/**
	 * Plain text with line breaks between blocks and " | " between table cells.
	 */
	public static function clean( string $html ): string {
		// Shortcodes ([mapster_wp_map id=1], [/caption]) are not content.
		$html = (string) preg_replace( '/\[\/?[a-z][a-z0-9_-]*(?:\s[^\]\[]*)?\]/i', ' ', $html );
		$html = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html );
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
		return array_values( array_unique( $stems ) );
	}

	/**
	 * The part of a page that answers the question: matching lines plus their neighbours, in page order, within $max
	 * characters. A page that fits is returned whole.
	 */
	public static function snippet( string $text, string $query, int $max = self::SNIPPET_CHARS ): string {
		$text = trim( $text );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}

		$lines = self::segments( $text );
		$stems = self::stems( $query );
		if ( ! $stems ) {
			return self::cut( $text, $max );
		}

		$scores = array();
		foreach ( $lines as $i => $line ) {
			$haystack = mb_strtolower( $line );
			$score    = 0;
			foreach ( $stems as $stem ) {
				if ( false !== mb_strpos( $haystack, $stem ) ) {
					++$score;
				}
			}
			if ( $score > 0 ) {
				$scores[ $i ] = $score;
			}
		}
		if ( ! $scores ) {
			return self::cut( $text, $max );
		}

		// Best lines first (ties: earlier in the page); each brings the line before it (the header of a table) and after.
		uksort(
			$scores,
			static fn( int $a, int $b ): int => $scores[ $b ] <=> $scores[ $a ] ?: $a <=> $b
		);
		$blocks = self::table_blocks( $lines );
		$picked = array();
		$used   = 0;
		foreach ( array_keys( $scores ) as $i ) {
			// A match inside a table brings the whole table when it fits: the row asked for rarely names the thing
			// the visitor says ("celodenní skipas" is the row "1 den (9-17)" under the header "Skipas").
			$rows = array( $i - 1, $i, $i + 1 );
			if ( isset( $blocks[ $i ] ) ) {
				$rows = $blocks[ $i ];
			}
			foreach ( $rows as $j ) {
				if ( isset( $lines[ $j ] ) && ! isset( $picked[ $j ] ) ) {
					$cost = mb_strlen( $lines[ $j ] ) + 1;
					if ( $used + $cost > $max ) {
						if ( $j === $i && ! $picked ) {
							$picked[ $j ] = self::cut( $lines[ $j ], $max );
							$used         = $max;
						}
						continue;
					}
					$picked[ $j ] = $lines[ $j ];
					$used        += $cost;
				}
			}
			if ( $used >= $max ) {
				break;
			}
		}
		ksort( $picked );

		$out  = array();
		$prev = null;
		foreach ( $picked as $i => $line ) {
			if ( null !== $prev && $i > $prev + 1 ) {
				$out[] = '…';
			}
			$out[] = $line;
			$prev  = $i;
		}
		return implode( "\n", $out );
	}

	/**
	 * Tables of the text: line number => the line numbers of its whole block, for blocks of consecutive lines that hold
	 * " | " when the block is small enough to hand over whole.
	 *
	 * @param string[] $lines Lines.
	 * @return array<int, int[]>
	 */
	private static function table_blocks( array $lines ): array {
		$map   = array();
		$block = array();
		$flush = static function () use ( &$block, &$map, $lines ): void {
			if ( count( $block ) >= 2 && count( $block ) <= 40 ) {
				$chars = 0;
				foreach ( $block as $n ) {
					$chars += mb_strlen( $lines[ $n ] ) + 1;
				}
				if ( $chars <= 1800 ) {
					foreach ( $block as $n ) {
						$map[ $n ] = $block;
					}
				}
			}
			$block = array();
		};
		foreach ( $lines as $n => $line ) {
			if ( false !== strpos( $line, ' | ' ) ) {
				$block[] = $n;
			} else {
				$flush();
			}
		}
		$flush();
		return $map;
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
