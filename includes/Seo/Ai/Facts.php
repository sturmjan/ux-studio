<?php
/**
 * Flags numbers, prices, dates, percentages and ratings that the source does not contain.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * A safety net for invented facts, not a fact check: it compares figures only. Month names, superlatives and
 * claims in words are not recognised.
 */
final class Facts {

	private const NUMBER   = '\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?:[.,]\d+)?|\d+(?:[.,]\d+)*';
	private const CURRENCY = 'Kč|CZK|€|EUR|\$|USD|£|GBP|zł|PLN|,-';

	/**
	 * @param string $output Generated text.
	 * @param string $source Everything the model was given about the page.
	 * @return array<int, array{type:string,value:string}>
	 */
	public static function check( string $output, string $source ): array {
		$known = self::figures( $source );
		$out   = array();
		foreach ( self::figures( $output ) as $key => $figure ) {
			$type = $figure['type'];
			// A price or a percentage must be one in the source too; a plain number may come from any figure.
			$found = 'number' === $type
				? in_array( $figure['n'], array_column( $known, 'n' ), true )
				: isset( $known[ $key ] );
			if ( ! $found ) {
				$out[] = array(
					'type'  => $type,
					'value' => $figure['text'],
				);
			}
		}
		return $out;
	}

	/** @return array<string, array{type:string,n:string,text:string}> */
	private static function figures( string $text ): array {
		$out  = array();
		$take = static function ( string $pattern, string $type, callable $normalise ) use ( &$text, &$out ): void {
			$text = (string) preg_replace_callback(
				$pattern,
				static function ( array $m ) use ( $type, $normalise, &$out ): string {
					$n                        = $normalise( $m );
					$out[ $type . ':' . $n ] = array(
						'type' => $type,
						'n'    => $n,
						'text' => trim( $m[0] ),
					);
					return ' ';
				},
				$text
			);
		};
		$number = static fn ( array $m ): string => self::normalise( $m['n'] );

		$take( '~\b(?<y>\d{4})-(?<m>\d{2})-(?<d>\d{2})\b~u', 'date', static fn ( array $m ): string => (int) $m['d'] . '.' . (int) $m['m'] . '.' . $m['y'] );
		$take( '~(?<![\d.])(?<d>\d{1,2})\.\s?(?<m>\d{1,2})\.(?:\s?(?<y>\d{4}))?~u', 'date', static fn ( array $m ): string => (int) $m['d'] . '.' . (int) $m['m'] . '.' . ( $m['y'] ?? '' ) );
		$take( '~(?<n>' . self::NUMBER . ')\s?%~u', 'percent', $number );
		$take( '~(?<n>' . self::NUMBER . ')\s?(?:/\s?(?:5|10)(?!\d)|★|⭐|hvězd\w*|hviezd\w*|stars?\b)~iu', 'rating', $number );
		$take( '~(?<n>' . self::NUMBER . ')\s?(?:' . self::CURRENCY . ')~u', 'price', $number );
		$take( '~(?:€|\$|£)\s?(?<n>' . self::NUMBER . ')~u', 'price', $number );
		$take( '~(?<n>' . self::NUMBER . ')~u', 'number', $number );
		if ( preg_match( '~★|⭐~u', $text ) ) {
			$out['rating:stars'] = array(
				'type' => 'rating',
				'n'    => 'stars',
				'text' => '★',
			);
		}
		return $out;
	}

	private static function normalise( string $number ): string {
		$number = (string) preg_replace( '~[ \x{00A0}\x{202F}]~u', '', $number );
		// Groups of exactly three digits after a separator are thousands, anything else is a decimal part.
		$number = (string) preg_replace( '~(?<=\d)[.,](?=\d{3}(?!\d))~', '', $number );
		$number = str_replace( ',', '.', $number );
		return str_contains( $number, '.' ) ? rtrim( rtrim( $number, '0' ), '.' ) : $number;
	}
}
