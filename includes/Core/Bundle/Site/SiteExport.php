<?php
/**
 * Exports the content of any WordPress site for the importer of UX1 Studio on EmDash (ux1-site).
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle\Site;

defined( 'ABSPATH' ) || exit;

/**
 * Strictly read only: SELECT and WordPress getters. It does not need UX1 Studio to be active.
 * Password hashes, session tokens and secrets are never read into the export.
 */
final class SiteExport {

	/** Post types that are WordPress or plugin internals. */
	private const INTERNAL_TYPES = array(
		'attachment', 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request',
		'acf-field', 'acf-field-group', 'acf-post-type', 'acf-taxonomy', 'acf-ui-options-page', 'product_variation',
		'uxstudio_popup', 'uxstudio_location', 'scheduled-action', 'patterns_ai_data', 'rank_math_schema', 'elementor_snippet',
	);

	/** Templates of page builders: design, not content. */
	private const TEMPLATE_TYPES = array( 'elementor_library', 'bricks_template', 'salient_g_sections', 'et_pb_layout', 'fusion_template', 'fl-builder-template', 'jet-smart-filters', 'jet-woo-builder', 'jet-engine' );

	/** Bookkeeping taxonomies of Polylang: read as the language and translation group of an entry. */
	private const LANGUAGE_TAXONOMIES = array( 'language', 'post_translations', 'term_language', 'term_translations' );

	/** Types that hold data a CMS cannot show: counted, never exported. */
	private const PRIVATE_TYPES = array( 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_coupon', 'shop_subscription', 'flamingo_contact', 'flamingo_inbound' );

	/** Types that hold form submissions, form definitions, orders, bookings or logs: never exported. */
	private const SUBMISSION_TYPES = array(
		'feedback', 'nf_sub', 'wpcf7_contact_form', 'wpforms', 'wpforms_log', 'wpforms-log', 'flamingo_outbound', 'frm_form_actions', 'mc4wp-form',
		'edd_log', 'edd_payment', 'edd_discount', 'edd_license', 'give_payment', 'give_log', 'mphb_booking', 'mphb_payment', 'wc_booking',
		'tribe_rsvp_attendees', 'tribe_tpp_attendees', 'tec_tc_order', 'tec_tc_attendee', 'shop_webhook', 'email_log', 'stream',
	);

	/** Upload folders that are not public: paid downloads and files people sent through forms. */
	private const PROTECTED_DIRS = array( 'woocommerce_uploads', 'edd', 'gravity_forms', 'wpforms', 'wpcf7_uploads', 'ninja-forms' );

	private const INTERNAL_TAXONOMIES = array(
		'nav_menu', 'link_category', 'post_format', 'product_type', 'product_visibility', 'product_shipping_class',
		'elementor_library_type', 'elementor_library_category', 'action-group', 'wp_theme', 'wp_template_part_area', 'wp_pattern_category',
	);

	private const PRODUCT_FIELDS = array(
		'price'          => 'number',
		'regular_price'  => 'number',
		'sale_price'     => 'number',
		'sku'            => 'text',
		'stock_quantity' => 'number',
		'stock_status'   => 'text',
		'gallery'        => 'gallery',
		'attributes'     => 'json',
		'variations'     => 'json',
	);

	private SiteWriter $out;
	private SiteFields $fields;
	private ?SiteSeo $seo = null;

	/** @var array<string, int> */
	private array $shortcodes = array();

	/** @var array<int, true> */
	private array $authors = array();

	/** @var string[] Non-public post types the operator wants to keep, as drafts without addresses. */
	private array $keep = array();

	/** @var array<string, bool> Upload folder => its .htaccess denies the web. */
	private array $denied = array();

	/** @param string[] $keep Non-public post types to export nevertheless. */
	public static function run( string $dir, array $keep = array() ): array {
		$export       = new self( $dir );
		$export->keep = $keep;
		return $export->export();
	}

	/** The WP-CLI side of the export: the directory must be outside the web root. */
	public static function cli( string $output, string $keep = '' ): void {
		$parent = '' === $output ? false : realpath( dirname( $output ) );
		if ( false === $parent ) {
			\WP_CLI::error( 'The parent directory of the output does not exist.' );
		}
		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		if ( \UxStudio\Core\Bundle\PublicRoots::contains( $parent, ABSPATH, WP_CONTENT_DIR, (string) get_option( 'siteurl' ), $document_root ) ) {
			\WP_CLI::error( 'Write the export outside the web root: it contains personal data.' );
		}
		try {
			$result = self::run( $output, array_values( array_filter( array_map( 'trim', explode( ',', $keep ) ) ) ) );
		} catch ( \RuntimeException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
		foreach ( $result['counts'] as $file => $count ) {
			\WP_CLI::log( sprintf( '%s: %d', $file, $count ) );
		}
		\WP_CLI::success( sprintf( 'Export written to %s. %d notes about what does not move are in report.json.', $output, count( $result['report'] ) ) );
	}

	private function __construct( string $dir ) {
		$this->out    = new SiteWriter( $dir );
		$this->fields = new SiteFields();
	}

	/** @return array{counts:array<string,int>,report:array<int,array<string,mixed>>} */
	private function export(): array {
		global $wpdb;
		$wpdb->last_error = '';
		$types            = $this->post_types();
		$taxonomies       = $this->taxonomies( array_keys( $types ) );
		if ( SiteSeo::available() ) {
			$this->seo = new SiteSeo( $this->out, array_keys( $types ), array_keys( $taxonomies ) );
			$this->seo->export();
		}
		$this->terms( $taxonomies );
		foreach ( array_keys( $types ) as $type ) {
			$this->content( $type, array_keys( $taxonomies ), (bool) $types[ $type ]['public'] );
		}
		$this->media();
		$this->users();
		$this->comments( array_keys( $types ) );
		$this->menus();
		$this->redirects();
		$this->options();
		( new SiteModules( $this->out ) )->export();
		$this->remaining();

		foreach ( $types as $name => &$type ) {
			$type['fields'] = (object) ( $this->fields->used[ $name ] ?? array() );
			if ( 'product' === $name ) {
				$fields = (array) $type['fields'];
				foreach ( self::PRODUCT_FIELDS as $field => $kind ) {
					$fields[ $field ] = array(
						'name'  => $field,
						'label' => ucwords( str_replace( '_', ' ', $field ) ),
						'type'  => $kind,
					);
				}
				$type['fields'] = (object) $fields;
			}
		}
		unset( $type );
		foreach ( $taxonomies as $name => &$taxonomy ) {
			$taxonomy['fields'] = (object) ( $this->fields->used[ 'tax:' . $name ] ?? array() );
		}
		unset( $taxonomy );
		$this->out->json( 'types', array_values( $types ) );
		$this->out->json( 'taxonomies', array_values( $taxonomies ) );

		foreach ( $this->shortcodes as $tag => $count ) {
			$this->out->note( 'shortcode:' . $tag, 'A shortcode stays as text in the content: replace it by hand.', $count );
		}
		foreach ( $this->fields->hidden as $key => $count ) {
			$this->out->note( 'hidden-meta:' . $key, 'Hidden meta of a plugin or theme is not transferred.', $count );
		}
		foreach ( $this->fields->secrets as $key => $count ) {
			$this->out->note( 'secret-meta:' . $key, 'A field or meta value that looks like a password or key is not exported: enter it by hand.', $count );
		}
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Database read failed: ' . $wpdb->last_error );
		}
		return $this->out->finish( $this->source() );
	}

	/** @return array<string, mixed> */
	private function source(): array {
		$uploads = wp_get_upload_dir();
		return array(
			'cms'                 => 'wordpress',
			'cms_version'         => (string) get_bloginfo( 'version' ),
			'url'                 => trailingslashit( home_url() ),
			'uploads_url'         => trailingslashit( $uploads['baseurl'] ),
			'language'            => (string) get_bloginfo( 'language' ),
			'title'               => (string) get_option( 'blogname' ),
			'tagline'             => (string) get_option( 'blogdescription' ),
			'timezone'            => wp_timezone_string(),
			'permalink_structure' => (string) get_option( 'permalink_structure' ),
			'front_page'          => 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0,
			'posts_page'          => 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0,
			'logo'                => (int) get_theme_mod( 'custom_logo', 0 ),
			'icon'                => (int) get_option( 'site_icon', 0 ),
		);
	}

	/** A URL of this site as a path below the home URL, anything else as it is. */
	public static function relative( string $url ): string {
		$home = (string) preg_replace( '#^https?://#i', '', rtrim( home_url(), '/' ) );
		foreach ( array( 'http://' . $home, 'https://' . $home ) as $base ) {
			if ( 0 === strcasecmp( $url, $base ) ) {
				return '/';
			}
			if ( 0 === stripos( $url, $base . '/' ) || 0 === stripos( $url, $base . '?' ) ) {
				return '/' . ltrim( substr( $url, strlen( $base ) ), '/' );
			}
		}
		return $url;
	}

	/** @return array<string, array<string, mixed>> */
	private function post_types(): array {
		global $wpdb;
		$found = array();
		foreach ( (array) $wpdb->get_results( "SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') GROUP BY post_type" ) as $row ) {
			$found[ $row->post_type ] = (int) $row->n;
		}
		$types = array();
		foreach ( $found as $name => $count ) {
			if ( in_array( $name, self::INTERNAL_TYPES, true ) || 0 === strpos( $name, 'wp_' ) ) {
				continue;
			}
			if ( in_array( $name, self::PRIVATE_TYPES, true ) ) {
				$this->out->note( 'type:' . $name, 'Shop orders, coupons and stored messages are not content: they stay on the source.', $count );
				continue;
			}
			if ( in_array( $name, self::TEMPLATE_TYPES, true ) ) {
				$this->out->note( 'type:' . $name, 'Templates of a page builder are design, not content: they are not exported.', $count );
				continue;
			}
			if ( in_array( $name, self::SUBMISSION_TYPES, true ) ) {
				$this->out->note( 'type:' . $name, 'Form submissions, form definitions, bookings and logs are not content: they are not exported.', $count );
				continue;
			}
			$object = get_post_type_object( $name );
			$public = in_array( $name, array( 'post', 'page' ), true ) || ( $object && ( $object->publicly_queryable || ( ! empty( $object->_builtin ) && $object->public ) ) );
			if ( ! $public ) {
				if ( ! in_array( $name, $this->keep, true ) ) {
					$this->out->note( 'type:' . $name, null === $object ? 'The plugin or theme that registers this type is not loaded, so it may hold private data: it is not exported (--keep-types keeps it as drafts).' : 'This type is not public on the source: it is not exported (--keep-types keeps it as drafts).', $count );
					continue;
				}
				$this->out->note( 'type:' . $name, 'A non-public type is kept on request: its entries are drafts without addresses.', $count );
			}
			$types[ $name ] = array(
				'name'         => $name,
				'label'        => $object ? (string) $object->labels->name : ucfirst( $name ),
				'singular'     => $object ? (string) $object->labels->singular_name : ucfirst( $name ),
				'public'       => $public,
				'hierarchical' => $object ? (bool) $object->hierarchical : false,
				'comments'     => $object ? post_type_supports( $name, 'comments' ) : false,
				'count'        => $count,
				'archive'      => $public && $object && $object->has_archive ? $this->relative( (string) get_post_type_archive_link( $name ) ) : '',
			);
		}
		// Posts and pages first: later types may refer to them.
		uksort( $types, static fn( string $a, string $b ): int => array( 'post' !== $a, 'page' !== $a, $a ) <=> array( 'post' !== $b, 'page' !== $b, $b ) );
		return $types;
	}

	/**
	 * @param string[] $types Exported post types.
	 * @return array<string, array<string, mixed>>
	 */
	private function taxonomies( array $types ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT taxonomy FROM {$wpdb->term_taxonomy}" ) as $name ) {
			if ( in_array( $name, self::INTERNAL_TAXONOMIES, true ) || ( in_array( $name, self::LANGUAGE_TAXONOMIES, true ) && $this->polylang() ) ) {
				continue;
			}
			$object = get_taxonomy( $name );
			$used   = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.post_type FROM {$wpdb->term_taxonomy} tt JOIN {$wpdb->term_relationships} r ON r.term_taxonomy_id = tt.term_taxonomy_id JOIN {$wpdb->posts} p ON p.ID = r.object_id WHERE tt.taxonomy = %s", $name ) );
			$linked = array_values( array_intersect( $types, array_merge( $object ? (array) $object->object_type : array(), $used ) ) );
			if ( ! $linked ) {
				continue;
			}
			$out[ $name ] = array(
				'name'         => $name,
				'label'        => $object ? (string) $object->labels->name : ucfirst( $name ),
				'singular'     => $object ? (string) $object->labels->singular_name : ucfirst( $name ),
				// Without its plugin the taxonomy is unknown: terms below other terms mean it is a tree.
				'hierarchical' => $object ? (bool) $object->hierarchical : (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND parent > 0 LIMIT 1", $name ) ),
				'public'       => $object ? (bool) $object->publicly_queryable : false,
				'types'        => $linked,
			);
		}
		return $out;
	}

	private function polylang(): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( "SELECT 1 FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'post_translations' LIMIT 1" );
	}

	/**
	 * Language and translation group from Polylang or WPML; empty on a site with one language.
	 *
	 * @param string $kind "post" or "term".
	 * @return array{lang?:string,translation?:string}
	 */
	private function language( string $kind, int $id, string $type ): array {
		global $wpdb;
		$out = array();
		if ( $this->polylang() ) {
			$prefix = 'post' === $kind ? '' : 'term_';
			$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT tt.taxonomy, tt.term_taxonomy_id, t.slug FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE r.object_id = %d AND tt.taxonomy IN (%s, %s)", $id, 'post' === $kind ? 'language' : 'term_language', $prefix . ( 'post' === $kind ? 'post_translations' : 'translations' ) ) );
			foreach ( (array) $rows as $row ) {
				if ( 'language' === $row->taxonomy || 'term_language' === $row->taxonomy ) {
					$out['lang'] = (string) preg_replace( '/^pll_/', '', $row->slug );
				} else {
					$out['translation'] = 'pll' . $row->term_taxonomy_id;
				}
			}
		}
		$table = $wpdb->prefix . 'icl_translations';
		if ( ! $out && $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT trid, language_code FROM {$table} WHERE element_id = %d AND element_type = %s", $id, ( 'post' === $kind ? 'post_' : 'tax_' ) . $type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $row ) {
				$out = array(
					'lang'        => (string) $row->language_code,
					'translation' => 'wpml' . $row->trid,
				);
			}
		}
		return $out;
	}

	/**
	 * All meta of one object.
	 *
	 * @return array<string, array<int, string>>
	 */
	private function meta( string $table, string $column, int $id ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$table} WHERE {$column} = %d", $id ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out[ (string) $row['meta_key'] ][] = (string) $row['meta_value'];
		}
		return $out;
	}

	/**
	 * Title, description, canonical, noindex and sharing image. Variables are filled in here only without SiteSeo
	 * (an older UX1 Studio on the site), then just for Yoast and Rank Math.
	 *
	 * @param array<string, string> $v     Raw values: title, description, canonical, noindex, image.
	 * @param object|null           $about Post or term the variables of a title refer to.
	 * @return array<string, mixed>
	 */
	private function seo( array $v, ?object $about ): array {
		foreach ( array( 'title', 'description' ) as $key ) {
			$text = (string) ( $v[ $key ] ?? '' );
			if ( false !== strpos( $text, '%' ) && preg_match( '/%%?[a-z_]+%%?/', $text ) ) {
				if ( $about && function_exists( 'wpseo_replace_vars' ) && false !== strpos( $text, '%%' ) ) {
					$text = wpseo_replace_vars( $text, $about );
				} elseif ( $about && class_exists( '\RankMath\Helper' ) ) {
					$text = \RankMath\Helper::replace_vars( $text, $about );
				}
				if ( preg_match( '/%%?[a-z_]+%%?/', $text ) ) {
					$this->out->note( 'seo-template', 'An SEO title or description uses variables of the SEO plugin that could not be filled in: it is left out.', 1 );
					$text = '';
				}
			}
			$v[ $key ] = trim( $text );
		}
		if ( ! empty( $v['canonical'] ) ) {
			$v['canonical'] = $this->relative( (string) $v['canonical'] );
		}
		return array_filter( $v );
	}

	/** @param array<string, array<int, string>> $meta Post meta. */
	private function post_seo( array $meta, \stdClass $post ): array {
		if ( $this->seo ) {
			return $this->seo( $this->seo->of( 'post', (int) $post->ID ), null );
		}
		$get    = static fn( string $key ): string => (string) ( $meta[ $key ][0] ?? '' );
		$robots = $get( 'rank_math_robots' );
		return $this->seo(
			array(
				'title'       => $get( '_yoast_wpseo_title' ) ?: $get( 'rank_math_title' ),
				'description' => $get( '_yoast_wpseo_metadesc' ) ?: $get( 'rank_math_description' ),
				'canonical'   => $get( '_yoast_wpseo_canonical' ) ?: $get( 'rank_math_canonical_url' ),
				'noindex'     => '1' === $get( '_yoast_wpseo_meta-robots-noindex' ) || false !== strpos( $robots, 'noindex' ) ? '1' : '',
				'image'       => $get( '_yoast_wpseo_opengraph-image' ) ?: $get( 'rank_math_facebook_image' ),
			),
			$post
		);
	}

	/** @param array<string, array<string, mixed>> $taxonomies Exported taxonomies. */
	private function terms( array $taxonomies ): void {
		global $wpdb;
		$yoast = (array) get_option( 'wpseo_taxonomy_meta', array() );
		foreach ( array_keys( $taxonomies ) as $taxonomy ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id, t.name, t.slug, tt.parent, tt.description, tt.count FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s ORDER BY tt.parent, t.term_id", $taxonomy ) );
			foreach ( (array) $rows as $row ) {
				$id   = (int) $row->term_id;
				$meta = $this->meta( $wpdb->termmeta, 'term_id', $id );
				$link = get_taxonomy( $taxonomy ) ? get_term_link( $id, $taxonomy ) : '';
				$y    = (array) ( $yoast[ $taxonomy ][ $id ] ?? array() );
				$this->out->record(
					'terms',
					$this->language( 'term', $id, $taxonomy ) + array(
						'id'          => $id,
						'taxonomy'    => $taxonomy,
						'slug'        => urldecode( (string) $row->slug ),
						'name'        => html_entity_decode( (string) $row->name, ENT_QUOTES, 'UTF-8' ),
						'parent'      => (int) $row->parent,
						'description' => (string) $row->description,
						'url'         => is_string( $link ) && '' !== $link ? $this->relative( $link ) : '',
						'image'       => (int) ( $meta['thumbnail_id'][0] ?? 0 ),
						'fields'      => (object) $this->fields->read( 'tax:' . $taxonomy, array_diff_key( $meta, array_flip( array( 'thumbnail_id', '_thumbnail_id' ) ) ) ),
						'seo'         => (object) $this->seo(
							$this->seo ? $this->seo->of( 'term', $id ) : array(
								'title'       => (string) ( $y['wpseo_title'] ?? $meta['rank_math_title'][0] ?? '' ),
								'description' => (string) ( $y['wpseo_desc'] ?? $meta['rank_math_description'][0] ?? '' ),
								'canonical'   => (string) ( $y['wpseo_canonical'] ?? $meta['rank_math_canonical_url'][0] ?? '' ),
							),
							(object) array(
								'term_id'  => $id,
								'taxonomy' => $taxonomy,
								'name'     => $row->name,
							)
						),
					)
				);
			}
		}
	}

	/** @param string[] $taxonomies Exported taxonomies. */
	private function content( string $type, array $taxonomies, bool $public ): void {
		global $wpdb;
		$last       = 0;
		do {
			$posts = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft','inherit') AND ID > %d ORDER BY ID ASC LIMIT 200", $type, $last ) );
			foreach ( $posts as $post ) {
				$last = (int) $post->ID;
				$this->post( $post, $public, $taxonomies );
			}
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( count( $posts ) === 200 );
	}

	/** @param string[] $taxonomies Exported taxonomies. */
	private function post( \stdClass $post, bool $public, array $taxonomies ): void {
		global $wpdb;
		$id     = (int) $post->ID;
		$meta   = $this->meta( $wpdb->postmeta, 'post_id', $id );
		$status = (string) $post->post_status;
		if ( '' !== (string) $post->post_password ) {
			$this->out->note( 'password-protected', 'Password protected entries are imported as drafts, so that nothing protected becomes public.', 1 );
			$status = 'draft';
		} elseif ( 'private' === $status ) {
			$this->out->note( 'private', 'Private entries are imported as drafts.', 1 );
			$status = 'draft';
		} elseif ( ! in_array( $status, array( 'publish', 'draft', 'future', 'pending' ), true ) ) {
			$this->out->note( 'status:' . $status, 'Entries with a status of a plugin are imported as drafts.', 1 );
			$status = 'draft';
		}
		if ( ! $public ) {
			$status = 'draft';
		}
		$terms = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT tt.taxonomy, tt.term_id FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id = %d ORDER BY r.term_order, tt.term_id", $id ) ) as $row ) {
			if ( in_array( $row->taxonomy, $taxonomies, true ) ) {
				$terms[ $row->taxonomy ][] = (int) $row->term_id;
			}
		}
		$elementor = 'builder' === ( $meta['_elementor_edit_mode'][0] ?? '' ) ? (string) ( $meta['_elementor_data'][0] ?? '' ) : '';
		$html      = (string) $post->post_content;
		if ( '' !== $elementor && 'elementor_library' !== $post->post_type ) {
			$text = $this->elementor( (array) json_decode( $elementor, true ) );
			if ( '' !== trim( $text ) ) {
				$html = $text;
			}
			$this->out->note( 'elementor', 'Elementor layouts are reduced to their headings, texts, images and buttons: the design does not move.', 1 );
		}
		$bricks = (array) SiteFields::decode( (string) ( $meta['_bricks_page_content_2'][0] ?? '' ) );
		if ( 'bricks_template' !== $post->post_type ) {
			$text = $this->bricks( $bricks );
			if ( '' !== trim( $text ) ) {
				$html = $text;
				$this->out->note( 'bricks', 'Bricks layouts are reduced to their headings, texts, images and buttons: the design does not move.', 1 );
			}
		}
		$this->authors[ (int) $post->post_author ] = true;

		$record = array(
			'id'          => $id,
			'type'        => (string) $post->post_type,
			'slug'        => urldecode( (string) $post->post_name ),
			'status'      => $status,
			'title'       => html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ),
			'content'     => $this->markup( $html ),
			'excerpt'     => (string) $post->post_excerpt,
			'date'        => $this->time( (string) $post->post_date_gmt, (string) $post->post_date ),
			'modified'    => $this->time( (string) $post->post_modified_gmt, (string) $post->post_modified ),
			'author'      => (int) $post->post_author,
			'parent'      => (int) $post->post_parent,
			'order'       => (int) $post->menu_order,
			'url'         => $public && 'publish' === $status ? $this->relative( (string) get_permalink( $id ) ) : '',
			'old_slugs'   => array_values( array_map( 'urldecode', $meta['_wp_old_slug'] ?? array() ) ),
			'template'    => (string) ( $meta['_wp_page_template'][0] ?? '' ),
			'sticky'      => in_array( $id, (array) get_option( 'sticky_posts', array() ), false ), // phpcs:ignore WordPress.PHP.StrictInArray.FoundNonStrictFalse
			'comments'    => 'open' === $post->comment_status,
			'image'       => (int) ( $meta['_thumbnail_id'][0] ?? 0 ),
			'link_to'     => (string) ( $meta['_links_to'][0] ?? '' ),
			'unpublish'   => (string) ( $meta['_uxstudio_auto_unpublish'][0] ?? '' ),
			'terms'       => (object) $terms,
			'fields'      => $this->fields->read( (string) $post->post_type, $meta ),
			'seo'         => (object) $this->post_seo( $meta, $post ),
		);
		if ( '' !== $record['unpublish'] ) {
			$record['unpublish'] = $this->time( '', $record['unpublish'] );
		}
		if ( 'product' === $post->post_type ) {
			$record['fields'] = array_merge( $record['fields'], $this->product( $id, $meta ) );
		}
		$record['fields'] = (object) $record['fields'];
		$this->out->record( 'content', $record + $this->language( 'post', $id, (string) $post->post_type ) );
	}

	private function time( string $gmt, string $local ): string {
		if ( '' === $gmt || 0 === strpos( $gmt, '0000' ) ) {
			if ( '' === $local || 0 === strpos( $local, '0000' ) ) {
				return '';
			}
			$gmt = get_gmt_from_date( $local );
		}
		return str_replace( ' ', 'T', substr( $gmt, 0, 19 ) ) . 'Z';
	}

	/** Stored content as markup: core shortcodes resolved, classic paragraphs added, others counted. */
	private function markup( string $html ): string {
		if ( '' === trim( $html ) ) {
			return '';
		}
		$html = (string) preg_replace( '/\[embed[^\]]*\]\s*(\S+?)\s*\[\/embed\]/i', "\n\n$1\n\n", $html );
		$html = (string) preg_replace( '/\[caption[^\]]*\]\s*(.*?<\/a>|<img[^>]*>)\s*(.*?)\[\/caption\]/is', '<figure>$1<figcaption>$2</figcaption></figure>', $html );
		$html = (string) preg_replace_callback(
			'/\[gallery\b[^\]]*?\bids\s*=\s*["\']([\d,\s]+)["\'][^\]]*\]/i',
			static function ( array $m ): string {
				$out = '';
				foreach ( array_filter( array_map( 'intval', explode( ',', $m[1] ) ) ) as $id ) {
					$url = wp_get_attachment_url( $id );
					if ( $url ) {
						$out .= '<figure><img src="' . esc_url( $url ) . '" alt="' . esc_attr( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) . '"></figure>';
					}
				}
				return $out;
			},
			$html
		);
		global $shortcode_tags;
		if ( preg_match_all( '/(?<!\[)\[([a-z][a-z0-9_-]{1,60})(\s[^\[\]]*)?\/?\]/i', $html, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $m ) {
				$looks = isset( $shortcode_tags[ $m[1] ] ) || false !== strpos( $m[2] ?? '', '=' ) || false !== strpos( $m[1], '_' ) || false !== stripos( $html, '[/' . $m[1] . ']' );
				if ( $looks ) {
					$this->shortcodes[ $m[1] ] = ( $this->shortcodes[ $m[1] ] ?? 0 ) + 1;
				}
			}
		}
		if ( preg_match_all( '/<!--\s+wp:([a-z0-9-]+\/[a-z0-9-]+)/', $html, $blocks ) ) {
			foreach ( $blocks[1] as $block ) {
				$this->out->note( 'block:' . $block, 'A block of a plugin: only its saved HTML moves, check the pages that use it.', 1 );
			}
		}
		return false === strpos( $html, '<!-- wp:' ) ? wpautop( $html ) : $html;
	}

	/** @param array<mixed> $nodes Elementor elements. */
	private function elementor( array $nodes ): string {
		$html = '';
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$s    = (array) ( $node['settings'] ?? array() );
			$text = static fn( string $key ): string => is_string( $s[ $key ] ?? null ) ? $s[ $key ] : '';
			switch ( (string) ( $node['widgetType'] ?? '' ) ) {
				case '':
					break;
				case 'heading':
					$tag   = preg_match( '/^h[1-6]$/', $text( 'header_size' ) ) ? $text( 'header_size' ) : 'h2';
					$html .= "<{$tag}>" . $text( 'title' ) . "</{$tag}>\n";
					break;
				case 'text-editor':
					$html .= wpautop( $text( 'editor' ) ) . "\n";
					break;
				case 'image':
					$image = (array) ( $s['image'] ?? array() );
					$html .= empty( $image['url'] ) ? '' : '<figure><img src="' . esc_url( (string) $image['url'] ) . '" alt=""></figure>' . "\n";
					break;
				case 'button':
					$link  = (array) ( $s['link'] ?? array() );
					$html .= '<p><a href="' . esc_url( (string) ( $link['url'] ?? '' ) ) . '">' . esc_html( $text( 'text' ) ) . '</a></p>' . "\n";
					break;
				case 'html':
					$html .= $text( 'html' ) . "\n";
					break;
				case 'shortcode':
					$html .= '<p>' . $text( 'shortcode' ) . "</p>\n";
					break;
				case 'image-box':
				case 'icon-box':
					$html .= '<h3>' . $text( 'title_text' ) . '</h3><p>' . $text( 'description_text' ) . "</p>\n";
					break;
				default:
					$found = '';
					foreach ( array( 'title', 'title_text', 'title_text_a', 'title_text_b', 'heading', 'description', 'description_text', 'description_text_a', 'description_text_b', 'editor', 'content' ) as $key ) {
						$found .= '' === $text( $key ) ? '' : wpautop( $text( $key ) );
					}
					$found .= $this->elementor_images( $s );
					$this->out->note( 'elementor-widget:' . $node['widgetType'], '' === $found ? 'An Elementor widget has no counterpart and is left out.' : 'Only the texts of an Elementor widget move.', 1 );
					$html .= $found;
			}
			$html .= $this->elementor( (array) ( $node['elements'] ?? array() ) );
		}
		return $html;
	}

	/** @param array<mixed> $settings Images of carousels, galleries and slides. */
	private function elementor_images( array $settings ): string {
		$html = '';
		foreach ( $settings as $key => $value ) {
			if ( ! is_array( $value ) || 'background_image' === $key ) {
				continue;
			}
			if ( ! empty( $value['url'] ) && is_string( $value['url'] ) && preg_match( '/\.(jpe?g|png|gif|webp|avif|svg)(\?|$)/i', $value['url'] ) ) {
				$html .= '<figure><img src="' . esc_url( $value['url'] ) . '" alt=""></figure>';
			} else {
				$html .= $this->elementor_images( $value );
			}
		}
		return $html;
	}

	/**
	 * Texts and images of a Bricks page in the order of its elements.
	 *
	 * @param array<int|string, mixed> $elements Stored elements.
	 */
	private function bricks( array $elements ): string {
		$html = '';
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			$s    = (array) ( $element['settings'] ?? array() );
			$text = static fn( string $key ): string => is_string( $s[ $key ] ?? null ) ? $s[ $key ] : '';
			switch ( (string) ( $element['name'] ?? '' ) ) {
				case 'heading':
					$tag   = preg_match( '/^h[1-6]$/', $text( 'tag' ) ) ? $text( 'tag' ) : 'h3';
					$html .= '' === $text( 'text' ) ? '' : "<{$tag}>" . $text( 'text' ) . "</{$tag}>\n";
					break;
				case 'button':
					$link  = (array) ( $s['link'] ?? array() );
					$html .= '<p><a href="' . esc_url( (string) ( $link['url'] ?? '' ) ) . '">' . esc_html( $text( 'text' ) ) . '</a></p>' . "\n";
					break;
				default:
					foreach ( array( 'title', 'text', 'content', 'description' ) as $key ) {
						$html .= '' === $text( $key ) ? '' : wpautop( $text( $key ) ) . "\n";
					}
					$html .= $this->elementor_images( $s );
			}
		}
		return $html;
	}

	/**
	 * Price, stock, gallery, attributes and variations of a product.
	 *
	 * @param array<string, array<int, string>> $meta Product meta.
	 * @return array<string, mixed>
	 */
	private function product( int $id, array $meta ): array {
		global $wpdb;
		$get = static fn( array $from, string $key ): string => (string) ( $from[ $key ][0] ?? '' );
		$out = array(
			'price'          => $get( $meta, '_price' ),
			'regular_price'  => $get( $meta, '_regular_price' ),
			'sale_price'     => $get( $meta, '_sale_price' ),
			'sku'            => $get( $meta, '_sku' ),
			'stock_quantity' => $get( $meta, '_stock' ),
			'stock_status'   => $get( $meta, '_stock_status' ),
			'gallery'        => array_values( array_filter( array_map( 'intval', explode( ',', $get( $meta, '_product_image_gallery' ) ) ) ) ),
		);
		$attributes = array();
		foreach ( (array) SiteFields::decode( $get( $meta, '_product_attributes' ) ) as $key => $attribute ) {
			$attribute = (array) $attribute;
			$name      = (string) ( $attribute['name'] ?? $key );
			if ( ! empty( $attribute['is_taxonomy'] ) ) {
				$values = (array) $wpdb->get_col( $wpdb->prepare( "SELECT t.name FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id JOIN {$wpdb->term_relationships} r ON r.term_taxonomy_id = tt.term_taxonomy_id WHERE r.object_id = %d AND tt.taxonomy = %s", $id, $name ) );
				$name   = (string) preg_replace( '/^pa_/', '', $name );
			} else {
				$values = array_map( 'trim', explode( '|', (string) ( $attribute['value'] ?? '' ) ) );
			}
			$attributes[] = array(
				'name'   => $name,
				'values' => $values,
			);
		}
		$out['attributes'] = $attributes;
		$variations        = array();
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_parent = %d AND post_status = 'publish' ORDER BY menu_order, ID", $id ) ) as $variation ) {
			$m       = $this->meta( $wpdb->postmeta, 'post_id', (int) $variation );
			$options = array();
			foreach ( $m as $key => $values ) {
				if ( 0 === strpos( $key, 'attribute_' ) ) {
					$options[ (string) preg_replace( '/^attribute_(pa_)?/', '', $key ) ] = urldecode( (string) $values[0] );
				}
			}
			$variations[] = array(
				'sku'          => $get( $m, '_sku' ),
				'price'        => $get( $m, '_price' ),
				'stock_status' => $get( $m, '_stock_status' ),
				'options'      => $options,
			);
		}
		$out['variations'] = $variations;
		$this->out->note( 'shop', 'Products move as content with price, stock and variations as data: the cart, checkout and payments do not exist in EmDash.', 1 );
		return array_filter( $out, static fn( $value ): bool => '' !== $value && array() !== $value );
	}

	/** Whether a path below the uploads directory is closed to the public. */
	private function protected_file( string $file, string $basedir ): bool {
		$file = str_replace( '\\', '/', $file );
		// Stored outside the uploads directory.
		if ( '/' === ( $file[0] ?? '' ) || preg_match( '#^[a-z]:/#i', $file ) || false !== strpos( "/{$file}/", '/../' ) ) {
			return true;
		}
		$dirs = explode( '/', $file );
		array_pop( $dirs );
		if ( array_intersect( $dirs, self::PROTECTED_DIRS ) ) {
			return true;
		}
		$path = rtrim( $basedir, '/\\' );
		foreach ( $dirs as $dir ) {
			$path .= '/' . $dir;
			if ( ! isset( $this->denied[ $path ] ) ) {
				$rules = is_file( $path . '/.htaccess' ) ? (string) file_get_contents( $path . '/.htaccess' ) : '';
				// A rule for some file names only (usually PHP) does not close the folder.
				$rules                 = (string) preg_replace( '#<(Files|FilesMatch)\b.*?</\1>#is', '', $rules );
				$this->denied[ $path ] = (bool) preg_match( '/^\s*(deny\s+from\s+all|require\s+all\s+denied)/im', $rules );
			}
			if ( $this->denied[ $path ] ) {
				return true;
			}
		}
		return false;
	}

	private function media(): void {
		global $wpdb;
		$last    = 0;
		$basedir = (string) wp_get_upload_dir()['basedir'];
		// Files of downloads that ask for a sign-in, also when they were never moved away.
		$login = array();
		$table = $wpdb->prefix . 'uxstudio_download_files';
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			$login = array_map( 'intval', (array) $wpdb->get_col( "SELECT attachment_id FROM {$table} WHERE require_login = 1" ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		}
		$private = array_merge( self::PRIVATE_TYPES, self::SUBMISSION_TYPES );
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_parent, post_title, post_excerpt, post_content, post_mime_type FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash' AND ID > %d ORDER BY ID ASC LIMIT 500", $last ) );
			foreach ( $rows as $row ) {
				$last = (int) $row->ID;
				if ( '' !== (string) get_post_meta( $last, '_uxstudio_df_original_file', true ) || in_array( $last, $login, true ) ) {
					$this->out->note( 'protected-file', 'A file that only signed-in users may download is not exported: EmDash media are public. Move it by hand.', 1 );
					continue;
				}
				if ( (int) $row->post_parent > 0 && in_array( (string) get_post_type( (int) $row->post_parent ), $private, true ) ) {
					$this->out->note( 'private-attachment', 'A file attached to an order, a form submission or a log is not exported.', 1 );
					continue;
				}
				$file = (string) get_post_meta( $last, '_wp_attached_file', true );
				if ( $this->protected_file( $file, $basedir ) ) {
					$this->out->note( 'protected-file:' . $last . ' ' . basename( $file ), 'A file in a protected folder is not exported: EmDash media are public. Move it by hand.' );
					continue;
				}
				$url = (string) wp_get_attachment_url( $last );
				$this->out->record(
					'media',
					array(
						'id'      => $last,
						'url'     => $url,
						'file'    => $file,
						'mime'    => (string) $row->post_mime_type,
						'title'   => (string) $row->post_title,
						'alt'     => (string) get_post_meta( $last, '_wp_attachment_image_alt', true ),
						'caption' => (string) $row->post_excerpt,
					)
				);
			}
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( count( $rows ) === 500 );
	}

	/** Editors and authors of content. No login names, password hashes or sessions. */
	private function users(): void {
		$skipped = 0;
		$offset  = 0;
		do {
			$users = get_users(
				array(
					'number'  => 500,
					'offset'  => $offset,
					'orderby' => 'ID',
					'blog_id' => get_current_blog_id(),
				)
			);
			foreach ( $users as $user ) {
				$roles  = array_values( (array) $user->roles );
				$author = isset( $this->authors[ $user->ID ] );
				if ( ! $author && ! array_intersect( $roles, array( 'administrator', 'editor', 'author', 'contributor', 'shop_manager' ) ) ) {
					++$skipped;
					continue;
				}
				$this->out->record(
					'users',
					array(
						'id'     => (int) $user->ID,
						// Many sites use the address as the display name; it must not become a public signature.
						'name'   => is_email( $user->display_name ) ? (string) strstr( $user->display_name, '@', true ) : (string) $user->display_name,
						'email'  => (string) $user->user_email,
						'roles'  => $roles,
						'url'    => (string) $user->user_url,
						'bio'    => (string) get_user_meta( $user->ID, 'description', true ),
						'author' => $author,
					)
				);
			}
			$offset += 500;
		} while ( count( $users ) === 500 );
		if ( $skipped > 0 ) {
			$this->out->note( 'accounts', 'Accounts of customers and subscribers are not exported: passwords cannot move and EmDash creates accounts by invitation.', $skipped );
		}
	}

	/** @param string[] $types Exported post types. */
	private function comments( array $types ): void {
		global $wpdb;
		$in   = implode( ',', array_fill( 0, max( 1, count( $types ) ), '%s' ) );
		$join = "{$wpdb->comments} c JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID AND p.post_type IN ({$in}) AND p.post_status NOT IN ('trash','auto-draft')";
		$args = $types ? $types : array( '' );
		$last = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT c.*, p.post_type FROM {$join} WHERE c.comment_approved IN ('0','1') AND c.comment_type IN ('','comment','review') AND c.comment_ID > %d ORDER BY c.comment_ID ASC LIMIT 1000", array_merge( $args, array( $last ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $rows as $row ) {
				$last = (int) $row->comment_ID;
				$this->out->record(
					'comments',
					array(
						'id'     => $last,
						'post'   => (int) $row->comment_post_ID,
						'parent' => (int) $row->comment_parent,
						'type'   => 'review' === $row->comment_type ? 'review' : 'comment',
						'author' => (string) $row->comment_author,
						'email'  => (string) $row->comment_author_email,
						'date'   => $this->time( (string) $row->comment_date_gmt, (string) $row->comment_date ),
						'status' => '1' === (string) $row->comment_approved ? 'approved' : 'pending',
						'text'   => trim( html_entity_decode( wp_strip_all_tags( (string) $row->comment_content ), ENT_QUOTES, 'UTF-8' ) ),
						'rating' => 'review' === $row->comment_type ? (float) get_comment_meta( $last, 'rating', true ) : 0,
					)
				);
			}
		} while ( count( $rows ) === 1000 );
		$rest = array(
			array( 'comments-spam', 'Spam and trashed comments are not exported.', "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved NOT IN ('0','1')" ),
			array( 'comments-orphan', 'Comments of content that no longer exists or is not exported cannot move.', "SELECT COUNT(*) FROM {$wpdb->comments} c LEFT JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE c.comment_approved IN ('0','1') AND (p.ID IS NULL OR p.post_status IN ('trash','auto-draft'))" ),
			array( 'comments-other', 'Pingbacks, trackbacks and comment types of plugins (order notes, logs) are not exported.', "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_approved IN ('0','1') AND comment_type NOT IN ('','comment','review')" ),
		);
		foreach ( $rest as list( $item, $reason, $sql ) ) {
			$count = (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( $count > 0 ) {
				$this->out->note( $item, $reason, $count );
			}
		}
	}

	private function menus(): void {
		$locations = array();
		foreach ( (array) get_nav_menu_locations() as $location => $menu ) {
			$locations[ (int) $menu ][] = (string) $location;
		}
		$menus = array();
		foreach ( (array) wp_get_nav_menus() as $menu ) {
			$items = array();
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id, array( 'update_post_term_cache' => false ) ) as $item ) {
				$items[] = array(
					'id'        => (int) $item->ID,
					'parent'    => (int) $item->menu_item_parent,
					'title'     => html_entity_decode( wp_strip_all_tags( (string) $item->title ), ENT_QUOTES, 'UTF-8' ),
					'type'      => (string) $item->type,
					'object'    => (string) $item->object,
					'object_id' => (int) $item->object_id,
					'url'       => $this->relative( (string) $item->url ),
					'target'    => (string) $item->target,
					'classes'   => trim( implode( ' ', array_filter( (array) $item->classes ) ) ),
					'order'     => (int) $item->menu_order,
				);
			}
			$menus[] = array(
				'name'      => urldecode( (string) $menu->slug ),
				'label'     => html_entity_decode( (string) $menu->name, ENT_QUOTES, 'UTF-8' ),
				'locations' => $locations[ (int) $menu->term_id ] ?? array(),
				'items'     => $items,
			);
		}
		$this->out->json( 'menus', $menus );
		if ( get_option( 'sidebars_widgets' ) ) {
			$this->out->note( 'widgets', 'Widgets, theme options and the design do not move: the new site has its own templates.' );
		}
	}

	private function redirect( string $source, string $destination, int $code, bool $enabled, bool $regex, string $origin ): void {
		if ( '' === $source ) {
			return;
		}
		$this->out->record(
			'redirects',
			array(
				'source'      => $regex ? $source : $this->relative( $source ),
				'destination' => $this->relative( $destination ),
				'code'        => $code,
				'enabled'     => $enabled,
				'regex'       => $regex,
				'origin'      => $origin,
			)
		);
	}

	/** Rules of the redirect plugins; they are read from their tables, active or not. */
	private function redirects(): void {
		global $wpdb;
		$read = static function ( string $table, string $where = '1=1' ) use ( $wpdb ): array {
			$name = $wpdb->prefix . $table;
			if ( $name !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) {
				return array();
			}
			return (array) $wpdb->get_results( "SELECT * FROM {$name} WHERE {$where} LIMIT 20000", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		};
		foreach ( $read( 'redirection_items' ) as $row ) {
			if ( 'url' !== ( $row['match_type'] ?? 'url' ) || ! in_array( $row['action_type'] ?? 'url', array( 'url', 'error' ), true ) ) {
				$this->out->note( 'redirect-conditions', 'Redirects with conditions (login, referrer, agent) are left out.', 1 );
				continue;
			}
			$this->redirect( (string) $row['url'], (string) $row['action_data'], (int) $row['action_code'], 'enabled' === ( $row['status'] ?? 'enabled' ), (bool) (int) $row['regex'], 'redirection' );
		}
		if ( $this->seo ) {
			$this->seo->redirects( \Closure::fromCallable( array( $this, 'redirect' ) ) );
		}
		foreach ( $this->seo ? array() : $read( 'rank_math_redirections', "status <> 'trashed'" ) as $row ) {
			foreach ( (array) SiteFields::decode( (string) $row['sources'] ) as $source ) {
				$source = (array) $source;
				$exact  = 'exact' === ( $source['comparison'] ?? 'exact' );
				$this->redirect( $exact ? '/' . ltrim( (string) ( $source['pattern'] ?? '' ), '/' ) : (string) ( $source['pattern'] ?? '' ), (string) $row['url_to'], (int) $row['header_code'], 'active' === $row['status'], ! $exact, 'rank-math' );
			}
		}
		foreach ( $this->seo ? array() : (array) get_option( 'wpseo-premium-redirects-base', array() ) as $row ) {
			$origin = (string) ( $row['origin'] ?? '' );
			$regex  = 'regex' === ( $row['format'] ?? '' );
			$this->redirect( $regex ? $origin : '/' . ltrim( $origin, '/' ), '/' . ltrim( (string) ( $row['url'] ?? '' ), '/' ), (int) ( $row['type'] ?? 301 ), true, $regex, 'yoast' );
		}
		foreach ( $read( 'uxstudio_redirects' ) as $row ) {
			if ( ! in_array( (string) ( $row['conditions'] ?? '' ), array( '', '[]', '{}', 'null' ), true ) ) {
				$this->out->note( 'redirect-conditions', 'Redirects with conditions (login, referrer, agent) are left out.', 1 );
				continue;
			}
			$target = (string) $row['target'];
			if ( class_exists( '\UxStudio\Modules\Redirects\Repository' ) && 'regex' !== $row['match_type'] ) {
				$target = \UxStudio\Modules\Redirects\Repository::resolve_target( $row );
			}
			$this->redirect( (string) $row['source'], $target, (int) $row['code'], (bool) (int) $row['enabled'], 'exact' !== $row['match_type'], 'ux-studio' );
		}
	}

	/** Values of ACF options pages. */
	private function options(): void {
		global $wpdb;
		$meta = array();
		foreach ( (array) $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'options\\_%' OR option_name LIKE '\\_options\\_%'", ARRAY_A ) as $row ) {
			$name = (string) $row['option_name'];
			$key  = '_' === $name[0] ? '_' . substr( $name, 9 ) : substr( $name, 8 );
			if ( SiteFields::is_secret( ltrim( $key, '_' ) ) ) {
				$this->out->note( 'secret:options.' . ltrim( $key, '_' ), 'An option that looks like a secret is not exported.' );
				continue;
			}
			$meta[ $key ][] = (string) $row['option_value'];
		}
		// Only fields ACF knows: other options named like this belong to anybody.
		$meta   = array_filter( $meta, static fn( string $key ): bool => isset( $meta[ '_' . ltrim( $key, '_' ) ] ), ARRAY_FILTER_USE_KEY );
		$values = $this->fields->read( 'options', $meta );
		$this->out->json(
			'options',
			array(
				'values' => (object) $values,
				'fields' => (object) ( $this->fields->used['options'] ?? array() ),
			)
		);
	}

	/** Whatever else the site has that does not move. */
	private function remaining(): void {
		global $wpdb;
		$this->out->note( 'design', 'Theme, templates, widgets and plugin functionality do not move: EmDash needs its own templates.' );
		if ( class_exists( '\UxStudio\Core\Bundle\Readiness' ) ) {
			foreach ( \UxStudio\Core\Bundle\Readiness::scan() as $finding ) {
				$this->out->note( 'readiness:' . $finding['id'], ucfirst( $finding['severity'] ) . ': ' . $finding['reason'], $finding['count'] ?? null );
			}
		}
		$plugins = array_map( static fn( string $file ): string => explode( '/', $file )[0], (array) get_option( 'active_plugins', array() ) );
		foreach ( $plugins as $plugin ) {
			$this->out->note( 'plugin:' . $plugin, 'An active plugin: its features do not move unless the report says otherwise.' );
		}
		$tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'wc_orders' ) ) );
		if ( $tables ) {
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders" );
			if ( $count > 0 ) {
				$this->out->note( 'orders', 'Shop orders and customers are not content: they stay on the source.', $count );
			}
		}
	}
}
