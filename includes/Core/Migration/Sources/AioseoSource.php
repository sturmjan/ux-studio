<?php
/**
 * Migration from All in One SEO into the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Seo\Compat\Foreign\Aioseo;
use UxStudio\Seo\Compat\SchemaData;
use UxStudio\Seo\Urls\Robots;

defined( 'ABSPATH' ) || exit;

/**
 * Storage: JSON options `aioseo_options` and `aioseo_options_dynamic` (translatable texts again in `*_localized`),
 * table `aioseo_posts` with a copy of the texts in post meta `_aioseo_*`. The term table `aioseo_terms` and the
 * redirect table `aioseo_redirects` belong to the paid version, their columns are not verified against a real install.
 * The plugin stores nothing for a value left at its default but prints it, so those defaults are written out here.
 */
final class AioseoSource extends AbstractSeoSource {

	private const PAGE_TYPES = array( 'AboutPage', 'CheckoutPage', 'CollectionPage', 'ContactPage', 'ItemPage', 'MedicalWebPage', 'ProfilePage', 'RealEstateListing', 'SearchResultsPage' );

	/** @var array<string, array> Decoded options. */
	private array $json = array();

	/** @var array<string, bool> */
	private array $tables = array();

	public function plugin_slugs(): array {
		return array( 'all-in-one-seo-pack', 'all-in-one-seo-pack-pro' );
	}

	protected function option_names(): array {
		return array( 'aioseo_options', 'aioseo_options_dynamic', 'aioseo_options_internal' );
	}

	protected function flavor(): string {
		return Aioseo::id();
	}

	protected function prefix( string $type ): string {
		return '_aioseo_';
	}

	public function forget(): void {
		$this->json   = array();
		$this->tables = array();
		parent::forget();
	}

	/* ── Reading the options ── */

	private static function decode_json( $value ): array {
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}
		return is_array( $value ) ? $value : array();
	}

	private function json( string $option ): array {
		return $this->json[ $option ] ??= self::decode_json( $this->opt( $option ) );
	}

	/**
	 * Value by dotted path, a filled translatable copy wins.
	 *
	 * @param mixed $default What the plugin does when nothing is stored.
	 * @return mixed
	 */
	private function o( string $path, $default = null, string $option = 'aioseo_options' ) {
		$localized = $this->opt( $option . '_localized' );
		$copy      = is_array( $localized ) ? ( $localized[ str_replace( '.', '_', $path ) ] ?? '' ) : '';
		if ( is_string( $copy ) && '' !== $copy ) {
			return $copy;
		}
		$value = $this->json( $option );
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $value ) || ! isset( $value[ $key ] ) ) {
				return $default;
			}
			$value = $value[ $key ];
		}
		return $value;
	}

	private function d( string $path, $default = null ) {
		return $this->o( $path, $default, 'aioseo_options_dynamic' );
	}

	private function str( string $path, string $default = '' ): string {
		$value = $this->o( $path, $default );
		return is_scalar( $value ) ? trim( (string) $value ) : $default;
	}

	private function had_pro(): bool {
		$files = (array) get_option( 'active_plugins', array() );
		if ( function_exists( 'get_plugins' ) ) {
			$files = array_merge( $files, array_keys( (array) get_plugins() ) );
		}
		foreach ( $files as $file ) {
			if ( str_starts_with( (string) $file, 'all-in-one-seo-pack-pro/' ) ) {
				return true;
			}
		}
		return $this->has_table( 'aioseo_terms' );
	}

	/* ── Texts ── */

	private static function plain( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** Converted first, so an encoded "#" stays text. */
	private function text( string $value ): string {
		return '' === $value ? '' : self::plain( $this->convert( $value ) );
	}

	/** On a single content our `term` is empty, the plugin printed the category there. */
	private static function for_content( string $template ): string {
		return str_replace( '%term%', '%category%', $template );
	}

	/* ── Robots ── */

	/**
	 * Directives of a robotsMeta group that differs from the default.
	 *
	 * @return array<string, mixed>
	 */
	private static function directives( array $meta ): array {
		$out = array();
		foreach ( array( 'noarchive', 'noimageindex', 'nosnippet' ) as $flag ) {
			if ( ! empty( $meta[ $flag ] ) ) {
				$out[ $flag ] = true;
			}
		}
		foreach ( array( 'maxSnippet' => 'max_snippet', 'maxVideoPreview' => 'max_video_preview' ) as $from => $to ) {
			if ( isset( $meta[ $from ] ) && is_numeric( $meta[ $from ] ) && -1 !== (int) $meta[ $from ] ) {
				$out[ $to ] = (int) $meta[ $from ];
			}
		}
		if ( in_array( $meta['maxImagePreview'] ?? '', array( 'none', 'standard' ), true ) ) {
			$out['max_image_preview'] = $meta['maxImagePreview'];
		}
		return $out;
	}

	/** Robots of one template entry, null = the site wide default. */
	private static function entry_robots( array $entry, bool $show_default = true ): ?array {
		if ( ! ( $entry['show'] ?? $show_default ) ) {
			return array( 'index' => false );
		}
		$meta = (array) ( $entry['advanced']['robotsMeta'] ?? array() );
		if ( ! $meta || ( $meta['default'] ?? true ) ) {
			return null;
		}
		return array(
			'index'  => empty( $meta['noindex'] ),
			'follow' => empty( $meta['nofollow'] ),
		) + self::directives( $meta );
	}

	/* ── Settings ── */

	/**
	 * Names of content types or taxonomies the plugin has templates for.
	 *
	 * @param string $group postTypes|taxonomies|archives.
	 * @return string[]
	 */
	private function names( string $group ): array {
		$names = array_keys( (array) $this->d( 'searchAppearance.' . $group, array() ) );
		if ( 'taxonomies' === $group && function_exists( 'get_taxonomies' ) ) {
			$names = array_merge( $names, array_keys( (array) get_taxonomies( array( 'public' => true ) ) ) );
		} elseif ( 'taxonomies' !== $group && function_exists( 'get_post_types' ) ) {
			foreach ( (array) get_post_types( array( 'public' => true ) ) as $type ) {
				$object = 'archives' === $group && function_exists( 'get_post_type_object' ) ? get_post_type_object( $type ) : null;
				if ( 'postTypes' === $group || ! empty( $object->has_archive ) ) {
					$names[] = $type;
				}
			}
		}
		// The plugin renames a type called "type".
		return array_values( array_unique( array_map( 'strval', $names ) ) );
	}

	/** @return array<string, mixed> */
	private function entry( string $group, string $name, string $title, string $description, string $fallback ): array {
		$stored = (array) $this->d( "searchAppearance.$group." . ( 'type' === $name ? '_aioseo_type' : $name ), array() );
		$path   = "searchAppearance.$group." . ( 'type' === $name ? '_aioseo_type' : $name );
		$own    = (string) $this->d( "$path.title", '' );
		$desc   = $this->d( "$path.metaDescription", $description );
		$desc   = '' === $desc ? $fallback : (string) $desc;

		$entry = array(
			// The plugin adds the page number to every title on further pages.
			'title'       => $this->text( '' !== $own ? $own : $title ) . ' %page%',
			'description' => $this->text( $desc ),
		);
		$robots = self::entry_robots( $stored );
		if ( $robots ) {
			$entry['robots'] = $robots;
		}
		return $entry;
	}

	private function content_entry( string $type ): array {
		$excerpt = ! function_exists( 'post_type_supports' ) || post_type_supports( $type, 'excerpt' );
		$default = 'attachment' === $type ? '#attachment_caption' : ( $excerpt ? '#post_excerpt' : '#post_content' );
		$entry   = $this->entry( 'postTypes', $type, '#post_title #separator_sa #site_title', $default, '#post_excerpt' );
		$entry   = array_merge( $entry, array_map( array( self::class, 'for_content' ), array_intersect_key( $entry, array( 'title' => 1, 'description' => 1 ) ) ) );

		$key    = "searchAppearance.postTypes.$type";
		$schema = (string) $this->d( "$key.schemaType", 'post' === $type ? 'Article' : 'WebPage' );
		if ( 'Article' === $schema ) {
			$entry['schema'] = (string) $this->d( "$key.articleType", 'BlogPosting' );
		} elseif ( 'WebPage' === $schema ) {
			$page = (string) $this->d( "$key.webPageType", 'WebPage' );
			if ( 'WebPage' !== $page && ! ( 'attachment' === $type && 'ItemPage' === $page ) ) {
				$entry['schema'] = $page;
			}
		}
		return $entry;
	}

	/** Title of an archive style page (author, date, search). */
	private function archive_entry( string $kind, string $title, string $description ): array {
		$path  = "searchAppearance.archives.$kind";
		$own   = $this->str( "$path.title" );
		$entry = array(
			'title'       => $this->text( '' !== $own ? $own : $title ) . ' %page%',
			'description' => $this->text( (string) $this->o( "$path.metaDescription", $description ) ),
		);
		$robots = self::entry_robots( (array) $this->o( $path, array() ), 'search' !== $kind );
		if ( $robots ) {
			$entry['robots'] = $robots;
		}
		return $entry;
	}

	private function titles(): array {
		$global = (array) $this->o( 'searchAppearance.advanced.globalRobotsMeta', array() );
		$own    = ! ( $global['default'] ?? true );
		$t      = array(
			'separator'           => self::plain( $this->str( 'searchAppearance.global.separator', '&#45;' ) ),
			'noindex_empty_terms' => (bool) $this->o( 'searchAppearance.advanced.noIndexEmptyCat', true ),
			// Further pages are hidden unless somebody switched it off.
			'noindex_paged'       => ! $own || (bool) ( $global['noindexPaginated'] ?? true ),
			// A password does not hide a content in the plugin.
			'noindex_protected'   => false,
		);
		if ( $own ) {
			$robots = self::directives( $global );
			if ( ! empty( $global['noindex'] ) ) {
				$robots['index'] = false;
			}
			if ( ! empty( $global['nofollow'] ) ) {
				$robots['follow'] = false;
			}
			if ( $robots ) {
				$t['robots_default'] = $robots;
			}
		}

		foreach ( $this->names( 'postTypes' ) as $name ) {
			$t['pt'][ '_aioseo_type' === $name ? 'type' : $name ] = $this->content_entry( '_aioseo_type' === $name ? 'type' : $name );
		}
		foreach ( $this->names( 'taxonomies' ) as $name ) {
			$name              = '_aioseo_type' === $name ? 'type' : $name;
			$t['tax'][ $name ] = $this->entry( 'taxonomies', $name, '#taxonomy_title #separator_sa #site_title', '#taxonomy_description', '' );
		}
		foreach ( $this->names( 'archives' ) as $name ) {
			// The same group holds the fixed author, date and search archives.
			if ( in_array( $name, array( 'author', 'date', 'search' ), true ) ) {
				continue;
			}
			$name                  = '_aioseo_type' === $name ? 'type' : $name;
			$t['archive'][ $name ] = $this->entry( 'archives', $name, '#archive_title #separator_sa #site_title', '', '' );
		}

		$t['author'] = $this->archive_entry( 'author', '#author_name #separator_sa #site_title', '#author_bio' );
		$t['date']   = $this->archive_entry( 'date', '#archive_date #separator_sa #site_title', '' );
		$t['search'] = $this->archive_entry( 'search', '#search_term #separator_sa #site_title', '' );
		// Without own robots the hidden search follows the switch of ours.
		$search              = (array) $this->o( 'searchAppearance.archives.search', array() );
		$t['noindex_search'] = empty( $search['show'] ) || ! empty( $search['advanced']['robotsMeta']['noindex'] ) && empty( $search['advanced']['robotsMeta']['default'] );

		if ( 'page' === get_option( 'show_on_front' ) ) {
			$home = $t['pt']['page'] ?? array();
		} else {
			$home = array(
				'title'       => $this->text( $this->str( 'searchAppearance.global.siteTitle', '#site_title #separator_sa #tagline' ) ) . ' %page%',
				'description' => $this->text( $this->str( 'searchAppearance.global.metaDescription', '#tagline' ) ),
			);
			foreach ( array( 'title' => 'og_title', 'description' => 'og_description' ) as $from => $to ) {
				$value = $this->str( "social.facebook.homePage.$from" );
				if ( '' !== $value ) {
					$home[ $to ] = $this->text( $value );
				}
			}
			$image = $this->attachment_of( $this->str( 'social.facebook.homePage.image' ) );
			if ( $image ) {
				$home['og_image'] = $image;
			}
		}
		// The first page of the home page is never hidden by the plugin.
		unset( $home['robots'] );
		$t['home'] = $home;
		return $t;
	}

	/** Organization and profile addresses of the plugin, in its order. */
	private function profiles(): array {
		$bases = array(
			'facebookPageUrl' => 'https://facebook.com/',
			'twitterUrl'      => 'https://x.com/',
			'instagramUrl'    => 'https://instagram.com/',
			'tiktokUrl'       => 'https://tiktok.com/@',
			'pinterestUrl'    => 'https://pinterest.com/',
			'youtubeUrl'      => 'https://youtube.com/',
			'linkedinUrl'     => 'https://linkedin.com/in/',
			'tumblrUrl'       => 'https://tumblr.com/',
			'yelpPageUrl'     => 'https://yelp.com/biz/',
			'soundCloudUrl'   => 'https://soundcloud.com/',
			'wikipediaUrl'    => 'https://en.wikipedia.org/wiki/',
			'myspaceUrl'      => 'https://myspace.com/',
			'googlePlacesUrl' => '',
			'wordPressUrl'    => 'https://profiles.wordpress.org/',
			'blueskyUrl'      => 'https://bsky.app/profile/',
			'threadsUrl'      => 'https://threads.com/@',
		);
		$urls  = array();
		foreach ( $bases as $key => $base ) {
			$urls[ $key ] = $this->str( "social.profiles.urls.$key" );
		}
		if ( $this->o( 'social.profiles.sameUsername.enable' ) ) {
			$user = $this->str( 'social.profiles.sameUsername.username' );
			foreach ( (array) $this->o( 'social.profiles.sameUsername.included', array( 'facebookPageUrl', 'twitterUrl', 'tiktokUrl', 'pinterestUrl', 'instagramUrl', 'youtubeUrl', 'linkedinUrl' ) ) as $key ) {
				if ( ! empty( $bases[ $key ] ) ) {
					$urls[ $key ] = '' !== $user ? $bases[ $key ] . $user : '';
				}
			}
		}
		return $urls;
	}

	private function social(): array {
		$s     = array();
		$image = $this->attachment_of( $this->str( 'social.facebook.general.defaultImagePosts' ) );
		if ( ! $image ) {
			$image = $this->attachment_of( $this->str( 'social.facebook.homePage.image' ) );
		}
		if ( $image ) {
			$s['default_image_id'] = $image;
		}
		$s['twitter_card'] = 'summary' === $this->str( 'social.twitter.general.defaultCardType', 'summary_large_image' ) ? 'summary' : 'summary_large_image';
		$urls              = $this->profiles();
		if ( preg_match( '#(?:twitter\.com|x\.com)/@?([A-Za-z0-9_]+)|^@?([A-Za-z0-9_]+)$#', $urls['twitterUrl'], $m ) ) {
			$s['twitter_site'] = (string) end( $m );
		}
		if ( '' !== $urls['facebookPageUrl'] ) {
			$s['facebook_url'] = $urls['facebookPageUrl'];
		}
		if ( $this->o( 'social.facebook.advanced.enable' ) && '' !== $this->str( 'social.facebook.advanced.appId' ) ) {
			$s['facebook_app_id'] = $this->str( 'social.facebook.advanced.appId' );
		}
		return $s;
	}

	private function verification(): array {
		$out = array();
		foreach ( array( 'google', 'bing', 'yandex', 'baidu', 'pinterest', 'norton' ) as $key ) {
			$value = $this->str( "webmasterTools.$key" );
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		$custom = self::plain( $this->str( 'webmasterTools.miscellaneousVerification' ) );
		if ( '' !== $custom ) {
			$out['custom'] = $custom;
		}
		return $out;
	}

	private function entity(): array {
		$schema = 'searchAppearance.global.schema.';
		$person = 'person' === $this->str( $schema . 'siteRepresents', 'organization' );
		$out    = array( 'type' => $person ? 'person' : 'organization' );

		if ( $person ) {
			$name = $this->str( $schema . 'personName' );
			$id   = (int) $this->str( $schema . 'person' );
			if ( $id > 0 && get_userdata( $id ) ) {
				$name = (string) get_userdata( $id )->display_name;
			}
		} else {
			$name = $this->str( $schema . 'organizationName', '#site_title' );
		}
		$logo = $this->attachment_of( $this->str( $schema . ( $person ? 'personLogo' : 'organizationLogo' ) ) );
		foreach (
			array(
				'name'                => $name,
				'site_name'           => $this->str( $schema . 'websiteName', '#site_title' ),
				'site_alternate_name' => $this->str( $schema . 'websiteAlternateName' ),
				'email'               => $this->str( $schema . 'email' ),
				'phone'               => $this->str( $schema . 'phone' ),
			) as $key => $value
		) {
			// The plain site title is what an empty field means here too.
			if ( '' !== $value && '#site_title' !== $value ) {
				$out[ $key ] = $this->text( $value );
			}
		}
		if ( $logo ) {
			$out['logo_id'] = $logo;
		}
		$urls  = $this->profiles();
		$extra = preg_split( '/\R/', $this->str( 'social.profiles.additionalUrls' ) );
		$all   = array_values( array_unique( array_filter( array_map( 'trim', array_merge( array_values( $urls ), (array) $extra ) ) ) ) );
		if ( $all ) {
			$out['profiles'] = $all;
		}
		return $out;
	}

	private function breadcrumbs(): array {
		$out = array(
			'separator'    => self::plain( $this->str( 'breadcrumbs.separator', '&raquo;' ) ),
			'show_home'    => (bool) $this->o( 'breadcrumbs.homepageLink', true ),
			'blog_page'    => (bool) $this->o( 'breadcrumbs.showBlogHome', false ),
			'hide_current' => ! $this->o( 'breadcrumbs.showCurrentItem', true ),
		);
		$home = $this->str( 'breadcrumbs.homepageLabel' );
		if ( '' !== $home ) {
			$out['home_label'] = self::plain( $home );
		}
		foreach (
			array(
				'archiveFormat'      => array( 'prefix_archive', '#breadcrumb_archive_post_type_name' ),
				'searchResultFormat' => array( 'prefix_search', '#breadcrumb_search_string' ),
			) as $from => $spec
		) {
			$value = $this->str( "breadcrumbs.$from" );
			if ( str_contains( $value, $spec[1] ) ) {
				$out[ $spec[0] ] = self::plain( str_replace( $spec[1], '%s', $value ) );
			}
		}
		$missing = $this->str( 'breadcrumbs.errorFormat404' );
		if ( '' !== $missing ) {
			$out['label_404'] = self::plain( $missing );
		}
		return $out;
	}

	/** Feed text around an item; our output puts it into its own paragraph. */
	private function feed_text( string $path, string $default ): string {
		$value = trim( self::plain( $this->str( $path, $default ) ) );
		$value = (string) preg_replace( '#^<p>((?:(?!</?p[\s>]).)*)</p>$#is', '$1', $value );
		return '' === $value ? '' : $this->convert( $value );
	}

	private function urls(): array {
		$out = array( 'strip_category_base' => (bool) $this->o( 'searchAppearance.advanced.removeCategoryBase', false ) );
		if ( 'disabled' !== (string) $this->d( 'searchAppearance.postTypes.attachment.redirectAttachmentUrls', 'attachment' ) ) {
			$out['attachment_redirect'] = 'parent';
		}
		$before = $this->feed_text( 'rssContent.before', '' );
		$after  = $this->feed_text( 'rssContent.after', '&lt;p&gt;The post #post_link first appeared on #site_link.&lt;/p&gt;' );
		if ( '' !== $before ) {
			$out['rss_before'] = $before;
		}
		if ( '' !== $after ) {
			$out['rss_after'] = $after;
		}
		return $out;
	}

	/** Ids from a list of numbers or JSON strings `{"value":1}`. */
	private static function ids( $list ): string {
		$out = array();
		foreach ( (array) $list as $item ) {
			$item  = is_string( $item ) && ! is_numeric( $item ) ? json_decode( $item, true ) : $item;
			$value = is_array( $item ) ? ( $item['value'] ?? null ) : $item;
			if ( is_numeric( $value ) ) {
				$out[] = (int) $value;
			}
		}
		return implode( ',', $out );
	}

	private function sitemap(): array {
		$g   = 'sitemap.general.';
		$out = array(
			'per_page' => (int) $this->o( $g . 'linksPerIndex', 1000 ),
			'authors'  => (bool) $this->o( $g . 'author', false ),
			'images'   => ! ( $this->o( $g . 'advancedSettings.enable' ) && $this->o( $g . 'advancedSettings.excludeImages' ) ),
		);
		foreach ( array( 'postTypes' => 'excluded_types', 'taxonomies' => 'excluded_taxonomies' ) as $group => $to ) {
			if ( $this->o( $g . "$group.all", true ) ) {
				continue;
			}
			$included = array_map( 'strval', (array) $this->o( $g . "$group.included", array() ) );
			$excluded = array_values( array_diff( $this->names( $group ), $included, array( 'attachment' ) ) );
			if ( $excluded ) {
				$out[ $to ] = $excluded;
			}
		}
		foreach ( array( 'excludePosts' => 'exclude_posts', 'excludeTerms' => 'exclude_terms' ) as $from => $to ) {
			$ids = self::ids( $this->o( $g . "advancedSettings.$from", array() ) );
			if ( '' !== $ids ) {
				$out[ $to ] = $ids;
			}
		}
		return $out;
	}

	/** Own rules are added to the ones of WordPress. */
	private function robots(): array {
		if ( ! $this->o( 'tools.robots.enable' ) ) {
			return array();
		}
		$groups = array( '*' => array() );
		foreach ( explode( "\n", trim( Robots::core_default() ) ) as $line ) {
			if ( ! str_starts_with( $line, 'User-agent:' ) ) {
				$groups['*'][] = $line;
			}
		}
		$added = false;
		foreach ( (array) $this->o( 'tools.robots.rules', array() ) as $rule ) {
			$rule = is_string( $rule ) ? json_decode( $rule, true ) : $rule;
			if ( ! is_array( $rule ) || ! is_scalar( $rule['userAgent'] ?? null ) || ! is_scalar( $rule['directive'] ?? null ) || ! is_scalar( $rule['fieldValue'] ?? null ) ) {
				continue;
			}
			$agent = trim( (string) $rule['userAgent'] );
			$value = trim( (string) $rule['fieldValue'] );
			if ( '' === $agent || '' === $value || '' === (string) $rule['directive'] ) {
				continue;
			}
			$line = ucfirst( (string) $rule['directive'] ) . ': ' . $value;
			if ( ! in_array( $line, $groups[ $agent ] ?? array(), true ) ) {
				$groups[ $agent ][] = $line;
				$added              = true;
			}
		}
		if ( ! $added ) {
			return array();
		}
		$text = array();
		foreach ( $groups as $agent => $lines ) {
			$text[] = "User-agent: $agent\n" . implode( "\n", $lines );
		}
		return array( 'content' => implode( "\n\n", $text ) );
	}

	protected function build_sections(): array {
		if ( ! $this->json( 'aioseo_options' ) && ! $this->json( 'aioseo_options_dynamic' ) ) {
			return array();
		}
		return array(
			'titles'       => $this->titles(),
			'social'       => $this->social(),
			'verification' => $this->verification(),
			'entity'       => $this->entity(),
			'breadcrumbs'  => $this->breadcrumbs(),
			'urls'         => $this->urls(),
			'sitemap'      => $this->sitemap(),
			'robots'       => $this->robots(),
		);
	}

	protected function parts(): array {
		$urls = $this->urls();
		return array(
			'meta'        => true,
			'social'      => (bool) $this->o( 'social.facebook.general.enable', true ) || (bool) $this->o( 'social.twitter.general.enable', true ),
			'sitemap'     => (bool) $this->o( 'sitemap.general.enable', true ),
			'schema'      => true,
			// The function, block and shortcode are always there.
			'breadcrumbs' => true,
			'urls'        => $urls['strip_category_base'] || isset( $urls['attachment_redirect'] ) || isset( $urls['rss_before'] ) || isset( $urls['rss_after'] ) || $this->robots(),
			'compat'      => true,
		);
	}

	protected function indexnow_key(): string {
		// IndexNow is a paid add-on whose storage is not known.
		return '';
	}

	public function activate( string $kind, array $ids, array $data = array() ): int {
		if ( 'seo' === $kind && $this->had_pro() ) {
			update_option( Aioseo::FAQ_OPTION, 1, true );
		}
		return parent::activate( $kind, $ids, $data );
	}

	public function deactivate( string $kind, array $ids, array $data = array() ): int {
		if ( 'seo' === $kind ) {
			delete_option( Aioseo::FAQ_OPTION );
		}
		return parent::deactivate( $kind, $ids, $data );
	}

	/* ── Objects ── */

	private function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	private function has_table( string $name ): bool {
		global $wpdb;
		$table = $this->table( $name );
		return $this->tables[ $name ] ??= $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB
	}

	/** @return array{0:string,1:string}|null Table and id column of a stream. */
	private function object_table( string $type ): ?array {
		$name = 'post' === $type ? 'aioseo_posts' : ( 'term' === $type ? 'aioseo_terms' : '' );
		return '' !== $name && $this->has_table( $name ) ? array( $this->table( $name ), $type . '_id' ) : null;
	}

	protected function count_stream( string $stream, array $options ): int {
		global $wpdb;
		if ( 'users' === $stream ) {
			return 0; // Authors have only profile addresses there.
		}
		if ( 'posts' === $stream || 'terms' === $stream ) {
			$table = $this->object_table( rtrim( $stream, 's' ) );
			if ( $table ) {
				return (int) $wpdb->get_var( "SELECT COUNT(DISTINCT {$table[1]}) FROM {$table[0]}" ); // phpcs:ignore WordPress.DB
			}
		}
		return parent::count_stream( $stream, $options );
	}

	protected function read_stream( string $stream, int $after, int $limit, array $options ): array {
		global $wpdb;
		if ( 'users' === $stream ) {
			return array();
		}
		if ( 'posts' === $stream || 'terms' === $stream ) {
			$table = $this->object_table( rtrim( $stream, 's' ) );
			if ( $table ) {
				list( $name, $column ) = $table;
				$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$name} WHERE {$column} > %d ORDER BY {$column}, id LIMIT %d", $after, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB
				$out  = array();
				foreach ( $rows as $row ) {
					$id = (int) ( $row[ $column ] ?? 0 );
					// The plugin reads the oldest row of an object.
					if ( $id > 0 && ! isset( $out[ $id ] ) ) {
						$out[ $id ] = array( 'cursor' => $id, 'key' => (string) $id, 'id' => $id, 'meta' => (array) $row );
					}
				}
				return array_values( $out );
			}
		}
		return parent::read_stream( $stream, $after, $limit, $options );
	}

	protected function kept_meta( string $type, int $id, array $meta ): array {
		global $wpdb;
		$table = $this->object_table( $type );
		if ( ! $table ) {
			return 'post' === $type ? $meta : array();
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table[0]} WHERE {$table[1]} = %d ORDER BY id LIMIT %d", $id, 1 ), ARRAY_A ); // phpcs:ignore WordPress.DB
		return (array) ( $rows[0] ?? array() );
	}

	/** Robots of one row; `robots_default` means the template of the type. */
	private static function row_robots( array $row ): array {
		if ( ! isset( $row['robots_default'] ) || (int) $row['robots_default'] ) {
			return array();
		}
		$robots = array(
			'index'  => empty( (int) ( $row['robots_noindex'] ?? 0 ) ),
			'follow' => empty( (int) ( $row['robots_nofollow'] ?? 0 ) ),
		);
		return $robots + self::directives(
			array(
				'noarchive'       => (int) ( $row['robots_noarchive'] ?? 0 ),
				'noimageindex'    => (int) ( $row['robots_noimageindex'] ?? 0 ),
				'nosnippet'       => (int) ( $row['robots_nosnippet'] ?? 0 ),
				'maxSnippet'      => $row['robots_max_snippet'] ?? null,
				'maxVideoPreview' => $row['robots_max_videopreview'] ?? null,
				'maxImagePreview' => $row['robots_max_imagepreview'] ?? '',
			)
		);
	}

	/** Image of a network: a chosen one, or the one a special source resolved to. */
	private function row_image( array $row, string $network ): array {
		$source = (string) ( $row[ $network . '_image_type' ] ?? 'default' );
		if ( 'default' === $source || '' === $source ) {
			return array();
		}
		$url = 'custom_image' === $source ? (string) ( $row[ $network . '_image_custom_url' ] ?? '' ) : '';
		$url = '' !== $url ? $url : (string) ( $row[ $network . '_image_url' ] ?? '' );
		return $this->image_pair( $this->attachment_of( $url ), $url );
	}

	/** Focus keyword first, then the additional ones. */
	private static function keywords( array $row ): array {
		$out     = array( (string) ( $row['focus_keyword'] ?? '' ) );
		$phrases = self::decode_json( $row['keyphrases'] ?? '' );
		if ( '' === $out[0] ) {
			$out[0] = (string) ( $phrases['focus']['keyphrase'] ?? '' );
		}
		$extra = self::decode_json( $row['additional_keywords'] ?? '' );
		foreach ( $extra ? $extra : (array) ( $phrases['additional'] ?? array() ) as $item ) {
			$out[] = (string) ( is_array( $item ) ? ( $item['word'] ?? $item['keyphrase'] ?? '' ) : $item );
		}
		return array_values( array_filter( array_map( 'trim', $out ), 'strlen' ) );
	}

	/** Own page type and FAQ written in the schema tab. */
	private function row_schema( array $row ): array {
		$out = array();
		foreach ( (array) ( self::decode_json( $row['schema'] ?? '' )['graphs'] ?? array() ) as $graph ) {
			$type  = is_array( $graph ) ? (string) ( $graph['graphName'] ?? '' ) : '';
			$id    = 'aioseo-' . strtolower( $type );
			$entry = array( 'id' => $id, 'type' => $type, 'primary' => ! $out, 'source' => 'custom' );
			if ( in_array( $type, self::PAGE_TYPES, true ) ) {
				$out[] = $entry;
				continue;
			}
			if ( 'FAQPage' !== $type ) {
				continue;
			}
			$questions = array();
			foreach ( (array) ( $graph['properties']['questions'] ?? array() ) as $q ) {
				if ( ! empty( $q['question'] ) && ! empty( $q['answer'] ) ) {
					$questions[] = array( '@type' => 'Question', 'name' => (string) $q['question'], 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => (string) $q['answer'] ) );
				}
			}
			if ( $questions ) {
				$out[] = $entry + array( 'data' => SchemaData::fields( 'FAQPage', array( 'mainEntity' => $questions ) ) );
			}
		}
		return $out;
	}

	protected function object_patch( string $type, int $id, array $meta ): array {
		// Without the table only the copy of the texts in the post meta is left.
		$row = array();
		foreach ( $meta as $key => $value ) {
			$row[ str_starts_with( (string) $key, '_aioseo_' ) ? substr( (string) $key, 8 ) : (string) $key ] = $value;
		}
		$s = static fn ( string $key ): string => is_scalar( $row[ $key ] ?? null ) ? (string) $row[ $key ] : '';
		$t = fn ( string $key ): string => 'post' === $type ? self::for_content( $this->text( $s( $key ) ) ) : $this->text( $s( $key ) );

		$patch = array(
			'title'       => $t( 'title' ),
			'description' => $t( 'description' ),
			'canonical'   => $s( 'canonical_url' ),
			'keywords'    => self::keywords( $row ),
		);
		$robots = self::row_robots( $row );
		if ( $robots ) {
			$patch['robots'] = $robots;
		}
		if ( (int) $s( 'pillar_content' ) ) {
			$patch['pillar'] = true;
		}
		foreach ( self::decode_json( $row['primary_term'] ?? '' ) as $taxonomy => $term ) {
			if ( is_numeric( $term ) ) {
				$patch['primary'][ (string) $taxonomy ] = (int) $term;
			}
		}

		$og = array_filter( array( 'title' => $t( 'og_title' ), 'description' => $t( 'og_description' ) ) ) + $this->row_image( $row, 'og' );
		if ( $og ) {
			$patch['og'] = $og;
		}
		$x = array();
		// With "use Facebook data" the own X values are never printed.
		if ( ! (int) $s( 'twitter_use_og' ) ) {
			$x = array_filter( array( 'title' => $t( 'twitter_title' ), 'description' => $t( 'twitter_description' ) ) ) + $this->row_image( $row, 'twitter' );
			if ( $x ) {
				$x['use_og'] = false;
			}
		}
		if ( in_array( $s( 'twitter_card' ), array( 'summary', 'summary_large_image' ), true ) ) {
			$x['card'] = $s( 'twitter_card' );
		}
		if ( $x ) {
			$patch['x'] = $x;
		}
		$schema = $this->row_schema( $row );
		if ( $schema ) {
			$patch['schema'] = $schema;
		}
		return $patch;
	}

	/* ── Redirects (paid version) ── */

	protected function count_redirects(): int {
		global $wpdb;
		return $this->has_table( 'aioseo_redirects' ) ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->table( 'aioseo_redirects' ) ) : 0; // phpcs:ignore WordPress.DB
	}

	private static function has_conditions( array $row ): bool {
		return (bool) self::decode_json( $row['custom_rules'] ?? '' );
	}

	protected function read_redirects( int $after, int $limit ): array {
		global $wpdb;
		if ( ! $this->has_table( 'aioseo_redirects' ) ) {
			return array();
		}
		$table = $this->table( 'aioseo_redirects' );
		$out   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id > %d ORDER BY id LIMIT %d", $after, $limit ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB
			$source = trim( (string) ( $row['source_url'] ?? '' ) );
			$regex  = ! empty( $row['regex'] );
			$code   = (int) ( $row['type'] ?? 301 );
			$rule   = array(
				'sources' => array( $regex ? self::anchor_regex( $source ) : $source ),
				'match'   => $regex ? 'regex' : 'exact',
				'target'  => in_array( $code, array( 410, 451 ), true ) ? '' : (string) ( $row['target_url'] ?? '' ),
				'code'    => $code,
				'enabled' => ! isset( $row['enabled'] ) || (bool) (int) $row['enabled'],
			);
			if ( isset( $row['ignore_case'] ) && ! (int) $row['ignore_case'] ) {
				$rule['case_sensitive'] = true;
			}
			$out[] = array(
				'cursor' => (int) $row['id'],
				'key'    => 'a' . (int) $row['id'],
				'label'  => $source,
				// A rule with conditions would redirect everybody.
				'rows'   => '' === $source || self::has_conditions( $row ) ? array() : array( $rule ),
			);
		}
		return $out;
	}

	/* ── Readiness ── */

	protected function plugin_findings(): array {
		global $wpdb;
		$rows = array();
		if ( $this->count_redirects() > 0 ) {
			$rows[] = self::finding( 'premium-redirects', 'differs', __( 'Redirects of All in One SEO Pro', 'ux-studio' ), __( 'Their storage format was not verified against a real installation, check a few of them. Rules with conditions are left out, and rules written into .htaccess or an nginx include stay on the server.', 'ux-studio' ), $this->count_redirects() );
		}
		if ( $this->has_table( 'aioseo_terms' ) ) {
			$rows[] = self::finding( 'terms-unverified', 'differs', __( 'Category and tag data of All in One SEO Pro', 'ux-studio' ), __( 'Their storage format was not verified against a real installation, check a few of them.', 'ux-studio' ) );
		}
		if ( $this->has_table( 'aioseo_posts' ) ) {
			$types = array_merge( self::PAGE_TYPES, array( 'FAQPage' ) );
			$table = $this->table( 'aioseo_posts' );
			$other = 0;
			$after = 0;
			do {
				$batch = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE post_id > %d ORDER BY post_id, id LIMIT %d", $after, 500 ), ARRAY_A ); // phpcs:ignore WordPress.DB
				foreach ( $batch as $row ) {
					$after = (int) $row['post_id'];
					foreach ( (array) ( self::decode_json( $row['schema'] ?? '' )['graphs'] ?? array() ) as $graph ) {
						$other += in_array( $graph['graphName'] ?? '', $types, true ) ? 0 : 1;
					}
				}
			} while ( 500 === count( $batch ) );
			if ( $other ) {
				$rows[] = self::finding( 'schema-custom', 'cannot', __( 'Own structured data of single contents', 'ux-studio' ), __( 'Only page types and FAQ are taken over.', 'ux-studio' ), $other );
			}
		}
		if ( 'attachment' === (string) $this->d( 'searchAppearance.postTypes.attachment.redirectAttachmentUrls', 'attachment' ) ) {
			$rows[] = self::finding( 'attachment-redirect', 'differs', __( 'Attachment pages were redirected to the file', 'ux-studio' ), __( 'UX1 Studio redirects them to the parent content, or to the home page.', 'ux-studio' ) );
		}
		$dropped = array_keys(
			array_filter(
				array(
					'breadcrumbs.breadcrumbPrefix'                => $this->str( 'breadcrumbs.breadcrumbPrefix' ),
					'webmasterTools.microsoftClarityProjectId'    => $this->str( 'webmasterTools.microsoftClarityProjectId' ),
					'sitemap.general.additionalPages'             => $this->o( 'sitemap.general.additionalPages.enable' ),
					'sitemap.general.date'                        => $this->o( 'sitemap.general.date' ),
					'sitemap.llms'                                => $this->o( 'sitemap.llms.enable' ),
					'searchAppearance.advanced.useKeywords'       => $this->o( 'searchAppearance.advanced.useKeywords' ),
					'searchAppearance.advanced.crawlCleanup'      => $this->o( 'searchAppearance.advanced.crawlCleanup.enable' ),
					'searchAppearance.advanced.searchCleanup'     => $this->o( 'searchAppearance.advanced.searchCleanup.enable' ),
				)
			)
		);
		if ( $dropped ) {
			$rows[] = self::finding( 'settings-dropped', 'cannot', __( 'Settings without a counterpart', 'ux-studio' ), '', count( $dropped ), $dropped );
		}
		$rows[] = self::finding( 'behaviour', 'differs', __( 'Small differences after the switch', 'ux-studio' ), __( 'The page number is written differently, further pages keep following their links, the social site name is the site title, and priorities of the sitemap are not used.', 'ux-studio' ) );
		return $rows;
	}
}
