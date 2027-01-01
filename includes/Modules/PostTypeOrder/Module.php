<?php
/**
 * Post Type Order module (ported from the legacy free + pro modules, merged).
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\PostTypeOrder;

use UxStudio\Modules\BaseModule;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Drag-and-drop ordering for the configured post types in the admin list tables.
 * New posts get the next menu_order; the list is sorted by menu_order and the
 * new order is persisted through a REST endpoint. Dragging only rearranges the
 * rows that are on screen: they are written back into the places they already
 * hold in the whole list, so a filtered or paginated view cannot push its rows
 * to the top. WooCommerce products are left to the native WooCommerce sorting.
 */
final class Module extends BaseModule {

	/**
	 * Post types that can never be reordered.
	 *
	 * @var string[]
	 */
	private array $excluded_post_types = self::DEFAULT_EXCLUDED;

	/** Post types that are never offered, before the `ux_studio/post_order/excluded_post_types` filter. */
	public const DEFAULT_EXCLUDED = array(
		'attachment',
		'elementor_library',
		'e-landing-page',
		'sfwd-courses',
	);

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		$this->excluded_post_types = apply_filters( 'ux_studio/post_order/excluded_post_types', $this->excluded_post_types );

		add_action( 'wp_insert_post', array( $this, 'handle_post_created' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'current_screen', array( $this, 'handle_post_list_redirect' ) );
		add_action( 'admin_init', array( $this, 'register_order_column' ) );
		add_filter( 'posts_orderby', array( $this, 'stable_list_order' ), 20, 2 );
	}

	/**
	 * Register the module REST controller.
	 */
	public function register_rest_routes(): void {
		( new RestController( $this ) )->register_routes();
	}

	/**
	 * REST controller class.
	 */
	public function rest_controller(): ?string {
		return RestController::class;
	}

	/**
	 * Capability required to manage this module.
	 */
	public function capability(): string {
		return 'edit_others_posts';
	}

	/* ---------------------------------------------------------------------
	 * Assets
	 * ------------------------------------------------------------------- */

	/**
	 * Enqueue the sortable script + styles on enabled list tables.
	 */
	public function enqueue_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'edit' !== $screen->base || ! $this->is_enabled_post_type( $screen->post_type ) || ! $this->is_sortable_view( $screen->post_type ) ) {
			return;
		}

		$base = UXSTUDIO_URL . 'includes/Modules/PostTypeOrder/assets/';
		$ver  = defined( 'UXSTUDIO_VERSION' ) ? UXSTUDIO_VERSION : false;

		wp_enqueue_style( 'uxstudio-post-order', $base . 'post-type-order.css', array(), $ver );
		wp_enqueue_script( 'uxstudio-post-order', $base . 'post-type-order.js', array( 'jquery-ui-sortable' ), $ver, true );

		wp_localize_script(
			'uxstudio-post-order',
			'uxStudioPostOrder',
			array(
				'restUrl'   => rest_url( 'uxstudio/v1' ),
				'restNonce' => wp_create_nonce( 'wp_rest' ),
				'i18n'      => array(
					'updating' => __( 'Updating order...', 'ux-studio' ),
					'saved'    => __( 'Order saved.', 'ux-studio' ),
					'failed'   => __( 'Failed to update post order. Please try again.', 'ux-studio' ),
					'move'     => __( 'Drag to reorder', 'ux-studio' ),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * List ordering (admin)
	 * ------------------------------------------------------------------- */

	/**
	 * Force the list table to sort by menu_order for enabled non-page types.
	 */
	public function handle_post_list_redirect(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'edit' !== $screen->base || ! $this->is_enabled_post_type( $screen->post_type ) ) {
			return;
		}

		// Pages have a natural hierarchical order already.
		if ( 'page' === $screen->post_type ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_REQUEST['orderby'] ) ) {
			$this->redirect_to_ordered_view();
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Redirect to the current list with orderby=menu_order applied.
	 */
	private function redirect_to_ordered_view(): void {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$parsed      = wp_parse_url( $request_uri );
		$query       = $parsed['query'] ?? '';
		$order       = http_build_query(
			array(
				'orderby' => 'menu_order',
				'order'   => 'asc',
			)
		);

		$new_query = $query ? $query . '&' . $order : $order;
		$redirect  = ( $parsed['path'] ?? '' ) . '?' . $new_query;

		wp_safe_redirect( $redirect, 302 );
		exit;
	}

	/**
	 * Whether the current list shows rows in menu_order, so dragging is meaningful.
	 *
	 * @param string $post_type Post type.
	 */
	private function is_sortable_view( string $post_type ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_REQUEST['orderby'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['orderby'] ) ) : '';
		$order   = isset( $_REQUEST['order'] ) ? strtolower( sanitize_key( wp_unslash( $_REQUEST['order'] ) ) ) : 'asc';
		$status  = isset( $_REQUEST['post_status'] ) ? sanitize_key( wp_unslash( $_REQUEST['post_status'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Trashed posts have no place in the order.
		if ( 'trash' === $status ) {
			return false;
		}

		if ( '' === $orderby ) {
			// Hierarchical lists are sorted by "menu_order title" by WordPress itself.
			return is_post_type_hierarchical( $post_type );
		}

		return in_array( $orderby, array( 'menu_order', 'menu_order title' ), true ) && 'desc' !== $order;
	}

	/**
	 * Give rows with the same menu_order a fixed order, the same one reorder_items() uses.
	 *
	 * @param string    $orderby SQL ORDER BY clause.
	 * @param \WP_Query $query   Query.
	 */
	public function stable_list_order( $orderby, $query ) {
		global $wpdb;

		if ( ! is_admin() || ! $query->is_main_query() || 'menu_order' !== $query->get( 'orderby' ) ) {
			return $orderby;
		}
		$post_type = (string) ( is_array( $query->get( 'post_type' ) ) ? '' : $query->get( 'post_type' ) );
		if ( '' === $post_type || ! $this->is_enabled_post_type( $post_type ) ) {
			return $orderby;
		}

		$direction = 'DESC' === strtoupper( (string) $query->get( 'order' ) ) ? 'DESC' : 'ASC';
		$ties      = is_post_type_hierarchical( $post_type )
			? "{$wpdb->posts}.post_title ASC, {$wpdb->posts}.ID ASC"
			: "{$wpdb->posts}.post_date DESC, {$wpdb->posts}.ID DESC";

		return "{$wpdb->posts}.menu_order {$direction}, {$ties}";
	}

	/* ---------------------------------------------------------------------
	 * Optional "Order" column
	 * ------------------------------------------------------------------- */

	/**
	 * Add the sortable "Order" column to the enabled list tables.
	 */
	public function register_order_column(): void {
		if ( ! $this->settings->get( 'show_order_column', false ) ) {
			return;
		}

		foreach ( (array) $this->settings->get( 'post_types', array() ) as $post_type ) {
			if ( ! $this->is_enabled_post_type( (string) $post_type ) ) {
				continue;
			}
			// Screen filter: themes replace the whole column set there (WoodMart slides).
			add_filter( "manage_edit-{$post_type}_columns", array( $this, 'add_order_column' ), 100 );
			add_action( "manage_{$post_type}_posts_custom_column", array( $this, 'render_order_column' ), 10, 2 );
			add_filter( "manage_edit-{$post_type}_sortable_columns", array( $this, 'sortable_order_column' ) );
		}
	}

	/**
	 * Column header.
	 *
	 * @param array $columns List table columns.
	 */
	public function add_order_column( $columns ) {
		$columns['uxstudio_order'] = _x( 'Order', 'list table column', 'ux-studio' );
		return $columns;
	}

	/**
	 * Column cell.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Post ID.
	 */
	public function render_order_column( $column, $post_id ): void {
		if ( 'uxstudio_order' === $column ) {
			echo (int) get_post_field( 'menu_order', $post_id );
		}
	}

	/**
	 * Make the column sortable (WordPress handles orderby=menu_order itself).
	 *
	 * @param array $columns Sortable columns.
	 */
	public function sortable_order_column( $columns ) {
		$columns['uxstudio_order'] = array( 'menu_order', false );
		return $columns;
	}

	/**
	 * Give newly created posts the next menu_order value.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @param bool     $update  Whether this is an update.
	 */
	public function handle_post_created( $post_id, $post, $update ): void {
		if ( $update || ! $this->is_enabled_post_type( $post->post_type ) || 0 !== (int) $post->menu_order ) {
			return;
		}

		$max = $this->get_max_menu_order( $post->post_type );

		wp_update_post(
			array(
				'ID'         => $post_id,
				'menu_order' => $max + 1,
			),
			false,
			false
		);
	}

	/**
	 * Highest menu_order currently used by a post type.
	 *
	 * @param string $post_type Post type.
	 */
	private function get_max_menu_order( string $post_type ): int {
		$posts = get_posts(
			array(
				'post_type'   => $post_type,
				'post_status' => array( 'publish', 'pending', 'draft', 'future', 'private' ),
				'numberposts' => 1,
				'orderby'     => 'menu_order',
				'order'       => 'DESC',
				'fields'      => 'ids',
			)
		);

		if ( empty( $posts ) ) {
			return 0;
		}

		$top = get_post( $posts[0] );
		return $top ? (int) $top->menu_order : 0;
	}

	/* ---------------------------------------------------------------------
	 * Reorder (called by the REST controller)
	 * ------------------------------------------------------------------- */

	/**
	 * Persist a new order for a set of posts.
	 *
	 * @param array $items List of { id, order }.
	 * @return array|WP_Error
	 */
	public function reorder_items( array $items ) {
		global $wpdb;

		$results = array(
			'updated'         => array(),
			'order'           => array(),
			'errors'          => array(),
			'post_type'       => null,
			'post_type_label' => null,
		);

		$post_type = null;
		$posts     = array();

		usort(
			$items,
			static function ( $a, $b ) {
				return (int) $a['order'] <=> (int) $b['order'];
			}
		);

		foreach ( $items as $item ) {
			$id    = (int) $item['id'];
			$order = (int) $item['order'];
			$post  = get_post( $id );

			if ( ! $post ) {
				return new WP_Error( 'uxstudio_post_not_found', sprintf( /* translators: %d: post id */ __( 'Post %d not found.', 'ux-studio' ), $id ), array( 'status' => 400 ) );
			}
			if ( ! $this->is_enabled_post_type( $post->post_type ) ) {
				return new WP_Error( 'uxstudio_post_type_unsupported', __( 'Post type not supported.', 'ux-studio' ), array( 'status' => 400 ) );
			}
			if ( ! current_user_can( 'edit_post', $id ) ) {
				return new WP_Error( 'uxstudio_forbidden', __( 'You are not allowed to edit one of these posts.', 'ux-studio' ), array( 'status' => 403 ) );
			}

			if ( null === $post_type ) {
				$post_type    = $post->post_type;
				$type_object  = get_post_type_object( $post_type );
				$results['post_type']       = $post_type;
				$results['post_type_label'] = $type_object ? $type_object->labels->singular_name : $post_type;
			} elseif ( $post_type !== $post->post_type ) {
				return new WP_Error( 'uxstudio_mixed_types', __( 'Cannot reorder posts of different types together.', 'ux-studio' ), array( 'status' => 400 ) );
			}

			$posts[] = array(
				'post'  => $post,
				'order' => $order,
			);
		}

		// For hierarchical types, children must not appear before their parent.
		if ( $post_type && is_post_type_hierarchical( $post_type ) ) {
			$error = $this->validate_hierarchical_order( $posts );
			if ( is_wp_error( $error ) ) {
				return $error;
			}
		}

		$visible = array();
		foreach ( $posts as $entry ) {
			$visible[] = (int) $entry['post']->ID;
		}

		$ties = is_post_type_hierarchical( $post_type ) ? 'post_title ASC, ID ASC' : 'post_date DESC, ID DESC';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $ties is one of two literals.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, menu_order FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft') ORDER BY menu_order ASC, {$ties}", $post_type ) );

		$current = array();
		foreach ( (array) $rows as $row ) {
			$current[ (int) $row->ID ] = (int) $row->menu_order;
		}

		$merged = self::merge_order( array_keys( $current ), $visible );
		if ( null === $merged ) {
			return new WP_Error( 'uxstudio_stale_list', __( 'The list has changed. Reload the page and try again.', 'ux-studio' ), array( 'status' => 409 ) );
		}

		$changed = 0;
		foreach ( $merged as $index => $id ) {
			$order = $index + 1;
			if ( $current[ $id ] !== $order ) {
				// Parameterised update of menu_order only (post dates stay as they were).
				if ( false === $wpdb->update( $wpdb->posts, array( 'menu_order' => $order ), array( 'ID' => $id ), array( '%d' ), array( '%d' ) ) ) {
					$results['errors'][] = array(
						'id'      => $id,
						'message' => __( 'Database update failed.', 'ux-studio' ),
					);
					continue;
				}
				clean_post_cache( $id );
				++$changed;
				$results['updated'][] = $id;
			}
			if ( in_array( $id, $visible, true ) ) {
				$results['order'][ $id ] = $order;
			}
		}

		if ( $changed ) {
			$this->purge_page_cache( $post_type, $results['updated'] );
		}

		return $results;
	}

	/**
	 * Put the visible rows, in their new order, into the places they hold in the whole list.
	 *
	 * @param int[] $all     Every ID of the post type in current order.
	 * @param int[] $visible IDs from the screen in the new order.
	 * @return int[]|null New full order, or null when the screen does not match the list.
	 */
	public static function merge_order( array $all, array $visible ): ?array {
		$all   = array_values( $all );
		$slots = array_keys( array_intersect( $all, $visible ) );
		if ( count( $slots ) !== count( $visible ) || count( array_unique( $visible ) ) !== count( $visible ) ) {
			return null;
		}

		$visible = array_values( $visible );
		foreach ( $slots as $i => $slot ) {
			$all[ $slot ] = $visible[ $i ];
		}
		return $all;
	}

	/**
	 * Cached pages would keep showing the old order.
	 *
	 * Purges only what the new order changes (the moved posts, their term and post type archives, the home
	 * page), never the whole site. A full LiteSpeed purge also empties the object cache, opcache and the
	 * optimised CSS/JS, so on a busy shop every single drag left the whole site cold.
	 *
	 * @param string $post_type Post type.
	 * @param int[]  $ids       IDs of the posts whose order changed.
	 */
	private function purge_page_cache( string $post_type, array $ids = array() ): void {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) ), 0, 100 );

		if ( has_action( 'litespeed_purge_post' ) ) {
			$terms = array();
			foreach ( $ids as $id ) {
				do_action( 'litespeed_purge_post', $id );
				foreach ( get_object_taxonomies( $post_type ) as $taxonomy ) {
					$found = wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'ids' ) );
					if ( ! is_wp_error( $found ) ) {
						$terms = array_merge( $terms, $found );
					}
				}
			}
			foreach ( array_unique( array_map( 'intval', $terms ) ) as $term_id ) {
				do_action( 'litespeed_purge', 'T.' . $term_id );
			}
			do_action( 'litespeed_purge_posttype', $post_type );
			do_action( 'litespeed_purge', 'H' );
			do_action( 'litespeed_purge', 'F' );
		}

		if ( function_exists( 'rocket_clean_post' ) ) {
			foreach ( $ids as $id ) {
				rocket_clean_post( $id );
			}
			if ( function_exists( 'rocket_clean_home' ) ) {
				rocket_clean_home();
			}
		} elseif ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}

		do_action( 'ux_studio/post_order/reordered', $post_type, $ids );
	}

	/**
	 * Validate parent/child ordering for hierarchical post types.
	 *
	 * @param array $posts Ordered post entries.
	 * @return true|WP_Error
	 */
	private function validate_hierarchical_order( array $posts ) {
		$positions = array();
		foreach ( $posts as $index => $entry ) {
			$positions[ (int) $entry['post']->ID ] = $index;
		}

		foreach ( $posts as $index => $entry ) {
			$parent_id = (int) $entry['post']->post_parent;
			if ( $parent_id <= 0 || ! isset( $positions[ $parent_id ] ) ) {
				continue;
			}
			if ( $index <= $positions[ $parent_id ] ) {
				return new WP_Error(
					'uxstudio_invalid_hierarchy',
					__( 'Invalid hierarchy: child items cannot appear before their parent items.', 'ux-studio' ),
					array( 'status' => 400 )
				);
			}
		}

		return true;
	}

	/* ---------------------------------------------------------------------
	 * Helpers + settings
	 * ------------------------------------------------------------------- */

	/**
	 * Whether ordering is enabled for a post type.
	 *
	 * @param string $post_type Post type.
	 */
	private function is_enabled_post_type( string $post_type ): bool {
		if ( in_array( $post_type, $this->excluded_post_types, true ) || self::is_woocommerce_product( $post_type ) ) {
			return false;
		}
		$types = (array) $this->settings->get( 'post_types', array() );
		return in_array( $post_type, $types, true );
	}

	/**
	 * WooCommerce sorts its products itself; a second drag and drop on that list would clash.
	 *
	 * @param string $post_type Post type.
	 */
	private static function is_woocommerce_product( string $post_type ): bool {
		return 'product' === $post_type && class_exists( 'WooCommerce', false );
	}

	/**
	 * Settings schema for the generic renderer.
	 */
	public function settings_schema(): array {
		return array(
			array(
				'key'     => 'post_types',
				'type'    => 'multiselect',
				'label'   => __( 'Post types', 'ux-studio' ),
				'help'    => __( 'Enable drag-and-drop ordering for these post types.', 'ux-studio' ),
				'options' => $this->get_post_type_options(),
				'default' => array( 'post', 'page' ),
			),
			array(
				'key'     => 'show_order_column',
				'type'    => 'toggle',
				'label'   => __( 'Show the Order column', 'ux-studio' ),
				'help'    => __( 'Adds a column with the order number to the enabled post types. Click its header to sort the list by it and drag the rows. WooCommerce products keep their own sorting.', 'ux-studio' ),
				'default' => false,
			),
		);
	}

	/**
	 * Public post types available for selection.
	 *
	 * @return array<string, string>
	 */
	private function get_post_type_options(): array {
		return self::selectable_post_types( $this->excluded_post_types );
	}

	/**
	 * Post types the module can order: public ones except the excluded.
	 *
	 * @param string[]|null $excluded Excluded types (null = the defaults after the filter).
	 * @return array<string, string> Slug => label.
	 */
	public static function selectable_post_types( ?array $excluded = null ): array {
		$excluded = $excluded ?? (array) apply_filters( 'ux_studio/post_order/excluded_post_types', self::DEFAULT_EXCLUDED );
		$options  = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type ) {
			if ( in_array( $post_type->name, $excluded, true ) || self::is_woocommerce_product( $post_type->name ) ) {
				continue;
			}
			$options[ $post_type->name ] = $post_type->label;
		}
		return $options;
	}
}
