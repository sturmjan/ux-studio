<?php
/**
 * "EmDash readiness": what on this site would not survive the move to EmDash.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle;

use UxStudio\Core\Migration\SourceRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Strictly read only: get_option() and SELECT. A `blocker` is a part of the site that stops working after the
 * move and needs a decision first, a `warning` needs manual work or a check. The detection is by plugin folder,
 * shortcode, block namespace and builder post meta, so it can miss a feature that lives only in a theme.
 */
final class Readiness {

	public const BLOCKER = 'blocker';
	public const WARNING = 'warning';

	private const BATCH = 200;

	/** Post types the other findings already cover, or which only hold templates. */
	private const HANDLED_POST_TYPES = array( 'post', 'page', 'attachment', 'product', 'elementor_library' );

	/** Upper bound of posts read; more is reported, never silently skipped. */
	private const MAX_POSTS = 20000;

	/** Category => [severity, why]. */
	private const CATEGORIES = array(
		'shop'         => array( self::BLOCKER, 'EmDash has no shop: products, orders, cart and checkout are not transferred.' ),
		'builder'      => array( self::WARNING, 'Page builder: its layouts do not convert to Portable Text. Pages built with it have to be rebuilt.' ),
		'slider'       => array( self::WARNING, 'Sliders and galleries of this plugin are not transferred; its shortcodes and blocks show nothing.' ),
		'membership'   => array( self::BLOCKER, 'Membership: restricted content would become public or unreachable, and accounts, plans and payments are not transferred.' ),
		'booking'      => array( self::BLOCKER, 'Bookings and reservations have no counterpart: new bookings stop and stored ones are not transferred.' ),
		'events'       => array( self::WARNING, 'Events: the calendar, recurrence and registrations have no counterpart, at most the plain posts move.' ),
		'lms'          => array( self::BLOCKER, 'Online courses: lessons progress, enrolments and quizzes have no counterpart.' ),
		'multilingual' => array( self::BLOCKER, 'Multilingual plugin: the links between translations are not transferred by the bundle or by the WordPress importer. Plan the EmDash locales first.' ),
		'community'    => array( self::BLOCKER, 'Forum or community: topics, profiles and messages have no counterpart.' ),
		'forms'        => array( self::WARNING, 'Forms of this plugin are not in the bundle: recreate them in the EmDash forms module.' ),
		'seo'          => array( self::WARNING, 'Redirects of Yoast SEO Premium are not read by UX1 Studio (their storage could not be verified): export them from Yoast and import the CSV.' ),
	);

	/** Plugin folder => [category, shortcode tags, block namespaces]. */
	private const PLUGINS = array(
		'woocommerce'                              => array( 'shop', array( 'products', 'product', 'woocommerce_cart', 'woocommerce_checkout', 'woocommerce_my_account', 'add_to_cart', 'product_category' ), array( 'woocommerce' ) ),
		'easy-digital-downloads'                   => array( 'shop', array( 'downloads', 'download_checkout', 'purchase_link' ), array( 'edd' ) ),
		'elementor'                                => array( 'builder', array( 'elementor-template' ), array() ),
		'elementor-pro'                            => array( 'builder', array(), array() ),
		'beaver-builder-lite-version'              => array( 'builder', array( 'fl_builder_insert_layout' ), array( 'fl-builder' ) ),
		'siteorigin-panels'                        => array( 'builder', array( 'siteorigin_widget' ), array( 'siteorigin-panels' ) ),
		'js_composer'                              => array( 'builder', array( 'vc_row', 'vc_column', 'vc_column_text' ), array() ),
		'brizy'                                    => array( 'builder', array(), array( 'brizy' ) ),
		'oxygen'                                   => array( 'builder', array(), array() ),
		'revslider'                                => array( 'slider', array( 'rev_slider' ), array() ),
		'layerslider'                              => array( 'slider', array( 'layerslider' ), array() ),
		'ml-slider'                                => array( 'slider', array( 'metaslider' ), array( 'metaslider' ) ),
		'smart-slider-3'                           => array( 'slider', array( 'smartslider3' ), array( 'nextend' ) ),
		'soliloquy-lite'                           => array( 'slider', array( 'soliloquy' ), array() ),
		'paid-memberships-pro'                     => array( 'membership', array( 'membership', 'pmpro_levels', 'pmpro_checkout', 'pmpro_account' ), array( 'pmpro' ) ),
		'memberpress'                              => array( 'membership', array( 'mepr-membership-registration-form' ), array() ),
		'members'                                  => array( 'membership', array( 'members_access' ), array() ),
		'ultimate-member'                          => array( 'membership', array( 'ultimatemember' ), array( 'um-block' ) ),
		'restrict-content'                         => array( 'membership', array( 'restrict', 'register_form' ), array() ),
		'bookly-responsive-appointment-booking-tool' => array( 'booking', array( 'bookly-form' ), array() ),
		'ameliabooking'                            => array( 'booking', array( 'ameliabooking', 'ameliacatalog' ), array( 'amelia' ) ),
		'simply-schedule-appointments'             => array( 'booking', array( 'ssa_booking' ), array( 'ssa' ) ),
		'motopress-hotel-booking-lite'             => array( 'booking', array( 'mphb_search', 'mphb_rooms', 'mphb_availability' ), array( 'motopress-hotel-booking' ) ),
		'booking'                                  => array( 'booking', array( 'booking', 'bookingform' ), array() ),
		'events-manager'                           => array( 'events', array( 'events_list', 'events_calendar' ), array( 'events-manager' ) ),
		'the-events-calendar'                      => array( 'events', array( 'tribe_events' ), array( 'tribe' ) ),
		'learnpress'                               => array( 'lms', array( 'learn_press_profile' ), array( 'learnpress' ) ),
		'tutor'                                    => array( 'lms', array( 'tutor_dashboard' ), array( 'tutor' ) ),
		'sfwd-lms'                                 => array( 'lms', array( 'ld_course_list' ), array( 'learndash' ) ),
		'sitepress-multilingual-cms'               => array( 'multilingual', array( 'wpml_language_switcher' ), array( 'wpml' ) ),
		'polylang'                                 => array( 'multilingual', array(), array( 'polylang' ) ),
		'translatepress-multilingual'              => array( 'multilingual', array( 'language-switcher' ), array() ),
		'gtranslate'                               => array( 'multilingual', array( 'gtranslate' ), array() ),
		'bbpress'                                  => array( 'community', array( 'bbp-forum-index' ), array( 'bbpress' ) ),
		'buddypress'                               => array( 'community', array(), array( 'bp' ) ),
		'contact-form-7'                           => array( 'forms', array( 'contact-form-7', 'contact-form' ), array( 'contact-form-7' ) ),
		'wpforms'                                  => array( 'forms', array( 'wpforms' ), array( 'wpforms' ) ),
		'fluentform'                               => array( 'forms', array( 'fluentform' ), array( 'fluentfom' ) ),
		'gravityforms'                             => array( 'forms', array( 'gravityform' ), array( 'gravityforms' ) ),
		'ninja-forms'                              => array( 'forms', array( 'ninja_form', 'ninja_forms' ), array( 'ninja-forms' ) ),
		'formidable'                               => array( 'forms', array( 'formidable' ), array( 'formidable' ) ),
		'wordpress-seo-premium'                    => array( 'seo', array(), array() ),
	);

	/** Plugin folder of another edition => the id it is reported under. */
	private const ALIASES = array(
		'wpforms-lite' => 'wpforms',
		'polylang-pro' => 'polylang',
	);

	/** Builder id => [post meta key, value it must have (null = any non empty), plugin folder]. */
	private const BUILDER_META = array(
		'elementor'                   => array( '_elementor_edit_mode', 'builder' ),
		'beaver-builder-lite-version' => array( '_fl_builder_enabled', '1' ),
		'siteorigin-panels'           => array( 'panels_data', null ),
	);

	/** Core shortcodes that the WordPress importer does not turn into blocks. */
	private const CORE_SHORTCODES = array( 'gallery', 'caption', 'audio', 'video', 'playlist', 'embed' );

	/** Read the site and evaluate. @return array<int, array<string, mixed>> */
	public static function scan(): array {
		return self::evaluate( self::facts() );
	}

	/**
	 * The findings for a set of facts. Pure, so tests cover it.
	 *
	 * @param array{plugins:string[],theme:string,shortcodes:array<string,int>,blocks:array<string,int>,builders:array<string,int>,unread:int,products?:int,comment_types?:array<string,int>,post_types?:array<string,int>,pending_redirects?:array<string,int>} $facts Facts.
	 * @return array<int, array{id:string,severity:string,reason:string,count?:int}>
	 */
	public static function evaluate( array $facts ): array {
		$out      = array();
		$add      = static function ( string $id, string $severity, string $reason, ?int $count = null ) use ( &$out ): void {
			$entry = array(
				'id'       => mb_substr( $id, 0, 64 ),
				'severity' => $severity,
				'reason'   => mb_substr( $reason, 0, 1000 ),
			);
			if ( null !== $count ) {
				$entry['count'] = $count;
			}
			$out[] = $entry;
		};
		$facts['plugins'] = array_map( static fn( string $folder ): string => self::ALIASES[ $folder ] ?? $folder, $facts['plugins'] );
		$known_tags       = array();
		$known_blocks = array();
		foreach ( self::PLUGINS as $slug => $spec ) {
			list( $category, $tags, $namespaces ) = $spec;
			$used = 0;
			foreach ( $tags as $tag ) {
				$known_tags[ $tag ] = true;
				$used              += (int) ( $facts['shortcodes'][ $tag ] ?? 0 );
			}
			foreach ( $facts['blocks'] as $block => $posts ) {
				if ( in_array( strstr( (string) $block, '/', true ), $namespaces, true ) ) {
					$known_blocks[ $block ] = true;
					$used                  += (int) $posts;
				}
			}
			$built  = (int) ( $facts['builders'][ $slug ] ?? 0 );
			$active = in_array( $slug, $facts['plugins'], true );
			if ( ! $active && ! $used && ! $built ) {
				continue;
			}
			list( $severity, $why ) = self::CATEGORIES[ $category ];
			// A builder or slider really used by the content stops the move until somebody decides.
			if ( ( 'builder' === $category && $built + $used > 0 ) || ( 'slider' === $category && $used > 0 ) ) {
				$severity = self::BLOCKER;
			}
			$state = $active ? 'active' : 'not active, but the content still uses it';
			$count = max( $built, $used );
			$add( $slug, $severity, sprintf( '%s (%s%s). %s', $slug, $state, $count ? ', used in ' . $count . ' places' : '', $why ), $count ? $count : null );
		}

		$products = (int) ( $facts['products'] ?? 0 );
		if ( $products > 0 && in_array( 'woocommerce', $facts['plugins'], true ) ) {
			$add( 'shop-products', self::BLOCKER, 'Products arrive only as plain content: the WordPress importer leaves out hidden meta, so prices, SKU, stock and product galleries are lost.', $products );
		}
		foreach ( $facts['comment_types'] ?? array() as $type => $count ) {
			if ( 'review' === $type ) {
				$add( 'comments:review', self::WARNING, 'The WordPress importer of EmDash does not move product reviews. They are in the ux1-bundle: import them into the ux1-marketing plugin after the products.', (int) $count );
				continue;
			}
			$name = 'review-other' === $type ? 'review (not of an existing product)' : $type;
			$add( 'comments:' . $type, self::BLOCKER, "Comments of type {$name} are not transferred: the WordPress importer exports ordinary comments only.", (int) $count );
		}
		foreach ( $facts['post_types'] ?? array() as $type => $count ) {
			$add( 'post-type:' . $type, self::WARNING, "Custom post type {$type} becomes a collection without a URL pattern or templates: its addresses stop working until you build them.", (int) $count );
		}
		foreach ( $facts['pending_redirects'] ?? array() as $plugin => $count ) {
			$add( 'redirects:' . $plugin, self::WARNING, "Redirect rules found in {$plugin}: check that they were migrated into the UX1 Studio Redirects module (only its rules are in the bundle). If not, run the migration of that plugin, then export again.", (int) $count );
		}

		if ( 'Divi' === $facts['theme'] || (int) ( $facts['shortcodes']['et_pb_section'] ?? 0 ) || self::has_namespace( $facts['blocks'], 'divi' ) ) {
			$add( 'divi', self::BLOCKER, 'Divi theme or builder. ' . self::CATEGORIES['builder'][1], (int) ( $facts['shortcodes']['et_pb_section'] ?? 0 ) );
		}
		$known_tags['et_pb_section'] = true;

		foreach ( $facts['shortcodes'] as $tag => $posts ) {
			$tag = (string) $tag;
			if ( isset( $known_tags[ $tag ] ) || 0 === strpos( $tag, 'et_pb_' ) || 0 === strpos( $tag, 'vc_' ) ) {
				continue;
			}
			$reason = in_array( $tag, self::CORE_SHORTCODES, true )
				? "Shortcode [{$tag}] of WordPress: check how it arrives after the import."
				: ( 0 === strpos( $tag, 'uxstudio_' )
					? "Shortcode [{$tag}] of UX1 Studio does not work in EmDash: replace it."
					: "Shortcode [{$tag}] has nothing that would run it in EmDash: it arrives as text." );
			$add( 'shortcode:' . $tag, self::WARNING, $reason, (int) $posts );
		}
		foreach ( $facts['blocks'] as $block => $posts ) {
			if ( isset( $known_blocks[ $block ] ) || 0 === strpos( (string) $block, 'divi/' ) ) {
				continue;
			}
			$add( 'block:' . $block, self::WARNING, "Plugin block {$block} has no counterpart: its content does not convert.", (int) $posts );
		}
		if ( $facts['unread'] > 0 ) {
			$add( 'content-scan', self::WARNING, 'Too much content: not every post was searched for shortcodes and blocks.', (int) $facts['unread'] );
		}
		usort(
			$out,
			static fn( array $a, array $b ): int => array( self::BLOCKER === $a['severity'] ? 0 : 1, $a['id'] ) <=> array( self::BLOCKER === $b['severity'] ? 0 : 1, $b['id'] )
		);
		return $out;
	}

	/** @param array<string, int> $blocks Block name => posts. */
	private static function has_namespace( array $blocks, string $namespace ): bool {
		foreach ( array_keys( $blocks ) as $block ) {
			if ( 0 === strpos( (string) $block, $namespace . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Shortcode tags and plugin block names in one text. A tag counts only when WordPress knows it, one of the
	 * listed plugins owns it or it is closed by [/tag], so "[sic]" is not reported.
	 *
	 * @param string   $content Post content.
	 * @param string[] $known   Tags that count without a closing tag.
	 * @return array{0:string[],1:string[]} Shortcodes, blocks.
	 */
	public static function parse( string $content, array $known ): array {
		$tags = array();
		if ( preg_match_all( '/(?<!\[)\[([a-zA-Z][\w-]*)(?=[\s\]\/])/', $content, $m ) ) {
			foreach ( array_unique( $m[1] ) as $tag ) {
				if ( in_array( $tag, $known, true ) || 0 === strpos( $tag, 'et_pb_' ) || false !== strpos( $content, '[/' . $tag . ']' ) ) {
					$tags[] = $tag;
				}
			}
		}
		$blocks = array();
		// Core blocks have no namespace in the comment.
		if ( preg_match_all( '#<!--\s+wp:([a-z][a-z0-9-]*/[a-z][a-z0-9-]*)#', $content, $m ) ) {
			$blocks = array_values( array_unique( $m[1] ) );
		}
		return array( $tags, $blocks );
	}

	/** @return array<string, mixed> Facts of this site. */
	private static function facts(): array {
		global $wpdb, $shortcode_tags;
		$active = (array) get_option( 'active_plugins', array() );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$plugins = array_values( array_unique( array_map( static fn( $file ): string => strtolower( (string) strtok( (string) $file, '/' ) ), $active ) ) );

		$known = array_merge( array_keys( (array) $shortcode_tags ), self::CORE_SHORTCODES );
		foreach ( self::PLUGINS as $spec ) {
			$known = array_merge( $known, $spec[1] );
		}

		$where      = "post_status IN ('publish','draft','pending','private','future') AND post_type NOT IN ('revision','nav_menu_item','wpcf7_contact_form','wpforms','flamingo_inbound') AND (post_content LIKE '%[%' OR post_content LIKE '%<!-- wp:%')";
		$shortcodes = array();
		$blocks     = array();
		$after      = 0;
		$read       = 0;
		do {
			$wpdb->last_error = '';
			$rows             = (array) $wpdb->get_results( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID > " . (int) $after . " AND {$where} ORDER BY ID ASC LIMIT " . self::BATCH ); // phpcs:ignore WordPress.DB
			if ( '' !== $wpdb->last_error ) {
				throw new \RuntimeException( 'Database read failed: ' . $wpdb->last_error );
			}
			foreach ( $rows as $row ) {
				$after = (int) $row->ID;
				++$read;
				list( $tags, $names ) = self::parse( (string) $row->post_content, $known );
				foreach ( $tags as $tag ) {
					$shortcodes[ $tag ] = ( $shortcodes[ $tag ] ?? 0 ) + 1;
				}
				foreach ( $names as $name ) {
					$blocks[ $name ] = ( $blocks[ $name ] ?? 0 ) + 1;
				}
			}
		} while ( count( $rows ) === self::BATCH && $read < self::MAX_POSTS );
		$unread = $read >= self::MAX_POSTS ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID > " . (int) $after . " AND {$where}" ) : 0; // phpcs:ignore WordPress.DB

		$builders = array();
		foreach ( self::BUILDER_META as $slug => list( $key, $value ) ) {
			$sql = "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type <> 'revision' AND p.post_status IN ('publish','draft','pending','private','future') AND m.meta_key = %s";
			$builders[ $slug ] = (int) $wpdb->get_var( null === $value ? $wpdb->prepare( $sql . " AND m.meta_value <> ''", $key ) : $wpdb->prepare( $sql . ' AND m.meta_value = %s', $key, $value ) ); // phpcs:ignore WordPress.DB
		}

		$post_types = array();
		foreach ( get_post_types( array( 'public' => true, '_builtin' => false ) ) as $type ) {
			if ( in_array( $type, self::HANDLED_POST_TYPES, true ) ) {
				continue;
			}
			$count = self::count_posts_of( (string) $type );
			if ( $count > 0 ) {
				$post_types[ (string) $type ] = $count;
			}
		}

		return array(
			'products'          => self::count_posts_of( 'product' ),
			'comment_types'     => self::other_comments(),
			'post_types'        => $post_types,
			'pending_redirects' => self::pending_redirects(),
			'plugins'    => $plugins,
			'theme'      => (string) get_option( 'template', '' ),
			'shortcodes' => $shortcodes,
			'blocks'     => $blocks,
			'builders'   => $builders,
			'unread'     => $unread,
		);
	}

	private static function count_posts_of( string $type ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','draft','pending','private','future')", $type ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Comments the WordPress importer of EmDash leaves behind: every type but plain comments and shop order notes.
	 *
	 * @return array<string, int>
	 */
	private static function other_comments(): array {
		global $wpdb;
		// Only reviews of existing products travel in the bundle; the others are named apart.
		$rows = (array) $wpdb->get_results( "SELECT CASE WHEN c.comment_type = 'review' AND (p.post_type <> 'product' OR p.post_status IN ('trash','auto-draft')) THEN 'review-other' ELSE c.comment_type END AS t, COUNT(*) AS n FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE c.comment_approved IN ('0','1') AND c.comment_type NOT IN ('','comment','order_note','pingback','trackback','action_log','webhook_delivery') GROUP BY t" ); // phpcs:ignore WordPress.DB
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row->t ] = (int) $row->n;
		}
		return $out;
	}

	/**
	 * Redirect rules found in other plugins. Reported even when UX1 Studio has rules of its own: those say nothing
	 * about whether the rules of a particular plugin were migrated.
	 *
	 * @return array<string, int>
	 */
	private static function pending_redirects(): array {
		$out = array();
		foreach ( array( 'redirection', 'safe-redirect-manager', 'simple-301-redirects', '301-redirects', 'seo-by-rank-math' ) as $slug ) {
			$source = SourceRegistry::get( $slug );
			if ( ! $source || 'absent' === $source->detect()['status'] ) {
				continue;
			}
			// Only the total: the other rows of the plan are subsets of it (turned off, regular expressions, 410).
			$count = (int) ( array_column( (array) ( $source->plan()['data'] ?? array() ), 'count', 'key' )['redirect'] ?? 0 );
			if ( $count > 0 ) {
				$out[ $slug ] = $count;
			}
		}
		return $out;
	}
}
