<?php
/**
 * Keyword map: phrase -> address, compiled once and applied in one pass.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

defined( 'ABSPATH' ) || exit;

final class Keywords {

	public const MAX_ROWS = 500;

	/** Elements whose text never gets a link. */
	private const SKIP = array( 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'code', 'pre', 'kbd', 'samp', 'button', 'label', 'select', 'option', 'figcaption', 'svg', 'math', 'nav' );

	/** Blocks whose saved text may get a link without breaking the block. */
	private const WRITE_BLOCKS = array( 'paragraph', 'list', 'list-item', 'quote', 'table', 'freeform', 'group', 'columns', 'column' );

	/** Common Czech case endings, longest first. */
	private const ENDINGS = 'ami|emi|ách|ích|ech|ům|ám|ím|ými|ého|ému|ovi|ové|ou|em|ém|ým|ých|ů|a|e|i|o|u|y|ě|á|í|é|ý';

	/**
	 * @param array $rows    [ {phrase, url, forms: string[]} ].
	 * @param bool  $inflect Also match Czech inflected forms.
	 * @return array{regex:string,urls:array<int,string>} Empty regex when there is nothing to link.
	 */
	public static function compile( array $rows, bool $inflect = false ): array {
		$items = array();
		foreach ( array_slice( $rows, 0, self::MAX_ROWS ) as $row ) {
			$url    = (string) ( $row['url'] ?? '' );
			$phrase = trim( (string) ( $row['phrase'] ?? '' ) );
			if ( '' === $url || mb_strlen( $phrase ) < 2 ) {
				continue;
			}
			$alternatives = array();
			foreach ( array_merge( array( $phrase ), (array) ( $row['forms'] ?? array() ) ) as $i => $form ) {
				$form = trim( (string) $form );
				if ( mb_strlen( $form ) >= 2 ) {
					$alternatives[] = self::pattern( $form, $inflect && 0 === $i );
				}
			}
			$items[] = array( 'length' => mb_strlen( $phrase ), 'url' => $url, 'pattern' => implode( '|', $alternatives ) );
		}
		if ( ! $items ) {
			return array( 'regex' => '', 'urls' => array() );
		}
		usort( $items, static fn ( array $a, array $b ): int => $b['length'] <=> $a['length'] );
		$groups = array();
		foreach ( $items as $i => $item ) {
			$groups[] = "(?<k{$i}>{$item['pattern']})";
		}
		return array(
			'regex' => '~(?<![\p{L}\p{N}_&#])(?:' . implode( '|', $groups ) . ')(?![\p{L}\p{N}_])~iu',
			'urls'  => array_column( $items, 'url' ),
		);
	}

	private static function pattern( string $phrase, bool $inflect ): string {
		$words = preg_split( '/\s+/u', htmlspecialchars( $phrase, ENT_NOQUOTES | ENT_HTML5, 'UTF-8' ) ) ?: array();
		foreach ( $words as $i => $word ) {
			if ( $inflect && mb_strlen( $word ) >= 4 && preg_match( '/^\p{L}+$/u', $word ) ) {
				$stem        = (string) preg_replace( '/[aeiouyáéíóúůýě]$/iu', '', $word );
				$words[ $i ] = preg_quote( $stem, '~' ) . '(?:' . self::ENDINGS . ')?';
			} else {
				$words[ $i ] = preg_quote( $word, '~' );
			}
		}
		return implode( '(?:\s|&nbsp;)+', $words );
	}

	/**
	 * Add links to the text.
	 *
	 * @param string $html     Content.
	 * @param array  $compiled Result of compile().
	 * @param array  $options  max_total, max_per_url, current_url (never linked), write (stored content), base.
	 * @return array{content:string,count:int}
	 */
	public static function apply( string $html, array $compiled, array $options = array() ): array {
		$none = array( 'content' => $html, 'count' => 0 );
		if ( '' === ( $compiled['regex'] ?? '' ) || '' === $html ) {
			return $none;
		}
		$max_total = max( 1, (int) ( $options['max_total'] ?? 3 ) );
		$max_url   = max( 1, (int) ( $options['max_per_url'] ?? 1 ) );
		$write     = ! empty( $options['write'] );
		$base      = (string) ( $options['base'] ?? '' );
		$current   = Url::normalize( (string) ( $options['current_url'] ?? '' ), $base );
		$tokens    = Html::tokens( $html );

		// Links already there count, which also makes a second run change nothing.
		$used = array();
		foreach ( $tokens as $token ) {
			if ( 'tag' === $token['type'] && 'a' === $token['name'] && ! $token['close'] ) {
				$url = Url::normalize( (string) Html::attribute( $token['raw'], 'href' ), $base );
				if ( '' !== $url ) {
					$used[ $url ] = ( $used[ $url ] ?? 0 ) + 1;
				}
			}
		}

		$stack  = array();
		$blocks = array();
		$count  = 0;
		foreach ( $tokens as $i => $token ) {
			if ( $count >= $max_total ) {
				break;
			}
			if ( 'comment' === $token['type'] ) {
				if ( preg_match( '~^<!--\s*(/?)wp:([a-z0-9/\-]+)[\s\S]*?(/?)-->$~', $token['raw'], $m ) ) {
					if ( '/' === $m[1] ) {
						array_pop( $blocks );
					} elseif ( '/' !== $m[3] ) {
						$blocks[] = $m[2];
					}
				}
				continue;
			}
			if ( 'tag' === $token['type'] ) {
				if ( $token['close'] ) {
					for ( $j = count( $stack ) - 1; $j >= 0; $j-- ) {
						if ( $stack[ $j ]['name'] === $token['name'] ) {
							array_splice( $stack, $j );
							break;
						}
					}
				} elseif ( ! Html::is_void( $token['name'] ) && ! str_ends_with( $token['raw'], '/>' ) ) {
					$stack[] = array(
						'name' => $token['name'],
						'skip' => in_array( $token['name'], self::SKIP, true ) || str_contains( $token['raw'], 'uxstudio-no-autolink' ),
					);
				}
				continue;
			}
			if ( 'text' !== $token['type'] || array_filter( array_column( $stack, 'skip' ) ) ) {
				continue;
			}
			if ( $write && ( ! array_intersect( array_column( $stack, 'name' ), array( 'p', 'li', 'td' ) ) || ( $blocks && ! in_array( end( $blocks ), self::WRITE_BLOCKS, true ) ) ) ) {
				continue;
			}
			// Shortcodes are left alone.
			$pieces = preg_split( '/(\x5B[^\x5D]*\x5D)/', $token['raw'], -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array( $token['raw'] );
			foreach ( $pieces as $p => $piece ) {
				if ( 1 === $p % 2 ) {
					continue;
				}
				$result = preg_replace_callback(
					$compiled['regex'],
					static function ( array $m ) use ( $compiled, &$used, &$count, $max_total, $max_url, $current, $base ): string {
						foreach ( $compiled['urls'] as $k => $href ) {
							if ( '' !== ( $m[ "k{$k}" ] ?? '' ) ) {
								$url = Url::normalize( $href, $base );
								$url = '' !== $url ? $url : $href;
								if ( $count >= $max_total || $url === $current || ( $used[ $url ] ?? 0 ) >= $max_url ) {
									break;
								}
								$used[ $url ] = ( $used[ $url ] ?? 0 ) + 1;
								++$count;
								return '<a href="' . htmlspecialchars( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '">' . $m[0] . '</a>';
							}
						}
						return $m[0];
					},
					$piece
				);
				$pieces[ $p ] = null === $result ? $piece : $result;
			}
			$tokens[ $i ]['raw'] = implode( '', $pieces );
		}
		return $count ? array( 'content' => Html::join( $tokens ), 'count' => $count ) : $none;
	}
}
