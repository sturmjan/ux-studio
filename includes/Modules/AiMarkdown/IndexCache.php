<?php
/**
 * Cache and conditional HTTP answer of /llms.txt and /ai-sitemap.md.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\AiMarkdown;

defined( 'ABSPATH' ) || exit;

/**
 * One transient per document, holding one entry per variant (address and locale, so multilingual sites do not get
 * each other's copy). Invalidating deletes the transient with all variants.
 */
final class IndexCache {

	public const LLMS    = 'uxstudio_ai_markdown_llms';
	public const SITEMAP = 'uxstudio_ai_markdown_sitemap';

	/** Upper bound of stored variants of one document. */
	private const MAX_VARIANTS = 20;

	/**
	 * The stored entry, built when missing.
	 *
	 * @param string   $key   self::LLMS or self::SITEMAP.
	 * @param int      $ttl   Lifetime in seconds (never 0, that would autoload the transient).
	 * @param callable $build Returns the document body.
	 * @return array{body:string,etag:string,modified:int}
	 */
	public static function get( string $key, int $ttl, callable $build ): array {
		$locale  = function_exists( 'determine_locale' ) ? determine_locale() : '';
		$variant = md5( home_url( '/' ) . '|' . $locale );
		$all     = get_transient( $key );
		// The sitemap transient of earlier versions was a plain string.
		$all = is_array( $all ) ? $all : array();
		if ( isset( $all[ $variant ]['body'], $all[ $variant ]['etag'], $all[ $variant ]['modified'] ) ) {
			return $all[ $variant ];
		}

		$body  = (string) $build();
		$entry = array(
			'body'     => $body,
			'etag'     => '"' . md5( $body ) . '"',
			'modified' => time(),
		);
		if ( count( $all ) >= self::MAX_VARIANTS ) {
			$all = array();
		}
		$all[ $variant ] = $entry;
		set_transient( $key, $all, $ttl );
		return $entry;
	}

	/** Drop both documents. */
	public static function flush(): void {
		delete_transient( self::LLMS );
		delete_transient( self::SITEMAP );
	}

	/**
	 * Does the client already have this version? If-None-Match wins over If-Modified-Since (RFC 9110).
	 *
	 * @param array{body:string,etag:string,modified:int} $entry  Cache entry.
	 * @param array<string, mixed>                        $server $_SERVER.
	 */
	public static function not_modified( array $entry, array $server ): bool {
		$method = (string) ( $server['REQUEST_METHOD'] ?? 'GET' );
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return false;
		}
		$none_match = trim( stripslashes( (string) ( $server['HTTP_IF_NONE_MATCH'] ?? '' ) ) );
		if ( '' !== $none_match ) {
			foreach ( explode( ',', $none_match ) as $tag ) {
				// Weak prefix and the suffix Apache adds to compressed answers do not change the content.
				$tag = str_replace( array( '-gzip"', '-br"' ), '"', preg_replace( '/^W\//', '', trim( $tag ) ) );
				if ( '*' === $tag || $tag === $entry['etag'] ) {
					return true;
				}
			}
			return false;
		}
		$since = strtotime( (string) ( $server['HTTP_IF_MODIFIED_SINCE'] ?? '' ) );
		return false !== $since && $since >= $entry['modified'];
	}

	/**
	 * Send the document (200) or an empty 304. The caller exits afterwards.
	 *
	 * `no-cache` lets the client keep a copy but makes it ask every time, so invalidation and the access log work;
	 * page caches are told to stay out. nocache_headers() is not used, it removes Last-Modified.
	 *
	 * @param array{body:string,etag:string,modified:int} $entry        Cache entry.
	 * @param string                                      $content_type Content-Type value.
	 */
	public static function send( array $entry, string $content_type ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		$not_modified = self::not_modified( $entry, $_SERVER );
		status_header( $not_modified ? 304 : 200 );
		header( 'Cache-Control: no-cache, must-revalidate, max-age=0' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'ETag: ' . $entry['etag'] );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $entry['modified'] ) . ' GMT' );
		header( 'X-Robots-Tag: noindex' );
		if ( $not_modified ) {
			return;
		}
		header( 'Content-Type: ' . $content_type );
		echo $entry['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text / markdown, not HTML.
	}
}
