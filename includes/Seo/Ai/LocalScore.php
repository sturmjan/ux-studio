<?php
/**
 * Deterministic score for the old editor panel.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * A few rules that need no AI and no other service. The full analysis runs in the browser (seo-analyzer).
 */
final class LocalScore {

	/**
	 * @param array<string, string> $f title, content, meta_title, meta_desc, focus_keyword, slug.
	 * @return array{success:bool,score:int,grade:string,checks:array,serp_preview:array,computed_at:string}
	 */
	public static function analyze( array $f ): array {
		$title   = trim( (string) ( $f['meta_title'] ?? '' ) ) ?: trim( (string) ( $f['title'] ?? '' ) );
		$desc    = trim( (string) ( $f['meta_desc'] ?? '' ) );
		$keyword = mb_strtolower( trim( (string) ( $f['focus_keyword'] ?? '' ) ) );
		$content = (string) ( $f['content'] ?? '' );
		$text    = Source::plain( $content, 100000 );
		$words   = count( (array) preg_split( '~\s+~u', $text, -1, PREG_SPLIT_NO_EMPTY ) );
		$lower   = mb_strtolower( $text );
		$checks  = array();
		$add     = static function ( string $id, string $label, string $status, string $message, int $weight ) use ( &$checks ): void {
			$checks[] = compact( 'id', 'label', 'status', 'message', 'weight' );
		};

		$len = mb_strlen( $title );
		$add( 'title_length', __( 'SEO title length', 'ux-studio' ), $len >= 30 && $len <= 60 ? 'ok' : ( $len ? 'warn' : 'fail' ), sprintf( /* translators: %d: characters. */ __( '%d characters, 30 to 60 is ideal.', 'ux-studio' ), $len ), 15 );
		$len = mb_strlen( $desc );
		$add( 'description_length', __( 'Description length', 'ux-studio' ), $len >= 120 && $len <= 160 ? 'ok' : ( $len ? 'warn' : 'fail' ), sprintf( /* translators: %d: characters. */ __( '%d characters, 120 to 160 is ideal.', 'ux-studio' ), $len ), 15 );
		$add( 'content_length', __( 'Content length', 'ux-studio' ), $words >= 300 ? 'ok' : ( $words >= 100 ? 'warn' : 'fail' ), sprintf( /* translators: %d: words. */ __( '%d words.', 'ux-studio' ), $words ), 15 );
		if ( '' === $keyword ) {
			$add( 'keyword', __( 'Focus keyword', 'ux-studio' ), 'fail', __( 'No focus keyword is set.', 'ux-studio' ), 40 );
		} else {
			$in = static function ( string $haystack, string $id, string $label, int $weight ) use ( $keyword, $add ): void {
				$found = false !== mb_strpos( mb_strtolower( $haystack ), $keyword );
				$add( $id, $label, $found ? 'ok' : 'fail', $found ? __( 'The keyword is there.', 'ux-studio' ) : __( 'The keyword is missing.', 'ux-studio' ), $weight );
			};
			$in( $title, 'keyword_title', __( 'Keyword in title', 'ux-studio' ), 15 );
			$in( $desc, 'keyword_description', __( 'Keyword in description', 'ux-studio' ), 10 );
			$in( mb_substr( $lower, 0, max( 300, (int) ( mb_strlen( $lower ) / 10 ) ) ), 'keyword_intro', __( 'Keyword at the start of the text', 'ux-studio' ), 10 );
			$slug  = str_replace( '-', ' ', (string) ( $f['slug'] ?? '' ) );
			$fold  = static fn ( string $s ): string => function_exists( 'remove_accents' ) ? remove_accents( $s ) : $s;
			$found = false !== mb_strpos( $fold( mb_strtolower( $slug ) ), $fold( $keyword ) );
			$add( 'keyword_url', __( 'Keyword in address', 'ux-studio' ), $found ? 'ok' : 'warn', $found ? __( 'The keyword is there.', 'ux-studio' ) : __( 'The keyword is missing.', 'ux-studio' ), 5 );
		}
		$links = preg_match_all( '~<a\s[^>]*href=~i', $content );
		$add( 'links', __( 'Links in the text', 'ux-studio' ), $links ? 'ok' : 'warn', sprintf( /* translators: %d: links. */ __( '%d links.', 'ux-studio' ), $links ), 8 );
		$images  = preg_match_all( '~<img\b[^>]*>~i', $content, $m );
		$without = count( preg_grep( '~\balt=(["\'])\s*[^"\'\s]~i', $m[0], PREG_GREP_INVERT ) );
		$add( 'image_alt', __( 'Image alternative texts', 'ux-studio' ), $without ? 'warn' : 'ok', sprintf( /* translators: 1: images without alt, 2: images. */ __( '%1$d of %2$d images have none.', 'ux-studio' ), $without, $images ), 7 );

		$max = 0;
		$got = 0.0;
		foreach ( $checks as $i => $check ) {
			$max += $check['weight'];
			$got += $check['weight'] * ( 'ok' === $check['status'] ? 1 : ( 'warn' === $check['status'] ? 0.5 : 0 ) );
			unset( $checks[ $i ]['weight'] );
		}
		$score = (int) round( 100 * $got / max( 1, $max ) );
		return array(
			'success'      => true,
			'score'        => $score,
			'grade'        => $score >= 80 ? 'good' : ( $score >= 50 ? 'warn' : 'fail' ),
			'checks'       => $checks,
			'serp_preview' => array(
				'title'       => $title,
				'description' => $desc,
			),
			'computed_at'  => gmdate( 'c' ),
		);
	}
}
