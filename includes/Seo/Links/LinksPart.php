<?php
/**
 * The links part of the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Part;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Rest\LinksController;

defined( 'ABSPATH' ) || exit;

final class LinksPart implements Part {

	public static function boot(): void {
		add_filter( 'uxstudio_seo_settings_schema', array( self::class, 'schema' ), 10, 2 );
		add_filter( 'uxstudio_seo_runtime', array( self::class, 'runtime' ), 10, 2 );
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'saved' ) );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );

		Queue::handler( LinkIndex::JOB, array( LinkIndex::class, 'job' ), 20 );
		Queue::handler( LinkIndex::SCAN_JOB, array( LinkIndex::class, 'scan' ), 4 );
		Queue::handler( Checker::JOB, array( Checker::class, 'job' ), 1 );
		// Without the master switch the queue does not run, so nothing is queued either.
		if ( Config::enabled() ) {
			add_action( 'wp_after_insert_post', array( LinkIndex::class, 'on_save' ), 30, 1 );
			add_action( 'deleted_post', array( LinkIndex::class, 'on_delete' ) );
		}

		add_shortcode( 'uxstudio_related', array( Related::class, 'shortcode' ) );
		if ( did_action( 'init' ) && ! doing_action( 'init' ) ) {
			RelatedBlock::register();
		} else {
			add_action( 'init', array( RelatedBlock::class, 'register' ) );
		}

		if ( ! is_admin() && Coexist::output_allowed() ) {
			add_filter( 'the_content', array( self::class, 'content' ), 13 );
			add_filter( 'comment_text', array( self::class, 'comment' ), 20 );
		}
	}

	public static function rest(): void {
		( new LinksController() )->register_routes();
	}

	/** With Link Manager on, it owns the links of the content; comments stay here. */
	public static function handed_over(): bool {
		$active = in_array( 'link-manager', (array) get_option( 'uxstudio_active_modules', array() ), true );
		return (bool) apply_filters( 'uxstudio_seo_links_handed_over', $active );
	}

	private static function options( bool $comment ): array {
		$home = Url::host( home_url( '/' ) );
		return array(
			'home_host'         => $home,
			'comment'           => $comment,
			'nofollow_external' => Config::runtime( 'links.nofollow', false ),
			'nofollow_images'   => Config::runtime( 'links.nofollow_img', false ),
			'new_tab_external'  => Config::runtime( 'links.blank', false ),
			'new_tab_images'    => Config::runtime( 'links.blank_img', false ),
			'only_domains'      => (array) Config::runtime( 'links.only', array() ),
			'exclude_domains'   => (array) Config::runtime( 'links.except', array() ),
			'sponsored_domains' => (array) Config::runtime( 'links.sponsored', array() ),
			'ugc_domains'       => (array) Config::runtime( 'links.ugc', array() ),
			'comments_ugc'      => Config::runtime( 'links.comments', true ),
		);
	}

	public static function content( $content ): string {
		$content = (string) $content;
		if ( is_feed() ) {
			return $content;
		}
		if ( Config::runtime( 'links.kw_render', false ) && is_singular() && in_the_loop() && is_main_query() ) {
			$post = get_post();
			if ( $post && in_array( $post->post_type, LinkIndex::post_types(), true ) ) {
				$url     = (string) get_permalink( $post );
				$content = Keywords::apply( $content, KeywordMap::compiled(), KeywordMap::limits() + array( 'base' => $url, 'current_url' => $url ) )['content'];
			}
		}
		return self::handed_over() ? $content : Output::process( $content, self::options( false ) );
	}

	public static function comment( $text ): string {
		return Output::process( (string) $text, self::options( true ) );
	}

	/** Short runtime keys: the autoloaded option is small. */
	private const RUNTIME = array(
		'nofollow'     => 'nofollow_external',
		'nofollow_img' => 'nofollow_images',
		'blank'        => 'new_tab_external',
		'blank_img'    => 'new_tab_images',
		'only'         => 'only_domains',
		'except'       => 'exclude_domains',
		'sponsored'    => 'sponsored_domains',
		'ugc'          => 'ugc_domains',
		'comments'     => 'comments_ugc',
		'kw_render'    => 'keywords_render',
		'kw_max'       => 'keywords_max',
		'kw_per_url'   => 'keywords_per_url',
	);

	public static function runtime( $runtime, $stored ): array {
		$own = (array) ( $stored['links'] ?? array() );
		foreach ( self::RUNTIME as $short => $key ) {
			if ( array_key_exists( $key, $own ) ) {
				$runtime['links'][ $short ] = $own[ $key ];
			}
		}
		return (array) $runtime;
	}

	public static function saved( string $section ): void {
		if ( 'links' !== $section ) {
			return;
		}
		KeywordMap::compile();
		if ( Config::get( 'links.check_enabled', false ) ) {
			Queue::push( Checker::JOB, 'run', array(), 10 );
		}
	}

	public static function schema( $fields, $section ): array {
		if ( 'links' !== $section ) {
			return (array) $fields;
		}
		$toggle = static fn ( string $key, string $label, bool $default = false ): array => array( 'key' => $key, 'type' => 'toggle', 'label' => $label, 'default' => $default );
		$list   = static fn ( string $key, string $label ): array => array( 'key' => $key, 'type' => 'list', 'label' => $label, 'default' => array() );
		$number = static fn ( string $key, string $label, int $default, int $min, int $max ): array => array( 'key' => $key, 'type' => 'number', 'label' => $label, 'default' => $default, 'min' => $min, 'max' => $max );
		return array(
			$toggle( 'nofollow_external', __( 'nofollow on external links', 'ux-studio' ) ),
			$toggle( 'new_tab_external', __( 'Open external links in a new window', 'ux-studio' ) ),
			$toggle( 'nofollow_images', __( 'nofollow on links to images', 'ux-studio' ) ),
			$toggle( 'new_tab_images', __( 'Open links to images in a new window', 'ux-studio' ) ),
			$toggle( 'comments_ugc', __( 'Mark links in comments as user content (nofollow ugc)', 'ux-studio' ), true ),
			$list( 'only_domains', __( 'Apply only to these domains (one per line, empty means all)', 'ux-studio' ) ),
			$list( 'exclude_domains', __( 'Never apply to these domains (one per line)', 'ux-studio' ) ),
			$list( 'sponsored_domains', __( 'Domains marked as sponsored (one per line)', 'ux-studio' ) ),
			$list( 'ugc_domains', __( 'Domains marked as user content (one per line)', 'ux-studio' ) ),
			$toggle( 'keywords_render', __( 'Link keywords of the map while the page is shown', 'ux-studio' ) ),
			$toggle( 'keywords_inflect', __( 'Match Czech inflected forms of keywords', 'ux-studio' ) ),
			$number( 'keywords_max', __( 'Most keyword links on one page', 'ux-studio' ), 3, 1, 20 ),
			$number( 'keywords_per_url', __( 'Most links to one address on a page', 'ux-studio' ), 1, 1, 5 ),
			$toggle( 'check_enabled', __( 'Check links for errors in the background', 'ux-studio' ) ),
			$number( 'check_interval', __( 'Check a working link again after (days)', 'ux-studio' ), 14, 1, 90 ),
			$number( 'check_retries', __( 'Failures before a link is reported', 'ux-studio' ), 2, 1, 5 ),
			$number( 'check_delay', __( 'Seconds between requests to one site', 'ux-studio' ), 3, 1, 60 ),
			$list( 'check_ignore', __( 'Never check these addresses (one per line)', 'ux-studio' ) ),
		);
	}
}
