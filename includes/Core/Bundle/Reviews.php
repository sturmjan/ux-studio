<?php
/**
 * One product review of WooCommerce as a record of the ux1-bundle module `reviews`.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * Pure (no WordPress calls), so tests/bundle.php covers it. Personal data is limited to what the site shows
 * publicly: the author name and the text. E-mail, IP address, browser and user id are never read.
 */
final class Reviews {

	/** The importer refuses more records in one file. */
	public const MAX = 20000;

	/** The importer refuses a file over 16 MiB unpacked and a bundle over 8 MiB; other modules need room too. */
	public const MAX_BYTES  = 15 * 1048576;
	public const MAX_PACKED = 6 * 1048576;

	private const MAX_TEXT     = 8000;
	private const MAX_REPLIES  = 10;
	private const MAX_REPLY    = 2000;
	private const MAX_CRITERIA = 20;

	/**
	 * The record, or null when the review has nothing to show (no rating, no text, no reply).
	 *
	 * @param array<string, mixed>             $row     id, product_id, slug, title, author, content, date (ISO 8601 UTC), approved.
	 * @param array<string, string>            $meta    Comment meta of the review: rating, verified, ivole_c_questions.
	 * @param array<int, array<string, mixed>> $replies Approved replies: author, content, date.
	 * @return array<string, mixed>|null
	 */
	public static function record( array $row, array $meta, array $replies = array() ): ?array {
		$rating   = self::rating( $meta['rating'] ?? null );
		$criteria = self::criteria( (string) ( $meta['ivole_c_questions'] ?? '' ) );
		$text     = self::text( (string) $row['content'], self::MAX_TEXT );
		$answers  = array();
		foreach ( array_slice( $replies, 0, self::MAX_REPLIES ) as $reply ) {
			$body = self::text( (string) $reply['content'], self::MAX_REPLY );
			if ( '' !== $body ) {
				$answers[] = array(
					'author' => self::author( (string) $reply['author'] ),
					'text'   => $body,
					'date'   => self::time( (string) $reply['date'] ),
				);
			}
		}
		if ( 0.0 === (float) $rating && ! $criteria && '' === $text && ! $answers ) {
			return null;
		}
		return array(
			'key'      => (string) $row['id'],
			'product'  => array(
				'id'    => (string) $row['product_id'],
				'slug'  => (string) $row['slug'],
				'title' => mb_substr( (string) $row['title'], 0, 300 ),
			),
			'author'   => self::author( (string) $row['author'] ),
			'rating'   => $rating,
			'criteria' => $criteria,
			'text'     => $text,
			'date'     => self::time( (string) $row['date'] ),
			'status'   => '1' === (string) $row['approved'] ? 'approved' : 'pending',
			'verified' => '1' === (string) ( $meta['verified'] ?? '' ),
			'replies'  => $answers,
		);
	}

	/** An ISO 8601 UTC time as the importer accepts it, or "" for a source row without a usable date. */
	public static function time( string $value ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\dZ$/D', $value, $part ) ) {
			return '';
		}
		return (int) $part[1] >= 1970 && checkdate( (int) $part[2], (int) $part[3], (int) $part[1] ) ? $value : '';
	}

	/**
	 * How many records from the start of the list one bundle can hold, by the size of their file.
	 *
	 * @param array<int, array<string, mixed>> $records Records, the ones to keep first.
	 */
	public static function fit( array $records, int $max_bytes = self::MAX_BYTES, int $max_packed = self::MAX_PACKED ): int {
		$data  = '';
		$sizes = array();
		foreach ( $records as $record ) {
			$line = Writer::line( $record );
			if ( strlen( $data ) + strlen( $line ) > $max_bytes ) {
				break;
			}
			$data   .= $line;
			$sizes[] = strlen( $data );
		}
		$count = count( $sizes );
		while ( $count > 0 ) {
			$packed = strlen( (string) gzdeflate( substr( $data, 0, $sizes[ $count - 1 ] ) ) );
			if ( $packed <= $max_packed ) {
				break;
			}
			$count = min( $count - 1, (int) ( $count * $max_packed / $packed * 0.95 ) );
		}
		return $count;
	}

	/** A name as the site shows it. An e-mail address typed as a name is left out. */
	public static function author( string $name ): string {
		$name = self::text( $name, 100 );
		return false === strpos( $name, '@' ) ? $name : '';
	}

	/**
	 * 0.5 to 5 in halves, 0 for none or a value of another scale.
	 *
	 * @param mixed $value Stored value.
	 * @return int|float
	 */
	private static function rating( $value ) {
		$number = is_numeric( $value ) ? (float) $value : 0.0;
		if ( $number < 0.5 || $number > 5 ) {
			return 0;
		}
		$number = round( $number * 2 ) / 2;
		return floor( $number ) === $number ? (int) $number : $number;
	}

	private static function text( string $html, int $max ): string {
		$plain = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $html );
		$plain = html_entity_decode( strip_tags( $plain ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- pure, script and style removed above.
		return trim( mb_substr( trim( str_replace( "\r\n", "\n", $plain ) ), 0, $max ) );
	}

	/**
	 * Sub-ratings of Customer Reviews for WooCommerce: a serialized list of question objects. No class is
	 * ever instantiated from the stored value.
	 *
	 * @return array<int, array{name:string,rating:int|float}>
	 */
	private static function criteria( string $stored ): array {
		$list = '' === $stored ? null : @unserialize( $stored, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP
		if ( is_string( $list ) ) {
			// Stored serialized twice by some code of the source site.
			$list = @unserialize( $list, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP
		}
		if ( ! is_array( $list ) ) {
			return array();
		}
		$out = array();
		foreach ( $list as $question ) {
			$fields = (array) $question;
			$name   = (string) ( $fields['label'] ?? '' );
			$name   = self::text( '' !== $name ? $name : (string) ( $fields['title'] ?? '' ), 80 );
			$rating = self::rating( $fields['value'] ?? null );
			if ( 'rating' === ( $fields['type'] ?? '' ) && '' !== $name && $rating > 0 ) {
				$out[] = array(
					'name'   => $name,
					'rating' => $rating,
				);
			}
		}
		return array_slice( $out, 0, self::MAX_CRITERIA );
	}
}
