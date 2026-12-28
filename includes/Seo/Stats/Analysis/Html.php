<?php
/**
 * What the analyzer reads from the HTML of one page.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats\Analysis;

defined( 'ABSPATH' ) || exit;

final class Html {

	/** @return array<string, mixed> */
	public static function parse( string $html ): array {
		$out = array(
			'title'       => '',
			'description' => '',
			'robots'      => '',
			'canonical'   => '',
			'lang'        => '',
			'viewport'    => false,
			'og'          => array(),
			'h1'          => 0,
			'schema'      => array(),
			'schema_bad'  => 0,
			'images'      => 0,
			'no_alt'      => array(),
			'words'       => 0,
		);
		if ( '' === trim( $html ) || ! class_exists( '\DOMDocument' ) ) {
			return $out;
		}
		$doc      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		// The XML hint makes libxml read the page as UTF-8. Nothing is loaded from the network.
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$text = static fn ( string $s ): string => trim( (string) preg_replace( '/\s+/u', ' ', $s ) );

		$root = $doc->documentElement;
		if ( $root ) {
			$out['lang'] = $root->getAttribute( 'lang' );
		}
		foreach ( $doc->getElementsByTagName( 'title' ) as $node ) {
			$out['title'] = $text( $node->textContent );
			break;
		}
		foreach ( $doc->getElementsByTagName( 'meta' ) as $node ) {
			$name    = strtolower( $node->getAttribute( 'name' ) );
			$content = $text( $node->getAttribute( 'content' ) );
			if ( 'description' === $name ) {
				$out['description'] = $content;
			} elseif ( 'robots' === $name ) {
				$out['robots'] = strtolower( $content );
			} elseif ( 'viewport' === $name ) {
				$out['viewport'] = true;
			}
			$property = strtolower( $node->getAttribute( 'property' ) );
			if ( str_starts_with( $property, 'og:' ) && '' !== $content ) {
				$out['og'][ $property ] = true;
			}
		}
		foreach ( $doc->getElementsByTagName( 'link' ) as $node ) {
			if ( 'canonical' === strtolower( $node->getAttribute( 'rel' ) ) ) {
				$out['canonical'] = trim( $node->getAttribute( 'href' ) );
				break;
			}
		}
		$out['h1'] = $doc->getElementsByTagName( 'h1' )->length;
		foreach ( $doc->getElementsByTagName( 'img' ) as $node ) {
			++$out['images'];
			// An empty alt marks a decorative picture and is fine.
			if ( ! $node->hasAttribute( 'alt' ) && count( $out['no_alt'] ) < Checks::SAMPLES ) {
				$out['no_alt'][] = mb_substr( $node->getAttribute( 'src' ), 0, 200 );
			}
		}
		$remove = array();
		foreach ( $doc->getElementsByTagName( 'script' ) as $node ) {
			if ( 'application/ld+json' === strtolower( $node->getAttribute( 'type' ) ) ) {
				$data = json_decode( $node->textContent, true );
				if ( ! is_array( $data ) ) {
					++$out['schema_bad'];
				} else {
					foreach ( isset( $data['@graph'] ) ? (array) $data['@graph'] : array( $data ) as $piece ) {
						foreach ( (array) ( $piece['@type'] ?? array() ) as $type ) {
							$out['schema'][] = mb_substr( (string) $type, 0, 40 );
						}
					}
				}
			}
			$remove[] = $node;
		}
		foreach ( $doc->getElementsByTagName( 'style' ) as $node ) {
			$remove[] = $node;
		}
		foreach ( $remove as $node ) {
			$node->parentNode->removeChild( $node );
		}
		foreach ( $doc->getElementsByTagName( 'body' ) as $body ) {
			// Text nodes one by one: textContent would glue the last word of a heading to the next paragraph.
			$parts = array();
			foreach ( ( new \DOMXPath( $doc ) )->query( './/text()', $body ) as $node ) {
				$parts[] = $node->nodeValue;
			}
			$out['words'] = self::words( implode( ' ', $parts ) );
			break;
		}
		$out['schema'] = array_values( array_unique( $out['schema'] ) );
		return $out;
	}

	public static function words( string $text ): int {
		return count( (array) preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) );
	}
}
