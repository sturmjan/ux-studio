<?php
/**
 * Migration from The SEO Framework into the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Core\Migration\PluginInfo;
use UxStudio\Modules\Redirects\Url;
use UxStudio\Seo\Compat\Foreign\SeoFramework;

defined( 'ABSPATH' ) || exit;

/**
 * Storage: option autodescription-site-settings (archives of content types under `pta`), post meta `_genesis_*`
 * and friends (the same keys the Genesis theme uses), one array per term and user. The plugin has no templates: it
 * builds titles from settings and adds the site name to custom titles too, so templates and titles are composed
 * here to print the same result.
 */
final class SeoFrameworkSource extends AbstractSeoSource {

	private const OPTION    = 'autodescription-site-settings';
	private const TERM_META = 'autodescription-term-settings';
	private const USER_META = 'autodescription-user-settings';

	private const POST_KEYS = array(
		'_genesis_title',
		'_tsf_title_no_blogname',
		'_genesis_description',
		'_genesis_canonical_uri',
		'redirect',
		'_social_image_url',
		'_social_image_id',
		'_genesis_noindex',
		'_genesis_nofollow',
		'_genesis_noarchive',
		'exclude_local_search',
		'exclude_from_archive',
		'_open_graph_title',
		'_open_graph_description',
		'_twitter_title',
		'_twitter_description',
		'_tsf_twitter_card_type',
	);

	/** Keys any theme or plugin can use as well. */
	private const GENERIC_KEYS = array( 'redirect', 'exclude_local_search', 'exclude_from_archive' );

	/** Settings of the plugin that decide what the site prints and are not stored until somebody saves the page. */
	private const DEFAULTS = array(
		'title_separator'            => 'hyphen',
		'title_location'             => 'right',
		'home_title_location'        => 'right',
		'title_rem_additions'        => 0,
		'title_rem_prefixes'         => 0,
		'social_title_rem_additions' => 1,
		'homepage_tagline'           => 1,
		'auto_description'           => 1,
		'author_noindex'             => 0,
		'date_noindex'               => 1,
		'search_noindex'             => 1,
		'noindex_post_types'         => array( 'attachment' => 1 ),
		'noindex_taxonomies'         => array( 'post_format' => 1 ),
		'set_copyright_directives'   => 1,
		'max_snippet_length'         => -1,
		'max_image_preview'          => 'large',
		'max_video_preview'          => -1,
		'twitter_card'               => 'summary_large_image',
		'og_tags'                    => 1,
		'twitter_tags'               => 1,
		'sitemaps_output'            => 1,
		'sitemaps_robots'            => 1,
		'ld_json_enabled'            => 1,
		'ld_json_breadcrumbs'        => 1,
		'knowledge_output'           => 1,
		'knowledge_type'             => 'organization',
		'knowledge_logo'             => 1,
		'excerpt_the_feed'           => 1,
		'source_the_feed'            => 1,
	);

	private const SEPARATORS = array(
		'hyphen' => '-',
		'pipe'   => '|',
		'ndash'  => "\u{2013}",
		'mdash'  => "\u{2014}",
		'bull'   => "\u{2022}",
		'middot' => "\u{00B7}",
		'lsaquo' => "\u{2039}",
		'rsaquo' => "\u{203A}",
		'frasl'  => "\u{2044}",
		'laquo'  => "\u{00AB}",
		'raquo'  => "\u{00BB}",
		'le'     => "\u{2264}",
		'ge'     => "\u{2265}",
		// A bare "<" would be taken for the start of a tag and removed by the sanitiser.
		'lt'     => "\u{2039}",
		'gt'     => "\u{203A}",
	);

	/** @var array<int, array{key:string,origin:string,url:string}>|null */
	private ?array $listed_redirects = null;

	public function plugin_slugs(): array {
		return array( 'autodescription' );
	}

	protected function option_names(): array {
		return array( self::OPTION );
	}

	protected function flavor(): string {
		return SeoFramework::id();
	}

	protected function prefix( string $type ): string {
		return 'post' === $type ? '_genesis_' : ( 'term' === $type ? self::TERM_META : self::USER_META );
	}

	public function forget(): void {
		$this->listed_redirects = null;
		parent::forget();
	}

	/* ── Reading the settings ── */

	/** @return array<string, mixed> */
	private function stored(): array {
		$value = $this->opt( self::OPTION );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Effective value: saved one or the default of the plugin.
	 *
	 * @return mixed
	 */
	private function s( string $key ) {
		return $this->stored()[ $key ] ?? self::DEFAULTS[ $key ] ?? '';
	}

	private function str( string $key ): string {
		$value = $this->s( $key );
		return is_scalar( $value ) ? (string) $value : '';
	}

	private function on( string $key ): bool {
		return ! empty( $this->s( $key ) );
	}

	/** Is a content type or taxonomy listed in a checkbox array such as noindex_post_types? */
	private function listed( string $key, string $name ): bool {
		$value = $this->s( $key );
		return is_array( $value ) && ! empty( $value[ $name ] );
	}

	/** Stored text may hold entities; templates are plain text. */
	private function text( $value ): string {
		return is_scalar( $value ) ? trim( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
	}

	/** The name added to titles, as a variable unless the plugin has a name of its own. */
	private function name(): string {
		$own = $this->text( $this->s( 'site_title' ) );
		return '' !== $own ? $own : '%sitename%';
	}

	/** A title with the site name where the plugin puts it (page numbers go before the name). */
	private function brand( string $title, bool $branded = true ): string {
		if ( ! $branded || $this->on( 'title_rem_additions' ) ) {
			return $title;
		}
		return 'left' === $this->str( 'title_location' )
			? $this->name() . ' %sep% ' . $title . ' %page%'
			: $title . ' %page% %sep% ' . $this->name();
	}

	private function front_brand( string $title ): string {
		$addition = $this->text( $this->s( 'homepage_title_tagline' ) );
		$addition = '' !== $addition ? $addition : '%sitedesc%';
		if ( ! $this->on( 'homepage_tagline' ) ) {
			return $title;
		}
		return 'left' === $this->str( 'home_title_location' )
			? $addition . ' %sep% ' . $title . ' %page%'
			: $title . ' %page% %sep% ' . $addition;
	}

	/** Core string in the language of the site. */
	private static function core_text( string $text, string $context = '' ): string {
		$switched = function_exists( 'switch_to_locale' ) && function_exists( 'get_locale' ) && switch_to_locale( get_locale() );
		if ( '' !== $context && function_exists( '_x' ) ) {
			$out = _x( $text, $context, 'default' ); // phpcs:ignore WordPress.WP.I18n -- the string of core the old plugin prints.
		} else {
			$out = __( $text, 'default' ); // phpcs:ignore WordPress.WP.I18n -- the string of core the old plugin prints.
		}
		if ( $switched ) {
			restore_previous_locale();
		}
		return html_entity_decode( $out, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	private function prefixed( string $prefix, string $title ): string {
		return $this->on( 'title_rem_prefixes' ) ? $title : $prefix . ' ' . $title;
	}

	/** Term title as generated by the plugin, without the site name. */
	private function term_title( string $taxonomy ): string {
		if ( 'category' === $taxonomy ) {
			return $this->prefixed( self::core_text( 'Category:', 'category archive title prefix' ), '%term%' );
		}
		if ( 'post_tag' === $taxonomy ) {
			return $this->prefixed( self::core_text( 'Tag:', 'tag archive title prefix' ), '%term%' );
		}
		$object = function_exists( 'get_taxonomy' ) ? get_taxonomy( $taxonomy ) : false;
		$label  = $object ? (string) ( $object->labels->singular_name ?? '' ) : '';
		return '' === $label ? '%term%' : $this->prefixed( $label . ':', '%term%' );
	}

	private function author_title(): string {
		return $this->prefixed( self::core_text( 'Author:', 'author archive title prefix' ), '%name%' );
	}

	/** @return array<string, true> Public content types or taxonomies plus those the settings name. */
	private function known( string $function, array $keys ): array {
		$names = function_exists( $function ) ? (array) $function( array( 'public' => true ) ) : array();
		$names = array_fill_keys( array_map( 'strval', $names ), true );
		foreach ( $keys as $key ) {
			foreach ( array_keys( (array) $this->s( $key ) ) as $name ) {
				$names[ (string) $name ] = true;
			}
		}
		return $names;
	}

	/** @return array<string, bool> Robots switched on in the settings, `$prefix_x` holds the content type or taxonomy. */
	private function list_robots( string $suffix, string $name ): array {
		$out = array();
		foreach ( array( 'noindex' => array( 'index', false ), 'nofollow' => array( 'follow', false ), 'noarchive' => array( 'noarchive', true ) ) as $key => $to ) {
			if ( $this->listed( $key . '_' . $suffix, $name ) ) {
				$out[ $to[0] ] = $to[1];
			}
		}
		return $out;
	}

	/** @return array<string, bool> Robots of `<name>_noindex` style switches. */
	private function flag_robots( string $name ): array {
		$out = array();
		foreach ( array( 'noindex' => array( 'index', false ), 'nofollow' => array( 'follow', false ), 'noarchive' => array( 'noarchive', true ) ) as $key => $to ) {
			if ( $this->on( $name . '_' . $key ) ) {
				$out[ $to[0] ] = $to[1];
			}
		}
		return $out;
	}

	/* ── Settings ── */

	private function home(): array {
		$static = 'page' === get_option( 'show_on_front' );
		$custom = $this->text( $this->s( 'homepage_title' ) );
		$entry  = array( 'title' => $this->front_brand( '' !== $custom ? $this->convert( $custom ) : $this->name() ) );

		$description          = $this->text( $this->s( 'homepage_description' ) );
		$entry['description'] = '' !== $description ? $this->convert( $description ) : ( $static && $this->on( 'auto_description' ) ? '%excerpt%' : '' );

		$robots = $this->flag_robots( 'homepage' );
		if ( $robots ) {
			$entry['robots'] = $robots;
		}
		$og = $this->text( $this->s( 'homepage_og_title' ) );
		if ( '' !== $og ) {
			$entry['og_title'] = $this->convert( $og );
		} elseif ( $this->on( 'social_title_rem_additions' ) ) {
			$entry['og_title'] = '' !== $custom ? $this->convert( $custom ) : $this->name();
		}
		$og = $this->text( $this->s( 'homepage_og_description' ) );
		if ( '' !== $og ) {
			$entry['og_description'] = $this->convert( $og );
		}
		$image = $this->library_id( (int) $this->s( 'homepage_social_image_id' ), $this->str( 'homepage_social_image_url' ) );
		if ( $image ) {
			$entry['og_image'] = $image;
		}
		return $entry;
	}

	private function library_id( int $id, string $url ): int {
		$pair = $this->image_pair( $id, $url );
		return (int) ( $pair['image_id'] ?? $this->attachment_of( $url ) );
	}

	/** Archive of one content type, settings under `pta`. */
	private function archive_entry( string $type, array $meta ): array {
		$custom = $this->text( $meta['doctitle'] ?? '' );
		$prefix = $this->prefixed( self::core_text( 'Archives:', 'post type archive title prefix' ), '%pt_plural%' );
		$entry  = array(
			'title'       => $this->brand( '' !== $custom ? $this->convert( $custom ) : $prefix, empty( $meta['title_no_blog_name'] ) ),
			'description' => $this->convert( $this->text( $meta['description'] ?? '' ) ),
		);
		$robots = $this->list_robots( 'post_types', $type );
		foreach ( array( 'noindex' => array( 'index', false ), 'nofollow' => array( 'follow', false ), 'noarchive' => array( 'noarchive', true ) ) as $key => $to ) {
			$qubit = (int) ( $meta[ $key ] ?? 0 );
			if ( $qubit > 0 ) {
				$robots[ $to[0] ] = $to[1];
			} elseif ( $qubit < 0 && 'noarchive' !== $key ) {
				$robots[ $to[0] ] = true;
			}
		}
		if ( $robots ) {
			$entry['robots'] = $robots;
		}
		$og = $this->text( $meta['og_title'] ?? '' );
		if ( '' !== $og ) {
			$entry['og_title'] = $this->convert( $og );
		} elseif ( $this->on( 'social_title_rem_additions' ) ) {
			$entry['og_title'] = '' !== $custom ? $this->convert( $custom ) : $prefix;
		}
		$og = $this->text( $meta['og_description'] ?? '' );
		if ( '' !== $og ) {
			$entry['og_description'] = $this->convert( $og );
		}
		$image = $this->library_id( (int) ( $meta['social_image_id'] ?? 0 ), (string) ( $meta['social_image_url'] ?? '' ) );
		if ( $image ) {
			$entry['og_image'] = $image;
		}
		return $entry;
	}

	private function titles(): array {
		$auto = $this->on( 'auto_description' );
		$rem  = $this->on( 'social_title_rem_additions' );
		$t    = array(
			'separator'            => self::SEPARATORS[ $this->str( 'title_separator' ) ] ?? '-',
			'noindex_search'       => $this->on( 'search_noindex' ),
			'noindex_subpages'     => $this->on( 'paged_noindex' ),
			'noindex_empty_terms'  => true,
			'noindex_protected'    => true,
			'home'                 => $this->home(),
		);

		$default = $this->flag_robots( 'site' );
		if ( $this->on( 'set_copyright_directives' ) ) {
			$default['max_snippet']       = (int) $this->s( 'max_snippet_length' );
			$default['max_video_preview'] = (int) $this->s( 'max_video_preview' );
			$default['max_image_preview'] = $this->str( 'max_image_preview' );
			if ( -1 === $default['max_snippet'] && -1 === $default['max_video_preview'] && 'large' === $default['max_image_preview'] ) {
				unset( $default['max_snippet'], $default['max_video_preview'], $default['max_image_preview'] );
			}
		}
		if ( $default ) {
			$t['robots_default'] = $default;
		}

		$disabled = (array) $this->s( 'disabled_post_types' );
		foreach ( array_keys( $this->known( 'get_post_types', array( 'noindex_post_types', 'nofollow_post_types', 'noarchive_post_types' ) ) ) as $type ) {
			if ( ! empty( $disabled[ $type ] ) ) {
				continue;
			}
			$entry = array(
				'title'       => $this->brand( '%title%' ),
				'description' => $auto ? '%excerpt%' : '',
			);
			if ( $rem ) {
				$entry['og_title'] = '%title%';
			}
			$robots = $this->list_robots( 'post_types', (string) $type );
			if ( $robots ) {
				$entry['robots'] = $robots;
			}
			$t['pt'][ $type ] = $entry;
		}

		$disabled = (array) $this->s( 'disabled_taxonomies' );
		foreach ( array_keys( $this->known( 'get_taxonomies', array( 'noindex_taxonomies', 'nofollow_taxonomies', 'noarchive_taxonomies' ) ) ) as $taxonomy ) {
			if ( ! empty( $disabled[ $taxonomy ] ) ) {
				continue;
			}
			$title = $this->term_title( (string) $taxonomy );
			$entry = array(
				'title'       => $this->brand( $title ),
				'description' => $auto ? '%term_description%' : '',
			);
			if ( $rem ) {
				$entry['og_title'] = $title;
			}
			$robots = $this->list_robots( 'taxonomies', (string) $taxonomy ) + $this->type_robots( (string) $taxonomy );
			if ( $robots ) {
				$entry['robots'] = $robots;
			}
			$t['tax'][ $taxonomy ] = $entry;
		}

		$pta = (array) $this->s( 'pta' );
		foreach ( array_keys( $this->known( 'get_post_types', array() ) + $pta ) as $type ) {
			$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( (string) $type ) : null;
			if ( ! isset( $pta[ $type ] ) && empty( $object->has_archive ) ) {
				continue;
			}
			$t['archive'][ $type ] = $this->archive_entry( (string) $type, (array) ( $pta[ $type ] ?? array() ) );
		}

		$t['author'] = array(
			'title'       => $this->brand( $this->author_title() ),
			'description' => $auto ? '%user_description%' : '',
		);
		if ( $rem ) {
			$t['author']['og_title'] = $this->author_title();
		}
		$robots = $this->flag_robots( 'author' );
		if ( $robots ) {
			$t['author']['robots'] = $robots;
		}
		$t['date'] = array( 'title' => $this->brand( '%date%' ) );
		$robots    = $this->flag_robots( 'date' );
		if ( $robots ) {
			$t['date']['robots'] = $robots;
		}
		/* The sentences of the plugin, taken from WordPress itself. */
		$t['search'] = array( 'title' => $this->brand( sprintf( self::core_text( 'Search Results for &#8220;%s&#8221;' ), '%search_query%' ) ) );
		$robots      = $this->flag_robots( 'search' );
		unset( $robots['index'] ); // noindex_search covers it.
		if ( $robots ) {
			$t['search']['robots'] = $robots;
		}
		$t['error404'] = array( 'title' => $this->brand( self::core_text( 'Page not found' ) ) );
		return $t;
	}

	/** A term is hidden when all content types of its taxonomy are. */
	private function type_robots( string $taxonomy ): array {
		$object = function_exists( 'get_taxonomy' ) ? get_taxonomy( $taxonomy ) : false;
		$types  = $object ? (array) ( $object->object_type ?? array() ) : array();
		if ( ! $types ) {
			return array();
		}
		$out = null;
		foreach ( $types as $type ) {
			$robots = $this->list_robots( 'post_types', (string) $type );
			$out    = null === $out ? $robots : array_intersect_key( $out, $robots );
		}
		return (array) $out;
	}

	protected function build_sections(): array {
		if ( ! $this->stored() ) {
			return array();
		}

		$social = array();
		$image  = $this->library_id( (int) $this->s( 'social_image_fb_id' ), $this->str( 'social_image_fb_url' ) );
		if ( $image ) {
			$social['default_image_id'] = $image;
		}
		if ( in_array( $this->str( 'twitter_card' ), array( 'summary', 'summary_large_image' ), true ) ) {
			$social['twitter_card'] = $this->str( 'twitter_card' );
		}
		foreach ( array( 'twitter_site' => 'twitter_site', 'facebook_publisher' => 'facebook_url' ) as $from => $to ) {
			if ( '' !== $this->str( $from ) ) {
				$social[ $to ] = $this->str( $from );
			}
		}

		$verification = array();
		foreach ( array( 'google_verification' => 'google', 'bing_verification' => 'bing', 'yandex_verification' => 'yandex', 'baidu_verification' => 'baidu', 'pint_verification' => 'pinterest' ) as $from => $to ) {
			if ( '' !== $this->str( $from ) ) {
				$verification[ $to ] = $this->str( $from );
			}
		}
		if ( '' !== $this->str( 'facebook_verification' ) ) {
			$verification['custom'] = '<meta name="facebook-domain-verification" content="' . htmlspecialchars( $this->str( 'facebook_verification' ), ENT_QUOTES ) . '" />';
		}

		$entity = array();
		if ( $this->on( 'knowledge_output' ) ) {
			$entity['type'] = 'person' === $this->str( 'knowledge_type' ) ? 'person' : 'organization';
			$values         = array( 'name' => $this->text( $this->s( 'knowledge_name' ) ) );
			if ( $this->on( 'knowledge_logo' ) ) {
				$values['logo_id'] = $this->library_id( (int) $this->s( 'knowledge_logo_id' ), $this->str( 'knowledge_logo_url' ) );
			}
			$profiles = array();
			foreach ( array( 'facebook', 'twitter', 'instagram', 'youtube', 'linkedin', 'pinterest', 'tiktok', 'soundcloud', 'tumblr' ) as $network ) {
				$profiles[] = $this->str( 'knowledge_' . $network );
			}
			$values['profiles'] = array_values( array_unique( array_filter( $profiles ) ) );
			$entity            += array_filter( $values );
		}
		if ( '' !== $this->text( $this->s( 'site_title' ) ) ) {
			$entity['site_name'] = $this->text( $this->s( 'site_title' ) );
		}

		$urls = array();
		if ( $this->listed_base( 'category' ) ) {
			$urls['strip_category_base'] = true;
		}
		if ( $this->on( 'source_the_feed' ) ) {
			$urls['rss_after'] = '<a href="%url%" rel="nofollow">' . esc_html( $this->feed_source() ) . '</a>';
		}

		$robots = array();
		if ( ! $this->on( 'sitemaps_robots' ) ) {
			$robots['sitemap_line'] = false;
		}
		if ( $this->on( 'robotstxt_block_ai' ) ) {
			$robots['blocked_bots'] = array( 'Amazonbot', 'Applebot-Extended', 'CCBot', 'ClaudeBot', 'GPTBot', 'Google-Extended', 'meta-externalagent' );
		}

		return array(
			'titles'       => $this->titles(),
			'social'       => $social,
			'verification' => $verification,
			'entity'       => $entity,
			'urls'         => $urls,
			'robots'       => $robots,
			'breadcrumbs'  => array( 'separator' => "\u{203A}" ),
		);
	}

	private function feed_source(): string {
		return function_exists( '_x' ) ? _x( 'Source', 'The content source', 'autodescription' ) : 'Source'; // phpcs:ignore WordPress.WP.I18n -- the link text of the old plugin.
	}

	private function listed_base( string $taxonomy ): bool {
		$bases = (array) $this->s( 'remove_taxonomy_bases' );
		return ! empty( $bases[ $taxonomy ] ) || in_array( $taxonomy, $bases, true );
	}

	protected function indexnow_key(): string {
		return '';
	}

	protected function parts(): array {
		return array(
			'meta'        => true,
			'social'      => $this->on( 'og_tags' ) || $this->on( 'twitter_tags' ),
			'sitemap'     => $this->on( 'sitemaps_output' ),
			'schema'      => $this->on( 'ld_json_enabled' ),
			'breadcrumbs' => $this->on( 'ld_json_breadcrumbs' ),
			'urls'        => $this->listed_base( 'category' ) || $this->on( 'source_the_feed' ),
			'compat'      => true,
		);
	}

	/* ── Objects ── */

	/** Fields of a term or user array under the names of the post meta. */
	private const ARRAY_FIELDS = array(
		'doctitle'           => '_genesis_title',
		'title_no_blog_name' => '_tsf_title_no_blogname',
		'description'        => '_genesis_description',
		'canonical'          => '_genesis_canonical_uri',
		'social_image_url'   => '_social_image_url',
		'social_image_id'    => '_social_image_id',
		'noindex'            => '_genesis_noindex',
		'nofollow'           => '_genesis_nofollow',
		'noarchive'          => '_genesis_noarchive',
		'og_title'           => '_open_graph_title',
		'og_description'     => '_open_graph_description',
		'tw_title'           => '_twitter_title',
		'tw_description'     => '_twitter_description',
		'tw_card_type'       => '_tsf_twitter_card_type',
	);

	/** @return array<string, string> Data of one object under the post meta names. */
	private function fields( string $type, array $meta ): array {
		$out = array();
		if ( 'post' === $type ) {
			foreach ( self::POST_KEYS as $key ) {
				if ( isset( $meta[ $key ] ) && is_scalar( $meta[ $key ] ) ) {
					$out[ $key ] = (string) $meta[ $key ];
				}
			}
			return $out;
		}
		$data = $meta[ 'term' === $type ? self::TERM_META : self::USER_META ] ?? array();
		foreach ( self::ARRAY_FIELDS as $from => $to ) {
			if ( is_array( $data ) && isset( $data[ $from ] ) && is_scalar( $data[ $from ] ) ) {
				$out[ $to ] = (string) $data[ $from ];
			}
		}
		return $out;
	}

	protected function object_patch( string $type, int $id, array $meta ): array {
		$taxonomy = '';
		if ( 'post' === $type ) {
			if ( $this->listed( 'disabled_post_types', (string) get_post_type( $id ) ) ) {
				return array();
			}
		} elseif ( 'term' === $type ) {
			$term     = get_term( $id );
			$taxonomy = $term instanceof \WP_Term ? $term->taxonomy : '';
			if ( $this->listed( 'disabled_taxonomies', $taxonomy ) ) {
				return array();
			}
		}
		$f     = $this->fields( $type, $meta );
		$get   = static fn ( string $key ): string => $f[ $key ] ?? '';
		$front = 'post' === $type && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $id;

		$own         = $this->text( $get( '_genesis_title' ) );
		$description = $this->text( $get( '_genesis_description' ) );
		$og_title    = $this->text( $get( '_open_graph_title' ) );
		$og_desc     = $this->text( $get( '_open_graph_description' ) );
		$tw_title    = $this->text( $get( '_twitter_title' ) );
		$tw_desc     = $this->text( $get( '_twitter_description' ) );
		$canonical   = $get( '_genesis_canonical_uri' );
		$card        = $get( '_tsf_twitter_card_type' );
		$image_id    = (int) $get( '_social_image_id' );
		$image_url   = $get( '_social_image_url' );
		$branded     = '1' !== $get( '_tsf_title_no_blogname' );

		if ( $front ) {
			// The home page settings win over what the page itself holds.
			$home        = fn ( string $key, string $fallback ): string => '' !== $this->text( $this->s( $key ) ) ? $this->text( $this->s( $key ) ) : $fallback;
			$own         = '' !== $own ? $home( 'homepage_title', $own ) : '';
			$description = '' !== $description ? $home( 'homepage_description', $description ) : '';
			$og_title    = '' !== $og_title ? $home( 'homepage_og_title', $og_title ) : '';
			$og_desc     = '' !== $og_desc ? $home( 'homepage_og_description', $og_desc ) : '';
			$tw_title    = $home( 'homepage_twitter_title', $tw_title );
			$tw_desc     = $home( 'homepage_twitter_description', $tw_desc );
			$canonical   = $home( 'homepage_canonical', $canonical );
			$card        = $home( 'homepage_twitter_card_type', $card );
			if ( '' !== $this->str( 'homepage_social_image_url' ) ) {
				$image_id  = (int) $this->s( 'homepage_social_image_id' );
				$image_url = $this->str( 'homepage_social_image_url' );
			}
		}

		$title = '';
		if ( '' !== $own ) {
			$text  = $this->convert( $own );
			$title = $front ? $this->front_brand( $text ) : $this->brand( $text, $branded );
		} elseif ( ! $branded && ! $front && ! $this->on( 'title_rem_additions' ) ) {
			// The generated title of this object goes without the site name.
			$title = 'post' === $type ? '%title%' : ( 'term' === $type ? $this->term_title( $taxonomy ) : $this->author_title() );
		}

		$patch = array(
			'title'       => $title,
			'description' => $this->convert( $description ),
			'canonical'   => $this->absolute( $canonical ),
		);

		$robots = array();
		foreach ( array( '_genesis_noindex' => 'index', '_genesis_nofollow' => 'follow' ) as $key => $directive ) {
			$qubit = (int) $get( $key );
			if ( 0 !== $qubit ) {
				$robots[ $directive ] = $qubit < 0;
			}
		}
		if ( (int) $get( '_genesis_noarchive' ) > 0 ) {
			$robots['noarchive'] = true;
		}
		if ( $robots ) {
			$patch['robots'] = $robots;
		}

		// Social titles go without the site name, also those taken from the custom title.
		if ( '' === $og_title && '' !== $own && $this->on( 'social_title_rem_additions' ) ) {
			$og_title = $own;
		}
		$og = array_filter(
			array(
				'title'       => $this->convert( $og_title ),
				'description' => $this->convert( $og_desc ),
			) + $this->image_pair( $image_id, $image_url )
		);
		if ( $og ) {
			$patch['og'] = $og;
		}
		$x = array_filter(
			array(
				'title'       => $this->convert( $tw_title ),
				'description' => $this->convert( $tw_desc ),
			)
		);
		if ( $x ) {
			$x['use_og'] = false;
		}
		if ( in_array( $card, array( 'summary', 'summary_large_image' ), true ) ) {
			$x['card'] = $card;
		}
		if ( $x ) {
			$patch['x'] = $x;
		}

		if ( 'post' === $type ) {
			foreach ( $meta as $key => $value ) {
				if ( str_starts_with( (string) $key, '_primary_term_' ) && is_numeric( $value ) && (int) $value > 0 ) {
					$patch['primary'][ substr( (string) $key, 14 ) ] = (int) $value;
				}
			}
		}
		return $patch;
	}

	/** The plugin accepts an address relative to the site. */
	private function absolute( string $url ): string {
		if ( '' === $url || ! str_starts_with( $url, '/' ) || str_starts_with( $url, '//' ) ) {
			return $url;
		}
		$home = (string) home_url( '/' );
		return (string) parse_url( $home, PHP_URL_SCHEME ) . '://' . (string) parse_url( $home, PHP_URL_HOST ) . ( parse_url( $home, PHP_URL_PORT ) ? ':' . parse_url( $home, PHP_URL_PORT ) : '' ) . $url;
	}

	/* ── Posts have no common key prefix ── */

	/** Was the plugin ever here? Its option is written on activation. */
	private function was_used(): bool {
		return false !== get_option( self::OPTION, false ) || null !== PluginInfo::find( 'autodescription' );
	}

	/** @return string[] Keys to look for: the generic names belong to somebody else on a site without this plugin. */
	private function post_keys(): array {
		return $this->was_used() ? self::POST_KEYS : array_values( array_diff( self::POST_KEYS, self::GENERIC_KEYS ) );
	}

	/** @return array{0:string,1:string[]} WHERE condition of the meta keys and its arguments. */
	private function post_where(): array {
		global $wpdb;
		$keys = $this->post_keys();
		$in   = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		return array( "(meta_key IN ({$in}) OR meta_key LIKE %s)", array_merge( $keys, array( $wpdb->esc_like( '_primary_term_' ) . '%' ) ) );
	}

	/** A failed query must not look like an empty result. */
	private function assert_query(): void {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( $wpdb->last_error );
		}
	}

	protected function count_stream( string $stream, array $options ): int {
		global $wpdb;
		if ( 'posts' !== $stream ) {
			return parent::count_stream( $stream, $options );
		}
		list( $where, $args ) = $this->post_where();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery -- placeholders built above.
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE {$where}", $args ) );
		$this->assert_query();
		return $count;
	}

	protected function read_stream( string $stream, int $after, int $limit, array $options ): array {
		global $wpdb;
		if ( 'posts' !== $stream ) {
			return parent::read_stream( $stream, $after, $limit, $options );
		}
		list( $where, $args ) = $this->post_where();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery -- placeholders built above, integer list.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE {$where} AND post_id > %d ORDER BY post_id LIMIT %d", array_merge( $args, array( $after, $limit ) ) ) ) );
		$this->assert_query();
		if ( ! $ids ) {
			return array();
		}
		$list = implode( ',', $ids );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id AS object_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$list}) AND {$where}", $args ), ARRAY_A );
		// phpcs:enable
		$this->assert_query();
		$meta = array();
		foreach ( $rows as $row ) {
			$meta[ (int) $row['object_id'] ][ (string) $row['meta_key'] ] = self::decode( (string) $row['meta_value'] );
		}
		return array_map(
			static fn ( int $id ): array => array( 'cursor' => $id, 'key' => (string) $id, 'id' => $id, 'meta' => $meta[ $id ] ?? array() ),
			$ids
		);
	}

	protected function kept_meta( string $type, int $id, array $meta ): array {
		if ( 'post' !== $type ) {
			return $meta;
		}
		$out = array();
		foreach ( (array) get_metadata( 'post', $id ) as $key => $values ) {
			if ( in_array( (string) $key, self::POST_KEYS, true ) || str_starts_with( (string) $key, '_primary_term_' ) ) {
				$value       = is_array( $values ) ? reset( $values ) : $values;
				$out[ $key ] = self::decode( (string) $value );
			}
		}
		return $out;
	}

	/* ── Redirects ── */

	private static function path_of( string $link ): string {
		if ( '' === $link ) {
			return '';
		}
		$path  = Url::strip_home_path( (string) parse_url( $link, PHP_URL_PATH ) );
		$query = (string) parse_url( $link, PHP_URL_QUERY );
		return $path . ( '' !== $query ? '?' . $query : '' );
	}

	/** @return array<int, array{key:string,origin:string,url:string}> Redirects of archives, terms and users. */
	private function other_redirects(): array {
		if ( null !== $this->listed_redirects ) {
			return $this->listed_redirects;
		}
		$out = array();
		$add = static function ( string $key, $link, $url ) use ( &$out ): void {
			$origin = is_string( $link ) ? self::path_of( $link ) : '';
			if ( is_string( $url ) && '' !== $url && '' !== $origin && '/' !== $origin ) {
				$out[] = array( 'key' => $key, 'origin' => $origin, 'url' => $url );
			}
		};
		foreach ( (array) $this->s( 'pta' ) as $type => $data ) {
			if ( ! empty( $data['redirect'] ) && function_exists( 'get_post_type_archive_link' ) ) {
				$add( 'a' . $type, get_post_type_archive_link( (string) $type ), $data['redirect'] );
			}
		}
		foreach ( array( 'term' => self::TERM_META, 'user' => self::USER_META ) as $type => $key ) {
			$after = 0;
			do {
				$items = $this->read_meta_objects( $type, $key, $after, 500 );
				foreach ( $items as $item ) {
					$after = (int) $item['cursor'];
					$data  = $item['meta'][ $key ] ?? null;
					if ( ! is_array( $data ) || empty( $data['redirect'] ) ) {
						continue;
					}
					if ( 'term' === $type ) {
						$term = get_term( $item['id'] );
						$link = $term instanceof \WP_Term && function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
					} else {
						$link = get_userdata( $item['id'] ) && function_exists( 'get_author_posts_url' ) ? get_author_posts_url( $item['id'] ) : '';
					}
					$add( $type . $item['id'], $link, $data['redirect'] );
				}
			} while ( 500 === count( $items ) );
		}
		return $this->listed_redirects = $out;
	}

	protected function count_redirects(): int {
		global $wpdb;
		$posts = $this->was_used() ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", 'redirect' ) ) : 0;
		return count( $this->other_redirects() ) + $posts;
	}

	private static function redirect_row( string $origin, string $target ): array {
		return array(
			'sources' => array( $origin ),
			'match'   => 'exact',
			'target'  => preg_match( '#^(https?://|//|/)#i', $target ) ? $target : '/' . $target,
			'code'    => 301,
			'enabled' => true,
		);
	}

	protected function read_redirects( int $after, int $limit ): array {
		global $wpdb;
		$other = $this->other_redirects();
		$count = count( $other );
		$out   = array();
		for ( $i = $after; $i < $count && count( $out ) < $limit; $i++ ) {
			$out[] = array(
				'cursor' => $i + 1,
				'key'    => $other[ $i ]['key'],
				'label'  => $other[ $i ]['origin'],
				'rows'   => array( self::redirect_row( $other[ $i ]['origin'], $other[ $i ]['url'] ) ),
			);
		}
		if ( count( $out ) >= $limit || ! $this->was_used() ) {
			return $out;
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' AND post_id > %d ORDER BY post_id LIMIT %d", 'redirect', max( 0, $after - $count ), $limit - count( $out ) ), ARRAY_A );
		foreach ( $rows as $row ) {
			$id   = (int) $row['post_id'];
			$type = (string) get_post_type( $id );
			$from = $type && ! $this->listed( 'disabled_post_types', $type ) ? self::path_of( (string) get_permalink( $id ) ) : '';
			$out[] = array(
				'cursor' => $count + $id,
				'key'    => 'm' . $id,
				'label'  => $from,
				// The front page cannot be redirected by a rule of this kind.
				'rows'   => '' === $from || '/' === $from ? array() : array( self::redirect_row( $from, (string) $row['meta_value'] ) ),
			);
		}
		return $out;
	}

	/* ── Readiness ── */

	private function count_flag( string $key ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", $key ) );
	}

	protected function plugin_findings(): array {
		if ( ! $this->stored() ) {
			return array();
		}
		$rows = array(
			self::finding( 'tsf-titles', 'differs', __( 'Generated titles and descriptions', 'ux-studio' ), __( 'The SEO Framework builds them while the page is shown. UX1 Studio gets templates with the same result; descriptions taken from the text can be cut a little differently, date archives lose the "Month:" style prefix and protected or private content is not marked in the title.', 'ux-studio' ) ),
		);

		$excluded = $this->count_flag( 'exclude_local_search' ) + $this->count_flag( 'exclude_from_archive' );
		if ( $excluded ) {
			$rows[] = self::finding( 'tsf-excluded', 'cannot', __( 'Content hidden from the site search or from archives', 'ux-studio' ), __( 'UX1 Studio has no such switch, the content shows up there again.', 'ux-studio' ), $excluded );
		}
		if ( $this->count_redirects() ) {
			$rows[] = self::finding( 'tsf-redirects', 'differs', __( 'Redirects of single pages', 'ux-studio' ), __( 'They become 301 rules of the Redirects module. A redirected page can stay in the XML sitemap and the home page cannot be redirected this way.', 'ux-studio' ), $this->count_redirects() );
		}

		$disabled = array_merge( array_keys( array_filter( (array) $this->s( 'disabled_post_types' ) ) ), array_keys( array_filter( (array) $this->s( 'disabled_taxonomies' ) ) ) );
		if ( $disabled ) {
			$rows[] = self::finding( 'tsf-disabled', 'differs', __( 'Content types without SEO', 'ux-studio' ), __( 'The old plugin left them alone and their data is not copied. UX1 Studio prints its default tags for them.', 'ux-studio' ), count( $disabled ), $disabled );
		}

		$dropped = array_values(
			array_filter(
				array( 'facebook_author', 'twitter_creator', 'fediverse_site', 'fediverse_creator', 'theme_color', 'excerpt_the_feed', 'index_the_feed', 'robotstxt_block_seo', 'breadcrumb_use_meta_title', 'breadcrumb_archive', 'breadcrumb_taxonomy', 'multi_og_image', 'homepage_redirect' ),
				fn ( string $key ): bool => $this->on( $key )
			)
		);
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			foreach ( array( 'homepage_canonical', 'homepage_twitter_title', 'homepage_twitter_description' ) as $key ) {
				if ( $this->on( $key ) ) {
					$dropped[] = $key;
				}
			}
		}
		foreach ( (array) $this->s( 'remove_taxonomy_bases' ) as $taxonomy => $on ) {
			if ( $on && 'category' !== $taxonomy ) {
				$dropped[] = 'remove_taxonomy_bases:' . $taxonomy;
			}
		}
		if ( $dropped ) {
			$rows[] = self::finding( 'settings-dropped', 'cannot', __( 'Settings without a counterpart', 'ux-studio' ), '', count( $dropped ), $dropped );
		}
		if ( $this->on( 'robotstxt_block_ai' ) ) {
			$rows[] = self::finding( 'tsf-bots', 'differs', __( 'Blocked AI crawlers', 'ux-studio' ), __( 'GoogleOther and FacebookBot are not in the list of UX1 Studio and are no longer blocked.', 'ux-studio' ) );
		}
		if ( $this->on( 'home_paged_noindex' ) && ! $this->on( 'paged_noindex' ) ) {
			$rows[] = self::finding( 'tsf-paged', 'differs', __( 'Page 2 and further of the home page', 'ux-studio' ), __( 'UX1 Studio cannot hide only those from search engines, they stay visible.', 'ux-studio' ) );
		}
		if ( function_exists( 'get_template' ) && 'genesis' === get_template() ) {
			$rows[] = self::finding( 'tsf-genesis', 'differs', __( 'Old category data of the Genesis theme', 'ux-studio' ), __( 'Values saved by the theme itself before The SEO Framework are not copied, check category and tag titles.', 'ux-studio' ) );
		}
		return $rows;
	}
}
