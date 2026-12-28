<?php
/**
 * Virtual robots.txt.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Urls;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Parts;
use UxStudio\Seo\Rest\HtaccessController;
use UxStudio\Seo\Rest\RobotsController;

defined( 'ABSPATH' ) || exit;

/**
 * Filter of WordPress' virtual robots.txt: own text, blocked AI crawlers and the sitemap line. A physical
 * robots.txt in the web root wins over all of this and is never touched. Booted by the sitemap and the urls part.
 */
final class Robots {

	/** Known crawlers of AI services: user agent token => owner. */
	public const AI_CRAWLERS = array(
		'GPTBot'             => 'OpenAI',
		'OAI-SearchBot'      => 'OpenAI',
		'ChatGPT-User'       => 'OpenAI',
		'ClaudeBot'          => 'Anthropic',
		'Claude-SearchBot'   => 'Anthropic',
		'Claude-User'        => 'Anthropic',
		'PerplexityBot'      => 'Perplexity',
		'Perplexity-User'    => 'Perplexity',
		'Google-Extended'    => 'Google',
		'CCBot'              => 'Common Crawl',
		'Bytespider'         => 'ByteDance',
		'Applebot-Extended'  => 'Apple',
		'Amazonbot'          => 'Amazon',
		'meta-externalagent' => 'Meta',
		'cohere-ai'          => 'Cohere',
		'DuckAssistBot'      => 'DuckDuckGo',
		'MistralAI-User'     => 'Mistral',
	);

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'schema' ), 10, 2 );
		add_filter( 'robots_txt', array( self::class, 'filter' ), 99, 2 );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
	}

	public static function rest(): void {
		( new RobotsController() )->register_routes();
		( new HtaccessController() )->register_routes();
	}

	public static function schema( array $fields, string $section ): array {
		if ( 'robots' !== $section ) {
			return $fields;
		}
		return array(
			array( 'key' => 'content', 'type' => 'textarea', 'label' => __( 'Content of robots.txt', 'ux-studio' ), 'default' => '' ),
			array( 'key' => 'blocked_bots', 'type' => 'list', 'label' => __( 'Blocked AI crawlers', 'ux-studio' ), 'default' => array() ),
			array( 'key' => 'sitemap_line', 'type' => 'toggle', 'label' => __( 'Announce the sitemap', 'ux-studio' ), 'default' => true ),
		);
	}

	/**
	 * @param string $output Text of WordPress and other plugins.
	 * @param mixed  $public Value of blog_public.
	 */
	public static function filter( $output, $public = '1' ): string {
		// A site hidden from search keeps what WordPress says.
		if ( ! Coexist::output_allowed() || '0' === (string) $public ) {
			return (string) $output;
		}
		return self::compose( (string) $output );
	}

	/** The final text made of the base (own content wins over the one of WordPress) and the switches. */
	public static function compose( string $base, ?array $settings = null ): string {
		$settings = $settings ?? array(
			'content'      => (string) Config::get( 'robots.content', '' ),
			'blocked_bots' => (array) Config::get( 'robots.blocked_bots', array() ),
			'sitemap_line' => (bool) Config::get( 'robots.sitemap_line', true ),
		);
		$text = trim( '' !== trim( (string) $settings['content'] ) ? (string) $settings['content'] : $base );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );

		foreach ( array_keys( self::AI_CRAWLERS ) as $bot ) {
			if ( in_array( $bot, (array) $settings['blocked_bots'], true ) ) {
				$text .= "\n\nUser-agent: {$bot}\nDisallow: /";
			}
		}
		if ( $settings['sitemap_line'] && Parts::enabled( 'sitemap' ) ) {
			$url = home_url( '/sitemap_index.xml' );
			if ( false === stripos( $text, $url ) ) {
				$text .= "\n\nSitemap: {$url}";
			}
		}
		return trim( $text ) . "\n";
	}

	/** What WordPress would answer without this plugin's settings. */
	public static function core_default(): string {
		$path = (string) parse_url( site_url(), PHP_URL_PATH );
		return "User-agent: *\nDisallow: {$path}/wp-admin/\nAllow: {$path}/wp-admin/admin-ajax.php\n";
	}

	/** Path of a robots.txt file that the web server sends instead of WordPress, '' when there is none. */
	public static function physical_file(): string {
		$roots = array( ABSPATH, (string) ( $_SERVER['DOCUMENT_ROOT'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		foreach ( $roots as $root ) {
			if ( '' !== $root && is_file( rtrim( $root, '/\\' ) . '/robots.txt' ) ) {
				return rtrim( $root, '/\\' ) . '/robots.txt';
			}
		}
		return '';
	}
}
