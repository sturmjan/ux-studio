<?php
/**
 * Migration from Yoast SEO (free and Premium) into the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Modules\Redirects\Url;
use UxStudio\Seo\Compat\CompatPart;
use UxStudio\Seo\Compat\VariableConverter;

defined( 'ABSPATH' ) || exit;

/**
 * Storage: options wpseo, wpseo_titles, wpseo_social, wpseo_taxonomy_meta (all term data in one option, may
 * hold ids of deleted terms), post meta `_yoast_wpseo_*`, user meta `wpseo_*`, CPT wpseo_locations and, with
 * Premium, the redirect options `wpseo-premium-redirects*` (format not verified against a real install).
 * Indexables are recalculable copies and are not imported.
 */
final class YoastSource extends AbstractSeoSource {

	private const LOCATION_META = '_uxstudio_seo_location';

	/** @var array<int, array<string, mixed>>|null */
	private ?array $option_redirects = null;

	/** @var array<int, array{taxonomy:string,meta:array}[]>|null */
	private ?array $term_data = null;

	private ?bool $premium = null;

	public function plugin_slugs(): array {
		return array( 'wordpress-seo', 'wordpress-seo-premium' );
	}

	protected function option_names(): array {
		return array( 'wpseo', 'wpseo_titles', 'wpseo_social', 'wpseo_taxonomy_meta' );
	}

	protected function flavor(): string {
		return VariableConverter::YOAST;
	}

	protected function prefix( string $type ): string {
		return 'user' === $type ? 'wpseo_' : '_yoast_wpseo_';
	}

	public function forget(): void {
		$this->option_redirects = null;
		$this->term_data        = null;
		$this->premium          = null;
		parent::forget();
	}

	/** @return array<string, mixed> */
	private function y( string $name ): array {
		return (array) ( $this->opt( $name ) ?? array() );
	}

	private static function on( $value ): bool {
		return true === $value || 'on' === $value || 1 === $value || '1' === $value;
	}

	/* ── Settings ── */

	/** Is Yoast Premium installed, or did it leave data behind? */
	private function had_premium(): bool {
		if ( null !== $this->premium ) {
			return $this->premium;
		}
		$files = (array) get_option( 'active_plugins', array() );
		if ( function_exists( 'get_plugins' ) ) {
			$files = array_merge( $files, array_keys( (array) get_plugins() ) );
		}
		foreach ( $files as $file ) {
			if ( str_starts_with( (string) $file, 'wordpress-seo-premium/' ) ) {
				return $this->premium = true;
			}
		}
		foreach ( array( 'wpseo_premium', 'wpseo_premium_version', 'wpseo-premium-redirects-base' ) as $option ) {
			if ( false !== get_option( $option, false ) ) {
				return $this->premium = true;
			}
		}
		return $this->premium = false;
	}

	/** A social template nobody changed: one main variable, for archives with the word "Archive(s)". */
	private static function is_social_default( string $value ): bool {
		return 1 === preg_match( '/^%%(title|name|date|term_title|pt_plural)%%( archives?)?$/i', trim( $value ) );
	}

	/**
	 * Template entry from `title-<suffix>` style keys.
	 *
	 * @param array<string, mixed> $titles Options.
	 * @return array<string, mixed>
	 */
	private function entry( array $titles, string $suffix ): array {
		$entry = array();
		if ( ! empty( $titles[ 'title-' . $suffix ] ) ) {
			$entry['title'] = $this->convert( (string) $titles[ 'title-' . $suffix ] );
		}
		if ( isset( $titles[ 'metadesc-' . $suffix ] ) ) {
			$entry['description'] = $this->convert( (string) $titles[ 'metadesc-' . $suffix ] );
		}
		if ( self::on( $titles[ 'noindex-' . $suffix ] ?? false ) ) {
			$entry['robots'] = array( 'index' => false );
		}
		foreach ( array( 'social-title-' => 'og_title', 'social-description-' => 'og_description' ) as $from => $to ) {
			$value = (string) ( $titles[ $from . $suffix ] ?? '' );
			// The free plugin never prints these, so an untouched default would change what the site shares.
			if ( '' !== $value && ( $this->had_premium() || ! self::is_social_default( $value ) ) ) {
				$entry[ $to ] = $this->convert( $value );
			}
		}
		if ( ! empty( $titles[ 'social-image-id-' . $suffix ] ) ) {
			$entry['og_image'] = (int) $titles[ 'social-image-id-' . $suffix ];
		}
		return $entry;
	}

	protected function build_sections(): array {
		$wpseo  = $this->y( 'wpseo' );
		$titles = $this->y( 'wpseo_titles' );
		$social = $this->y( 'wpseo_social' );
		if ( ! $wpseo && ! $titles && ! $social ) {
			return array();
		}

		$t = array();
		if ( ! empty( $titles['separator'] ) ) {
			$t['separator'] = VariableConverter::yoast_separator( (string) $titles['separator'] );
		}
		foreach ( array_keys( $titles ) as $key ) {
			$key = (string) $key;
			if ( preg_match( '/^title-ptarchive-(.+)$/', $key, $m ) ) {
				$t['archive'][ $m[1] ] = $this->entry( $titles, 'ptarchive-' . $m[1] );
			} elseif ( preg_match( '/^title-tax-(.+)$/', $key, $m ) ) {
				$entry = $this->entry( $titles, 'tax-' . $m[1] );
				$t['tax'][ $m[1] ] = $entry;
			} elseif ( preg_match( '/^title-(?!.*-wpseo$)(.+)$/', $key, $m ) ) {
				$entry = $this->entry( $titles, $m[1] );
				$page  = (string) ( $titles[ 'schema-page-type-' . $m[1] ] ?? '' );
				$art   = (string) ( $titles[ 'schema-article-type-' . $m[1] ] ?? '' );
				if ( '' !== $art && 'None' !== $art ) {
					$entry['schema'] = $art;
				} elseif ( '' !== $page && 'WebPage' !== $page ) {
					$entry['schema'] = $page;
				}
				$t['pt'][ $m[1] ] = $entry;
			}
		}
		// The taxonomy whose terms the breadcrumbs follow (0 = not chosen).
		foreach ( $titles as $key => $value ) {
			if ( preg_match( '/^post_types-(.+)-maintax$/', (string) $key, $m ) && is_string( $value ) && '' !== $value && '0' !== $value ) {
				$t['pt'][ $m[1] ]['primary_taxonomy'] = $value;
			}
		}

		if ( 'page' === get_option( 'show_on_front' ) ) {
			// A static front page reads its own data, then the template of pages.
			$t['home'] = $t['pt']['page'] ?? array();
		} else {
			$home = $this->entry( $titles, 'home-wpseo' );
			foreach ( array( 'open_graph_frontpage_title' => 'og_title', 'open_graph_frontpage_desc' => 'og_description' ) as $from => $to ) {
				$value = (string) ( $titles[ $from ] ?? $social[ str_replace( 'open_graph_', 'og_', $from ) ] ?? '' );
				if ( '' !== $value ) {
					$home[ $to ] = $this->convert( $value );
				}
			}
			$image = (int) ( $titles['open_graph_frontpage_image_id'] ?? $social['og_frontpage_image_id'] ?? 0 );
			if ( $image ) {
				$home['og_image'] = $image;
			}
			$t['home'] = $home;
		}
		$t['author'] = $this->entry( $titles, 'author-wpseo' );
		$t['date']   = $this->entry( $titles, 'archive-wpseo' );
		foreach ( array( 'search' => 'search-wpseo', 'error404' => '404-wpseo' ) as $kind => $suffix ) {
			if ( ! empty( $titles[ 'title-' . $suffix ] ) ) {
				$t[ $kind ]['title'] = $this->convert( (string) $titles[ 'title-' . $suffix ] );
			}
		}

		$s = array();
		if ( ! empty( $social['og_default_image_id'] ) ) {
			$s['default_image_id'] = (int) $social['og_default_image_id'];
		}
		if ( in_array( $social['twitter_card_type'] ?? '', array( 'summary', 'summary_large_image' ), true ) ) {
			$s['twitter_card'] = $social['twitter_card_type'];
		}
		foreach ( array( 'twitter_site' => 'twitter_site', 'facebook_site' => 'facebook_url', 'fbadminapp' => 'facebook_app_id' ) as $from => $to ) {
			if ( ! empty( $social[ $from ] ) ) {
				$s[ $to ] = (string) $social[ $from ];
			}
		}

		$verification = array();
		foreach ( array( 'googleverify' => 'google', 'msverify' => 'bing', 'yandexverify' => 'yandex', 'baiduverify' => 'baidu' ) as $from => $to ) {
			if ( ! empty( $wpseo[ $from ] ) ) {
				$verification[ $to ] = (string) $wpseo[ $from ];
			}
		}
		if ( ! empty( $social['pinterestverify'] ) ) {
			$verification['pinterest'] = (string) $social['pinterestverify'];
		}
		if ( ! empty( $wpseo['ahrefsverify'] ) ) {
			$verification['custom'] = '<meta name="ahrefs-site-verification" content="' . htmlspecialchars( (string) $wpseo['ahrefsverify'], ENT_QUOTES ) . '" />';
		}

		$person = 'person' === ( $titles['company_or_person'] ?? '' );
		$entity = array();
		if ( isset( $titles['company_or_person'] ) ) {
			$entity['type'] = $person ? 'person' : 'organization';
		}
		$name = (string) ( $titles[ $person ? 'person_name' : 'company_name' ] ?? '' );
		if ( '' === $name && $person && ! empty( $titles['company_or_person_user_id'] ) ) {
			$user = get_userdata( (int) $titles['company_or_person_user_id'] );
			$name = $user ? (string) $user->display_name : '';
		}
		$values = array(
			'name'           => $name,
			'alternate_name' => (string) ( $titles[ $person ? 'alternate_website_name' : 'company_alternate_name' ] ?? '' ),
			'logo_id'        => (int) ( $titles[ $person ? 'person_logo_id' : 'company_logo_id' ] ?? 0 ),
			'email'          => (string) ( $titles['org-email'] ?? '' ),
			'phone'          => (string) ( $titles['org-phone'] ?? '' ),
		);
		$values['site_name']           = (string) ( $titles['website_name'] ?? '' );
		$values['site_alternate_name'] = (string) ( $titles['alternate_website_name'] ?? '' );
		$entity += array_filter( $values );
		$profiles = array();
		foreach ( array( 'instagram_url', 'linkedin_url', 'myspace_url', 'pinterest_url', 'youtube_url', 'wikipedia_url', 'mastodon_url' ) as $key ) {
			$profiles[] = (string) ( $social[ $key ] ?? '' );
		}
		$profiles = array_values( array_unique( array_filter( array_merge( $profiles, array_map( 'strval', (array) ( $social['other_social_urls'] ?? array() ) ) ) ) ) );
		if ( $profiles ) {
			$entity['profiles'] = $profiles;
		}

		return array(
			'titles'       => $t,
			'social'       => $s,
			'verification' => $verification,
			'entity'       => $entity,
		) + $this->deferred_sections( $titles );
	}

	private function deferred_sections( array $titles ): array {
		$breadcrumbs = array();
		foreach (
			array(
				'breadcrumbs-sep'               => 'separator',
				'breadcrumbs-home'              => 'home_label',
				'breadcrumbs-archiveprefix'     => 'prefix_archive',
				'breadcrumbs-searchprefix'      => 'prefix_search',
				'breadcrumbs-404crumb'          => 'label_404',
				'breadcrumbs-display-blog-page' => 'blog_page',
			) as $from => $to
		) {
			if ( isset( $titles[ $from ] ) && '' !== $titles[ $from ] ) {
				$value = $titles[ $from ];
				if ( 'prefix_archive' === $to || 'prefix_search' === $to ) {
					$value = trim( (string) $value ) . ' %s';
				}
				$breadcrumbs[ $to ] = $value;
			}
		}

		$urls = array();
		foreach ( array( 'stripcategorybase' => 'strip_category_base', 'disable-author' => 'disable_author', 'disable-date' => 'disable_date' ) as $from => $to ) {
			if ( isset( $titles[ $from ] ) ) {
				$urls[ $to ] = self::on( $titles[ $from ] );
			}
		}
		if ( self::on( $titles['disable-attachment'] ?? false ) ) {
			$urls['attachment_redirect'] = 'parent';
		}
		foreach ( array( 'rssbefore' => 'rss_before', 'rssafter' => 'rss_after' ) as $from => $to ) {
			if ( ! empty( $titles[ $from ] ) ) {
				$urls[ $to ] = $this->convert( (string) $titles[ $from ] );
			}
		}

		return array(
			'breadcrumbs' => $breadcrumbs,
			'urls'        => $urls,
		);
	}

	protected function indexnow_key(): string {
		$wpseo = $this->y( 'wpseo' );
		$key   = (string) ( $wpseo['index_now_key'] ?? '' );
		return self::on( $wpseo['enable_index_now'] ?? false ) && preg_match( '/^[A-Za-z0-9\-]{8,128}$/', $key ) ? $key : '';
	}

	protected function parts(): array {
		$wpseo  = $this->y( 'wpseo' );
		$titles = $this->y( 'wpseo_titles' );
		$social = $this->y( 'wpseo_social' );
		return array(
			'meta'        => true,
			'social'      => self::on( $social['opengraph'] ?? true ) || self::on( $social['twitter'] ?? true ),
			'sitemap'     => self::on( $wpseo['enable_xml_sitemap'] ?? true ),
			'schema'      => self::on( $wpseo['enable_schema'] ?? true ),
			// A theme that declares support shows them even with the setting off.
			'breadcrumbs' => self::on( $titles['breadcrumbs-enable'] ?? false ) || CompatPart::theme_breadcrumbs( VariableConverter::YOAST ),
			'urls'        => self::on( $titles['stripcategorybase'] ?? false ) || self::on( $titles['disable-attachment'] ?? false ),
			'compat'      => true,
		);
	}

	/* ── Objects ── */

	protected function object_patch( string $type, int $id, array $meta ): array {
		if ( isset( $meta['__stale'] ) ) {
			return array();
		}
		$prefix = 'post' === $type ? '_yoast_wpseo_' : 'wpseo_';
		$s      = static function ( string $key ) use ( $meta, $prefix ): string {
			$value = $meta[ $prefix . $key ] ?? '';
			return is_scalar( $value ) ? (string) $value : '';
		};
		$patch = array(
			'title'       => $this->convert( $s( 'title' ) ),
			'description' => $this->convert( $s( 'post' === $type ? 'metadesc' : 'desc' ) ),
			'canonical'   => $s( 'canonical' ),
			'breadcrumb'  => $s( 'bctitle' ),
			'score'       => (int) $s( 'linkdex' ),
		);
		if ( 'user' === $type ) {
			$patch['description'] = $this->convert( $s( 'metadesc' ) );
		}

		$keywords = array( $s( 'focuskw' ) );
		foreach ( (array) json_decode( $s( 'focuskeywords' ), true ) as $extra ) {
			$keywords[] = (string) ( $extra['keyword'] ?? '' );
		}
		$patch['keywords'] = array_values( array_filter( $keywords, 'strlen' ) );

		$robots = array();
		if ( 'post' === $type ) {
			// 1 = hidden, 2 = indexed even though the template says otherwise, empty = template.
			$noindex = $s( 'meta-robots-noindex' );
			if ( '1' === $noindex ) {
				$robots['index'] = false;
			} elseif ( '2' === $noindex ) {
				$robots['index'] = true;
			}
			if ( '1' === $s( 'meta-robots-nofollow' ) ) {
				$robots['follow'] = false;
			}
			foreach ( explode( ',', $s( 'meta-robots-adv' ) ) as $flag ) {
				if ( in_array( $flag, array( 'noarchive', 'noimageindex', 'nosnippet' ), true ) ) {
					$robots[ $flag ] = true;
				}
			}
		} elseif ( 'term' === $type ) {
			if ( 'noindex' === $s( 'noindex' ) ) {
				$robots['index'] = false;
			} elseif ( 'index' === $s( 'noindex' ) ) {
				$robots['index'] = true;
			}
		} elseif ( 'on' === $s( 'noindex_author' ) ) {
			$robots['index'] = false;
		}
		if ( $robots ) {
			$patch['robots'] = $robots;
		}
		if ( '1' === $s( 'is_cornerstone' ) ) {
			$patch['pillar'] = true;
		}

		$og = array_filter(
			array(
				'title'       => $this->convert( $s( 'opengraph-title' ) ),
				'description' => $this->convert( $s( 'opengraph-description' ) ),
			) + $this->image_pair( (int) $s( 'opengraph-image-id' ), $s( 'opengraph-image' ) )
		);
		if ( $og ) {
			$patch['og'] = $og;
		}
		$x = array_filter(
			array(
				'title'       => $this->convert( $s( 'twitter-title' ) ),
				'description' => $this->convert( $s( 'twitter-description' ) ),
			) + $this->image_pair( (int) $s( 'twitter-image-id' ), $s( 'twitter-image' ) )
		);
		if ( $x ) {
			$patch['x'] = $x + array( 'use_og' => false );
		}

		foreach ( $meta as $key => $value ) {
			if ( str_starts_with( (string) $key, '_yoast_wpseo_primary_' ) && is_numeric( $value ) ) {
				$patch['primary'][ substr( (string) $key, 21 ) ] = (int) $value;
			}
		}
		$schema = array();
		foreach ( array( 'schema_article_type', 'schema_page_type' ) as $key ) {
			$value = $s( $key );
			if ( '' !== $value && 'None' !== $value ) {
				$schema[] = array(
					'id'      => 'yoast-' . $key,
					'type'    => $value,
					'primary' => ! $schema,
					'source'  => 'custom',
				);
			}
		}
		if ( $schema ) {
			$patch['schema'] = $schema;
		}
		return $patch;
	}

	/* ── Term data (one option) ── */

	/** @return array<int, array<int, array{taxonomy:string,meta:array}>> Term id => entries, ascending. */
	private function terms(): array {
		if ( null === $this->term_data ) {
			$this->term_data = array();
			foreach ( $this->y( 'wpseo_taxonomy_meta' ) as $taxonomy => $entries ) {
				if ( ! is_array( $entries ) || 'wpseo_already_validated' === $taxonomy ) {
					continue;
				}
				foreach ( $entries as $term_id => $meta ) {
					if ( (int) $term_id > 0 && is_array( $meta ) && $meta ) {
						$this->term_data[ (int) $term_id ][] = array( 'taxonomy' => (string) $taxonomy, 'meta' => $meta );
					}
				}
			}
			ksort( $this->term_data );
		}
		return $this->term_data;
	}

	protected function count_stream( string $stream, array $options ): int {
		global $wpdb;
		if ( 'terms' === $stream ) {
			return count( $this->terms() );
		}
		if ( 'locations' === $stream ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash'", 'wpseo_locations' ) );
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
				$term = get_term( $id );
				$meta = array( '__stale' => true );
				foreach ( $entries as $entry ) {
					if ( $term instanceof \WP_Term && $term->taxonomy === $entry['taxonomy'] ) {
						$meta = $entry['meta'];
					}
				}
				$out[] = array( 'cursor' => $id, 'key' => (string) $id, 'id' => $id, 'meta' => $meta );
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
			return $out;
		}
		if ( 'locations' === $stream ) {
			$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash' AND ID > %d ORDER BY ID LIMIT %d", 'wpseo_locations', $after, $limit ) );
			return array_map( static fn ( $id ): array => array( 'cursor' => (int) $id, 'key' => (string) (int) $id, 'id' => (int) $id ), $ids );
		}
		return parent::read_stream( $stream, $after, $limit, $options );
	}

	protected function extra_streams( array $options ): array {
		return array( 'locations' => __( 'Locations', 'ux-studio' ) );
	}

	/** @return array<string, string> Address data of a location post. */
	private function location( int $id ): array {
		$out = array();
		foreach ( (array) get_post_meta( $id ) as $key => $values ) {
			if ( str_starts_with( (string) $key, '_wpseo_business_' ) || str_starts_with( (string) $key, '_wpseo_coordinates_' ) ) {
				$value = (string) ( is_array( $values ) ? reset( $values ) : $values );
				if ( '' !== $value ) {
					$out[ substr( (string) $key, 7 ) ] = $value;
				}
			}
		}
		return $out;
	}

	protected function inspect_item( string $stream, array $item ): array {
		if ( 'locations' === $stream ) {
			if ( get_post_meta( $item['id'], self::LOCATION_META, true ) || ! $this->location( $item['id'] ) ) {
				return array( 'status' => 'same' );
			}
			return array( 'status' => 'create', 'maps' => array( array( 'postmeta', $item['id'] . '|' . self::LOCATION_META ) ) );
		}
		if ( 'terms' === $stream && isset( $item['meta']['__stale'] ) ) {
			return array( 'status' => 'skip', 'message' => __( 'The object no longer exists.', 'ux-studio' ) );
		}
		return parent::inspect_item( $stream, $item );
	}

	protected function write_item( string $stream, array $item ): void {
		if ( 'locations' === $stream ) {
			add_metadata( 'post', $item['id'], self::LOCATION_META, wp_slash( $this->location( $item['id'] ) ), true );
			return;
		}
		parent::write_item( $stream, $item );
	}

	protected function kept_meta( string $type, int $id, array $meta ): array {
		if ( 'term' !== $type ) {
			return $meta;
		}
		$term = get_term( $id );
		foreach ( $this->terms()[ $id ] ?? array() as $entry ) {
			if ( $term instanceof \WP_Term && $term->taxonomy === $entry['taxonomy'] ) {
				return $entry['meta'];
			}
		}
		return array();
	}

	/* ── Redirects ── */

	/**
	 * Redirects of Premium. NOT VERIFIED against a real install: the list `wpseo-premium-redirects-base`
	 * ({origin, url, type, format}) is read, else the two export maps (origin => {url, type}).
	 *
	 * @return array<int, array{origin:string,url:string,type:int,format:string}>
	 */
	private function premium_redirects(): array {
		if ( null !== $this->option_redirects ) {
			return $this->option_redirects;
		}
		$out = array();
		foreach ( $this->y( 'wpseo-premium-redirects-base' ) as $row ) {
			if ( is_array( $row ) && isset( $row['origin'] ) ) {
				$out[] = array(
					'origin' => (string) $row['origin'],
					'url'    => (string) ( $row['url'] ?? '' ),
					'type'   => (int) ( $row['type'] ?? 301 ),
					'format' => (string) ( $row['format'] ?? 'plain' ),
				);
			}
		}
		if ( ! $out ) {
			foreach ( array( 'plain', 'regex' ) as $format ) {
				foreach ( $this->y( 'wpseo-premium-redirects-export-' . $format ) as $origin => $row ) {
					$out[] = array(
						'origin' => (string) $origin,
						'url'    => (string) ( $row['url'] ?? '' ),
						'type'   => (int) ( $row['type'] ?? 301 ),
						'format' => $format,
					);
				}
			}
		}
		return $this->option_redirects = $out;
	}

	/** Old per-post redirect of Yoast (meta `_yoast_wpseo_redirect`). */
	private function count_post_redirects(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", '_yoast_wpseo_redirect' ) );
	}

	protected function count_redirects(): int {
		return count( $this->premium_redirects() ) + $this->count_post_redirects();
	}

	private static function path( string $value ): string {
		return '' === $value || preg_match( '#^(https?://|//|/)#i', $value ) ? $value : '/' . $value;
	}

	private static function redirect_row( string $origin, string $target, int $type, bool $regex ): array {
		return array(
			'sources' => array( $regex ? self::anchor_regex( $origin ) : self::path( $origin ) ),
			'match'   => $regex ? 'regex' : 'exact',
			'target'  => in_array( $type, array( 410, 451 ), true ) ? '' : self::path( $target ),
			'code'    => $type,
			'enabled' => true,
		);
	}

	protected function read_redirects( int $after, int $limit ): array {
		global $wpdb;
		$premium = $this->premium_redirects();
		$count   = count( $premium );
		$out     = array();
		for ( $i = $after; $i < $count && count( $out ) < $limit; $i++ ) {
			$row   = $premium[ $i ];
			$out[] = array(
				'cursor' => $i + 1,
				'key'    => 'p' . md5( $row['format'] . '|' . $row['origin'] ),
				'label'  => $row['origin'],
				'rows'   => '' === $row['origin'] ? array() : array( self::redirect_row( $row['origin'], $row['url'], $row['type'], 'regex' === $row['format'] ) ),
			);
		}
		if ( count( $out ) >= $limit ) {
			return $out;
		}
		// Post redirects follow the options; the cursor is the number of option rows plus the post id.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' AND post_id > %d ORDER BY post_id LIMIT %d", '_yoast_wpseo_redirect', max( 0, $after - $count ), $limit - count( $out ) ), ARRAY_A );
		foreach ( $rows as $row ) {
			$id    = (int) $row['post_id'];
			$link  = (string) get_permalink( $id );
			// The rules are stored without the folder of the site (a site at example.com/blog).
			$path  = Url::strip_home_path( (string) parse_url( $link, PHP_URL_PATH ) );
			$query = (string) parse_url( $link, PHP_URL_QUERY );
			$from  = $path . ( '' !== $query ? '?' . $query : '' );
			$out[] = array(
				'cursor' => $count + $id,
				'key'    => 'm' . $id,
				'label'  => $from,
				// The front page cannot be redirected by a rule of this kind.
				'rows'   => '' === $path || '/' === $from ? array() : array( self::redirect_row( $from, (string) $row['meta_value'], 301, false ) ),
			);
		}
		return $out;
	}

	/* ── Readiness ── */

	protected function plugin_findings(): array {
		$rows = array();
		if ( $this->premium_redirects() ) {
			$rows[] = self::finding( 'premium-redirects', 'differs', __( 'Redirects of Yoast Premium', 'ux-studio' ), __( 'Their storage format was not verified against a real installation, check a few of them. Rules written into .htaccess or an nginx include stay on the server and have to be removed by hand.', 'ux-studio' ), count( $this->premium_redirects() ) );
		}
		$cleanup = array();
		foreach ( $this->y( 'wpseo' ) as $key => $value ) {
			if ( ( str_starts_with( (string) $key, 'remove_' ) || str_starts_with( (string) $key, 'deny_' ) ) && self::on( $value ) ) {
				$cleanup[] = (string) $key;
			}
		}
		if ( $cleanup ) {
			$rows[] = self::finding( 'unmapped', 'cannot', __( 'Cleanup of the page head and feeds', 'ux-studio' ), '', count( $cleanup ), $cleanup );
		}
		$titles  = $this->y( 'wpseo_titles' );
		$dropped = array_values(
			array_filter(
				array( 'breadcrumbs-prefix', 'breadcrumbs-boldlast', 'forcerewritetitle', 'disable-post_format' ),
				static fn ( string $key ): bool => ! empty( $titles[ $key ] )
			)
		);
		if ( $dropped ) {
			$rows[] = self::finding( 'settings-dropped', 'cannot', __( 'Settings without a counterpart', 'ux-studio' ), '', count( $dropped ), $dropped );
		}
		$stale = 0;
		foreach ( $this->terms() as $id => $entries ) {
			$term  = get_term( $id );
			$stale += $term instanceof \WP_Term ? 0 : 1;
		}
		if ( $stale ) {
			$rows[] = self::finding( 'stale-terms', 'differs', __( 'SEO data of deleted categories and tags', 'ux-studio' ), __( 'Left out.', 'ux-studio' ), $stale );
		}
		$rows[] = self::finding( 'indexables', 'differs', __( 'Indexable tables and link counts', 'ux-studio' ), __( 'They are calculated copies and are built again.', 'ux-studio' ) );
		return $rows;
	}
}
