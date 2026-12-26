<?php
/**
 * XML documents of the sitemaps.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Sitemap;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rendering of entries: { loc, lastmod?, images?: string[], alternates?: {hreflang: url},
 * extra?: string (XML built and escaped by the provider) }.
 */
final class Xml {

	public static function escape( string $value ): string {
		$value = (string) preg_replace( '/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value );
		return htmlspecialchars( $value, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	/** W3C date of a UTC 'Y-m-d H:i:s' value, '' for an empty or zero date. */
	public static function date( string $gmt ): string {
		if ( '' === $gmt || str_starts_with( $gmt, '0000' ) ) {
			return '';
		}
		$time = strtotime( str_contains( $gmt, 'T' ) ? $gmt : $gmt . ' UTC' );
		return false === $time ? '' : gmdate( 'Y-m-d\TH:i:s+00:00', $time );
	}

	private static function head( string $stylesheet ): string {
		$out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		return '' !== $stylesheet ? $out . '<?xml-stylesheet type="text/xsl" href="' . self::escape( $stylesheet ) . '"?>' . "\n" : $out;
	}

	/**
	 * @param array<int, array{loc:string,lastmod?:string}> $items Sitemaps.
	 */
	public static function index( array $items, string $stylesheet = '' ): string {
		$out = self::head( $stylesheet ) . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach ( $items as $item ) {
			$date = self::date( (string) ( $item['lastmod'] ?? '' ) );
			$out .= "\t<sitemap>\n\t\t<loc>" . self::escape( $item['loc'] ) . "</loc>\n"
				. ( '' !== $date ? "\t\t<lastmod>{$date}</lastmod>\n" : '' )
				. "\t</sitemap>\n";
		}
		return $out . '</sitemapindex>' . "\n";
	}

	/**
	 * @param array<int, array<string, mixed>> $entries    Entries.
	 * @param array<string, string>            $namespaces prefix => URI of additional namespaces (news, video).
	 */
	public static function urlset( array $entries, array $namespaces = array(), string $stylesheet = '' ): string {
		$namespaces += array(
			'image' => 'http://www.google.com/schemas/sitemap-image/1.1',
			'xhtml' => 'http://www.w3.org/1999/xhtml',
		);
		$attributes  = ' xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"';
		foreach ( $namespaces as $prefix => $uri ) {
			$attributes .= ' xmlns:' . preg_replace( '/[^a-z0-9]/i', '', (string) $prefix ) . '="' . self::escape( $uri ) . '"';
		}
		$out = self::head( $stylesheet ) . "<urlset{$attributes}>\n";
		foreach ( $entries as $entry ) {
			if ( empty( $entry['loc'] ) ) {
				continue;
			}
			$out .= "\t<url>\n\t\t<loc>" . self::escape( (string) $entry['loc'] ) . "</loc>\n";
			$date = self::date( (string) ( $entry['lastmod'] ?? '' ) );
			if ( '' !== $date ) {
				$out .= "\t\t<lastmod>{$date}</lastmod>\n";
			}
			foreach ( (array) ( $entry['alternates'] ?? array() ) as $language => $url ) {
				$out .= "\t\t" . '<xhtml:link rel="alternate" hreflang="' . self::escape( (string) $language ) . '" href="' . self::escape( (string) $url ) . '" />' . "\n";
			}
			foreach ( array_slice( (array) ( $entry['images'] ?? array() ), 0, 1000 ) as $image ) {
				$out .= "\t\t<image:image><image:loc>" . self::escape( (string) $image ) . "</image:loc></image:image>\n";
			}
			if ( ! empty( $entry['extra'] ) ) {
				$out .= "\t\t" . $entry['extra'] . "\n";
			}
			$out .= "\t</url>\n";
		}
		return $out . '</urlset>' . "\n";
	}

	/** Stylesheet that shows a sitemap as a readable table. */
	public static function xsl( string $title, string $address_label, string $modified_label ): string {
		$title    = self::escape( $title );
		$address  = self::escape( $address_label );
		$modified = self::escape( $modified_label );
		return <<<XSL
<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform" xmlns:s="http://www.sitemaps.org/schemas/sitemap/0.9">
<xsl:output method="html" encoding="UTF-8" indent="yes"/>
<xsl:template match="/">
<html>
<head>
<title>{$title}</title>
<meta name="robots" content="noindex"/>
<meta name="viewport" content="width=device-width, initial-scale=1"/>
<style>body{font:14px/1.5 system-ui,sans-serif;margin:2rem;color:#1f2933;background:#fff}table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:.4rem .6rem;border-bottom:1px solid #d9dee3;word-break:break-all}a{color:#1d4ed8}@media(prefers-color-scheme:dark){body{color:#e5e7eb;background:#111418}th,td{border-color:#2d333b}a{color:#93c5fd}}</style>
</head>
<body>
<h1>{$title}</h1>
<table>
<tr><th>{$address}</th><th>{$modified}</th></tr>
<xsl:for-each select="s:sitemapindex/s:sitemap|s:urlset/s:url">
<tr><td><a href="{s:loc}"><xsl:value-of select="s:loc"/></a></td><td><xsl:value-of select="s:lastmod"/></td></tr>
</xsl:for-each>
</table>
</body>
</html>
</xsl:template>
</xsl:stylesheet>
XSL;
	}
}
