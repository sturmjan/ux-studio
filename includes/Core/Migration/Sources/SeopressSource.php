<?php
/**
 * Migration from SEOPress into the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Seo\Compat\Foreign\Seopress;

defined( 'ABSPATH' ) || exit;

/**
 * Storage: options `seopress_*_option_name` (features switched in `seopress_toggle`), meta `_seopress_*` of posts and
 * terms, redirects in meta `_seopress_redirections_*` (the paid version keeps standalone rules as `seopress_404`
 * posts). Everything of `seopress_pro_option_name`, the standalone rules and the schema meta belong to the paid
 * version, which was not available: not verified against a real install.
 */
final class SeopressSource extends AbstractSeoSource {

	private const PREFIX = '_seopress_';

	/** Cursor of term redirects, post redirects stay below it. */
	private const TERM_CURSOR = 1000000000;

	public function plugin_slugs(): array {
		return array( 'wp-seopress', 'wp-seopress-pro' );
	}

	protected function option_names(): array {
		return array( 'seopress_titles_option_name', 'seopress_social_option_name', 'seopress_xml_sitemap_option_name', 'seopress_advanced_option_name', 'seopress_toggle' );
	}

	protected function flavor(): string {
		return Seopress::id();
	}

	protected function prefix( string $type ): string {
		return self::PREFIX;
	}

	/* ── Reading the options ── */

	private function group( string $name ): array {
		$value = $this->opt( 'seopress_' . $name . '_option_name' );
		return is_array( $value ) ? $value : array();
	}

	private static function scalar( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/** Value of `seopress_<group>_<key>`. */
	private function val( string $group, string $key ): string {
		return self::scalar( $this->group( $group )[ "seopress_{$group}_{$key}" ] ?? '' );
	}

	private function title_opt( string $key ): string {
		return self::scalar( $this->group( 'titles' )[ "seopress_titles_$key" ] ?? '' );
	}

	private function social_opt( string $key ): string {
		return self::scalar( $this->group( 'social' )[ "seopress_social_$key" ] ?? '' );
	}

	private function advanced( string $key ): string {
		return $this->on( 'advanced' ) ? self::scalar( $this->group( 'advanced' )[ "seopress_advanced_$key" ] ?? '' ) : '';
	}

	private function pro( string $key ): string {
		return self::scalar( $this->group( 'pro' )[ "seopress_$key" ] ?? '' );
	}

	private function on( string $feature ): bool {
		$toggle = $this->opt( 'seopress_toggle' );
		return is_array( $toggle ) && '1' === self::scalar( $toggle[ "toggle-$feature" ] ?? '' );
	}

	private function had_pro(): bool {
		return (bool) $this->group( 'pro' );
	}

	/* ── Settings ── */

	/** @return string[] */
	private function names( string $option_key, string $kind ): array {
		$names = array_keys( (array) ( $this->group( 'titles' )[ $option_key ] ?? array() ) );
		if ( 'tax' === $kind && function_exists( 'get_taxonomies' ) ) {
			$names = array_merge( $names, array_keys( (array) get_taxonomies( array( 'public' => true ) ) ) );
		} elseif ( 'tax' !== $kind && function_exists( 'get_post_types' ) ) {
			foreach ( (array) get_post_types( array( 'public' => true ) ) as $type ) {
				$object = 'archive' === $kind && function_exists( 'get_post_type_object' ) ? get_post_type_object( $type ) : null;
				if ( 'pt' === $kind || ! empty( $object->has_archive ) ) {
					$names[] = $type;
				}
			}
		}
		return array_values( array_unique( array_map( 'strval', $names ) ) );
	}

	private static function flags( bool $noindex, bool $nofollow ): array {
		return ( $noindex ? array( 'index' => false ) : array() ) + ( $nofollow ? array( 'follow' => false ) : array() );
	}

	/** Entry from the values the plugin has for one kind of page; empty values keep our default. */
	private function entry( string $title, string $description, bool $noindex, bool $nofollow = false ): array {
		$out = array();
		if ( '' !== $title ) {
			$out['title'] = $this->convert( $title );
		}
		if ( '' !== $description ) {
			$out['description'] = $this->convert( $description );
		}
		$robots = self::flags( $noindex, $nofollow );
		if ( $robots ) {
			$out['robots'] = $robots;
		}
		return $out;
	}

	private function titles(): array {
		$titles = $this->group( 'titles' );
		$t      = array(
			'separator'           => $this->title_opt( 'sep' ) ?: '-',
			'noindex_empty_terms' => false,
			'noindex_paged'       => '1' === $this->title_opt( 'paged_noindex' ),
			'noindex_protected'   => true,
			'noindex_search'      => '1' === $this->title_opt( 'archives_search_title_noindex' ),
		);

		$robots = self::flags( (bool) $this->title_opt( 'noindex' ), (bool) $this->title_opt( 'nofollow' ) );
		foreach ( array( 'noimageindex', 'nosnippet' ) as $flag ) {
			if ( $this->title_opt( $flag ) ) {
				$robots[ $flag ] = true;
			}
		}
		if ( $robots ) {
			$t['robots_default'] = $robots;
		}

		foreach ( $this->names( 'seopress_titles_single_titles', 'pt' ) as $type ) {
			$own         = (array) ( $titles['seopress_titles_single_titles'][ $type ] ?? array() );
			$description = self::scalar( $own['description'] ?? '' );
			$t['pt'][ $type ] = $this->entry(
				self::scalar( $own['title'] ?? '' ) ?: '%%post_title%% %%sep%% %%sitetitle%%',
				// Without a template the plugin prints the excerpt.
				$description ?: '%%post_excerpt%%',
				! empty( $own['noindex'] ) || ( 'attachment' === $type && '' !== $this->title_opt( 'attachments_noindex' ) ),
				! empty( $own['nofollow'] )
			);
		}
		foreach ( $this->names( 'seopress_titles_tax_titles', 'tax' ) as $tax ) {
			$own               = (array) ( $titles['seopress_titles_tax_titles'][ $tax ] ?? array() );
			$t['tax'][ $tax ] = $this->entry(
				self::scalar( $own['title'] ?? '' ) ?: '%%term_title%% %%current_pagination%% %%sep%% %%sitetitle%%',
				self::scalar( $own['description'] ?? '' ) ?: '%%term_description%%',
				! empty( $own['noindex'] ),
				! empty( $own['nofollow'] )
			);
		}
		foreach ( $this->names( 'seopress_titles_archive_titles', 'archive' ) as $type ) {
			$own   = (array) ( $titles['seopress_titles_archive_titles'][ $type ] ?? array() );
			$entry = $this->entry( self::scalar( $own['title'] ?? '' ), self::scalar( $own['description'] ?? '' ), ! empty( $own['noindex'] ), ! empty( $own['nofollow'] ) );
			if ( $entry ) {
				$t['archive'][ $type ] = $entry;
			}
		}

		foreach (
			array(
				'author'   => array( 'archives_author_title', 'archives_author_desc', 'archives_author_noindex' ),
				'date'     => array( 'archives_date_title', 'archives_date_desc', 'archives_date_noindex' ),
				'search'   => array( 'archives_search_title', 'archives_search_desc', 'archives_search_title_noindex' ),
				'error404' => array( 'archives_404_title', 'archives_404_desc', '' ),
			) as $key => $keys
		) {
			$entry = $this->entry( $this->title_opt( $keys[0] ), $this->title_opt( $keys[1] ), '' !== $keys[2] && '1' === $this->title_opt( $keys[2] ) );
			if ( $entry ) {
				$t[ $key ] = $entry;
			}
		}

		$title       = $this->title_opt( 'home_site_title' );
		$description = $this->title_opt( 'home_site_desc' );
		if ( 'page' === get_option( 'show_on_front' ) ) {
			// Without a home template the front page is a page like any other.
			$home = $t['pt']['page'] ?? array();
		} else {
			$home = array();
		}
		if ( '' !== $title ) {
			$home['title'] = $this->convert( $title );
		}
		if ( '' !== $description ) {
			$home['description'] = $this->convert( $description );
		}
		unset( $home['robots'] );
		if ( $home ) {
			$t['home'] = $home;
		}
		return $t;
	}

	private function social(): array {
		$s     = array();
		$image = $this->attachment_of( $this->social_opt( 'facebook_img' ) );
		if ( $image ) {
			$s['default_image_id'] = $image;
		}
		$s['twitter_card'] = 'large' === $this->social_opt( 'twitter_card_img_size' ) ? 'summary_large_image' : 'summary';
		if ( preg_match( '#(?:(?:twitter|x)\.com/|^)@?([A-Za-z0-9_]{1,15})/?$#', $this->social_opt( 'accounts_twitter' ), $m ) ) {
			$s['twitter_site'] = $m[1];
		}
		foreach ( array( 'facebook_url' => 'accounts_facebook', 'facebook_app_id' => 'facebook_app_id' ) as $to => $from ) {
			if ( '' !== $this->social_opt( $from ) ) {
				$s[ $to ] = $this->social_opt( $from );
			}
		}
		return $s;
	}

	private function verification(): array {
		$out = array();
		foreach ( array( 'google', 'bing', 'yandex', 'baidu', 'pinterest' ) as $key ) {
			$value = $this->advanced( "advanced_$key" );
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		$custom = array();
		foreach ( array( 'facebook' => 'facebook-domain-verification', 'seznam' => 'seznam-wmt' ) as $key => $name ) {
			$value = $this->advanced( "advanced_$key" );
			if ( '' !== $value ) {
				$custom[] = '<meta name="' . $name . '" content="' . esc_attr( $value ) . '">';
			}
		}
		if ( $custom ) {
			$out['custom'] = implode( "\n", $custom );
		}
		return $out;
	}

	private function entity(): array {
		$type   = strtolower( $this->social_opt( 'knowledge_type' ) );
		$person = 'person' === $type;
		if ( '' === $type || 'none' === $type ) {
			return array();
		}
		$out  = array( 'type' => $person ? 'person' : 'organization' );
		$name = $this->social_opt( 'knowledge_name' );
		$id   = (int) $this->social_opt( 'knowledge_user_id' );
		if ( $person && $id > 0 && get_userdata( $id ) ) {
			$name = (string) get_userdata( $id )->display_name;
		}
		foreach ( array( 'name' => $name, 'email' => $this->social_opt( 'knowledge_email' ), 'phone' => $this->social_opt( 'knowledge_phone' ), 'site_alternate_name' => $this->title_opt( 'home_site_title_alt' ) ) as $key => $value ) {
			if ( '' !== $value ) {
				$out[ $key ] = $this->convert( $value );
			}
		}
		$logo = $this->attachment_of( $this->social_opt( 'knowledge_img' ) );
		if ( $logo ) {
			$out['logo_id'] = $logo;
		}
		foreach ( array( 'street' => 'street', 'city' => 'locality', 'region' => 'region', 'zip' => 'postal_code', 'country' => 'country' ) as $to => $from ) {
			if ( '' !== $this->social_opt( "knowledge_$from" ) ) {
				$out['address'][ $to ] = $this->social_opt( "knowledge_$from" );
			}
		}
		$profiles = array();
		foreach ( array( 'facebook', 'twitter', 'pinterest', 'instagram', 'youtube', 'linkedin' ) as $network ) {
			$url = $this->social_opt( "accounts_$network" );
			if ( 'twitter' === $network && '' !== $url && ! str_contains( $url, '/' ) ) {
				$url = 'https://x.com/' . ltrim( $url, '@' );
			}
			$profiles[] = $url;
		}
		$extra    = preg_split( '/\R/', $this->social_opt( 'accounts_extra' ) );
		$profiles = array_values( array_unique( array_filter( array_map( 'trim', array_merge( $profiles, (array) $extra ) ) ) ) );
		if ( $profiles ) {
			$out['profiles'] = $profiles;
		}
		return $out;
	}

	private function breadcrumbs(): array {
		if ( ! $this->had_pro() ) {
			return array();
		}
		$out = array();
		foreach ( array( 'separator' => 'breadcrumbs_separator', 'home_label' => 'breadcrumbs_i18n_home', 'label_404' => 'breadcrumbs_i18n_404' ) as $to => $from ) {
			if ( '' !== $this->pro( $from ) ) {
				$out[ $to ] = html_entity_decode( $this->pro( $from ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		if ( '' !== $this->pro( 'breadcrumbs_i18n_search' ) ) {
			$out['prefix_search'] = $this->pro( 'breadcrumbs_i18n_search' ) . ' %s';
		}
		if ( '' !== $this->pro( 'breadcrumbs_remove_blog_page' ) ) {
			$out['blog_page'] = false;
		}
		return $out;
	}

	private function urls(): array {
		$out = array(
			'strip_category_base' => '1' === $this->advanced( 'advanced_category_url' ),
			'disable_author'      => $this->on( 'titles' ) && '1' === $this->title_opt( 'archives_author_disable' ),
			'disable_date'        => $this->on( 'titles' ) && '1' === $this->title_opt( 'archives_date_disable' ),
			'remove_replytocom'   => '1' === $this->advanced( 'advanced_replytocom' ),
		);
		if ( '1' === $this->advanced( 'advanced_attachments' ) || '1' === $this->advanced( 'advanced_attachments_file' ) ) {
			$out['attachment_redirect'] = 'parent';
		}
		foreach ( array( 'rss_before' => 'rss_before_html', 'rss_after' => 'rss_after_html' ) as $to => $from ) {
			if ( '' !== $this->pro( $from ) ) {
				$out[ $to ] = $this->convert( $this->pro( $from ) );
			}
		}
		return $out;
	}

	private function sitemap(): array {
		$map = $this->group( 'xml_sitemap' );
		if ( ! $map ) {
			return array();
		}
		$flag = static fn ( string $key ): bool => '1' === self::scalar( $map[ "seopress_xml_sitemap_$key" ] ?? '' );
		$out  = array(
			'per_page' => (int) self::scalar( $map['seopress_xml_sitemap_max_urls'] ?? '' ) ?: 1000,
			'authors'  => $flag( 'author_enable' ),
			'images'   => $flag( 'img_enable' ),
		);
		foreach ( array( 'post_types_list' => array( 'excluded_types', 'pt', 'seopress_titles_single_titles' ), 'taxonomies_list' => array( 'excluded_taxonomies', 'tax', 'seopress_titles_tax_titles' ) ) as $key => $spec ) {
			$list     = (array) ( $map[ "seopress_xml_sitemap_$key" ] ?? array() );
			$included = array_keys( array_filter( $list, static fn ( $row ): bool => ! empty( $row['include'] ) ) );
			$excluded = array_values( array_diff( $this->names( $spec[2], $spec[1] ), array_map( 'strval', $included ), array( 'attachment' ) ) );
			if ( $excluded ) {
				$out[ $spec[0] ] = $excluded;
			}
		}
		return $out;
	}

	/** The paid editor replaces the whole file. */
	private function robots(): array {
		$content = $this->pro( 'robots_file' );
		return $this->on( 'robots' ) && '1' === $this->pro( 'robots_enable' ) && '' !== $content ? array( 'content' => $content ) : array();
	}

	protected function build_sections(): array {
		if ( ! $this->group( 'titles' ) && ! $this->group( 'social' ) && ! $this->group( 'advanced' ) && ! $this->group( 'xml_sitemap' ) ) {
			return array();
		}
		$social = $this->on( 'social' );
		return array(
			'titles'       => $this->on( 'titles' ) ? $this->titles() : array(),
			'social'       => $social ? $this->social() : array(),
			'verification' => $this->verification(),
			'entity'       => $social ? $this->entity() : array(),
			'breadcrumbs'  => $this->breadcrumbs(),
			'urls'         => $this->urls(),
			'sitemap'      => $this->on( 'xml-sitemap' ) ? $this->sitemap() : array(),
			'robots'       => $this->robots(),
		);
	}

	protected function parts(): array {
		$urls = $this->urls();
		return array(
			'meta'        => true,
			'social'      => $this->on( 'social' ) && ( '1' === $this->social_opt( 'facebook_og' ) || '1' === $this->social_opt( 'twitter_card' ) ),
			'sitemap'     => $this->on( 'xml-sitemap' ) && '1' === self::scalar( $this->group( 'xml_sitemap' )['seopress_xml_sitemap_general_enable'] ?? '' ),
			'schema'      => $this->on( 'social' ) || ( $this->had_pro() && $this->on( 'rich-snippets' ) ),
			'breadcrumbs' => $this->had_pro() && '1' === $this->pro( 'breadcrumbs_enable' ),
			'urls'        => (bool) array_filter( $urls ) || (bool) $this->robots(),
			'compat'      => true,
		);
	}

	protected function indexnow_key(): string {
		$key = $this->val( 'instant_indexing', 'bing_api_key' );
		if ( preg_match( '/^[A-Za-z0-9-]{8,128}$/', $key ) ) {
			return $key;
		}
		// Older versions stored the key base64 encoded.
		$decoded = (string) base64_decode( $key, true );
		return preg_match( '/^[A-Za-z0-9-]{8,128}$/', $decoded ) ? $decoded : '';
	}

	public function activate( string $kind, array $ids, array $data = array() ): int {
		if ( 'seo' === $kind && $this->had_pro() ) {
			update_option( Seopress::PRO_OPTION, 1, true );
		}
		return parent::activate( $kind, $ids, $data );
	}

	public function deactivate( string $kind, array $ids, array $data = array() ): int {
		if ( 'seo' === $kind ) {
			delete_option( Seopress::PRO_OPTION );
		}
		return parent::deactivate( $kind, $ids, $data );
	}

	/* ── Objects ── */

	protected function count_stream( string $stream, array $options ): int {
		// The plugin keeps nothing about authors.
		return 'users' === $stream ? 0 : parent::count_stream( $stream, $options );
	}

	protected function read_stream( string $stream, int $after, int $limit, array $options ): array {
		return 'users' === $stream ? array() : parent::read_stream( $stream, $after, $limit, $options );
	}

	protected function object_patch( string $type, int $id, array $meta ): array {
		$post_type = 'post' === $type ? (string) get_post_type( $id ) : '';
		if ( 'seopress_404' === $post_type ) {
			return array(); // A redirect or a log record, not a content.
		}
		$s = static fn ( string $key ): string => self::scalar( $meta[ self::PREFIX . $key ] ?? '' );
		$t = fn ( string $key ): string => $this->convert( $s( $key ) );

		$patch = array(
			'title'       => $t( 'titles_title' ),
			'description' => $t( 'titles_desc' ),
			'canonical'   => $s( 'robots_canonical' ),
			'breadcrumb'  => $s( 'robots_breadcrumbs' ),
			'keywords'    => array_values( array_filter( array_map( 'trim', explode( ',', $s( 'analysis_target_kw' ) ) ), 'strlen' ) ),
		);

		$robots = array();
		if ( 'yes' === $s( 'robots_index' ) ) {
			$robots['index'] = false;
		} elseif ( 'index' === $s( 'robots_index' ) ) {
			$robots['index'] = true;
		}
		if ( 'yes' === $s( 'robots_follow' ) ) {
			$robots['follow'] = false;
		}
		foreach ( array( 'imageindex' => 'noimageindex', 'snippet' => 'nosnippet' ) as $from => $to ) {
			if ( 'yes' === $s( "robots_$from" ) ) {
				$robots[ $to ] = true;
			}
		}
		if ( $robots ) {
			$patch['robots'] = $robots;
		}

		$category = (int) $s( 'robots_primary_cat' );
		if ( $category > 0 ) {
			$patch['primary'][ 'product' === $post_type ? 'product_cat' : 'category' ] = $category;
		}
		foreach ( $meta as $key => $value ) {
			if ( str_starts_with( (string) $key, self::PREFIX . 'robots_primary_term_' ) && (int) self::scalar( $value ) > 0 ) {
				$patch['primary'][ substr( (string) $key, strlen( self::PREFIX . 'robots_primary_term_' ) ) ] = (int) self::scalar( $value );
			}
		}

		$image = fn ( string $network ): array => $this->image_pair( (int) $s( "social_{$network}_img_attachment_id" ), $s( "social_{$network}_img" ) );
		$og    = array_filter( array( 'title' => $t( 'social_fb_title' ), 'description' => $t( 'social_fb_desc' ) ) ) + $image( 'fb' );
		if ( $og ) {
			$patch['og'] = $og;
		}
		$x = array_filter( array( 'title' => $t( 'social_twitter_title' ), 'description' => $t( 'social_twitter_desc' ) ) ) + $image( 'twitter' );
		// Unless told so, the plugin does not fill X from the Facebook values.
		if ( ( $x || $og ) && '1' !== $this->social_opt( 'twitter_card_og' ) ) {
			$x['use_og'] = false;
		}
		if ( $x ) {
			$patch['x'] = $x;
		}
		return $patch;
	}

	/* ── Redirects ── */

	/** Ids of objects with redirect meta. */
	private function redirect_ids( string $type, int $after, int $limit ): array {
		global $wpdb;
		$table  = 'post' === $type ? ( $wpdb->postmeta ?? '' ) : ( $wpdb->termmeta ?? '' );
		$column = $type . '_id';
		if ( '' === $table ) {
			return array();
		}
		$like = $wpdb->esc_like( self::PREFIX . 'redirections_' ) . '%';
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT {$column} FROM {$table} WHERE meta_key LIKE %s AND {$column} > %d ORDER BY {$column} LIMIT %d", $like, $after, $limit ) ) ); // phpcs:ignore WordPress.DB
	}

	/** @return array{sources:string,target:string,code:int,enabled:bool,match:string}|null */
	private function redirect_of( string $type, int $id ): ?array {
		$read  = static fn ( string $key ): string => self::scalar( get_metadata( $type, $id, self::PREFIX . 'redirections_' . $key, true ) );
		$own   = 'post' === $type && 'seopress_404' === get_post_type( $id );
		$code  = (int) $read( 'type' );
		$value = $read( 'value' );
		// A 404 log record has neither a type nor a target.
		if ( ( ! $code && '' === $value ) || in_array( $read( 'logged_status' ), array( 'only_logged_in', 'only_not_logged_in' ), true ) ) {
			return null;
		}
		$code  = $code ?: 301;
		$gone  = in_array( $code, array( 410, 451 ), true );
		$regex = false;
		if ( $own ) {
			$post   = get_post( $id );
			$source = $post ? trim( (string) $post->post_title ) : '';
			$regex  = 'yes' === $read( 'enabled_regex' );
			if ( '' === $source || 'trash' === ( $post->post_status ?? '' ) ) {
				return null;
			}
			$source = $regex ? self::anchor_regex( $source ) : '/' . ltrim( $source, '/' );
		} else {
			if ( 'post' === $type && 'publish' !== get_post_status( $id ) ) {
				return null;
			}
			$url    = 'post' === $type ? get_permalink( $id ) : get_term_link( $id );
			$parts  = is_string( $url ) ? wp_parse_url( $url ) : array();
			$source = (string) ( $parts['path'] ?? '' );
			// Plain permalinks have no path of their own.
			if ( '' === $source || ! empty( $parts['query'] ) ) {
				return null;
			}
		}
		if ( '' === $value && ! $gone ) {
			return null;
		}
		return array(
			'sources' => array( $source ),
			'match'   => $regex ? 'regex' : 'exact',
			'target'  => $gone ? '' : $value,
			'code'    => $code,
			'enabled' => 'yes' === $read( 'enabled' ),
		);
	}

	protected function count_redirects(): int {
		$count = 0;
		foreach ( array( 'post', 'term' ) as $type ) {
			$after = 0;
			do {
				$ids = $this->redirect_ids( $type, $after, 500 );
				foreach ( $ids as $id ) {
					$count += $this->redirect_of( $type, $id ) ? 1 : 0;
					$after  = $id;
				}
			} while ( 500 === count( $ids ) );
		}
		return $count;
	}

	protected function read_redirects( int $after, int $limit ): array {
		$out = array();
		foreach ( array( 'post' => 0, 'term' => self::TERM_CURSOR ) as $type => $base ) {
			if ( count( $out ) >= $limit || ( 'post' === $type && $after >= self::TERM_CURSOR ) ) {
				continue;
			}
			foreach ( $this->redirect_ids( $type, max( 0, $after - $base ), $limit - count( $out ) ) as $id ) {
				$rule  = $this->redirect_of( $type, $id );
				$out[] = array(
					'cursor' => $base + $id,
					'key'    => $type[0] . $id,
					'label'  => $rule ? $rule['sources'][0] : $type . ' ' . $id,
					'rows'   => $rule ? array( $rule ) : array(),
				);
			}
		}
		return $out;
	}

	/* ── Readiness ── */

	/** Contents that have any of the meta keys. */
	private function meta_count( array $keys ): int {
		global $wpdb;
		if ( empty( $wpdb->postmeta ) ) {
			return 0;
		}
		$in = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ($in) AND meta_value <> ''", ...$keys ) ); // phpcs:ignore WordPress.DB
	}

	protected function plugin_findings(): array {
		$rows = array();
		if ( $this->had_pro() ) {
			$rows[] = self::finding( 'premium-unverified', 'differs', __( 'Data of SEOPress PRO', 'ux-studio' ), __( 'Breadcrumbs, feed texts, robots.txt and standalone redirects were read without a real installation to compare, check them.', 'ux-studio' ) );
		}
		$off = array_filter( array( 'titles' => ! $this->on( 'titles' ), 'social' => ! $this->on( 'social' ) ) );
		if ( $off ) {
			$rows[] = self::finding( 'features-off', 'differs', __( 'Features switched off in SEOPress', 'ux-studio' ), __( 'Titles or sharing data saved with single contents are taken over anyway and will be printed after the switch.', 'ux-studio' ), count( $off ), array_keys( $off ) );
		}
		$schema = $this->meta_count( array( '_seopress_pro_schemas_manual', '_seopress_pro_rich_snippets_type' ) );
		if ( $schema ) {
			$rows[] = self::finding( 'schema-custom', 'cannot', __( 'Own structured data of single contents', 'ux-studio' ), __( 'Structured data of SEOPress PRO is not taken over.', 'ux-studio' ), $schema );
		}
		$other = $this->meta_count( array( '_seopress_robots_custom_modified_date', '_seopress_robots_freeze_modified_date', '_seopress_robots_ai_training', '_seopress_robots_ai_grounding', '_seopress_video' ) );
		if ( $other ) {
			$rows[] = self::finding( 'meta-dropped', 'cannot', __( 'Modification dates, AI preferences and videos of single contents', 'ux-studio' ), __( 'UX1 Studio has no counterpart for them.', 'ux-studio' ), $other );
		}
		if ( '1' === $this->advanced( 'advanced_attachments_file' ) ) {
			$rows[] = self::finding( 'attachment-redirect', 'differs', __( 'Attachment pages were redirected to the file', 'ux-studio' ), __( 'UX1 Studio redirects them to the parent content, or to the home page.', 'ux-studio' ) );
		}
		if ( '1' === $this->social_opt( 'facebook_img_default' ) ) {
			$rows[] = self::finding( 'image-override', 'differs', __( 'One social image replaced all others', 'ux-studio' ), __( 'UX1 Studio uses it only when a content has no image of its own.', 'ux-studio' ) );
		}
		$dropped = array_keys(
			array_filter(
				array(
					'facebook_img_cpt'            => ! empty( $this->group( 'social' )['seopress_social_facebook_img_cpt'] ),
					'link_ownership_id'           => $this->social_opt( 'facebook_link_ownership_id' ),
					'product_cat_url'             => $this->advanced( 'advanced_product_cat_url' ),
					'image_auto_alt_txt'          => $this->advanced( 'advanced_image_auto_alt_txt' ),
					'image_auto_alt_target_kw'    => $this->advanced( 'advanced_image_auto_alt_target_kw' ),
					'noreferrer'                  => $this->advanced( 'advanced_noreferrer' ),
					'wp_generator'                => $this->advanced( 'advanced_wp_generator' ),
					'wp_shortlink'                => $this->advanced( 'advanced_wp_shortlink' ),
					'404_redirect_home'           => in_array( $this->pro( '404_redirect_home' ), array( 'home', 'custom' ), true ),
					'news'                        => $this->pro( 'news_enable' ),
				)
			)
		);
		if ( $dropped ) {
			$rows[] = self::finding( 'settings-dropped', 'cannot', __( 'Settings without a counterpart', 'ux-studio' ), '', count( $dropped ), $dropped );
		}
		$rows[] = self::finding( 'behaviour', 'differs', __( 'Small differences after the switch', 'ux-studio' ), __( 'The sitemap gets a new address, the page number is written differently, and old FAQ blocks show all answers open.', 'ux-studio' ) );
		return $rows;
	}
}
