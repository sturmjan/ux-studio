<?php
/**
 * Changing links of stored content: address, anchor text, removal. Untouched bytes stay as they were.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

defined( 'ABSPATH' ) || exit;

/**
 * Every method returns array{content:string,count:int,skipped:int}. `skipped` are matching links that were left
 * alone because changing them would break the block or lose markup.
 */
final class Rewriter {

	/** Is the address as written the searched one? */
	private static function matches( string $href, string $base, string $search, string $mode ): bool {
		$url = Url::normalize( $href, $base );
		if ( '' === $url || '' === $search ) {
			return false;
		}
		return 'prefix' === $mode ? str_starts_with( $url, $search ) : $url === $search;
	}

	/**
	 * @param string $from   Normalised searched address (or prefix).
	 * @param string $to     New address (replaces the whole address, or the prefix).
	 * @param string $mode   exact|prefix.
	 */
	public static function change_url( string $content, string $base, string $from, string $to, string $mode = 'exact' ): array {
		$tokens = Html::tokens( $content );
		$count  = 0;
		$map    = array();
		foreach ( $tokens as $i => $token ) {
			if ( 'tag' !== $token['type'] || 'a' !== $token['name'] || $token['close'] ) {
				continue;
			}
			$href = (string) Html::attribute( $token['raw'], 'href' );
			if ( ! self::matches( $href, $base, $from, $mode ) ) {
				continue;
			}
			$fragment = false !== strpos( $href, '#' ) ? substr( $href, (int) strpos( $href, '#' ) ) : '';
			$rest     = 'prefix' === $mode ? substr( Url::normalize( $href, $base ), strlen( $from ) ) : '';
			$new      = $to . $rest . ( str_contains( $to, '#' ) ? '' : $fragment );
			$map[ $href ]        = $new;
			$tokens[ $i ]['raw'] = Html::set_attribute( $token['raw'], 'href', $new );
			++$count;
		}
		// Blocks that keep the same address in their comment (dynamic and third-party blocks) must follow.
		if ( $map ) {
			foreach ( $tokens as $i => $token ) {
				if ( 'comment' === $token['type'] && preg_match( '/^<!--\s*wp:/', $token['raw'] ) ) {
					foreach ( $map as $old => $new ) {
						$tokens[ $i ]['raw'] = str_replace( self::json( $old ), self::json( $new ), $tokens[ $i ]['raw'] );
					}
				}
			}
		}
		return self::result( $count ? Html::join( $tokens ) : $content, $count, 0 );
	}

	/** A string the way the block serialiser writes it into the delimiter. */
	private static function json( string $value ): string {
		$json = (string) json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return str_replace( array( '--', '<', '>', '&', '\\"' ), array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ), $json );
	}

	/**
	 * Remove the link and keep what is inside. A button keeps its element and only loses the address.
	 */
	public static function unlink( string $content, string $base, string $from, string $mode = 'exact' ): array {
		$tokens   = Html::tokens( $content );
		$count    = 0;
		$dropping = false;
		foreach ( $tokens as $i => $token ) {
			if ( 'tag' !== $token['type'] || 'a' !== $token['name'] ) {
				continue;
			}
			if ( $token['close'] ) {
				if ( $dropping ) {
					$tokens[ $i ]['raw'] = '';
					$dropping            = false;
				}
				continue;
			}
			$dropping = false;
			if ( ! self::matches( (string) Html::attribute( $token['raw'], 'href' ), $base, $from, $mode ) ) {
				continue;
			}
			++$count;
			if ( preg_match( '/wp-block-button__link|wp-element-button/', (string) Html::attribute( $token['raw'], 'class' ) ) ) {
				$tag = $token['raw'];
				foreach ( array( 'href', 'target', 'rel' ) as $name ) {
					$tag = Html::remove_attribute( $tag, $name );
				}
				$tokens[ $i ]['raw'] = $tag;
			} else {
				$tokens[ $i ]['raw'] = '';
				$dropping            = true;
			}
		}
		return self::result( $count ? Html::join( $tokens ) : $content, $count, 0 );
	}

	/**
	 * Replace the anchor text of links. Links that hold other markup are skipped.
	 *
	 * @param string $from_text Only anchors with exactly this text ('' = any).
	 * @param string $url       Only links to this normalised address ('' = any).
	 */
	public static function change_anchor( string $content, string $base, string $url, string $from_text, string $to_text ): array {
		if ( '' === $to_text || ( '' === $url && '' === $from_text ) ) {
			return self::result( $content, 0, 0 );
		}
		$tokens  = Html::tokens( $content );
		$count   = 0;
		$skipped = 0;
		$total   = count( $tokens );
		for ( $i = 0; $i < $total; $i++ ) {
			$token = $tokens[ $i ];
			if ( 'tag' !== $token['type'] || 'a' !== $token['name'] || $token['close'] ) {
				continue;
			}
			if ( '' !== $url && ! self::matches( (string) Html::attribute( $token['raw'], 'href' ), $base, $url, 'exact' ) ) {
				continue;
			}
			$end  = null;
			$text = '';
			$tags = false;
			for ( $j = $i + 1; $j < $total; $j++ ) {
				if ( 'tag' === $tokens[ $j ]['type'] && 'a' === $tokens[ $j ]['name'] ) {
					$end = $tokens[ $j ]['close'] ? $j : null;
					break;
				}
				if ( 'text' === $tokens[ $j ]['type'] ) {
					$text .= $tokens[ $j ]['raw'];
				} else {
					$tags  = true;
					$text .= '';
				}
			}
			if ( null === $end ) {
				continue;
			}
			$plain = trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' !== $from_text && $plain !== $from_text ) {
				continue;
			}
			if ( $tags || $end !== $i + 2 ) {
				++$skipped;
				continue;
			}
			preg_match( '/^(\s*)(?:.*?)(\s*)$/su', $tokens[ $i + 1 ]['raw'], $space );
			$tokens[ $i + 1 ]['raw'] = ( $space[1] ?? '' ) . htmlspecialchars( $to_text, ENT_NOQUOTES | ENT_HTML5, 'UTF-8' ) . ( $space[2] ?? '' );
			++$count;
		}
		return self::result( $count ? Html::join( $tokens ) : $content, $count, $skipped );
	}

	private static function result( string $content, int $count, int $skipped ): array {
		return array( 'content' => $content, 'count' => $count, 'skipped' => $skipped );
	}

	/** Short plain text around the first difference, for the preview. */
	public static function snippet( string $before, string $after ): array {
		$max = min( strlen( $before ), strlen( $after ) );
		$at  = 0;
		while ( $at < $max && $before[ $at ] === $after[ $at ] ) {
			++$at;
		}
		$from = max( 0, $at - 80 );
		return array(
			'before' => mb_scrub( substr( $before, $from, 200 ), 'UTF-8' ),
			'after'  => mb_scrub( substr( $after, $from, 200 ), 'UTF-8' ),
		);
	}
}
