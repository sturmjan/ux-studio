<?php
/**
 * Migration from Rank Math (free and Pro) into the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Core\Migration\MigrationMap;
use UxStudio\Modules\Redirects\Module as RedirectsModule;
use UxStudio\Modules\Redirects\NotFoundLog;
use UxStudio\Seo\Clean;
use UxStudio\Seo\Compat\CompatPart;
use UxStudio\Seo\Compat\SchemaData;
use UxStudio\Seo\Compat\VariableConverter;

defined( 'ABSPATH' ) || exit;

/**
 * Storage: options rank-math-options-{titles,general,sitemap,instant-indexing}, rank_math_modules, post / term /
 * user meta `rank_math_*`, CPT rank_math_schema and rank_math_locations, tables rank_math_redirections and
 * rank_math_404_logs.
 */
final class RankMathSource extends AbstractSeoSource {

	private const LOCATION_META = '_uxstudio_seo_location';

	public function plugin_slugs(): array {
		return array( 'seo-by-rank-math', 'seo-by-rank-math-pro' );
	}

	protected function option_names(): array {
		return array( 'rank-math-options-titles', 'rank-math-options-general', 'rank-math-options-sitemap', 'rank_math_modules' );
	}

	protected function flavor(): string {
		return VariableConverter::RANK_MATH;
	}

	protected function prefix( string $type ): string {
		return 'rank_math_';
	}

	public function options(): array {
		return array_merge(
			parent::options(),
			array(
				array(
					'key'     => 'log404',
					'label'   => __( 'Log of missing pages (404)', 'ux-studio' ),
					'help'    => __( 'Optional history of addresses that were not found.', 'ux-studio' ),
					'default' => false,
				),
			)
		);
	}

	/* ── Settings ── */

	/** @return array<string, mixed> */
	private function rm( string $name ): array {
		return (array) ( $this->opt( $name ) ?? array() );
	}

	/** @return string[] Enabled modules of Rank Math. */
	private function modules(): array {
		return array_map( 'strval', (array) ( $this->opt( 'rank_math_modules' ) ?? array() ) );
	}

	private function has_module( string $module ): bool {
		return in_array( $module, $this->modules(), true );
	}

	private static function on( $value ): bool {
		return 'on' === $value || true === $value || 1 === $value || '1' === $value;
	}

	/**
	 * Robots of the list format ('noindex', 'nofollow' ...) plus the advanced limits.
	 *
	 * @param mixed $list     Directives.
	 * @param mixed $advanced max-snippet, max-video-preview, max-image-preview.
	 * @return array<string, mixed>
	 */
	private static function robots( $list, $advanced = array() ): array {
		$out  = array();
		$list = array_map( 'strval', (array) $list );
		if ( in_array( 'noindex', $list, true ) ) {
			$out['index'] = false;
		} elseif ( in_array( 'index', $list, true ) ) {
			$out['index'] = true;
		}
		if ( in_array( 'nofollow', $list, true ) ) {
			$out['follow'] = false;
		}
		foreach ( array( 'noarchive', 'noimageindex', 'nosnippet' ) as $flag ) {
			if ( in_array( $flag, $list, true ) ) {
				$out[ $flag ] = true;
			}
		}
		$advanced = (array) $advanced;
		foreach ( array( 'max-snippet' => 'max_snippet', 'max-video-preview' => 'max_video_preview' ) as $from => $to ) {
			if ( isset( $advanced[ $from ] ) && is_numeric( $advanced[ $from ] ) ) {
				$out[ $to ] = (int) $advanced[ $from ];
			}
		}
		if ( ! empty( $advanced['max-image-preview'] ) ) {
			$out['max_image_preview'] = (string) $advanced['max-image-preview'];
		}
		return $out;
	}

	/** Schema type of a default in the settings ('off' = none). */
	private static function schema_type( string $snippet, string $article ): string {
		if ( '' === $snippet ) {
			return '';
		}
		if ( 'off' === $snippet ) {
			return 'none';
		}
		return 'article' === $snippet && '' !== $article ? $article : ucfirst( $snippet );
	}

	/**
	 * One template entry out of prefixed option keys.
	 *
	 * @param array<string, mixed> $titles Options.
	 * @param string               $p      Prefix such as `pt_post_`.
	 * @return array<string, mixed>
	 */
	private function entry( array $titles, string $p ): array {
		$entry = array();
		if ( isset( $titles[ $p . 'title' ] ) && '' !== $titles[ $p . 'title' ] ) {
			$entry['title'] = $this->convert( (string) $titles[ $p . 'title' ] );
		}
		if ( isset( $titles[ $p . 'description' ] ) ) {
			$entry['description'] = $this->convert( (string) $titles[ $p . 'description' ] );
		}
		// Inheritance: the robots of the kind count only when it has its own switched on.
		if ( self::on( $titles[ $p . 'custom_robots' ] ?? '' ) ) {
			$entry['robots'] = self::robots( $titles[ $p . 'robots' ] ?? array(), $titles[ $p . 'advanced_robots' ] ?? array() );
		}
		foreach ( array( 'facebook_title' => 'og_title', 'facebook_description' => 'og_description' ) as $from => $to ) {
			if ( ! empty( $titles[ $p . $from ] ) ) {
				$entry[ $to ] = $this->convert( (string) $titles[ $p . $from ] );
			}
		}
		if ( ! empty( $titles[ $p . 'facebook_image_id' ] ) ) {
			$entry['og_image'] = (int) $titles[ $p . 'facebook_image_id' ];
		}
		return $entry;
	}

	protected function build_sections(): array {
		$titles  = $this->rm( 'rank-math-options-titles' );
		$general = $this->rm( 'rank-math-options-general' );
		$sitemap = $this->rm( 'rank-math-options-sitemap' );
		if ( ! $titles && ! $general ) {
			return array();
		}
		$toggle = static function ( array $from, string $key, array &$to, string $as ): void {
			if ( isset( $from[ $key ] ) ) {
				$to[ $as ] = self::on( $from[ $key ] );
			}
		};
		$text = static function ( array $from, string $key, array &$to, string $as ): void {
			if ( isset( $from[ $key ] ) && is_scalar( $from[ $key ] ) && '' !== (string) $from[ $key ] ) {
				$to[ $as ] = (string) $from[ $key ];
			}
		};

		// Titles and robots.
		$t = array();
		$text( $titles, 'title_separator', $t, 'separator' );
		$toggle( $titles, 'capitalize_titles', $t, 'capitalize' );
		if ( isset( $titles['robots_global'] ) ) {
			$t['robots_default'] = self::robots( $titles['robots_global'], $titles['advanced_robots_global'] ?? array() );
		}
		$toggle( $titles, 'noindex_empty_taxonomies', $t, 'noindex_empty_terms' );
		$toggle( $titles, 'noindex_search', $t, 'noindex_search' );
		$toggle( $titles, 'noindex_archive_subpages', $t, 'noindex_subpages' );
		$toggle( $titles, 'noindex_paginated_pages', $t, 'noindex_paged' );
		$toggle( $titles, 'noindex_password_protected', $t, 'noindex_protected' );

		foreach ( array_keys( $titles ) as $key ) {
			if ( preg_match( '/^pt_(.+)_archive_title$/', (string) $key, $m ) ) {
				$t['archive'][ $m[1] ] = $this->entry( $titles, 'pt_' . $m[1] . '_archive_' );
			} elseif ( preg_match( '/^(pt|tax)_(.+?)(?<!_archive)_title$/', (string) $key, $m ) ) {
				$p     = $m[1] . '_' . $m[2] . '_';
				$entry = $this->entry( $titles, $p );
				if ( 'pt' === $m[1] ) {
					$schema = self::schema_type( (string) ( $titles[ $p . 'default_rich_snippet' ] ?? '' ), (string) ( $titles[ $p . 'default_article_type' ] ?? '' ) );
					if ( '' !== $schema ) {
						$entry['schema'] = $schema;
					}
					if ( ! empty( $titles[ $p . 'primary_taxonomy' ] ) ) {
						$entry['primary_taxonomy'] = (string) $titles[ $p . 'primary_taxonomy' ];
					}
				}
				$t[ $m[1] ][ $m[2] ] = $entry;
			}
		}

		// The homepage template is that of the list of posts; a static page reads its own data, then that of pages.
		if ( 'page' === get_option( 'show_on_front' ) ) {
			$t['home'] = $t['pt']['page'] ?? array();
		} else {
			$home = array();
			foreach ( array( 'title' => 'homepage_title', 'description' => 'homepage_description', 'og_title' => 'homepage_facebook_title', 'og_description' => 'homepage_facebook_description' ) as $to => $from ) {
				if ( isset( $titles[ $from ] ) && ( '' !== $titles[ $from ] || 'description' === $to ) ) {
					$home[ $to ] = $this->convert( (string) $titles[ $from ] );
				}
			}
			if ( ! empty( $titles['homepage_facebook_image_id'] ) ) {
				$home['og_image'] = (int) $titles['homepage_facebook_image_id'];
			}
			if ( self::on( $titles['homepage_custom_robots'] ?? '' ) ) {
				$home['robots'] = self::robots( $titles['homepage_robots'] ?? array(), $titles['homepage_advanced_robots'] ?? array() );
			}
			$t['home'] = $home;
		}
		foreach ( array( 'search' => 'search_title', 'error404' => '404_title' ) as $kind => $key ) {
			if ( ! empty( $titles[ $key ] ) ) {
				$t[ $kind ]['title'] = $this->convert( (string) $titles[ $key ] );
			}
		}
		foreach ( array( 'author' => array( 'author_archive_', 'author_custom_robots', 'author_robots' ), 'date' => array( 'date_archive_', '', 'date_archive_robots' ) ) as $kind => $keys ) {
			$entry = $this->entry( $titles, $keys[0] );
			unset( $entry['robots'] );
			if ( isset( $titles[ $keys[2] ] ) && ( '' === $keys[1] || self::on( $titles[ $keys[1] ] ?? '' ) ) ) {
				$entry['robots'] = self::robots( $titles[ $keys[2] ] );
			}
			$t[ $kind ] = $entry;
		}

		// Social.
		$social = array();
		if ( ! empty( $titles['open_graph_image_id'] ) ) {
			$social['default_image_id'] = (int) $titles['open_graph_image_id'];
		}
		if ( in_array( $titles['twitter_card_type'] ?? '', array( 'summary', 'summary_large_image' ), true ) ) {
			$social['twitter_card'] = $titles['twitter_card_type'];
		}
		$text( $titles, 'twitter_author_names', $social, 'twitter_site' );
		$text( $titles, 'facebook_app_id', $social, 'facebook_app_id' );
		$text( $titles, 'social_url_facebook', $social, 'facebook_url' );

		// Verification.
		$verification = array();
		foreach ( array( 'google', 'bing', 'yandex', 'baidu', 'pinterest', 'norton' ) as $service ) {
			$text( $general, $service . '_verify', $verification, $service );
		}
		$text( $general, 'custom_webmaster_tags', $verification, 'custom' );

		// Organization or person.
		$entity = array();
		if ( isset( $titles['knowledgegraph_type'] ) ) {
			$entity['type'] = 'person' === $titles['knowledgegraph_type'] ? 'person' : 'organization';
		}
		$text( $titles, 'knowledgegraph_name', $entity, 'name' );
		$text( $titles, 'website_alternate_name', $entity, 'alternate_name' );
		$text( $titles, 'website_name', $entity, 'site_name' );
		$text( $titles, 'website_alternate_name', $entity, 'site_alternate_name' );
		if ( ! empty( $titles['knowledgegraph_logo_id'] ) ) {
			$entity['logo_id'] = (int) $titles['knowledgegraph_logo_id'];
		}
		$text( $titles, 'url', $entity, 'url' );
		$text( $titles, 'email', $entity, 'email' );
		$text( $titles, 'phone', $entity, 'phone' );
		if ( empty( $entity['phone'] ) && ! empty( $titles['phone_numbers'][0]['number'] ) ) {
			$entity['phone'] = (string) $titles['phone_numbers'][0]['number'];
		}
		foreach ( array( 'streetAddress' => 'street', 'addressLocality' => 'city', 'addressRegion' => 'region', 'postalCode' => 'zip', 'addressCountry' => 'country' ) as $from => $to ) {
			if ( ! empty( $titles['local_address'][ $from ] ) ) {
				$entity['address'][ $to ] = (string) $titles['local_address'][ $from ];
			}
		}
		$geo = array_map( 'trim', explode( ',', (string) ( $titles['geo'] ?? '' ) ) );
		if ( 2 === count( $geo ) && is_numeric( $geo[0] ) && is_numeric( $geo[1] ) ) {
			$entity['geo'] = array( 'lat' => $geo[0], 'lng' => $geo[1] );
		}
		$text( $titles, 'local_business_type', $entity, 'business_type' );
		$text( $titles, 'price_range', $entity, 'price_range' );
		$profiles = preg_split( '/\r\n|\r|\n/', (string) ( $titles['social_additional_profiles'] ?? '' ) ) ?: array();
		foreach ( $titles as $key => $value ) {
			if ( str_starts_with( (string) $key, 'social_url_' ) && 'social_url_facebook' !== $key ) {
				$profiles[] = (string) $value;
			}
		}
		$profiles = array_values( array_unique( array_filter( array_map( 'trim', $profiles ) ) ) );
		if ( $profiles ) {
			$entity['profiles'] = $profiles;
		}

		return array(
			'titles'       => $t,
			'social'       => $social,
			'verification' => $verification,
			'entity'       => $entity,
		) + $this->deferred_sections( $titles, $general, $sitemap );
	}

	/** Sections of parts that have their own settings (see docs/seo/migration.md for the names). */
	private function deferred_sections( array $titles, array $general, array $sitemap ): array {
		$pick = static function ( array $from, array $map ): array {
			$out = array();
			foreach ( $map as $key => $as ) {
				if ( isset( $from[ $key ] ) && '' !== $from[ $key ] && array() !== $from[ $key ] ) {
					$value      = $from[ $key ];
					$out[ $as ] = in_array( $value, array( 'on', 'off' ), true ) ? 'on' === $value : $value;
				}
			}
			return $out;
		};

		$breadcrumbs = $pick(
			$general,
			array(
				'breadcrumbs_separator'           => 'separator',
				'breadcrumbs_home'                => 'show_home',
				'breadcrumbs_home_label'          => 'home_label',
				'breadcrumbs_archive_format'      => 'prefix_archive',
				'breadcrumbs_search_format'       => 'prefix_search',
				'breadcrumbs_404_label'           => 'label_404',
				'breadcrumbs_ancestor_categories' => 'ancestors',
				'breadcrumbs_blog_page'           => 'blog_page',
			)
		);

		$map = $pick(
			$sitemap,
			array(
				'items_per_page'  => 'per_page',
				'include_images'  => 'images',
				'authors_sitemap' => 'authors',
				'exclude_posts'   => 'exclude_posts',
				'exclude_terms'   => 'exclude_terms',
			)
		);
		foreach ( $sitemap as $key => $value ) {
			if ( preg_match( '/^(pt|tax)_(.+)_sitemap$/', (string) $key, $m ) && ! self::on( $value ) ) {
				$map[ 'pt' === $m[1] ? 'excluded_types' : 'excluded_taxonomies' ][] = $m[2];
			}
		}

		$urls = $pick(
			$general,
			array(
				'strip_category_base'         => 'strip_category_base',
				'attachment_redirect_default' => 'attachment_url',
				'rss_before_content'          => 'rss_before',
				'rss_after_content'           => 'rss_after',
			)
		) + $pick(
			$titles,
			array(
				'disable_author_archives' => 'disable_author',
				'disable_date_archives'   => 'disable_date',
				'url_author_base'         => 'author_base',
			)
		);
		if ( self::on( $general['attachment_redirect_urls'] ?? '' ) ) {
			$urls['attachment_redirect'] = 'parent';
		}

		return array(
			'breadcrumbs' => $breadcrumbs,
			'sitemap'     => $map,
			'urls'        => $urls,
			'links'       => $pick(
				$general,
				array(
					'nofollow_external_links'   => 'nofollow_external',
					'nofollow_image_links'      => 'nofollow_images',
					'new_window_external_links' => 'new_tab_external',
					'nofollow_domains'          => 'only_domains',
					'nofollow_exclude_domains'  => 'exclude_domains',
				)
			),
			'images'      => array_map(
				fn ( $v ) => is_string( $v ) ? $this->convert( $v ) : $v,
				$pick( $general, array( 'add_img_alt' => 'alt', 'img_alt_format' => 'alt_format', 'add_img_title' => 'title', 'img_title_format' => 'title_format' ) )
			),
			'robots'      => $pick( $general, array( 'robots_txt_content' => 'content' ) ),
			'woo'         => $this->shop_bases_used() ? $pick( $general, $this->shop_base_map() ) : array(),
		);
	}

	/** Are addresses of the shop shortened, so that they have to stay short after the switch? */
	private function shop_bases_used(): bool {
		$general = $this->rm( 'rank-math-options-general' );
		// Without its WooCommerce module Rank Math does not touch the addresses.
		return $this->has_module( 'woocommerce' )
			&& (bool) array_filter( array_keys( $this->shop_base_map() ), static fn ( string $key ): bool => self::on( $general[ $key ] ?? '' ) );
	}

	/** @return array<string, string> Their setting => ours. */
	private function shop_base_map(): array {
		$map = array(
			'wc_remove_product_base'          => 'remove_product_base',
			'wc_remove_category_base'         => 'remove_category_base',
			'wc_remove_category_parent_slugs' => 'remove_parent_slugs',
		);
		if ( $this->category_in_product_address() ) {
			unset( $map['wc_remove_product_base'] );
		}
		return $map;
	}

	/** Rank Math keeps the category in such an address and drops only the base word, ours would drop both. */
	private function category_in_product_address(): bool {
		$saved = (array) get_option( 'woocommerce_permalinks', array() );
		return str_contains( (string) ( $saved['product_base'] ?? '' ), '%product_cat%' );
	}

	protected function indexnow_key(): string {
		if ( ! $this->has_module( 'instant-indexing' ) ) {
			return '';
		}
		$key = (string) ( $this->rm( 'rank-math-options-instant-indexing' )['indexnow_api_key'] ?? '' );
		return preg_match( '/^[A-Za-z0-9\-]{8,128}$/', $key ) ? $key : '';
	}

	protected function parts(): array {
		$general = $this->rm( 'rank-math-options-general' );
		$on      = static fn ( string ...$keys ): bool => (bool) array_filter( $keys, static fn ( string $k ): bool => self::on( $general[ $k ] ?? '' ) );
		return array(
			'meta'        => true,
			'social'      => true,
			'sitemap'     => $this->has_module( 'sitemap' ),
			'schema'      => $this->has_module( 'rich-snippet' ),
			// A theme that declares support shows them even with the setting off.
			'breadcrumbs' => $on( 'breadcrumbs' ) || CompatPart::theme_breadcrumbs( VariableConverter::RANK_MATH ),
			'urls'        => $on( 'strip_category_base', 'attachment_redirect_urls', 'wc_remove_product_base', 'wc_remove_category_base' ),
			'links'       => $on( 'nofollow_external_links', 'nofollow_image_links', 'new_window_external_links' ),
			'images'      => $this->has_module( 'image-seo' ) || $on( 'add_img_alt', 'add_img_title' ),
			'local'       => $this->has_module( 'local-seo' ),
			'woo'         => $this->has_module( 'woocommerce' ),
			'news'        => $this->has_module( 'news-sitemap' ),
			'video'       => $this->has_module( 'video-sitemap' ),
			'compat'      => true,
		);
	}

	/* ── Objects ── */

	protected function object_patch( string $type, int $id, array $meta ): array {
		$m     = static fn ( string $key ) => $meta[ 'rank_math_' . $key ] ?? '';
		$s     = static fn ( string $key ): string => is_scalar( $m( $key ) ) ? (string) $m( $key ) : '';
		$patch = array(
			'title'       => $this->convert( $s( 'title' ) ),
			'description' => $this->convert( $s( 'description' ) ),
			'canonical'   => $s( 'canonical_url' ),
			'breadcrumb'  => $s( 'breadcrumb_title' ),
			'keywords'    => $s( 'focus_keyword' ),
			'score'       => (int) $s( 'seo_score' ),
		);
		$robots = self::robots( $m( 'robots' ), $m( 'advanced_robots' ) );
		if ( $robots ) {
			$patch['robots'] = $robots;
		}
		if ( 'on' === $m( 'pillar_content' ) ) {
			$patch['pillar'] = true;
		}
		if ( self::on( $m( 'lock_modified_date' ) ) ) {
			$patch['lock_modified'] = true;
		}

		$og = array(
			'title'       => $this->convert( $s( 'facebook_title' ) ),
			'description' => $this->convert( $s( 'facebook_description' ) ),
		) + $this->image_pair( (int) $s( 'facebook_image_id' ), $s( 'facebook_image' ) );
		$patch['og'] = array_filter( $og );

		// "Use the Facebook data for X" is on unless it was switched off.
		if ( 'off' === $m( 'twitter_use_facebook' ) ) {
			$patch['x'] = array_filter(
				array(
					'title'       => $this->convert( $s( 'twitter_title' ) ),
					'description' => $this->convert( $s( 'twitter_description' ) ),
				) + $this->image_pair( (int) $s( 'twitter_image_id' ), $s( 'twitter_image' ) )
			) + array( 'use_og' => false );
		}
		$card = $s( 'twitter_card_type' );
		if ( in_array( $card, array( 'summary', 'summary_large_image' ), true ) ) {
			$patch['x']['card'] = $card;
		}

		foreach ( $meta as $key => $value ) {
			if ( str_starts_with( (string) $key, 'rank_math_primary_' ) && is_numeric( $value ) ) {
				$patch['primary'][ substr( (string) $key, 18 ) ] = (int) $value;
			}
		}
		$schema = $this->schemas( $meta );
		if ( $schema ) {
			$patch['schema'] = $schema;
		}
		if ( '' !== $s( 'news_sitemap_robots' ) ) {
			$patch['news'] = array( 'robots' => $s( 'news_sitemap_robots' ) );
		}
		return $patch;
	}

	/**
	 * Rows `rank_math_schema_<Type>`: the data plus a `metadata` block describing it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function schemas( array $meta ): array {
		$out = array();
		foreach ( $meta as $key => $value ) {
			if ( ! str_starts_with( (string) $key, 'rank_math_schema_' ) || ! is_array( $value ) ) {
				continue;
			}
			$info = (array) ( $value['metadata'] ?? array() );
			unset( $value['metadata'] );
			$type  = $value['@type'] ?? substr( (string) $key, 17 );
			$out[] = array(
				'id'      => (string) ( $info['shortcode'] ?? strtolower( (string) $key ) ),
				'type'    => is_array( $type ) ? (string) reset( $type ) : (string) $type,
				'data'    => SchemaData::fields( (string) preg_replace( '/[^A-Za-z0-9]/', '', is_array( $type ) ? (string) reset( $type ) : (string) $type ), $this->convert_deep( $value ) ),
				'primary' => ! empty( $info['isPrimary'] ),
				'source'  => 'template' === ( $info['type'] ?? '' ) ? 'template' : 'custom',
			);
		}
		return $out;
	}

	private function convert_deep( array $data ): array {
		foreach ( $data as $key => $value ) {
			$data[ $key ] = is_array( $value ) ? $this->convert_deep( $value ) : ( is_string( $value ) ? $this->convert( $value ) : $value );
		}
		return $data;
	}

	/* ── Redirects ── */

	protected function count_redirects(): int {
		return $this->count_rows( 'rank_math_redirections' );
	}

	protected function read_redirects( int $after, int $limit ): array {
		if ( 0 === $this->count_redirects() ) {
			return array();
		}
		$rows   = $this->read_rows( 'rank_math_redirections', 'id', $after, $limit );
		$groups = $this->redirect_groups( array_column( $rows, 'cursor' ) );
		$out    = array();
		foreach ( $rows as $item ) {
			$row     = $item['row'];
			$out[]   = array(
				'cursor' => $item['cursor'],
				'key'    => $item['key'],
				'label'  => (string) ( $row['url_to'] ?? '' ),
				'rows'   => self::redirect_rows( $row, $groups[ $item['cursor'] ] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * One row of Rank Math (several sources) as rows of our importer.
	 *
	 * @param array<string, mixed> $row   Table row.
	 * @param string               $group Category (Pro).
	 * @return array<int, array<string, mixed>>
	 */
	public static function redirect_rows( array $row, string $group = '' ): array {
		if ( 'trashed' === ( $row['status'] ?? '' ) ) {
			return array();
		}
		$sources = self::decode( (string) ( $row['sources'] ?? '' ) );
		$code    = (int) ( $row['header_code'] ?? 301 );
		$target  = trim( (string) ( $row['url_to'] ?? '' ) );
		if ( '' !== $target && ! preg_match( '#^(https?://|//|/)#i', $target ) ) {
			$target = '/' . $target;
		}
		$out = array();
		foreach ( is_array( $sources ) ? $sources : array() as $source ) {
			$pattern = (string) ( $source['pattern'] ?? '' );
			if ( '' === $pattern ) {
				continue;
			}
			$match = array( 'start' => 'starts', 'end' => 'ends' )[ $source['comparison'] ?? '' ] ?? (string) ( $source['comparison'] ?? 'exact' );
			if ( 'regex' === $match ) {
				$pattern = self::anchor_regex( $pattern );
			} elseif ( ( 'exact' === $match || 'starts' === $match ) && ! preg_match( '#^(https?://|/)#i', $pattern ) ) {
				$pattern = '/' . $pattern;
			}
			$out[] = array(
				'sources'        => array( $pattern ),
				'match'          => $match,
				'case_sensitive' => 'case' !== ( $source['ignore'] ?? '' ),
				'target'         => in_array( $code, array( 410, 451 ), true ) ? '' : $target,
				'code'           => $code,
				'enabled'        => 'active' === ( $row['status'] ?? 'active' ),
				'hits'           => (int) ( $row['hits'] ?? 0 ),
				'group'          => $group,
				'updated'        => (string) ( $row['updated'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * @param int[] $ids Redirect ids.
	 * @return array<int, string> Id => first category name (Rank Math Pro).
	 */
	private function redirect_groups( array $ids ): array {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids || empty( $wpdb->term_relationships ) ) {
			return array();
		}
		$list = implode( ',', $ids );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		$rows = (array) $wpdb->get_results( "SELECT r.object_id, t.name FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy = 'rank_math_redirection_category' AND r.object_id IN ({$list})", ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['object_id'] ] ??= (string) $row['name'];
		}
		return $out;
	}

	/* ── Schema templates, locations, 404 log ── */

	protected function extra_streams( array $options ): array {
		$streams = array(
			'schema_templates' => __( 'Structured data templates', 'ux-studio' ),
			'locations'        => __( 'Locations', 'ux-studio' ),
		);
		if ( ! empty( $options['log404'] ) && class_exists( NotFoundLog::class ) ) {
			$streams['log404'] = __( 'Missing pages (404 log)', 'ux-studio' );
		}
		return $streams;
	}

	private const POST_STREAMS = array(
		'schema_templates' => 'rank_math_schema',
		'locations'        => 'rank_math_locations',
	);

	protected function count_stream( string $stream, array $options ): int {
		global $wpdb;
		if ( isset( self::POST_STREAMS[ $stream ] ) ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash'", self::POST_STREAMS[ $stream ] ) );
		}
		if ( 'log404' === $stream ) {
			return $this->count_rows( 'rank_math_404_logs' );
		}
		return parent::count_stream( $stream, $options );
	}

	protected function read_stream( string $stream, int $after, int $limit, array $options ): array {
		global $wpdb;
		if ( isset( self::POST_STREAMS[ $stream ] ) ) {
			$ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'trash' AND ID > %d ORDER BY ID LIMIT %d", self::POST_STREAMS[ $stream ], $after, $limit ) );
			return array_map(
				static fn ( $id ): array => array( 'cursor' => (int) $id, 'key' => (string) (int) $id, 'id' => (int) $id ),
				$ids
			);
		}
		if ( 'log404' === $stream ) {
			return $this->count_rows( 'rank_math_404_logs' ) ? $this->read_rows( 'rank_math_404_logs', 'id', $after, $limit ) : array();
		}
		return parent::read_stream( $stream, $after, $limit, $options );
	}

	/** @return array<string, mixed>|null Data of a schema template or location. */
	private function post_data( int $id ): ?array {
		$meta = array();
		foreach ( (array) get_post_meta( $id ) as $key => $values ) {
			if ( str_starts_with( (string) $key, 'rank_math_schema_' ) ) {
				$meta[ $key ] = self::decode( (string) ( is_array( $values ) ? reset( $values ) : $values ) );
				if ( is_string( $meta[ $key ] ) ) {
					unset( $meta[ $key ] );
				}
			}
		}
		if ( ! $meta ) {
			return null;
		}
		return array(
			'title'   => (string) get_the_title( $id ),
			'schemas' => $this->schemas( $meta ),
		);
	}

	private static function log_url( array $row ): string {
		$uri = '/' . ltrim( (string) ( $row['uri'] ?? '' ), '/' );
		return mb_substr( $uri, 0, 2000 );
	}

	protected function inspect_item( string $stream, array $item ): array {
		global $wpdb;
		switch ( $stream ) {
			case 'schema_templates':
				$ids = array_column( (array) get_option( 'uxstudio_seo_schema_templates', array() ), 'id' );
				if ( in_array( 'rank-math-' . $item['id'], $ids, true ) || ! $this->post_data( $item['id'] ) ) {
					return array( 'status' => 'same' );
				}
				return array( 'status' => 'create', 'maps' => array() );
			case 'locations':
				if ( get_post_meta( $item['id'], self::LOCATION_META, true ) || ! $this->post_data( $item['id'] ) ) {
					return array( 'status' => 'same' );
				}
				return array( 'status' => 'create', 'maps' => array( array( 'postmeta', $item['id'] . '|' . self::LOCATION_META ) ) );
			case 'log404':
				$this->prepare_data();
				$table = NotFoundLog::table();
				$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE url_hash = %s", sha1( self::log_url( $item['row'] ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table.
				return $found ? array( 'status' => 'same' ) : array( 'status' => 'create', 'maps' => array() );
		}
		return parent::inspect_item( $stream, $item );
	}

	protected function write_item( string $stream, array $item ): void {
		global $wpdb;
		switch ( $stream ) {
			case 'schema_templates':
				$all  = array_values( (array) get_option( 'uxstudio_seo_schema_templates', array() ) );
				$data = (array) $this->post_data( $item['id'] );
				foreach ( $data['schemas'] as $n => $schema ) {
					// Switched off and without conditions: those of Rank Math are not translated, the user chooses.
					$all[] = array(
						'id'      => 'rank-math-' . $item['id'] . ( $n > 0 ? '-' . $n : '' ),
						'name'    => mb_substr( sanitize_text_field( $data['title'] ), 0, 100 ),
						'type'    => $schema['type'],
						'data'    => Clean::deep( $schema['data'] ),
						'enabled' => false,
						'include' => array(),
						'exclude' => array(),
					);
				}
				update_option( 'uxstudio_seo_schema_templates', $all, false );
				return;
			case 'locations':
				add_metadata( 'post', $item['id'], self::LOCATION_META, wp_slash( $this->post_data( $item['id'] ) ), true );
				return;
			case 'log404':
				$row  = $item['row'];
				$url  = self::log_url( $row );
				$seen = (string) ( $row['accessed'] ?? '' );
				if ( '' === $seen || str_starts_with( $seen, '0000' ) ) {
					$seen = current_time( 'mysql' );
				}
				$ok = $wpdb->insert(
					NotFoundLog::table(),
					array(
						'url_hash'   => sha1( $url ),
						'url'        => $url,
						'hits'       => max( 1, (int) ( $row['times_accessed'] ?? 1 ) ),
						'first_seen' => $seen,
						'last_seen'  => $seen,
						'referrer'   => mb_substr( (string) ( $row['referer'] ?? '' ), 0, 500 ),
						'user_agent' => mb_substr( (string) ( $row['user_agent'] ?? '' ), 0, 255 ),
					)
				);
				if ( false === $ok ) {
					throw new \RuntimeException( __( 'The log entry could not be saved.', 'ux-studio' ) );
				}
				MigrationMap::put( $this->slug, 'log404:' . $item['key'], 'tablerow', 'uxstudio_redirects_404|' . (int) $wpdb->insert_id, $this->current_run() );
				return;
		}
		parent::write_item( $stream, $item );
	}

	/* ── Readiness ── */

	protected function plugin_findings(): array {
		$rows    = array();
		$general = $this->rm( 'rank-math-options-general' );
		$dropped = array_values(
			array_filter(
				array( 'breadcrumbs_prefix', 'breadcrumbs_home_link' ),
				static fn ( string $key ): bool => ! empty( $general[ $key ] ) && 'off' !== $general[ $key ]
			)
		);
		// The shortcode is replaced, a list Rank Math appends to a chosen page is not. Featured images are always listed.
		$sitemap = $this->rm( 'rank-math-options-sitemap' );
		if ( self::on( $sitemap['html_sitemap'] ?? '' ) && ( 'page' === ( $sitemap['html_sitemap_display'] ?? '' ) || ! $this->has_module( 'sitemap' ) ) ) {
			$dropped[] = 'html_sitemap';
		}
		if ( $this->has_module( 'woocommerce' ) && self::on( $general['wc_remove_product_base'] ?? '' ) && $this->category_in_product_address() ) {
			$rows[] = self::finding( 'product-base', 'cannot', __( 'Product addresses with the category in them', 'ux-studio' ), __( 'Rank Math leaves out only the base word of these addresses, UX1 Studio cannot do that. Product addresses change after the switch, add redirects for them.', 'ux-studio' ) );
		}
		if ( $dropped ) {
			$rows[] = self::finding( 'unmapped', 'cannot', __( 'Settings without a counterpart', 'ux-studio' ), '', count( $dropped ), $dropped );
		}
		if ( $this->count_rows( 'rank_math_analytics_gsc' ) > 0 ) {
			$rows[] = self::finding( 'analytics', 'cannot', __( 'Search Console and Analytics history', 'ux-studio' ), __( 'It stays in the database of Rank Math.', 'ux-studio' ), $this->count_rows( 'rank_math_analytics_gsc' ) );
		}
		if ( $this->has_module( 'content-ai' ) ) {
			$rows[] = self::finding( 'content-ai', 'cannot', __( 'Content AI', 'ux-studio' ), __( 'A cloud service of Rank Math.', 'ux-studio' ) );
		}
		if ( $this->has_module( 'role-manager' ) ) {
			$rows[] = self::finding( 'roles', 'cannot', __( 'Permissions of roles for SEO features', 'ux-studio' ) );
		}
		if ( $this->has_module( 'link-counter' ) ) {
			$rows[] = self::finding( 'links', 'differs', __( 'Link counts', 'ux-studio' ), __( 'They are calculated again.', 'ux-studio' ) );
		}
		if ( $this->has_module( 'redirections' ) && $this->count_redirects() > 0 ) {
			$rows[] = self::finding( 'redirect-schedule', 'differs', __( 'Planned activation of redirects (Pro)', 'ux-studio' ), __( 'The planned dates are not moved, the current state of each redirect is.', 'ux-studio' ) );
		}
		if ( $this->count_stream( 'schema_templates', array() ) > 0 ) {
			$rows[] = self::finding( 'schema-templates', 'differs', __( 'Structured data templates', 'ux-studio' ), __( 'They arrive switched off and without display conditions, set the conditions and switch them on.', 'ux-studio' ), $this->count_stream( 'schema_templates', array() ) );
		}
		return $rows;
	}
}
