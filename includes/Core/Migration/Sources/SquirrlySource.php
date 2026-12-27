<?php
/**
 * Migration from Squirrly SEO into the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Modules\Redirects\Url;
use UxStudio\Seo\Compat\Foreign\Squirrly;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Schema\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Storage: the option sq_options (JSON; stored values lie over the defaults of the plugin) and the table
 * {prefix}qss. A row is one address: `url_hash`, `post` (serialised ID, post_type, term_id, taxonomy) and `seo`
 * (serialised values). The hash is md5 of the type and id of the object, which is how rows are matched here.
 * The post meta _sq_title, _sq_description and _sq_keywords fill values the row does not have.
 *
 * An empty value means "use the pattern of the type", so those are not copied to the objects.
 */
final class SquirrlySource extends AbstractSeoSource {

	private const TABLE = 'qss';
	private const SCAN_PAGE = 500;
	private const META  = array( '_sq_title', '_sq_description', '_sq_keywords' );

	private const SEPARATORS = array(
		'sc-dash'   => '-',
		'sc-ndash'  => "\u{2013}",
		'sc-mdash'  => "\u{2014}",
		'sc-middot' => '·',
		'sc-bull'   => '•',
		'sc-star'   => '*',
		'sc-smstar' => '⋆',
		'sc-pipe'   => '|',
		'sc-tilde'  => '~',
		'sc-laquo'  => '«',
		'sc-raquo'  => '»',
		// A bare "<" would be taken for the start of a tag and removed by the sanitiser.
		'sc-lt'     => '‹',
		'sc-gt'     => '>',
	);

	/** Flags of the plugin that are on when nothing is stored; all others are off. */
	private const ON_BY_DEFAULT = array( 'sq_use', 'sq_auto_title', 'sq_auto_description', 'sq_auto_keywords', 'sq_auto_canonical', 'sq_auto_noindex', 'sq_auto_redirects', 'sq_auto_indexnow', 'sq_auto_llms', 'sq_jsonld_breadcrumbs', 'sq_sitemap_exclude_noindex' );

	/** Structured data types UX1 Studio prints by itself. */
	private const PLAIN_SCHEMA = array( 'website', 'article', 'newsarticle', 'profile', 'product', 'organization', 'person' );

	/** @var array<string, mixed>|null */
	private ?array $options_cache = null;

	/** @var array<string, mixed>|null What one pass over the table found. */
	private ?array $index = null;

	/** @var array<string, int[]> Object type => ids with data. */
	private array $ids_cache = array();

	public function plugin_slugs(): array {
		return array( 'squirrly-seo' );
	}

	protected function option_names(): array {
		return array( 'sq_options' );
	}

	protected function flavor(): string {
		return Squirrly::id();
	}

	protected function prefix( string $type ): string {
		return '_sq_';
	}

	public function forget(): void {
		$this->options_cache = null;
		$this->index         = null;
		$this->ids_cache     = array();
		parent::forget();
	}

	/* ── Options ── */

	/** @return array<string, mixed> */
	private function options_of_plugin(): array {
		if ( null === $this->options_cache ) {
			$stored              = $this->opt( 'sq_options' );
			$stored              = is_string( $stored ) ? json_decode( $stored, true ) : $stored;
			$this->options_cache = is_array( $stored ) ? $stored : array();
		}
		return $this->options_cache;
	}

	private function o( string $key, $fallback = '' ) {
		return $this->options_of_plugin()[ $key ] ?? $fallback;
	}

	/** Is a feature switched on? Nothing works with the master switch off. */
	private function on( string $flag ): bool {
		$value = static fn ( $stored, string $key ): bool => ! empty( $stored ?? in_array( $key, self::ON_BY_DEFAULT, true ) );
		$all   = $this->options_of_plugin();
		return $value( $all['sq_use'] ?? null, 'sq_use' ) && $value( $all[ $flag ] ?? null, $flag );
	}

	/** Titles, descriptions, canonical and robots are printed only with the "metas" feature. */
	private function metas( string $flag = 'sq_auto_metas' ): bool {
		return $this->on( 'sq_auto_metas' ) && $this->on( $flag );
	}

	private static function str( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/** Texts are stored escaped for HTML. */
	private static function text( $value ): string {
		return trim( html_entity_decode( self::str( $value ), ENT_QUOTES, 'UTF-8' ) );
	}

	/* ── Patterns ── */

	/** @return array<string, mixed> Built-in pattern of a key, the parts that reach the page. */
	private static function default_pattern( string $key ): array {
		$full  = '{{title}} {{page}} {{sep}} {{sitename}}';
		$terms = array( 'tax-product_cat' => 'Category', 'tax-product_tag' => 'Tag', 'tax-post_format' => 'Format', 'tax-category' => 'Category', 'tax-post_tag' => 'Tag', 'tax-product_shipping_class' => 'Shipping Option' );
		$map   = array(
			'home'     => array( '{{sitename}} {{page}} {{sep}} {{sitedesc}}', '{{excerpt}} {{page}} {{sep}} {{sitename}}' ),
			'post'     => array( '{{title}} {{page}}', '{{excerpt}}' ),
			'category' => array( '{{category}} {{page}} {{sep}} {{sitename}}', '{{category_description}}' ),
			'tag'      => array( '{{tag}} {{page}} {{sep}} {{sitename}}', '{{excerpt}}' ),
			'profile'  => array( '{{name}}, Author at {{sitename}} {{page}}', '{{excerpt}}' ),
			'archive'  => array( '{{plural}} {{date}} {{page}} {{sep}} {{sitename}}', '{{excerpt}}' ),
			'search'   => array( 'Are you looking for {{searchphrase}}? {{page}} {{sep}} {{sitename}}', 'These are the results for {{searchphrase}} that you can find on our website. {{excerpt}}' ),
			'404'      => array( 'Page not found {{sep}} {{sitename}}', 'This page could not be found on our website. {{excerpt}}' ),
		);
		if ( isset( $terms[ $key ] ) ) {
			$map[ $key ] = array( '{{term_title}} ' . $terms[ $key ] . ' {{page}} {{sep}} {{sitename}}', '{{excerpt}}' );
		}
		$pair = $map[ $key ] ?? array( $full, '{{excerpt}}' );
		return array(
			'sep'        => '|',
			'title'      => $pair[0],
			'description' => $pair[1],
			'noindex'    => in_array( $key, array( 'search', '404' ), true ) ? 1 : 0,
			'nofollow'   => '404' === $key ? 1 : 0,
			'do_metas'   => 1,
			'do_pattern' => 1,
			'do_og'      => '404' === $key ? 0 : 1,
			'do_twc'     => '404' === $key ? 0 : 1,
			'do_sitemap' => in_array( $key, array( 'search', '404' ), true ) ? 0 : 1,
		);
	}

	/** @return array<string, mixed> Pattern of a type; unknown types use "custom", archives of a type "archive". */
	private function pattern( string $key ): array {
		$stored = (array) $this->o( 'patterns', array() );
		$known  = array( 'home', 'post', 'page', 'product', 'category', 'tag', 'tax-product_cat', 'tax-product_tag', 'tax-post_format', 'tax-category', 'tax-post_tag', 'tax-product_shipping_class', 'shop', 'profile', 'archive', 'search', 'attachment', '404', 'custom' );
		if ( ! isset( $stored[ $key ] ) && ! in_array( $key, $known, true ) ) {
			$key = str_starts_with( $key, 'archive-' ) ? 'archive' : 'custom';
		}
		return (array) ( $stored[ $key ] ?? array() ) + self::default_pattern( $key );
	}

	private function uses_pattern( array $pattern ): bool {
		return $this->on( 'sq_auto_pattern' ) && ! empty( $pattern['do_pattern'] );
	}

	private static function sep_of( array $pattern ): string {
		$sep = self::str( $pattern['sep'] ?? '' );
		$sep = self::SEPARATORS[ $sep ] ?? html_entity_decode( $sep, ENT_QUOTES, 'UTF-8' );
		return '' === $sep ? '-' : ( '<' === $sep ? '‹' : $sep );
	}

	private function global_separator(): string {
		return self::sep_of( $this->pattern( 'post' ) );
	}

	/** A type may have its own separator, it is then written into its texts. */
	private function template( string $text, array $pattern ): string {
		$sep = self::sep_of( $pattern );
		if ( $sep !== $this->global_separator() ) {
			$text = str_replace( '{{sep}}', $sep, $text );
		}
		return $this->convert( self::text( $text ) );
	}

	/** A text typed for one object. Without patterns the plugin only removes the variables. */
	private function own_text( $value, array $pattern ): string {
		$value = self::text( $value );
		if ( ! $this->uses_pattern( $pattern ) ) {
			return trim( (string) preg_replace( '/{{[^}]+}}/', '', $value ) );
		}
		return '' === $value ? '' : $this->template( $value, $pattern );
	}

	/* ── Table ── */

	private function table_exists(): bool {
		return $this->count_rows( self::TABLE ) > 0;
	}

	/** @return array<int, array<string, mixed>> Rows of this site after an id. */
	private function rows_after( int $after ): array {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		$blog  = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed table name.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, URL, url_hash, post, seo FROM {$table} WHERE blog_id = %d AND id > %d ORDER BY id LIMIT %d", $blog, $after, self::SCAN_PAGE ), ARRAY_A );
	}

	/** @return array<string, mixed> */
	private static function unpack( $raw ): array {
		$value = self::decode( (string) $raw );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * What a row belongs to.
	 *
	 * @param array<string, mixed> $post Stored identity of the row.
	 * @return array{0:string,1:int|string}|null Object type and id, or "special" and the location; null when unknown.
	 */
	private static function owner( string $hash, array $post ): ?array {
		$type = self::str( $post['post_type'] ?? '' );
		$id   = (int) ( $post['ID'] ?? 0 );
		$term = (int) ( $post['term_id'] ?? 0 );
		if ( $term > 0 ) {
			return md5( $type . $term ) === $hash ? array( 'term', $term ) : null;
		}
		if ( 'profile' === $type ) {
			return $id > 0 && md5( $type . $id ) === $hash ? array( 'user', $id ) : null;
		}
		if ( $id > 0 && ( md5( (string) $id ) === $hash || md5( $type . $id ) === $hash ) ) {
			return array( 'post', $id );
		}
		if ( md5( 'wp_homepage' ) === $hash ) {
			return array( 'special', 'home' );
		}
		if ( md5( $type ) === $hash && ( in_array( $type, array( 'search', '404' ), true ) || str_starts_with( $type, 'archive-' ) ) ) {
			return array( 'special', $type );
		}
		return null;
	}

	private static function exists( string $type, int $id ): bool {
		if ( 'post' === $type ) {
			return (bool) get_post( $id );
		}
		return 'term' === $type ? get_term( $id ) instanceof \WP_Term : (bool) get_userdata( $id );
	}

	/** One pass over the table: ids of the rows by owner, redirects, counts for the report. */
	private function index(): array {
		if ( null !== $this->index ) {
			return $this->index;
		}
		$index = array(
			'post'       => array(),
			'term'       => array(),
			'user'       => array(),
			'special'    => array(),
			'redirects'  => array(),
			'nositemap'  => array(
				'post' => array(),
				'term' => array(),
			),
			'unassigned' => array(),
			'jsonld'     => 0,
			'types'      => array(),
			'off'        => 0,
			'values'     => 0,
		);
		$after = 0;
		$rows  = $this->table_exists() ? $this->rows_after( 0 ) : array();
		while ( $rows ) {
			foreach ( $rows as $row ) {
				$after = max( $after, (int) $row['id'] );
				$seo   = self::unpack( $row['seo'] ?? '' );
				$owner = self::owner( (string) ( $row['url_hash'] ?? '' ), self::unpack( $row['post'] ?? '' ) );
				$url   = self::str( $row['URL'] ?? '' );
				if ( $owner && 'special' !== $owner[0] && ! self::exists( $owner[0], (int) $owner[1] ) ) {
					$owner = null;
				}
				if ( ! $owner ) {
					if ( array_filter( array_intersect_key( $seo, array_flip( array( 'title', 'description', 'canonical', 'redirect', 'noindex', 'nofollow', 'og_title', 'og_media' ) ) ) ) ) {
						$index['unassigned'][] = $url;
					}
					continue;
				}
				list( $type, $id ) = $owner;
				$index[ $type ][ $id ] = (int) $row['id'];
				$index['off']         += isset( $seo['doseo'] ) && 0 === (int) $seo['doseo'] ? 1 : 0;
				$index['values']      += array_filter( array_intersect_key( $seo, array_flip( array( 'title', 'description', 'canonical', 'noindex', 'nofollow' ) ) ) ) ? 1 : 0;
				$index['jsonld']      += '' !== self::str( $seo['jsonld'] ?? '' ) ? 1 : 0;
				foreach ( (array) ( $seo['jsonld_types'] ?? array() ) as $schema ) {
					$schema = self::str( $schema );
					if ( '' !== $schema && ! in_array( $schema, self::PLAIN_SCHEMA, true ) ) {
						$index['types'][ $schema ] = ( $index['types'][ $schema ] ?? 0 ) + 1;
					}
				}
				if ( ! empty( $seo['nositemap'] ) && isset( $index['nositemap'][ $type ] ) ) {
					$index['nositemap'][ $type ][] = (int) $id;
				}
				$target = self::str( $seo['redirect'] ?? '' );
				$code   = (int) ( $seo['redirect_type'] ?? 301 );
				if ( '' !== $target && in_array( $code, array( 301, 302, 307 ), true ) ) {
					$index['redirects'][ (int) $row['id'] ] = array( $type, $id, $target, $code, $url, ! isset( $seo['doseo'] ) || (int) $seo['doseo'] );
				}
			}
			$rows = count( $rows ) < self::SCAN_PAGE ? array() : $this->rows_after( $after );
		}
		return $this->index = $index;
	}

	/** @return array<string, mixed> Values of one row. */
	private function row( int $row_id ): array {
		global $wpdb;
		if ( $row_id <= 0 ) {
			return array();
		}
		$table = $wpdb->prefix . self::TABLE;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed table name.
		return self::unpack( $wpdb->get_var( $wpdb->prepare( "SELECT seo FROM {$table} WHERE id = %d", $row_id ) ) );
	}

	/** @return int[] Posts with values in meta only or in addition. */
	private function meta_posts(): array {
		global $wpdb;
		$ids = array();
		foreach ( self::META as $key ) {
			$after = 0;
			do {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' AND post_id > %d ORDER BY post_id LIMIT %d", $key, $after, self::SCAN_PAGE ), ARRAY_A );
				foreach ( $rows as $row ) {
					$after         = (int) $row['post_id'];
					$ids[ $after ] = true;
				}
			} while ( count( $rows ) >= self::SCAN_PAGE );
		}
		return array_keys( $ids );
	}

	/** @return int[] Ascending ids of the objects with data. */
	private function object_ids( string $type ): array {
		if ( isset( $this->ids_cache[ $type ] ) ) {
			return $this->ids_cache[ $type ];
		}
		$ids = array_keys( $this->index()[ $type ] );
		if ( 'post' === $type ) {
			$ids = array_values( array_unique( array_merge( $ids, $this->meta_posts() ) ) );
		}
		sort( $ids );
		return $this->ids_cache[ $type ] = $ids;
	}

	/** @return array<string, mixed> Meta of the object plus the values of its row. */
	private function object_meta( string $type, int $id ): array {
		$meta = array();
		if ( 'post' === $type ) {
			foreach ( self::META as $key ) {
				$value = get_post_meta( $id, $key, true );
				if ( '' !== $value && null !== $value ) {
					$meta[ $key ] = is_string( $value ) ? self::decode( $value ) : $value;
				}
			}
		}
		$seo = $this->row( (int) ( $this->index()[ $type ][ $id ] ?? 0 ) );
		return $seo ? $meta + array( '__seo' => $seo ) : $meta;
	}

	protected function count_stream( string $stream, array $options ): int {
		return in_array( $stream, array( 'posts', 'terms', 'users' ), true ) ? count( $this->object_ids( rtrim( $stream, 's' ) ) ) : parent::count_stream( $stream, $options );
	}

	protected function read_stream( string $stream, int $after, int $limit, array $options ): array {
		if ( ! in_array( $stream, array( 'posts', 'terms', 'users' ), true ) ) {
			return parent::read_stream( $stream, $after, $limit, $options );
		}
		$type = rtrim( $stream, 's' );
		$ids  = array_slice( array_values( array_filter( $this->object_ids( $type ), static fn ( int $id ): bool => $id > $after ) ), 0, $limit );
		return array_map(
			fn ( int $id ): array => array(
				'cursor' => $id,
				'key'    => (string) $id,
				'id'     => $id,
				'meta'   => $this->object_meta( $type, $id ),
			),
			$ids
		);
	}

	protected function kept_meta( string $type, int $id, array $meta ): array {
		return $this->object_meta( $type, $id );
	}

	/* ── Objects ── */

	private static function pattern_key( string $type, int $id ): string {
		if ( 'user' === $type ) {
			return 'profile';
		}
		if ( 'term' === $type ) {
			$term     = get_term( $id );
			$taxonomy = $term instanceof \WP_Term ? $term->taxonomy : '';
			return 'category' === $taxonomy ? 'category' : ( 'post_tag' === $taxonomy ? 'tag' : 'tax-' . $taxonomy );
		}
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $id ) {
			return 'home';
		}
		if ( function_exists( 'wc_get_page_id' ) && (int) wc_get_page_id( 'shop' ) === $id ) {
			return 'shop';
		}
		return (string) get_post_type( $id );
	}

	/** @return array{image_id?:int,image_url?:string} */
	private function image( $url ): array {
		$url = self::str( $url );
		return '' === $url ? array() : $this->image_pair( $this->attachment_of( $url ), $url );
	}

	protected function object_patch( string $type, int $id, array $meta ): array {
		$seo     = (array) ( $meta['__seo'] ?? array() );
		$pattern = $this->pattern( self::pattern_key( $type, $id ) );
		if ( isset( $seo['doseo'] ) && 0 === (int) $seo['doseo'] ) {
			return array();
		}
		$patch = array();

		if ( $this->metas() && ! empty( $pattern['do_metas'] ) ) {
			foreach ( array( 'title', 'description' ) as $field ) {
				$value = self::str( $seo[ $field ] ?? '' ) ?: self::str( $meta[ '_sq_' . $field ] ?? '' );
				if ( '' !== $value && $this->on( 'sq_auto_' . $field ) ) {
					$patch[ $field ] = $this->own_text( $value, $pattern );
				}
			}
			if ( $this->on( 'sq_auto_keywords' ) ) {
				$keywords = self::str( $seo['keywords'] ?? '' );
				if ( '' === $keywords ) {
					$found = array_column( (array) ( $seo['optimizations'] ?? array() ), 'keyword' );
					$own   = $meta['_sq_keywords'] ?? '';
					$keywords = implode( ',', array_filter( array_map( array( self::class, 'str' ), $found ?: (array) $own ) ) );
				}
				if ( '' !== $keywords ) {
					$patch['keywords'] = Meta::split_keywords( self::text( $keywords ) );
				}
			}
			if ( $this->on( 'sq_auto_canonical' ) && '' !== self::str( $seo['canonical'] ?? '' ) ) {
				$patch['canonical'] = self::str( $seo['canonical'] );
			}
			if ( $this->on( 'sq_auto_noindex' ) ) {
				// 0 means "as the type says", only "yes" is a choice of this object.
				foreach ( array( 'noindex' => 'index', 'nofollow' => 'follow' ) as $from => $to ) {
					if ( ! empty( $seo[ $from ] ) ) {
						$patch['robots'][ $to ] = false;
					}
				}
			}
		}

		$og = array();
		if ( $this->on( 'sq_auto_facebook' ) && ! empty( $pattern['do_og'] ) ) {
			$og = array_filter(
				array(
					'title'       => $this->own_social( $seo['og_title'] ?? '', $pattern ),
					'description' => $this->own_social( $seo['og_description'] ?? '', $pattern ),
				)
			) + $this->image( $seo['og_media'] ?? '' );
			if ( $og ) {
				$patch['og'] = $og;
			}
		}
		if ( $this->on( 'sq_auto_twitter' ) && ! empty( $pattern['do_twc'] ) ) {
			$x = array_filter(
				array(
					'title'       => $this->own_social( $seo['tw_title'] ?? '', $pattern ),
					'description' => $this->own_social( $seo['tw_description'] ?? '', $pattern ),
					'card'        => in_array( $seo['tw_type'] ?? '', array( 'summary', 'summary_large_image' ), true ) ? $seo['tw_type'] : '',
				)
			) + $this->image( $seo['tw_media'] ?? '' );
			// Squirrly never fills the X card from the Facebook values.
			if ( $x || $og ) {
				$patch['x'] = $x + array( 'use_og' => false );
			}
		}

		$primary = (int) ( $seo['primary_category'] ?? 0 );
		if ( $primary > 0 && 'post' === $type ) {
			$patch['primary'][ 'product' === get_post_type( $id ) ? 'product_cat' : 'category' ] = $primary;
		}

		$custom = self::str( $seo['jsonld'] ?? '' );
		if ( '' !== $custom && $this->on( 'sq_auto_jsonld' ) && class_exists( Import::class ) ) {
			$parsed = Import::from_code( $custom );
			foreach ( is_array( $parsed ) ? (array) $parsed['items'] : array() as $i => $item ) {
				$patch['schema'][] = array(
					'id'      => 'sq' . $i,
					'type'    => (string) $item['type'],
					'data'    => (array) $item['data'],
					'primary' => 0 === $i,
					'source'  => 'custom',
				);
			}
		}
		return $patch;
	}

	/** Social texts run through the variables too. */
	private function own_social( $value, array $pattern ): string {
		$value = self::text( $value );
		return '' === $value ? '' : $this->template( $value, $pattern );
	}

	/* ── Settings ── */

	/** @return array<string, mixed> */
	private static function robots_of( array $pattern ): array {
		$robots = array();
		if ( ! empty( $pattern['noindex'] ) ) {
			$robots['index'] = false;
		}
		if ( ! empty( $pattern['nofollow'] ) ) {
			$robots['follow'] = false;
		}
		return $robots;
	}

	/**
	 * Template entry of one location.
	 *
	 * @param string $title What is printed without patterns, '' when the plugin leaves the title of WordPress.
	 * @return array<string, mixed>
	 */
	private function entry( string $key, string $title, string $desc ): array {
		$pattern = $this->pattern( $key );
		$entry   = array();
		if ( empty( $pattern['do_metas'] ) ) {
			return $entry;
		}
		if ( $this->uses_pattern( $pattern ) ) {
			$title = self::str( $pattern['title'] ?? '' ) ?: $title;
			$desc  = self::str( $pattern['description'] ?? '' ) ?: $desc;
			// In the patterns of categories and tags these mean the term itself.
			if ( in_array( $key, array( 'category', 'tag' ), true ) || str_starts_with( $key, 'tax-' ) ) {
				$own   = 'category' === $key ? array( '{{category}}', '{{title}}' ) : ( 'tag' === $key ? array( '{{tag}}', '{{title}}' ) : array( '{{title}}' ) );
				$title = str_replace( $own, '{{term_title}}', $title );
				$desc  = str_replace( $own, '{{term_title}}', $desc );
				$desc  = str_replace( array( '{{excerpt}}', '{{category_description}}' ), '{{term_description}}', $desc );
			} elseif ( 'profile' === $key ) {
				$desc = str_replace( '{{excerpt}}', '{{user_description}}', $desc );
			}
		}
		if ( '' !== $title && $this->on( 'sq_auto_title' ) ) {
			$entry['title'] = $this->template( $title, $pattern );
		}
		if ( '' !== $desc && $this->on( 'sq_auto_description' ) ) {
			$entry['description'] = $this->template( $desc, $pattern );
		}
		if ( $this->on( 'sq_auto_noindex' ) && self::robots_of( $pattern ) ) {
			$entry['robots'] = self::robots_of( $pattern );
		}
		return $entry;
	}

	/** Values typed for the home page, search, 404 or an archive replace those of the pattern. */
	private function special( string $location, array $entry ): array {
		$seo = $this->row( (int) ( $this->index()['special'][ $location ] ?? 0 ) );
		$key = str_starts_with( $location, 'archive-' ) ? 'archive' : $location;
		if ( ! $seo || ( isset( $seo['doseo'] ) && 0 === (int) $seo['doseo'] ) ) {
			return $entry;
		}
		$pattern = $this->pattern( $key );
		foreach ( array( 'title', 'description' ) as $field ) {
			if ( '' !== self::str( $seo[ $field ] ?? '' ) && $this->on( 'sq_auto_' . $field ) ) {
				$entry[ $field ] = $this->own_text( $seo[ $field ], $pattern );
			}
		}
		foreach ( array( 'noindex' => 'index', 'nofollow' => 'follow' ) as $from => $to ) {
			if ( ! empty( $seo[ $from ] ) && $this->on( 'sq_auto_noindex' ) ) {
				$entry['robots'][ $to ] = false;
			}
		}
		if ( $this->on( 'sq_auto_facebook' ) ) {
			foreach ( array( 'og_title', 'og_description' ) as $field ) {
				if ( '' !== self::str( $seo[ $field ] ?? '' ) ) {
					$entry[ $field ] = $this->own_social( $seo[ $field ], $pattern );
				}
			}
			$image = $this->attachment_of( self::str( $seo['og_media'] ?? '' ) );
			if ( $image ) {
				$entry['og_image'] = $image;
			}
		}
		return $entry;
	}

	/** @return string[] */
	private static function types( bool $taxonomies ): array {
		$function = $taxonomies ? 'get_taxonomies' : 'get_post_types';
		$found    = function_exists( $function ) ? array_values( (array) $function( array( 'public' => true ) ) ) : array();
		return array_values( array_diff( $found, array( 'post_format' ) ) );
	}

	/** @return string[] Post types with an archive. */
	private static function archives(): array {
		return function_exists( 'get_post_types' ) ? array_values(
			(array) get_post_types(
				array(
					'public'      => true,
					'has_archive' => true,
				)
			)
		) : array();
	}

	private static function term_key( string $taxonomy ): string {
		return 'category' === $taxonomy ? 'category' : ( 'post_tag' === $taxonomy ? 'tag' : 'tax-' . $taxonomy );
	}

	/** @return array<string, mixed> */
	private function titles(): array {
		if ( ! $this->metas() ) {
			return array();
		}
		$t = array( 'separator' => $this->global_separator() );
		if ( $this->on( 'sq_auto_noindex' ) ) {
			$t['noindex_empty_terms'] = $this->on( 'sq_noindex_empty_terms' );
		}
		foreach ( self::types( false ) as $type ) {
			$t['pt'][ $type ] = $this->entry( $type, '{{title}}', '{{excerpt_only}}' );
		}
		foreach ( self::types( true ) as $taxonomy ) {
			$t['tax'][ $taxonomy ] = $this->entry( self::term_key( $taxonomy ), '{{term_title}}', 'post_tag' === $taxonomy ? '' : '{{term_description}}' );
		}
		foreach ( self::archives() as $type ) {
			$t['archive'][ $type ] = $this->special( 'archive-' . $type, $this->entry( 'archive-' . $type, '', '' ) );
		}
		$t['home']     = 'page' === get_option( 'show_on_front' )
			? $this->entry( 'home', '{{title}}', '{{excerpt_only}}' )
			: $this->special( 'home', $this->entry( 'home', '{{sitename}}', '{{sitedesc}}' ) );
		$t['author']   = $this->entry( 'profile', '{{name}}', '{{user_description}}' );
		$t['date']     = $this->entry( 'archive', '', '' );
		$t['search']   = $this->special( 'search', $this->entry( 'search', '', '' ) );
		$t['error404'] = $this->special( '404', $this->entry( '404', '', '' ) );
		return $t;
	}

	/** @return array<string, mixed> */
	private function social(): array {
		$socials = (array) $this->o( 'socials', array() );
		$s       = array();
		if ( $this->on( 'sq_auto_facebook' ) ) {
			foreach ( array( 'fbadminapp' => 'facebook_app_id', 'facebook_site' => 'facebook_url' ) as $from => $to ) {
				if ( '' !== self::str( $socials[ $from ] ?? '' ) ) {
					$s[ $to ] = self::str( $socials[ $from ] );
				}
			}
		}
		if ( $this->on( 'sq_auto_twitter' ) ) {
			$card = self::str( $socials['twitter_card_type'] ?? '' ) ?: 'summary_large_image';
			if ( in_array( $card, array( 'summary', 'summary_large_image' ), true ) ) {
				$s['twitter_card'] = $card;
			}
			$account = self::str( $socials['twitter'] ?? '' ) ?: self::str( $socials['twitter_site'] ?? '' );
			$account = ltrim( basename( rtrim( $account, '/' ) ), '@' );
			if ( '' !== $account ) {
				$s['twitter_site'] = $account;
			}
		}
		foreach ( array( 'sq_auto_facebook' => 'sq_og_image', 'sq_auto_twitter' => 'sq_tc_image' ) as $flag => $key ) {
			$image = $this->on( $flag ) ? $this->attachment_of( self::str( $this->o( $key ) ) ) : 0;
			if ( $image && empty( $s['default_image_id'] ) ) {
				$s['default_image_id'] = $image;
			}
		}
		return $s;
	}

	/** @return array<string, mixed> */
	private function verification(): array {
		if ( ! $this->on( 'sq_auto_webmasters' ) ) {
			return array();
		}
		$codes = (array) $this->o( 'codes', array() );
		$out   = array();
		foreach ( array( 'google_wt' => 'google', 'bing_wt' => 'bing', 'baidu_wt' => 'baidu', 'yandex_wt' => 'yandex', 'pinterest_verify' => 'pinterest', 'norton_verify' => 'norton' ) as $from => $to ) {
			if ( '' !== self::str( $codes[ $from ] ?? '' ) ) {
				$out[ $to ] = self::str( $codes[ $from ] );
			}
		}
		return $out;
	}

	/** @return array<string, mixed> */
	private function entity(): array {
		if ( ! $this->on( 'sq_auto_jsonld' ) ) {
			return array();
		}
		$person = 'Person' === $this->o( 'sq_jsonld_type', 'Organization' );
		$all    = (array) $this->o( 'sq_jsonld', array() );
		$data   = (array) ( $all[ $person ? 'Person' : 'Organization' ] ?? array() );
		$image  = (array) ( $data[ $person ? 'image' : 'logo' ] ?? array() );
		$entity = array_filter(
			array(
				'name'    => self::text( $data['name'] ?? '' ),
				'url'     => self::str( $data['url'] ?? '' ),
				'logo_id' => $this->attachment_of( self::str( $image['url'] ?? '' ) ),
				'phone'   => self::str( $data['telephone'] ?? ( (array) ( $data['contactPoint'] ?? array() ) )['telephone'] ?? '' ),
			)
		);

		$address = (array) ( $data['address'] ?? array() );
		$address = array_filter(
			array(
				'street'  => self::text( $address['streetAddress'] ?? '' ),
				'city'    => self::text( $address['addressLocality'] ?? '' ),
				'region'  => self::text( $address['addressRegion'] ?? '' ),
				'zip'     => self::str( $address['postalCode'] ?? '' ),
				'country' => self::text( $address['addressCountry'] ?? '' ),
			)
		);
		if ( $address ) {
			$entity['address'] = $address;
		}
		$geo = (array) ( ( (array) ( $data['place'] ?? array() ) )['geo'] ?? array() );
		$geo = array_filter(
			array(
				'lat' => self::str( $geo['latitude'] ?? '' ),
				'lng' => self::str( $geo['longitude'] ?? '' ),
			)
		);
		if ( $geo ) {
			$entity['geo'] = $geo;
		}
		$socials  = (array) $this->o( 'socials', array() );
		$profiles = array();
		foreach ( array( 'facebook_site', 'twitter_site', 'instagram_url', 'linkedin_url', 'myspace_url', 'pinterest_url', 'youtube_url' ) as $key ) {
			$value = self::str( $socials[ $key ] ?? '' );
			if ( str_starts_with( $value, 'http' ) ) {
				$profiles[] = $value;
			}
		}
		if ( $profiles ) {
			$entity['profiles'] = array_values( array_unique( $profiles ) );
		}
		return $entity || $person ? array( 'type' => $person ? 'person' : 'organization' ) + $entity : array();
	}

	/** Is one of the sitemap files of the plugin switched on? */
	private function sitemap_file( string $name, bool $fallback ): bool {
		$files = (array) $this->o( 'sq_sitemap', array() );
		return isset( $files[ $name ][1] ) ? (bool) $files[ $name ][1] : $fallback;
	}

	/** @return array<string, mixed> */
	private function sitemap(): array {
		if ( ! $this->on( 'sq_auto_sitemap' ) ) {
			return array();
		}
		$types = array();
		foreach ( self::types( false ) as $type ) {
			$file = in_array( $type, array( 'post', 'page', 'product', 'attachment' ), true )
				? $this->sitemap_file( 'sitemap-' . $type, 'attachment' !== $type )
				: $this->sitemap_file( 'sitemap-custom-post', false );
			if ( ! $file || empty( $this->pattern( $type )['do_sitemap'] ) ) {
				$types[] = $type;
			}
		}
		$taxonomies = array();
		foreach ( self::types( true ) as $taxonomy ) {
			$file = in_array( $taxonomy, array( 'category', 'post_tag' ), true )
				? $this->sitemap_file( 'sitemap-' . $taxonomy, true )
				: $this->sitemap_file( 'sitemap-custom-tax', false );
			if ( ! $file || empty( $this->pattern( self::term_key( $taxonomy ) )['do_sitemap'] ) ) {
				$taxonomies[] = $taxonomy;
			}
		}
		$show   = (array) $this->o( 'sq_sitemap_show', array() );
		$hidden = $this->index()['nositemap'];
		return array(
			'per_page'            => max( 1, (int) $this->o( 'sq_sitemap_perpage', 500 ) ),
			'images'              => (bool) ( $show['images'] ?? true ),
			'authors'             => $this->sitemap_file( 'sitemap-author', false ),
			'excluded_types'      => $types,
			'excluded_taxonomies' => $taxonomies,
			'exclude_posts'       => implode( ',', $hidden['post'] ),
			'exclude_terms'       => implode( ',', $hidden['term'] ),
		);
	}

	/** @return array<string, mixed> */
	private function robots(): array {
		if ( ! $this->on( 'sq_auto_robots' ) ) {
			return array();
		}
		$lines = array_values( array_filter( array_map( array( self::class, 'str' ), (array) $this->o( 'sq_robots_permission', array() ) ) ) );
		if ( ! $lines ) {
			$lines = array( 'User-agent: *', 'Disallow: */trackback/', 'Disallow: */xmlrpc.php', 'Disallow: /wp-*.php', 'Disallow: /cgi-bin/', 'Disallow: /wp-admin/', 'Allow: /wp-admin/admin-ajax.php', 'Allow: */wp-content/uploads/' );
		} elseif ( false === stripos( implode( "\n", $lines ), 'admin-ajax.php' ) ) {
			$with = array();
			foreach ( $lines as $line ) {
				$with[] = $line;
				if ( preg_match( '#^Disallow:\s*/wp-admin/?$#i', $line ) ) {
					$with[] = 'Allow: /wp-admin/admin-ajax.php';
				}
			}
			$lines = $with;
		}
		return array(
			'content'      => implode( "\n", $lines ),
			'sitemap_line' => $this->on( 'sq_auto_sitemap' ),
		);
	}

	protected function build_sections(): array {
		return array(
			'titles'       => $this->titles(),
			'social'       => $this->social(),
			'verification' => $this->verification(),
			'entity'       => $this->entity(),
			'sitemap'      => $this->sitemap(),
			'robots'       => $this->robots(),
		);
	}

	protected function parts(): array {
		return array(
			'meta'    => $this->metas(),
			'social'  => $this->on( 'sq_auto_facebook' ) || $this->on( 'sq_auto_twitter' ),
			'schema'  => $this->on( 'sq_auto_jsonld' ),
			'sitemap' => $this->on( 'sq_auto_sitemap' ),
			'urls'    => $this->on( 'sq_auto_robots' ),
			'compat'  => true,
		);
	}

	/* ── Redirects ── */

	protected function count_redirects(): int {
		return count( $this->index()['redirects'] );
	}

	/** Address of the object, the stored one when WordPress no longer knows it. */
	private static function source_url( string $type, $id, string $stored ): string {
		$url = '';
		if ( 'post' === $type ) {
			$url = get_permalink( (int) $id );
		} elseif ( 'term' === $type && function_exists( 'get_term_link' ) ) {
			$url = get_term_link( (int) $id );
		} elseif ( 'user' === $type && function_exists( 'get_author_posts_url' ) ) {
			$url = get_author_posts_url( (int) $id );
		}
		return is_string( $url ) && '' !== $url ? $url : $stored;
	}

	protected function read_redirects( int $after, int $limit ): array {
		$redirects = $this->index()['redirects'];
		ksort( $redirects );
		$enabled = $this->on( 'sq_auto_redirects' );
		$out     = array();
		foreach ( $redirects as $row_id => list( $type, $id, $target, $code, $url, $active ) ) {
			if ( $row_id <= $after ) {
				continue;
			}
			$url  = self::source_url( $type, $id, $url );
			$path = '' === $url ? '' : Url::strip_home_path( (string) parse_url( $url, PHP_URL_PATH ) );
			// A redirect of the home page would take the whole site away.
			$rows = '' === $path || '/' === $path ? array() : array(
				array(
					'sources' => array( $path ),
					'match'   => 'exact',
					'target'  => $target,
					'code'    => $code,
					'enabled' => $enabled && $active,
				),
			);
			$out[] = array(
				'cursor' => $row_id,
				'key'    => 'qss-' . $row_id,
				'label'  => $path,
				'rows'   => $rows,
			);
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	protected function indexnow_key(): string {
		$key = self::str( $this->o( 'indexnow_key' ) );
		return $this->on( 'sq_auto_indexnow' ) && preg_match( '/^[A-Za-z0-9\-]{8,128}$/', $key ) ? $key : '';
	}

	/* ── Report ── */

	protected function plugin_findings(): array {
		$index = $this->index();
		$rows  = array();
		$add   = static function ( string $id, string $status, string $label, string $detail = '', int $count = 0, array $examples = array() ) use ( &$rows ): void {
			$rows[] = self::finding( $id, $status, $label, $detail, $count, $examples );
		};

		if ( $index['unassigned'] ) {
			$add( 'unassigned', 'cannot', __( 'Squirrly data of addresses without content', 'ux-studio' ), __( 'Date archives, search phrases, other addresses or deleted content. These rows are not transferred.', 'ux-studio' ), count( $index['unassigned'] ), $index['unassigned'] );
		}
		if ( ! $this->metas() && $index['values'] ) {
			$add( 'metas-off', 'cannot', __( 'Titles and descriptions of Squirrly are switched off', 'ux-studio' ), __( 'Squirrly does not print them, so they are not transferred. Switch the feature on in Squirrly first if you want them.', 'ux-studio' ), $index['values'] );
		}
		if ( $index['off'] ) {
			$add( 'seo-off', 'differs', __( 'Pages with SEO switched off in Squirrly', 'ux-studio' ), __( 'Their values are not transferred, UX1 Studio prints the usual tags there.', 'ux-studio' ), $index['off'] );
		}
		if ( $index['jsonld'] && $this->on( 'sq_auto_jsonld' ) ) {
			$add( 'custom-jsonld', 'differs', __( 'Custom JSON-LD code', 'ux-studio' ), __( 'It is added as own structured data next to the usual data of the page, in Squirrly it replaced it.', 'ux-studio' ), $index['jsonld'] );
		}
		if ( $index['types'] && $this->on( 'sq_auto_jsonld' ) ) {
			$add( 'schema-types', 'cannot', __( 'Structured data types chosen in Squirrly', 'ux-studio' ), __( 'Set these types again in UX1 Studio.', 'ux-studio' ), array_sum( $index['types'] ), array_keys( $index['types'] ) );
		}
		if ( ! $this->on( 'sq_auto_facebook' ) || ! $this->on( 'sq_auto_twitter' ) ) {
			$add( 'og-off', 'differs', __( 'Social tags that are switched off', 'ux-studio' ), __( 'UX1 Studio prints Open Graph and X tags once its social part is on.', 'ux-studio' ) );
		}
		if ( $this->on( 'sq_auto_tracking' ) || $this->on( 'sq_auto_pixels' ) ) {
			$add( 'tracking', 'cannot', __( 'Analytics and pixel codes', 'ux-studio' ), __( 'Add them again outside of the SEO module.', 'ux-studio' ) );
		}
		if ( $this->on( 'sq_auto_links' ) ) {
			if ( $this->on( 'sq_external_nofollow' ) || $this->on( 'sq_external_blank' ) ) {
				$add( 'external-links', 'cannot', __( 'Automatic nofollow and new window on external links', 'ux-studio' ) );
			}
			if ( $this->on( 'sq_attachment_redirect' ) ) {
				$add( 'attachments', 'differs', __( 'Attachment pages redirect to the file', 'ux-studio' ), __( 'UX1 Studio can only redirect them to the parent content.', 'ux-studio' ) );
			}
		}
		if ( $this->on( 'sq_auto_innelinks' ) ) {
			$add( 'innerlinks', 'cannot', __( 'Inner links added by Squirrly', 'ux-studio' ) );
		}
		if ( $this->on( 'sq_auto_favicon' ) ) {
			$add( 'favicon', 'cannot', __( 'Favicon of Squirrly', 'ux-studio' ), __( 'Set the site icon in WordPress.', 'ux-studio' ) );
		}
		if ( $this->on( 'sq_auto_llms' ) ) {
			$add( 'llms', 'differs', __( 'The llms.txt file of Squirrly', 'ux-studio' ), __( 'It is not transferred.', 'ux-studio' ) );
		}
		if ( $this->on( 'sq_auto_sitemap' ) ) {
			$add( 'sitemap-urls', 'differs', __( 'Sitemap addresses change', 'ux-studio' ), __( 'Submit the new sitemap to the search engines.', 'ux-studio' ) );
			if ( $this->sitemap_file( 'sitemap-news', false ) ) {
				$add( 'news-sitemap', 'cannot', __( 'News sitemap', 'ux-studio' ), __( 'Set it up in the news sitemap of UX1 Studio if you need it.', 'ux-studio' ) );
			}
		}
		$not_found = self::str( $this->o( '404_url_redirect' ) );
		if ( '' !== $not_found && rtrim( $not_found, '/' ) !== rtrim( home_url(), '/' ) && ! empty( $this->pattern( '404' )['do_redirects'] ) ) {
			$add( '404-redirect', 'cannot', __( 'Redirect of missing pages', 'ux-studio' ), __( 'Squirrly sends every missing page to one address.', 'ux-studio' ), 0, array( $not_found ) );
		}
		return $rows;
	}
}
