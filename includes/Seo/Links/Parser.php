<?php
/**
 * Links of a piece of content.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

defined( 'ABSPATH' ) || exit;

final class Parser {

	public const LIMIT = 1000;

	/**
	 * @param string $html      Content.
	 * @param string $base      Address of the page (for relative links).
	 * @param string $home_host Host of the site without www.
	 * @return array<int, array{url:string,href:string,anchor:string,rel:string,kind:string}> kind: internal|external.
	 */
	public static function extract( string $html, string $base, string $home_host ): array {
		$out  = array();
		$open = null;
		$text = '';
		$alt  = '';
		$push = static function () use ( &$out, &$open, &$text, &$alt ): void {
			if ( null === $open ) {
				return;
			}
			$anchor         = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			$open['anchor'] = mb_substr( '' !== $anchor ? $anchor : $alt, 0, 191 );
			$out[]          = $open;
			$open           = null;
		};
		foreach ( Html::tokens( $html ) as $token ) {
			if ( 'tag' === $token['type'] && 'a' === $token['name'] ) {
				$push();
				if ( count( $out ) >= self::LIMIT ) {
					break;
				}
				if ( $token['close'] ) {
					continue;
				}
				$attrs = Html::attributes( $token['raw'] );
				$href  = trim( $attrs['href']['value'] ?? '' );
				$url   = Url::normalize( $href, $base );
				if ( '' === $url ) {
					continue;
				}
				$open = array(
					'url'    => $url,
					'href'   => $href,
					'anchor' => '',
					'rel'    => mb_substr( $attrs['rel']['value'] ?? '', 0, 100 ),
					'kind'   => Url::host( $url ) === $home_host ? 'internal' : 'external',
				);
				$text = '';
				$alt  = '';
			} elseif ( null !== $open && 'text' === $token['type'] ) {
				$text .= $token['raw'];
			} elseif ( null !== $open && 'tag' === $token['type'] && 'img' === $token['name'] ) {
				$alt = (string) Html::attribute( $token['raw'], 'alt' );
			}
		}
		$push();
		return $out;
	}
}
