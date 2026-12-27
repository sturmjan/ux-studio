<?php
/**
 * Migration from Slim SEO into the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Modules\Redirects\Url;
use UxStudio\Seo\Compat\Foreign\SlimSeo;

defined( 'ABSPATH' ) || exit;

/**
 * Storage: option slim_seo (one array per content type, taxonomy, `<type>_archive`, `home`, `author`), one array
 * `slim_seo` per post and term, primary terms in `_slim_seo_primary_term_<taxonomy>`, redirects in the option
 * ss_redirects and former addresses of pages in `_ss_old_permalink`. Users carry no data. An empty title means the
 * one of WordPress, which is also what UX1 Studio prints by default.
 */
final class SlimSeoSource extends AbstractSeoSource {

	private const OPTION    = 'slim_seo';
	private const REDIRECTS = 'ss_redirects';
	private const META      = 'slim_seo';
	private const PRIMARY   = '_slim_seo_primary_term_';
	private const OLD_LINK  = '_ss_old_permalink';

	/** Features the plugin has; all but the category base are on until somebody saves the list. */
	private const FEATURES = array( 'meta_title', 'meta_description', 'meta_robots', 'open_graph', 'twitter_cards', 'canonical_url', 'rel_links', 'sitemaps', 'images_alt', 'breadcrumbs', 'feed', 'schema', 'redirection', 'no_category_base' );

	/** @var array<string, true> Image settings we cannot turn into a file. */
	private array $lost_images = array();

	public function plugin_slugs(): array {
		return array( 'slim-seo', 'slim-seo-pro' );
	}

	protected function option_names(): array {
		return array( self::OPTION, self::REDIRECTS );
	}

	protected function flavor(): string {
		return SlimSeo::id();
	}

	protected function prefix( string $type ): string {
		return self::META;
	}

	/* ── Reading the settings ── */

	/** @return array<string, mixed> */
	private function stored(): array {
		$value = $this->opt( self::OPTION );
		return is_array( $value ) ? $value : array();
	}

	/** Has the site ever used the plugin? */
	private function used(): bool {
		if ( $this->stored() || is_array( $this->opt( self::REDIRECTS ) ) ) {
			return true;
		}
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( str_starts_with( (string) $file, 'slim-seo/' ) ) {
				return true;
			}
		}
		return false;
	}

	private function feature( string $name ): bool {
		$list = $this->stored()['features'] ?? array();
		if ( ! is_array( $list ) || ! $list ) {
			$list = array_diff( self::FEATURES, array( 'no_category_base' ) );
		}
		return in_array( $name, $list, true );
	}

	/** @return array<string, mixed> Settings of one kind of page. */
	private function group( string $name ): array {
		$value = $this->stored()[ $name ] ?? array();
		return is_array( $value ) ? $value : array();
	}

	private function str( string $key ): string {
		$value = $this->stored()[ $key ] ?? '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/** Settings of the redirection tab: -1 is "switched off", a missing one is the default. */
	private function setting( string $key, $default = 0 ) {
		$value = $this->stored()[ $key ] ?? $default;
		return -1 === $value || '-1' === $value ? 0 : $value;
	}

	private function auto_redirection(): bool {
		return $this->feature( 'redirection' ) && ! empty( $this->setting( 'auto_redirection', 1 ) );
	}

	/** @return array<string, true> Public content types or taxonomies plus those the settings name. */
	private function known( string $function, array $skip ): array {
		$names = function_exists( $function ) ? (array) $function( array( 'public' => true ) ) : array();
		return array_fill_keys( array_diff( array_map( 'strval', $names ), $skip ), true );
	}

	/** Address or id of an image setting, which may also be one of the variables. */
	private function image_url( $value, int $post_id = 0 ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( false === strpos( $value, '{{' ) ) {
			return $value;
		}
		if ( preg_match( '/^\{\{\s*site\.(facebook|twitter)_image\s*\}\}$/', $value, $m ) ) {
			return $this->str( 'default_' . $m[1] . '_image' );
		}
		// The featured image is used anyway.
		if ( preg_match( '/^\{\{\s*post\.thumbnail\s*\}\}$/', $value ) ) {
			return '';
		}
		if ( $post_id && preg_match( '/^\{\{\s*post\.custom_field\.([A-Za-z0-9_\-]+)\s*\}\}$/', $value, $m ) ) {
			$field = get_post_meta( $post_id, $m[1], true );
			if ( is_numeric( $field ) ) {
				return function_exists( 'wp_get_attachment_url' ) ? (string) wp_get_attachment_url( (int) $field ) : '';
			}
			return is_string( $field ) ? $field : '';
		}
		$this->lost_images[ $value ] = true;
		return '';
	}

	/** Attachment id of an image setting, 0 when it is not a file of this site. */
	private function library_id( $value ): int {
		$url = $this->image_url( $value );
		if ( '' === $url ) {
			return 0;
		}
		$id = $this->attachment_of( $url );
		if ( ! $id ) {
			$this->lost_images[ $url ] = true;
		}
		return $id;
	}

	/* ── Settings ── */

	/**
	 * One template entry. The default of the plugin for the description is in $fallback.
	 *
	 * @param array<string, mixed> $group Saved settings.
	 */
	private function entry( array $group, string $fallback, bool $noindex ): array {
		$entry = array();
		if ( $this->feature( 'meta_title' ) && ! empty( $group['title'] ) ) {
			$entry['title'] = $this->convert( (string) $group['title'] );
		}
		if ( $this->feature( 'meta_description' ) ) {
			$entry['description'] = isset( $group['description'] ) ? $this->convert( (string) $group['description'] ) : $fallback;
		} else {
			$entry['description'] = '';
		}
		if ( $noindex && $this->feature( 'meta_robots' ) ) {
			$entry['robots'] = array( 'index' => false );
		}
		if ( $this->feature( 'open_graph' ) && ! empty( $group['facebook_image'] ) ) {
			$image = $this->library_id( $group['facebook_image'] );
			if ( $image ) {
				$entry['og_image'] = $image;
			}
		}
		return $entry;
	}

	/** The page that stands for the archive of a content type, its own data wins there. */
	private function archive_page( string $type ): array {
		$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( $type ) : null;
		if ( ! $object || ! is_string( $object->has_archive ?? null ) || ! function_exists( 'get_page_by_path' ) ) {
			return array();
		}
		$page = get_page_by_path( $object->has_archive );
		$data = $page ? get_post_meta( (int) $page->ID, self::META, true ) : array();
		return is_array( $data ) ? $data : array();
	}

	private function titles(): array {
		$robots = $this->feature( 'meta_robots' );
		$static = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) > 0;
		$t      = array(
			// The plugin does not hide password protected content.
			'noindex_protected'   => false,
			'noindex_empty_terms' => $robots,
		);

		// A static front page is a page like any other, only the title template of pages does not apply to it.
		if ( $static ) {
			$page      = $this->group( 'page' );
			$t['home'] = $this->entry( array_diff_key( $page, array( 'title' => 1 ) ), '%excerpt%', ! empty( $page['noindex'] ) );
		} else {
			$t['home'] = $this->entry( $this->group( 'home' ), '%sitedesc%', false );
		}

		foreach ( array_keys( $this->known( 'get_post_types', array( 'attachment' ) ) ) as $type ) {
			$group = $this->group( (string) $type );
			$entry = $this->entry( $group, '%excerpt%', ! empty( $group['noindex'] ) );
			if ( $entry ) {
				$t['pt'][ $type ] = $entry;
			}
			$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( (string) $type ) : null;
			if ( empty( $object->has_archive ) ) {
				continue;
			}
			$archive = array_merge( $this->group( $type . '_archive' ), array_filter( $this->archive_page( (string) $type ) ) );
			$entry   = $this->entry( $archive, '', ! empty( $group['noindex'] ) || ! empty( $archive['noindex'] ) );
			if ( $entry ) {
				$t['archive'][ $type ] = $entry;
			}
		}

		foreach ( array_keys( $this->known( 'get_taxonomies', array( 'post_format' ) ) ) as $taxonomy ) {
			$group = $this->group( (string) $taxonomy );
			$entry = $this->entry( $group, '%term_description%', ! empty( $group['noindex'] ) );
			if ( $entry ) {
				$t['tax'][ $taxonomy ] = $entry;
			}
		}

		$author      = $this->group( 'author' );
		$t['author'] = $this->entry( $author, '%user_description%', ! empty( $author['noindex'] ) );
		return $t;
	}

	private function urls(): array {
		$urls = array();
		if ( $this->feature( 'no_category_base' ) ) {
			$urls['strip_category_base'] = true;
		}
		if ( $this->feature( 'feed' ) ) {
			$urls['rss_after'] = '<p><a href="%url%">' . esc_html( $this->feed_source() ) . '</a></p>';
		}
		if ( $this->auto_redirection() ) {
			$urls['attachment_redirect'] = 'parent';
			if ( function_exists( 'get_users' ) && 1 === count( (array) get_users( array( 'number' => 2, 'fields' => 'ID' ) ) ) ) {
				$urls['disable_author'] = true;
			}
		}
		return $urls;
	}

	private function feed_source(): string {
		return function_exists( '__' ) ? __( 'Source', 'slim-seo' ) : 'Source'; // phpcs:ignore WordPress.WP.I18n -- the link text of the old plugin.
	}

	private function custom_robots(): array {
		$content = (string) ( $this->stored()['robots_txt_content'] ?? '' );
		if ( empty( $this->stored()['robots_txt_editable'] ) || '' === trim( $content ) ) {
			return array();
		}
		return array(
			// The sitemap has another name here.
			'content'      => str_replace( (string) home_url( '/sitemap.xml' ), (string) home_url( '/sitemap_index.xml' ), $content ),
			'sitemap_line' => false,
		);
	}

	protected function build_sections(): array {
		if ( ! $this->used() ) {
			return array();
		}

		$social = array( 'slack_labels' => false );
		$image  = $this->str( 'default_facebook_image' );
		$image  = '' !== $image ? $image : $this->str( 'default_twitter_image' );
		if ( '' !== $image && $this->library_id( $image ) ) {
			$social['default_image_id'] = $this->library_id( $image );
		}
		foreach ( array( 'twitter_site', 'facebook_app_id' ) as $key ) {
			if ( '' !== $this->str( $key ) ) {
				$social[ $key ] = $this->str( $key );
			}
		}

		$entity = array( 'type' => 'organization' );
		// The logo of the theme is the only one the plugin prints.
		if ( function_exists( 'current_theme_supports' ) && current_theme_supports( 'custom-logo' ) && (int) get_theme_mod( 'custom_logo' ) > 0 ) {
			$entity['logo_id'] = (int) get_theme_mod( 'custom_logo' );
		}

		$sections = array(
			'titles'      => $this->titles(),
			'social'      => $social,
			'entity'      => $entity,
			'urls'        => $this->urls(),
			'robots'      => $this->custom_robots(),
			// Only an extension of the plugin adds authors to its sitemap.
			'sitemap'     => $this->feature( 'sitemaps' ) ? array( 'authors' => false ) : array(),
			'breadcrumbs' => $this->feature( 'breadcrumbs' ) ? array(
				'separator'      => "\u{00BB}",
				'prefix_archive' => '%s',
			) : array(),
			'images'      => $this->feature( 'images_alt' ) ? array(
				'alt'        => true,
				'alt_format' => '%image_title%',
				'keep_empty' => false,
				'avatars'    => true,
			) : array( 'alt' => false ),
		);
		return $sections;
	}

	protected function indexnow_key(): string {
		return '';
	}

	protected function parts(): array {
		return array(
			'meta'        => $this->feature( 'meta_title' ) || $this->feature( 'meta_description' ) || $this->feature( 'meta_robots' ) || $this->feature( 'canonical_url' ),
			'social'      => $this->feature( 'open_graph' ) || $this->feature( 'twitter_cards' ),
			'sitemap'     => $this->feature( 'sitemaps' ),
			'schema'      => $this->feature( 'schema' ),
			'breadcrumbs' => $this->feature( 'breadcrumbs' ),
			'urls'        => (bool) $this->urls(),
			'images'      => $this->feature( 'images_alt' ),
			'compat'      => true,
		);
	}

	/* ── Objects ── */

	protected function object_patch( string $type, int $id, array $meta ): array {
		if ( 'user' === $type ) {
			return array();
		}
		$data = $meta[ self::META ] ?? array();
		$data = is_array( $data ) ? $data : array();
		$get  = static fn ( string $key ): string => isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? trim( (string) $data[ $key ] ) : '';

		$patch = array();
		foreach ( array( 'title' => 'meta_title', 'description' => 'meta_description' ) as $field => $feature ) {
			if ( $this->feature( $feature ) && '' !== $get( $field ) ) {
				$patch[ $field ] = $this->convert( $get( $field ) );
			}
		}
		$canonical = $get( 'canonical' );
		if ( $this->feature( 'canonical_url' ) && '' !== $canonical && false === strpos( $canonical, '{{' ) ) {
			$patch['canonical'] = $canonical;
		}
		if ( $this->feature( 'meta_robots' ) && ! empty( $data['noindex'] ) ) {
			$patch['robots'] = array( 'index' => false );
		}

		$post_id  = 'post' === $type ? $id : 0;
		$facebook = $this->feature( 'open_graph' ) ? $this->image_url( $get( 'facebook_image' ), $post_id ) : '';
		if ( '' !== $facebook ) {
			$patch['og'] = $this->image_pair( $this->attachment_of( $facebook ), $facebook );
		}
		$twitter = $this->feature( 'twitter_cards' ) ? $this->image_url( $get( 'twitter_image' ), $post_id ) : '';
		if ( '' !== $twitter && $twitter !== $facebook ) {
			$patch['x'] = $this->image_pair( $this->attachment_of( $twitter ), $twitter ) + array( 'use_og' => false );
		}

		if ( 'post' === $type ) {
			foreach ( $meta as $key => $value ) {
				if ( str_starts_with( (string) $key, self::PRIMARY ) && is_numeric( $value ) && (int) $value > 0 ) {
					$patch['primary'][ substr( (string) $key, strlen( self::PRIMARY ) ) ] = (int) $value;
				}
			}
		}
		return $patch;
	}

	/* ── Posts have two key prefixes ── */

	/** @return array{0:string,1:string[]} WHERE condition of the meta keys and its arguments. */
	private function post_where(): array {
		global $wpdb;
		return array( '(meta_key IN (%s) OR meta_key LIKE %s)', array( self::META, $wpdb->esc_like( self::PRIMARY ) . '%' ) );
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
		if ( 'users' === $stream ) {
			return 0;
		}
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
		if ( 'users' === $stream ) {
			return array();
		}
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
			if ( self::META === (string) $key || str_starts_with( (string) $key, self::PRIMARY ) ) {
				$value       = is_array( $values ) ? reset( $values ) : $values;
				$out[ $key ] = self::decode( (string) $value );
			}
		}
		return $out;
	}

	/* ── Redirects ── */

	/** @return array<int, array{key:string,rule:array<string, mixed>}> Rules of the option. */
	private function rules(): array {
		$out = array();
		foreach ( (array) $this->opt( self::REDIRECTS ) as $id => $rule ) {
			if ( is_array( $rule ) && is_string( $rule['from'] ?? null ) && '' !== $rule['from'] ) {
				$out[] = array( 'key' => 'r' . $id, 'rule' => $rule );
			}
		}
		return $out;
	}

	/** A path as stored by the plugin (no slash at the start) or a full address. */
	private static function rooted( string $path ): string {
		return preg_match( '#^(https?://|//|/)#i', $path ) ? $path : '/' . $path;
	}

	/** @return array<string, mixed> */
	private function rule_row( array $rule ): array {
		$from   = (string) $rule['from'];
		$match  = array(
			'contain'    => 'contains',
			'start-with' => 'starts',
			'end-with'   => 'ends',
			'regex'      => 'regex',
		)[ (string) ( $rule['condition'] ?? '' ) ] ?? 'exact';
		$code   = (int) ( $rule['type'] ?? 301 );
		$target = (string) ( $rule['to'] ?? '' );
		if ( 'regex' === $match ) {
			$from = self::anchor_regex( $from );
		} elseif ( 'exact' === $match || 'starts' === $match ) {
			$from = self::rooted( $from );
		}
		return array(
			'sources'        => array( $from ),
			'match'          => $match,
			'target'         => 410 === $code || '' === $target ? '' : self::rooted( $target ),
			'code'           => $code,
			'enabled'        => ! empty( $rule['enable'] ) && $this->feature( 'redirection' ),
			'case_sensitive' => ! empty( $this->setting( 'case_sensitive' ) ),
		);
	}

	private function count_old_links(): int {
		global $wpdb;
		if ( ! $this->auto_redirection() ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", self::OLD_LINK ) );
	}

	protected function count_redirects(): int {
		return count( $this->rules() ) + $this->count_old_links();
	}

	protected function read_redirects( int $after, int $limit ): array {
		global $wpdb;
		$rules = $this->rules();
		$count = count( $rules );
		$out   = array();
		for ( $i = $after; $i < $count && count( $out ) < $limit; $i++ ) {
			$out[] = array(
				'cursor' => $i + 1,
				'key'    => $rules[ $i ]['key'],
				'label'  => (string) $rules[ $i ]['rule']['from'],
				'rows'   => array( $this->rule_row( $rules[ $i ]['rule'] ) ),
			);
		}
		if ( count( $out ) >= $limit || ! $this->auto_redirection() ) {
			return $out;
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' AND meta_id > %d ORDER BY meta_id LIMIT %d", self::OLD_LINK, max( 0, $after - $count ), $limit - count( $out ) ), ARRAY_A );
		foreach ( $rows as $row ) {
			$old = trim( (string) $row['meta_value'] );
			$old = preg_match( '#^https?://#i', $old ) ? Url::strip_home_path( (string) parse_url( $old, PHP_URL_PATH ) ) : self::rooted( $old );
			$to  = (string) get_permalink( (int) $row['post_id'] );
			// The plugin redirects only when nothing else answers at the former address.
			$taken = function_exists( 'url_to_postid' ) && url_to_postid( (string) home_url( $old ) ) > 0;
			$same  = untrailingslashit( Url::strip_home_path( (string) parse_url( $to, PHP_URL_PATH ) ) ) === untrailingslashit( $old );
			$out[] = array(
				'cursor' => $count + (int) $row['meta_id'],
				'key'    => 'o' . (int) $row['meta_id'],
				'label'  => $old,
				'rows'   => '' === $to || '/' === $old || $taken || $same ? array() : array(
					array(
						'sources' => array( $old ),
						'match'   => 'exact',
						'target'  => $to,
						'code'    => 301,
						'enabled' => true,
					),
				),
			);
		}
		return $out;
	}

	/* ── Readiness ── */

	protected function plugin_findings(): array {
		global $wpdb;
		if ( ! $this->used() ) {
			return array();
		}
		$rows = array(
			self::finding( 'slim-generated', 'differs', __( 'Generated descriptions and page numbers', 'ux-studio' ), __( 'Descriptions taken from the text can be cut a little differently and page numbers read "Page 2 of 5" instead of "Page 2".', 'ux-studio' ) ),
		);

		$off = array_values( array_filter( self::FEATURES, fn ( string $f ): bool => 'no_category_base' !== $f && ! $this->feature( $f ) ) );
		if ( $off ) {
			$rows[] = self::finding( 'slim-features', 'differs', __( 'Features switched off in Slim SEO', 'ux-studio' ), __( 'Data of these features is not copied; check the parts of the SEO module after the switch.', 'ux-studio' ), count( $off ), $off );
		}

		$code = array_values( array_filter( array( 'header_code', 'body_code', 'footer_code' ), fn ( string $key ): bool => '' !== $this->str( $key ) ) );
		if ( $code ) {
			$rows[] = self::finding( 'slim-code', 'cannot', __( 'Code added to the header, body or footer', 'ux-studio' ), __( 'It stops being printed. Move it to the Code Snippets module before the switch.', 'ux-studio' ), count( $code ), $code );
		}

		$dropped = array();
		if ( '' !== (string) $this->setting( 'redirect_www', '' ) ) {
			$dropped[] = 'redirect_www';
		}
		if ( $this->setting( 'force_trailing_slash' ) ) {
			$dropped[] = 'force_trailing_slash';
		}
		if ( '' !== (string) $this->setting( 'redirect_404_to', '' ) ) {
			$dropped[] = 'redirect_404_to';
		}
		$twitter = $this->str( 'default_twitter_image' );
		if ( '' !== $twitter && '' !== $this->str( 'default_facebook_image' ) && $twitter !== $this->str( 'default_facebook_image' ) ) {
			$dropped[] = 'default_twitter_image';
		}
		if ( $dropped ) {
			$rows[] = self::finding( 'settings-dropped', 'cannot', __( 'Settings without a counterpart', 'ux-studio' ), '', count( $dropped ), $dropped );
		}

		$this->lost_images = array();
		$this->build_sections();
		if ( $this->lost_images ) {
			$rows[] = self::finding( 'slim-images', 'cannot', __( 'Sharing images that are not in the media library', 'ux-studio' ), __( 'The setting of UX1 Studio needs a file of the library. Upload the image and choose it again.', 'ux-studio' ), count( $this->lost_images ), array_keys( $this->lost_images ) );
		}
		$typed = array_keys( array_filter( $this->stored(), static fn ( $v ): bool => is_array( $v ) && ! empty( $v['facebook_image'] ) ) );
		if ( $typed ) {
			$rows[] = self::finding( 'slim-image-order', 'differs', __( 'Sharing images of content types', 'ux-studio' ), __( 'In UX1 Studio the featured image comes before the image of the content type.', 'ux-studio' ), count( $typed ), $typed );
		}

		if ( $this->auto_redirection() ) {
			$rows[] = self::finding( 'slim-attachments', 'differs', __( 'Attachment pages', 'ux-studio' ), __( 'Slim SEO sends them to the file, UX1 Studio to the parent content.', 'ux-studio' ) );
		}
		if ( $this->count_redirects() ) {
			$rows[] = self::finding( 'slim-redirects', 'differs', __( 'Redirects', 'ux-studio' ), __( 'Former addresses of pages become ordinary redirect rules, which also work when a new page takes the old address. Rules that ignore address parameters may treat them differently.', 'ux-studio' ), $this->count_redirects() );
		}
		if ( $this->feature( 'meta_robots' ) && ! $this->custom_robots() ) {
			$rows[] = self::finding( 'slim-robots', 'differs', __( 'Search results in robots.txt', 'ux-studio' ), __( 'The lines that keep crawlers out of the search results are not added any more; search results stay hidden from indexing.', 'ux-studio' ) );
		}
		if ( $this->feature( 'sitemaps' ) ) {
			$rows[] = self::finding( 'slim-sitemap', 'differs', __( 'XML sitemap', 'ux-studio' ), __( 'The address changes to sitemap_index.xml (the old one redirects) and news tags of fresh posts are no longer part of it; switch on the news sitemap if you need them.', 'ux-studio' ) );
		}
		if ( str_contains( (string) get_option( 'permalink_structure' ), '%category%' ) && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''", self::PRIMARY . 'category' ) ) ) {
			$rows[] = self::finding( 'slim-permalinks', 'cannot', __( 'Primary category in addresses', 'ux-studio' ), __( 'Slim SEO puts the primary category into the address of a post, WordPress picks another one without it. Check these addresses and add redirects.', 'ux-studio' ) );
		}
		return $rows;
	}
}
