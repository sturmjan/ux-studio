<?php
/**
 * Migration from SmartCrawl into the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Modules\Redirects\Url;
use UxStudio\Seo\Compat\Foreign\Smartcrawl;
use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * Storage: options wds_onpage_options, wds_social_options, wds_schema_options, wds_sitemap_options,
 * wds_settings_options (module switches), wds-advanced (breadcrumbs, redirects, robots.txt, autolinks),
 * wds_taxonomy_meta (all term data in one option), post meta `_wds_*` and `wds_primary_<taxonomy>`, redirects in
 * the table smartcrawl_redirects (older versions: options wds-redirections and wds-redirections-types).
 *
 * The plugin prints built-in values where nothing is stored, those are carried over as well.
 */
final class SmartcrawlSource extends AbstractSeoSource {

	private const REDIRECTS_TABLE = 'smartcrawl_redirects';

	/** Cursor of the redirects kept in post meta, above any table id. */
	private const POST_CURSOR = 1000000000;

	private const DEFAULT_PER_SITEMAP = 2000;

	/** Suffixes of title-<x> keys that are not a content type or taxonomy. */
	private const SPECIAL = array( 'home', 'author', 'date', 'search', '404', 'bp_groups', 'bp_profile' );

	private const SEPARATORS = array(
		'dot'           => '·',
		'dot-l'         => '•',
		'dash'          => '-',
		'dash-l'        => "\u{2014}",
		'pipe'          => '|',
		'forward-slash' => '/',
		'back-slash'    => '\\',
		'tilde'         => '~',
		'greater-than'  => '>',
		// A bare "<" would be taken for the start of a tag and removed by the sanitiser.
		'less-than'     => '‹',
		'caret-right'   => '›',
		'caret-left'    => '‹',
		'arrow-right'   => '→',
		'arrow-left'    => '←',
	);

	/** @var array<int, array<int, array{taxonomy:string,meta:array}>>|null */
	private ?array $term_data = null;

	public function plugin_slugs(): array {
		return array( 'smartcrawl-seo' );
	}

	protected function option_names(): array {
		return array( 'wds_onpage_options', 'wds_social_options', 'wds_schema_options', 'wds_sitemap_options', 'wds_settings_options', 'wds-advanced', 'wds_taxonomy_meta', 'wds-redirections' );
	}

	protected function flavor(): string {
		return Smartcrawl::id();
	}

	protected function prefix( string $type ): string {
		return '_wds_';
	}

	public function forget(): void {
		$this->term_data = null;
		parent::forget();
	}

	/** @return array<string, mixed> */
	private function o( string $name ): array {
		$value = $this->opt( $name );
		return is_array( $value ) ? $value : array();
	}

	private static function str( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/* ── Switches ── */

	/** Is a module (onpage, social, sitemap, instant_indexing) switched on? */
	private function component( string $name ): bool {
		$settings = $this->o( 'wds_settings_options' );
		if ( ! $settings ) {
			return in_array( $name, array( 'onpage', 'sitemap' ), true );
		}
		return ! empty( $settings[ $name ] );
	}

	/** @return array<string, mixed>|null Options of an advanced tool, null when it is off. */
	private function tool( string $name ): ?array {
		$all     = $this->o( 'wds-advanced' );
		$options = (array) ( $all[ $name ] ?? array() );
		return ! empty( $all['active'] ) && ! empty( $options['active'] ) ? $options : null;
	}

	private function social_on(): bool {
		return $this->component( 'social' );
	}

	/** @return string[] */
	private static function types( bool $taxonomies, array $args = array( 'public' => true ) ): array {
		$function = $taxonomies ? 'get_taxonomies' : 'get_post_types';
		return function_exists( $function ) ? array_values( (array) $function( $args ) ) : array();
	}

	/* ── Settings ── */

	/**
	 * Social values of one location, only where the plugin prints them.
	 *
	 * @param array<string, mixed> $onpage Options.
	 * @return array<string, mixed>
	 */
	private function social_entry( array $onpage, string $location ): array {
		$social = $this->o( 'wds_social_options' );
		if ( ! $this->social_on() || empty( $social['og-enable'] ) || empty( $onpage[ 'og-active-' . $location ] ) ) {
			return array();
		}
		$entry = array();
		foreach ( array( 'og-title-' => 'og_title', 'og-description-' => 'og_description' ) as $from => $to ) {
			$value = self::str( $onpage[ $from . $location ] ?? '' );
			if ( '' !== $value ) {
				$entry[ $to ] = $this->convert( $value );
			}
		}
		$image = $this->first_image( $onpage[ 'og-images-' . $location ] ?? array() );
		if ( ! empty( $image['image_id'] ) ) {
			$entry['og_image'] = $image['image_id'];
		} elseif ( ! empty( $image['image_url'] ) && $this->attachment_of( $image['image_url'] ) ) {
			$entry['og_image'] = $this->attachment_of( $image['image_url'] );
		}
		return $entry;
	}

	/** @return array{image_id?:int,image_url?:string} */
	private function first_image( $images ): array {
		foreach ( (array) $images as $image ) {
			if ( is_numeric( $image ) ) {
				return $this->image_pair( (int) $image, '' );
			}
			$url = self::str( $image );
			if ( '' !== $url ) {
				return $this->image_pair( $this->attachment_of( $url ), $url );
			}
		}
		return array();
	}

	/**
	 * Template entry of one location; `title` and `desc` are what the plugin prints when nothing is stored.
	 *
	 * @param array<string, mixed> $onpage Options.
	 * @return array<string, mixed>
	 */
	private function entry( array $onpage, string $location, string $title, string $desc, string $taxonomy = '' ): array {
		$title = self::str( $onpage[ 'title-' . $location ] ?? '' ) ?: $title;
		$desc  = self::str( $onpage[ 'metadesc-' . $location ] ?? '' ) ?: $desc;
		// On a term page these mean the term itself.
		$own = 'category' === $taxonomy ? '%%category%%' : ( 'post_tag' === $taxonomy ? '%%tag%%' : '' );
		if ( '' !== $own ) {
			$title = str_replace( $own, '%%term_title%%', $title );
			$desc  = str_replace( $own, '%%term_title%%', $desc );
		}
		$entry = array(
			'title'       => $this->convert( $title ),
			'description' => $this->convert( $desc ),
		);
		// With "only on further pages" the first page stays indexed, which our templates cannot express.
		if ( empty( $onpage[ 'meta_robots-' . $location . '-subsequent_pages' ] ) ) {
			$robots = array();
			if ( ! empty( $onpage[ 'meta_robots-noindex-' . $location ] ) ) {
				$robots['index'] = false;
			}
			if ( ! empty( $onpage[ 'meta_robots-nofollow-' . $location ] ) ) {
				$robots['follow'] = false;
			}
			if ( $robots ) {
				$entry['robots'] = $robots;
			}
		}
		return $entry + $this->social_entry( $onpage, $location );
	}

	private function separator( array $onpage ): string {
		$custom = self::str( $onpage['separator'] ?? '' );
		if ( '' !== $custom ) {
			return '<' === $custom ? '‹' : $custom;
		}
		return self::SEPARATORS[ self::str( $onpage['preset-separator'] ?? '' ) ] ?? '|';
	}

	/**
	 * Content types and taxonomies with templates: registered public ones and those the options name.
	 *
	 * @param array<string, mixed> $onpage Options.
	 * @return array{0:string[],1:string[],2:string[]} Types, taxonomies, types with an archive.
	 */
	private function locations( array $onpage ): array {
		$types      = self::types( false );
		$taxonomies = array_values( array_diff( self::types( true ), array( 'post_format' ) ) );
		$archives   = self::types(
			false,
			array(
				'public'      => true,
				'has_archive' => true,
			)
		);
		foreach ( array_keys( $onpage ) as $key ) {
			if ( ! preg_match( '/^title-(.+)$/', (string) $key, $m ) || in_array( $m[1], self::SPECIAL, true ) ) {
				continue;
			}
			$name = $m[1];
			if ( str_starts_with( $name, 'pt-archive-' ) ) {
				$archives[] = substr( $name, 11 );
			} elseif ( in_array( $name, array( 'category', 'post_tag' ), true ) || ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( $name ) ) ) {
				$taxonomies[] = $name;
			} elseif ( in_array( $name, array( 'post', 'page', 'attachment' ), true ) || ( function_exists( 'post_type_exists' ) && post_type_exists( $name ) ) ) {
				$types[] = $name;
			}
		}
		return array( array_values( array_unique( $types ) ), array_values( array_unique( $taxonomies ) ), array_values( array_unique( $archives ) ) );
	}

	/** @return array<string, mixed> */
	private function titles(): array {
		$onpage = $this->o( 'wds_onpage_options' );
		list( $types, $taxonomies, $archives ) = $this->locations( $onpage );

		$t = array(
			'separator'           => $this->separator( $onpage ),
			// The plugin has no rule for empty categories and tags.
			'noindex_empty_terms' => false,
		);
		foreach ( $types as $type ) {
			$t['pt'][ $type ] = $this->entry( $onpage, $type, '%%title%% %%sep%% %%sitename%%', '%%excerpt%%' );
		}
		foreach ( $taxonomies as $taxonomy ) {
			$term = 'category' === $taxonomy ? array( '%%category%%', '%%category_description%%' ) : ( 'post_tag' === $taxonomy ? array( '%%tag%%', '%%tag_description%%' ) : array( '%%term_title%%', '%%term_description%%' ) );

			$t['tax'][ $taxonomy ] = $this->entry( $onpage, $taxonomy, $term[0] . ' %%sep%% %%sitename%%', $term[1], $taxonomy );
		}
		foreach ( $archives as $type ) {
			$t['archive'][ $type ] = $this->entry( $onpage, 'pt-archive-' . $type, '%%pt_plural%% %%sep%% %%sitename%%', '' );
		}

		$t['home'] = 'page' === get_option( 'show_on_front' )
			? ( $t['pt']['page'] ?? $this->entry( $onpage, 'page', '%%title%% %%sep%% %%sitename%%', '%%excerpt%%' ) )
			: $this->entry( $onpage, 'home', '%%sitename%%', '%%sitedesc%%' );

		$t['author'] = $this->entry( $onpage, 'author', '%%name%% %%sep%% %%sitename%%', '%%user_description%%' );
		$t['date']   = $this->entry( $onpage, 'date', '%%date%% %%sep%% %%sitename%%', '' );
		foreach ( array( 'author', 'date' ) as $kind ) {
			// A switched off archive is only hidden from search engines, links on it are followed.
			if ( empty( $onpage[ 'enable-' . $kind . '-archive' ] ) ) {
				$t[ $kind ]['robots'] = array( 'index' => false );
			}
		}
		foreach ( array( 'search' => array( 'search', '%%searchphrase%% %%sep%% %%sitename%%' ), 'error404' => array( '404', 'Page not found %%sep%% %%sitename%%' ) ) as $kind => $spec ) {
			$entry = $this->entry( $onpage, $spec[0], $spec[1], '' );
			$t[ $kind ] = array_filter( $entry, static fn ( $v ): bool => '' !== $v );
		}
		$t['noindex_search'] = ! empty( $onpage['meta_robots-noindex-search'] );
		return $t;
	}

	/** @return array<string, mixed> */
	private function social(): array {
		$social = $this->o( 'wds_social_options' );
		$s      = array();
		if ( in_array( $social['twitter-card-type'] ?? '', array( 'summary', 'summary_large_image' ), true ) ) {
			$s['twitter_card'] = $social['twitter-card-type'];
		}
		foreach ( array( 'twitter_username' => 'twitter_site', 'facebook_url' => 'facebook_url', 'fb-app-id' => 'facebook_app_id' ) as $from => $to ) {
			$value = self::str( $social[ $from ] ?? '' );
			if ( '' !== $value ) {
				$s[ $to ] = 'twitter_site' === $to ? ltrim( $value, '@' ) : $value;
			}
		}
		return $s;
	}

	/** @return array<string, mixed> */
	private function verification(): array {
		$sitemap = $this->o( 'wds_sitemap_options' );
		$out     = array();
		foreach ( array( 'verification-google-meta' => 'google', 'verification-bing-meta' => 'bing' ) as $from => $to ) {
			$value = self::str( $sitemap[ $from ] ?? '' );
			if ( '' !== $value ) {
				$out[ $to ] = $value;
			}
		}
		$pinterest = self::str( $this->o( 'wds_social_options' )['pinterest-verify'] ?? '' );
		if ( '' !== $pinterest && $this->social_on() ) {
			$out['pinterest'] = $pinterest;
		}
		$custom = implode( "\n", array_filter( array_map( array( self::class, 'str' ), (array) ( $sitemap['additional-metas'] ?? array() ) ) ) );
		if ( '' !== $custom ) {
			$out['custom'] = $custom;
		}
		return $out;
	}

	/** @return array<string, mixed> */
	private function entity(): array {
		$social = $this->o( 'wds_social_options' );
		$schema = $this->o( 'wds_schema_options' );
		if ( ! $social && ! $schema ) {
			return array();
		}
		$person = 'Person' === ( $social['schema_type'] ?? '' );
		$name   = self::str( $social[ $person ? 'override_name' : 'organization_name' ] ?? '' );
		if ( '' === $name && $person ) {
			$owner = get_userdata( 1 );
			$name  = $owner ? (string) $owner->display_name : '';
		}
		$logo = 0;
		$url  = self::str( $social['organization_logo'] ?? '' );
		if ( ! $person && '' !== $url ) {
			$logo = $this->attachment_of( $url );
		}
		if ( ! $logo ) {
			$logo = (int) ( $schema[ $person ? 'person_brand_logo' : 'schema_website_logo' ] ?? 0 );
		}
		$site = self::str( $social['sitename'] ?? '' );

		$entity = array( 'type' => $person ? 'person' : 'organization' ) + array_filter(
			array(
				'name'      => $name,
				'logo_id'   => $logo,
				'phone'     => self::str( $schema[ $person ? 'person_phone_number' : 'organization_phone_number' ] ?? '' ),
				'site_name' => function_exists( 'get_bloginfo' ) && get_bloginfo( 'name' ) === $site ? '' : $site,
			)
		);
		$profiles = array();
		foreach ( array( 'instagram_url', 'linkedin_url', 'pinterest_url', 'youtube_url' ) as $key ) {
			$profiles[] = self::str( $social[ $key ] ?? '' );
		}
		$profiles = array_values( array_unique( array_filter( $profiles ) ) );
		if ( $profiles ) {
			$entity['profiles'] = $profiles;
		}
		return $entity;
	}

	/** @return array<string, mixed> */
	private function sitemap(): array {
		$options = $this->o( 'wds_sitemap_options' );
		if ( ! $options ) {
			return array();
		}
		$excluded = array(
			'post_types' => array(),
			'taxonomies' => array(),
		);
		foreach ( $options as $key => $value ) {
			if ( ! empty( $value ) && preg_match( '/^(post_types|taxonomies)-(.+)-not_in_sitemap$/', (string) $key, $m ) ) {
				$excluded[ $m[1] ][] = $m[2];
			}
		}
		$per = $options['items-per-sitemap'] ?? '';
		return array(
			'per_page'            => is_numeric( $per ) && (int) $per > 0 ? (int) $per : self::DEFAULT_PER_SITEMAP,
			'images'              => ! empty( $options['sitemap-images'] ),
			// SmartCrawl has no author sitemap.
			'authors'             => false,
			'excluded_types'      => $excluded['post_types'],
			'excluded_taxonomies' => $excluded['taxonomies'],
			'exclude_posts'       => implode( ',', array_filter( array_map( 'intval', (array) $this->o( 'wds-sitemap-ignore_post_ids' ) ) ) ),
		);
	}

	/** Label of the breadcrumbs with the variable of the phrase turned into %s. */
	private static function phrase( $value, string $macro ): string {
		return str_replace( $macro, '%s', self::str( $value ) );
	}

	/** @return array<string, mixed> */
	private function breadcrumbs(): array {
		$options = $this->tool( 'breadcrumbs' );
		if ( null === $options ) {
			return array();
		}
		$labels    = (array) ( $options['labels'] ?? array() );
		$separator = self::str( $options['custom_sep'] ?? '' );
		if ( '' === $separator ) {
			$separator = self::SEPARATORS[ self::str( $options['separator'] ?? '' ) ] ?? '>';
		}
		return array_filter(
			array(
				'separator'      => '<' === $separator ? '‹' : $separator,
				'show_home'      => ! array_key_exists( 'home_trail', $options ) || ! empty( $options['home_trail'] ),
				'home_label'     => self::str( $options['home_label'] ?? '' ),
				'hide_current'   => ! empty( $options['hide_post_title'] ),
				/* translators: %s: name of the archive (keep it). */
				'prefix_archive' => self::phrase( $labels['archive'] ?? '', '%%original-title%%' ) ?: __( 'Archive for %s', 'ux-studio' ),
				/* translators: %s: the searched phrase (keep it). */
				'prefix_search'  => self::phrase( $labels['search'] ?? '', '%%searchphrase%%' ) ?: __( "Search for '%s'", 'ux-studio' ),
				'label_404'      => self::str( $labels['404'] ?? '' ) ?: __( '404 Error: Page not found', 'ux-studio' ),
			),
			static fn ( $v ): bool => '' !== $v
		);
	}

	/** @return array<string, mixed> */
	private function robots_txt(): array {
		$options = $this->tool( 'robots' );
		if ( null === $options ) {
			return array();
		}
		$content = self::str( $options['custom_directives'] ?? '' ) ?: "User-agent: *\nDisallow:";
		// Unset means the default, which leaves the line out.
		$line = array_key_exists( 'sitemap_directive_disabled', $options ) && empty( $options['sitemap_directive_disabled'] );
		if ( $line && ! $this->component( 'sitemap' ) ) {
			$url  = self::str( $options['custom_sitemap_url'] ?? '' );
			$line = false;
			if ( '' !== $url ) {
				$content .= "\n\nSitemap: " . ( str_starts_with( $url, 'http' ) ? $url : home_url( $url ) );
			}
		}
		return array(
			'content'      => $content,
			'sitemap_line' => $line,
		);
	}

	protected function build_sections(): array {
		if ( ! $this->o( 'wds_onpage_options' ) && ! $this->o( 'wds_social_options' ) && ! $this->o( 'wds_settings_options' ) ) {
			return array();
		}
		return array(
			'titles'       => $this->titles(),
			'social'       => $this->social(),
			'verification' => $this->verification(),
			'entity'       => $this->entity(),
			'sitemap'      => $this->sitemap(),
			'breadcrumbs'  => $this->breadcrumbs(),
			'robots'       => $this->robots_txt(),
		);
	}

	protected function indexnow_key(): string {
		// Instant Indexing is a paid feature, the free plugin stores no key.
		return '';
	}

	protected function parts(): array {
		$social = $this->o( 'wds_social_options' );
		return array(
			'meta'        => $this->component( 'onpage' ),
			'social'      => $this->social_on() && ( ! empty( $social['og-enable'] ) || ! empty( $social['twitter-card-enable'] ) ),
			'sitemap'     => $this->component( 'sitemap' ),
			'schema'      => empty( $social['disable-schema'] ),
			'breadcrumbs' => null !== $this->tool( 'breadcrumbs' ),
			'urls'        => null !== $this->tool( 'robots' ),
			'compat'      => true,
		);
	}

	/* ── Objects ── */

	/**
	 * @param bool $type_noindex  The template of the type hides it.
	 * @param bool $type_nofollow Same for links.
	 * @return array<string, bool>
	 */
	private function robots( bool $type_noindex, bool $type_nofollow, $index, $noindex, $follow, $nofollow ): array {
		$robots = array();
		// The plugin reads only the box that goes against the template.
		if ( $type_noindex ) {
			if ( ! empty( $index ) ) {
				$robots['index'] = true;
			}
		} elseif ( ! empty( $noindex ) ) {
			$robots['index'] = false;
		}
		if ( $type_nofollow ) {
			if ( ! empty( $follow ) ) {
				$robots['follow'] = true;
			}
		} elseif ( ! empty( $nofollow ) ) {
			$robots['follow'] = false;
		}
		return $robots;
	}

	/** @return array<string, mixed> */
	private function own_social( $data ): array {
		if ( ! is_array( $data ) ) {
			return array();
		}
		return array_filter(
			array(
				'title'       => $this->convert( self::str( $data['title'] ?? '' ) ),
				'description' => $this->convert( self::str( $data['description'] ?? '' ) ),
			) + $this->first_image( $data['images'] ?? array() )
		);
	}

	protected function object_patch( string $type, int $id, array $meta ): array {
		if ( isset( $meta['__stale'] ) || 'user' === $type ) {
			return array();
		}
		$post = 'post' === $type;
		$s    = static function ( string $key ) use ( $meta, $post ) {
			// Terms have their own names for title and description.
			$names = array(
				'title'    => array( '_wds_title', 'wds_title' ),
				'desc'     => array( '_wds_metadesc', 'wds_desc' ),
				'canon'    => array( '_wds_canonical', 'wds_canonical' ),
				'og'       => array( '_wds_opengraph', 'opengraph' ),
				'x'        => array( '_wds_twitter', 'twitter' ),
				'index'    => array( '_wds_meta-robots-index', 'wds_override_noindex' ),
				'noindex'  => array( '_wds_meta-robots-noindex', 'wds_noindex' ),
				'follow'   => array( '_wds_meta-robots-follow', 'wds_override_nofollow' ),
				'nofollow' => array( '_wds_meta-robots-nofollow', 'wds_nofollow' ),
			);
			return $meta[ $names[ $key ][ $post ? 0 : 1 ] ] ?? '';
		};

		$patch = array(
			'title'       => $this->convert( self::str( $s( 'title' ) ) ),
			'description' => $this->convert( self::str( $s( 'desc' ) ) ),
			'canonical'   => self::str( $s( 'canon' ) ),
		);

		$onpage = $this->o( 'wds_onpage_options' );
		$kind   = '';
		if ( $post ) {
			$kind = (string) get_post_type( $id );
		} else {
			$term = get_term( $id );
			$kind = $term instanceof \WP_Term ? $term->taxonomy : '';
		}
		$robots = $this->robots( ! empty( $onpage[ 'meta_robots-noindex-' . $kind ] ), ! empty( $onpage[ 'meta_robots-nofollow-' . $kind ] ), $s( 'index' ), $s( 'noindex' ), $s( 'follow' ), $s( 'nofollow' ) );
		if ( $post ) {
			foreach ( array_map( 'trim', explode( ',', self::str( $meta['_wds_meta-robots-adv'] ?? '' ) ) ) as $flag ) {
				if ( in_array( $flag, array( 'noarchive', 'noimageindex', 'nosnippet' ), true ) ) {
					$robots[ $flag ] = true;
				}
			}
			$patch['keywords'] = Meta::split_keywords( self::str( $meta['_wds_focus-keywords'] ?? '' ) );
			foreach ( $meta as $key => $value ) {
				if ( str_starts_with( (string) $key, 'wds_primary_' ) && is_numeric( $value ) && (int) $value > 0 ) {
					$patch['primary'][ substr( (string) $key, 12 ) ] = (int) $value;
				}
			}
		}
		if ( $robots ) {
			$patch['robots'] = $robots;
		}

		$og = $this->own_social( $s( 'og' ) );
		if ( $og ) {
			$patch['og'] = $og;
		}
		$x = $this->own_social( $s( 'x' ) );
		if ( $x ) {
			$patch['x'] = $x + array( 'use_og' => false );
		}
		return $patch;
	}

	/* ── Posts (two meta prefixes) and terms (one option) ── */

	/** @return array<int, array<int, array{taxonomy:string,meta:array}>> Term id => entries, ascending. */
	private function terms(): array {
		if ( null === $this->term_data ) {
			$this->term_data = array();
			foreach ( $this->o( 'wds_taxonomy_meta' ) as $taxonomy => $entries ) {
				foreach ( is_array( $entries ) ? $entries : array() as $term_id => $meta ) {
					if ( (int) $term_id > 0 && is_array( $meta ) && $meta ) {
						$this->term_data[ (int) $term_id ][] = array(
							'taxonomy' => (string) $taxonomy,
							'meta'     => $meta,
						);
					}
				}
			}
			ksort( $this->term_data );
		}
		return $this->term_data;
	}

	/** @return array{0:string,1:string} LIKE patterns of the post meta. */
	private static function post_likes(): array {
		global $wpdb;
		return array( $wpdb->esc_like( '_wds_' ) . '%', $wpdb->esc_like( 'wds_primary_' ) . '%' );
	}

	protected function count_stream( string $stream, array $options ): int {
		global $wpdb;
		if ( 'terms' === $stream ) {
			return count( $this->terms() );
		}
		if ( 'posts' === $stream ) {
			list( $own, $primary ) = self::post_likes();
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE (meta_key LIKE %s OR meta_key LIKE %s)", $own, $primary ) );
		}
		return parent::count_stream( $stream, $options );
	}

	protected function read_stream( string $stream, int $after, int $limit, array $options ): array {
		global $wpdb;
		if ( 'terms' === $stream ) {
			$out = array();
			foreach ( $this->terms() as $id => $entries ) {
				if ( $id <= $after ) {
					continue;
				}
				$out[] = array(
					'cursor' => $id,
					'key'    => (string) $id,
					'id'     => $id,
					'meta'   => $this->term_meta_of( $id, $entries ) ?: array( '__stale' => true ),
				);
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
			return $out;
		}
		if ( 'posts' === $stream ) {
			list( $own, $primary ) = self::post_likes();
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE (meta_key LIKE %s OR meta_key LIKE %s) AND post_id > %d ORDER BY post_id LIMIT %d", $own, $primary, $after, $limit ) ) );
			if ( ! $ids ) {
				return array();
			}
			$list = implode( ',', $ids );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id AS object_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$list}) AND (meta_key LIKE %s OR meta_key LIKE %s)", $own, $primary ), ARRAY_A );
			$meta = array();
			foreach ( $rows as $row ) {
				$meta[ (int) $row['object_id'] ][ (string) $row['meta_key'] ] = self::decode( (string) $row['meta_value'] );
			}
			return array_map(
				static fn ( int $id ): array => array(
					'cursor' => $id,
					'key'    => (string) $id,
					'id'     => $id,
					'meta'   => $meta[ $id ] ?? array(),
				),
				$ids
			);
		}
		return parent::read_stream( $stream, $after, $limit, $options );
	}

	/** Entry of the taxonomy the term really belongs to, empty when the term is gone. */
	private function term_meta_of( int $id, array $entries ): array {
		$term = get_term( $id );
		foreach ( $entries as $entry ) {
			if ( $term instanceof \WP_Term && $term->taxonomy === $entry['taxonomy'] ) {
				return $entry['meta'];
			}
		}
		return array();
	}

	protected function inspect_item( string $stream, array $item ): array {
		if ( 'terms' === $stream && isset( $item['meta']['__stale'] ) ) {
			return array(
				'status'  => 'skip',
				'message' => __( 'The object no longer exists.', 'ux-studio' ),
			);
		}
		return parent::inspect_item( $stream, $item );
	}

	protected function kept_meta( string $type, int $id, array $meta ): array {
		if ( 'term' === $type ) {
			return $this->term_meta_of( $id, $this->terms()[ $id ] ?? array() );
		}
		if ( 'post' === $type ) {
			foreach ( (array) get_metadata( 'post', $id ) as $key => $values ) {
				if ( str_starts_with( (string) $key, 'wds_primary_' ) ) {
					$meta[ $key ] = is_array( $values ) ? reset( $values ) : $values;
				}
			}
		}
		return $meta;
	}

	/* ── Redirects ── */

	private function has_table(): bool {
		global $wpdb;
		$table = $wpdb->prefix . self::REDIRECTS_TABLE;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/** @return array<int, array{source:string,target:mixed,type:int,regex:bool,rules:bool}> Redirects of old versions. */
	private function option_redirects(): array {
		$types = $this->o( 'wds-redirections-types' );
		$out   = array();
		foreach ( $this->o( 'wds-redirections' ) as $source => $target ) {
			$out[] = array(
				'source' => (string) $source,
				'target' => $target,
				'type'   => (int) ( $types[ $source ] ?? 302 ),
				'regex'  => false,
				'rules'  => false,
			);
		}
		return $out;
	}

	private function count_post_redirects(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", '_wds_redirect' ) );
	}

	protected function count_redirects(): int {
		$own = $this->has_table() ? $this->count_rows( self::REDIRECTS_TABLE ) : count( $this->option_redirects() );
		return $own + $this->count_post_redirects();
	}

	/** @return array<string, mixed> One row of the table in a plain shape. */
	private static function table_redirect( array $row ): array {
		$target = json_decode( (string) ( $row['destination'] ?? '' ), true );
		if ( null === $target ) {
			$target = (string) ( $row['destination'] ?? '' );
		}
		return array(
			'source' => (string) ( $row['source'] ?? '' ),
			'target' => $target,
			'type'   => (int) ( $row['type'] ?? 0 ),
			'regex'  => in_array( 'regex', explode( '|', (string) ( $row['options'] ?? '' ) ), true ),
			'rules'  => ! empty( json_decode( (string) ( $row['rules'] ?? '' ), true ) ),
		);
	}

	/** Path of a plain source relative to the site, null for an address of another site. */
	private static function source_path( string $source ): ?string {
		if ( preg_match( '#^https?://#i', $source ) ) {
			$host = static fn ( string $url ): string => (string) preg_replace( '/^www\./', '', strtolower( (string) parse_url( $url, PHP_URL_HOST ) ) );
			if ( $host( $source ) !== $host( home_url( '/' ) ) ) {
				return null;
			}
			$query  = (string) parse_url( $source, PHP_URL_QUERY );
			$source = Url::strip_home_path( (string) parse_url( $source, PHP_URL_PATH ) ?: '/' ) . ( '' !== $query ? '?' . $query : '' );
		}
		return '' === $source ? '' : '/' . ltrim( $source, '/' );
	}

	/**
	 * The plugin matches a regular expression against the whole address, from start to end; ours sees the path.
	 *
	 * @return array{0:string,1:bool} Pattern and whether it could ever match there.
	 */
	public static function path_regex( string $pattern, string $home ): array {
		$body = (string) preg_replace( '/^\^|(?<!\\\\)\$$/', '', $pattern );
		$host = (string) preg_replace( '#^https?://(www\.)?#i', '', rtrim( $home, '/' ) );
		$host = strtr( preg_quote( $host, '~' ), array( '\\.' => '\\\\?\\.', '/' => '\\\\?/' ) );
		if ( preg_match( '~^(?:https?\??|http\(s\)\?)?:(?:\\\\?/){2}(?:www\\\\?\.)?' . $host . '~i', $body, $m ) ) {
			$rest = substr( $body, strlen( $m[0] ) );
			return array( '^' . ( str_starts_with( $rest, '/' ) || str_starts_with( $rest, '\\/' ) ? '' : '/?' ) . $rest . '$', true );
		}
		$alive = str_starts_with( $body, '.*' ) || str_starts_with( $body, '.+' ) || str_starts_with( $body, '(.' );
		return array( '^' . $body . '$', $alive );
	}

	/**
	 * @param array<string, mixed> $redirect Plain shape.
	 * @return array<int, array<string, mixed>> Rows of the importer, none for a rule that does nothing.
	 */
	private function redirect_rows( array $redirect, bool $enabled ): array {
		$code   = $redirect['type'];
		$source = trim( (string) $redirect['source'] );
		if ( ! $code || '' === $source ) {
			return array();
		}
		$target = $redirect['target'];
		if ( is_array( $target ) ) {
			$target = ! empty( $target['id'] ) ? (string) get_permalink( (int) $target['id'] ) : '';
		}
		$target = self::str( $target );
		if ( in_array( $code, array( 410, 451 ), true ) ) {
			$target = '';
		} elseif ( '' === $target ) {
			return array();
		} elseif ( ! preg_match( '#^(https?://|//|/)#i', $target ) ) {
			$target = '/' . $target;
		}
		if ( $redirect['regex'] ) {
			list( $source, $alive ) = self::path_regex( $source, (string) home_url( '' ) );
			$enabled = $enabled && $alive;
		} else {
			$source = self::source_path( $source );
			if ( null === $source ) {
				return array();
			}
		}
		return array(
			array(
				'sources' => array( $source ),
				'match'   => $redirect['regex'] ? 'regex' : 'exact',
				'target'  => $target,
				'code'    => $code,
				'enabled' => $enabled,
			),
		);
	}

	/** @return array<int, array<string, mixed>> */
	private function redirect_item( int $cursor, string $key, array $redirect ): array {
		return array(
			'cursor' => $cursor,
			'key'    => $key,
			'label'  => (string) $redirect['source'],
			'rows'   => $this->redirect_rows( $redirect, null !== $this->tool( 'redirects' ) ),
		);
	}

	protected function read_redirects( int $after, int $limit ): array {
		global $wpdb;
		$out = array();
		if ( $after < self::POST_CURSOR ) {
			if ( $this->has_table() ) {
				$table = $wpdb->prefix . self::REDIRECTS_TABLE;
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table name.
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id > %d ORDER BY id LIMIT %d", $after, $limit ), ARRAY_A ) as $row ) {
					$out[] = $this->redirect_item( (int) $row['id'], 't' . (int) $row['id'], self::table_redirect( $row ) );
				}
			} else {
				foreach ( array_slice( $this->option_redirects(), $after, $limit ) as $i => $redirect ) {
					$out[] = $this->redirect_item( $after + $i + 1, 'o' . md5( $redirect['source'] ), $redirect );
				}
			}
		}
		if ( count( $out ) >= $limit ) {
			return $out;
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' AND post_id > %d ORDER BY post_id LIMIT %d", '_wds_redirect', max( 0, $after - self::POST_CURSOR ), $limit - count( $out ) ), ARRAY_A );
		foreach ( $rows as $row ) {
			$id    = (int) $row['post_id'];
			$link  = (string) get_permalink( $id );
			$query = (string) parse_url( $link, PHP_URL_QUERY );
			$from  = Url::strip_home_path( (string) parse_url( $link, PHP_URL_PATH ) ) . ( '' !== $query ? '?' . $query : '' );
			$item  = $this->redirect_item(
				self::POST_CURSOR + $id,
				'm' . $id,
				array(
					'source' => $from,
					'target' => (string) $row['meta_value'],
					'type'   => 301,
					'regex'  => false,
					'rules'  => false,
				)
			);
			// The front page cannot be redirected by a rule of this kind.
			if ( '' === $link || '/' === $from ) {
				$item['rows'] = array();
			}
			$out[] = $item;
		}
		return $out;
	}

	/* ── Readiness ── */

	/** @return array{0:string[],1:string[]} Sources of rules limited to countries and of dead regular expressions. */
	private function special_redirects(): array {
		global $wpdb;
		$rules = array();
		$dead  = array();
		if ( $this->has_table() ) {
			$table = $wpdb->prefix . self::REDIRECTS_TABLE;
			$after = 0;
			do {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table name.
				$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id > %d ORDER BY id LIMIT %d", $after, 500 ), ARRAY_A );
				foreach ( $rows as $row ) {
					$after    = (int) $row['id'];
					$redirect = self::table_redirect( $row );
					if ( $redirect['rules'] ) {
						$rules[] = $redirect['source'];
					}
					if ( $redirect['regex'] && ! self::path_regex( $redirect['source'], (string) home_url( '' ) )[1] ) {
						$dead[] = $redirect['source'];
					}
				}
			} while ( 500 === count( $rows ) );
		}
		return array( $rules, $dead );
	}

	protected function plugin_findings(): array {
		$rows   = array();
		$onpage = $this->o( 'wds_onpage_options' );
		$social = $this->o( 'wds_social_options' );

		list( $rules, $dead ) = $this->special_redirects();
		if ( $rules ) {
			$rows[] = self::finding( 'redirect-rules', 'differs', __( 'Redirects limited by country', 'ux-studio' ), __( 'Only the default target is imported. The storage of these rules was not verified against a real installation.', 'ux-studio' ), count( $rules ), $rules );
		}
		if ( $dead ) {
			$rows[] = self::finding( 'redirect-regex', 'differs', __( 'Regular expressions that never matched', 'ux-studio' ), __( 'SmartCrawl compares them with the whole address, so these did nothing. They are imported switched off.', 'ux-studio' ), count( $dead ), $dead );
		}
		$attachments = $this->tool( 'redirects' );
		if ( ! empty( $attachments['attachments'] ) ) {
			$rows[] = self::finding( 'attachments', 'cannot', __( 'Redirect of attachment pages to the file', 'ux-studio' ), __( 'UX1 Studio can only send them to the parent content.', 'ux-studio' ) );
		}
		if ( null !== $this->tool( 'autolinks' ) ) {
			$rows[] = self::finding( 'autolinks', 'cannot', __( 'Automatic linking', 'ux-studio' ), __( 'Set up the keywords again in the Links part.', 'ux-studio' ) );
		}
		if ( null !== $this->tool( 'woocommerce' ) ) {
			$rows[] = self::finding( 'woocommerce', 'differs', __( 'WooCommerce settings of SmartCrawl', 'ux-studio' ), __( 'Check the Online shop part, its settings are not transferred.', 'ux-studio' ) );
		}
		$schema_types = $this->o( 'wds-schema-types' );
		if ( $schema_types ) {
			$rows[] = self::finding( 'schema-types', 'cannot', __( 'Custom schema types', 'ux-studio' ), __( 'Create them again as structured data templates.', 'ux-studio' ), count( $schema_types ) );
		}
		if ( ! empty( $this->o( 'wds_sitemap_options' )['enable-news-sitemap'] ) ) {
			$rows[] = self::finding( 'news-sitemap', 'differs', __( 'News sitemap', 'ux-studio' ), __( 'Switch on the News part and check its settings.', 'ux-studio' ) );
		}
		$urls = array_merge( array_values( $this->o( 'wds-sitemap-extras' ) ), array_values( $this->o( 'wds-sitemap-ignore_urls' ) ) );
		if ( $urls ) {
			$rows[] = self::finding( 'sitemap-urls', 'cannot', __( 'Extra and excluded addresses of the sitemap', 'ux-studio' ), '', count( $urls ), $urls );
		}
		if ( $this->component( 'instant_indexing' ) ) {
			$rows[] = self::finding( 'indexnow', 'differs', __( 'Instant Indexing', 'ux-studio' ), __( 'The IndexNow key is not transferred, a new one is used.', 'ux-studio' ) );
		}

		$subsequent = array();
		$twitter    = array();
		$no_og      = array();
		foreach ( $onpage as $key => $value ) {
			$key = (string) $key;
			if ( $value && preg_match( '/^meta_robots-(.+)-subsequent_pages$/', $key, $m ) ) {
				$subsequent[] = $m[1];
			} elseif ( $value && preg_match( '/^twitter-(?:title|description|images)-(.+)$/', $key, $m ) && ! empty( $onpage[ 'twitter-active-' . $m[1] ] ) ) {
				$twitter[ $m[1] ] = $m[1];
			} elseif ( ! $value && preg_match( '/^og-active-(.+)$/', $key, $m ) ) {
				$no_og[] = $m[1];
			}
		}
		if ( $subsequent ) {
			$rows[] = self::finding( 'subsequent-pages', 'differs', __( 'Indexing rules of further pages only', 'ux-studio' ), __( 'The whole archive keeps being indexed.', 'ux-studio' ), count( $subsequent ), $subsequent );
		}
		if ( $this->social_on() ) {
			if ( $twitter && ! empty( $social['twitter-card-enable'] ) ) {
				$rows[] = self::finding( 'twitter-templates', 'differs', __( 'Own templates of X cards', 'ux-studio' ), __( 'X shows the same texts as Facebook.', 'ux-studio' ), count( $twitter ), array_values( $twitter ) );
			}
			if ( $no_og && ! empty( $social['og-enable'] ) ) {
				$rows[] = self::finding( 'og-off', 'differs', __( 'Sharing tags switched off for some kinds of pages', 'ux-studio' ), __( 'UX1 Studio prints them everywhere, also on content where they were switched off.', 'ux-studio' ), count( $no_og ), $no_og );
			}
			if ( empty( $social['og-enable'] ) !== empty( $social['twitter-card-enable'] ) ) {
				$rows[] = self::finding( 'one-network', 'differs', __( 'Sharing tags of one network only', 'ux-studio' ), __( 'UX1 Studio prints both Open Graph and X tags.', 'ux-studio' ) );
			}
		}
		$stale = 0;
		foreach ( $this->terms() as $id => $entries ) {
			$stale += $this->term_meta_of( $id, $entries ) ? 0 : 1;
		}
		if ( $stale ) {
			$rows[] = self::finding( 'stale-terms', 'differs', __( 'SEO data of deleted categories and tags', 'ux-studio' ), __( 'Left out.', 'ux-studio' ), $stale );
		}
		return $rows;
	}
}
