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
					'date'   => (string) $reply['date'],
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
			'date'     => (string) $row['date'],
			'status'   => '1' === (string) $row['approved'] ? 'approved' : 'pending',
			'verified' => '1' === (string) ( $meta['verified'] ?? '' ),
			'replies'  => $answers,
		);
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
