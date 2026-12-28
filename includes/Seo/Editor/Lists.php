<?php
/**
 * SEO columns, filters, sorting, quick edit and bulk actions of the list screens.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

use UxStudio\Seo\Context;
use UxStudio\Seo\Index;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Values come from the meta WordPress has already primed for the list, so a screen of 100 rows costs no extra
 * query per row. Sorting and filtering join the index table, which holds published content only.
 */
final class Lists {

	/** orderby value => index column. */
	private const SORT = array(
		'uxs_seo_score'  => 'score',
		'uxs_seo_robots' => 'noindex',
		'uxs_seo_title'  => 'has_title',
		'uxs_seo_desc'   => 'has_description',
	);

	private const LOW_SCORE = 50;

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'hooks' ) );
		add_action( 'save_post', array( self::class, 'quick_save' ), 11 );
	}

	public static function hooks(): void {
		if ( ! array_filter( Access::sections() ) ) {
			return;
		}
		foreach ( Objects::post_types() as $type ) {
			add_filter( "manage_{$type}_posts_columns", array( self::class, 'columns' ) );
			add_action( "manage_{$type}_posts_custom_column", array( self::class, 'post_column' ), 10, 2 );
			add_filter( "manage_edit-{$type}_sortable_columns", array( self::class, 'sortable' ) );
			add_filter( "bulk_actions-edit-{$type}", array( self::class, 'bulk_actions' ) );
			add_filter( "handle_bulk_actions-edit-{$type}", array( self::class, 'bulk_posts' ), 10, 3 );
		}
		foreach ( Objects::taxonomies() as $taxonomy ) {
			add_filter( "manage_edit-{$taxonomy}_columns", array( self::class, 'columns' ) );
			add_filter( "manage_{$taxonomy}_custom_column", array( self::class, 'term_column' ), 10, 3 );
			add_filter( "manage_edit-{$taxonomy}_sortable_columns", array( self::class, 'sortable' ) );
			add_filter( "bulk_actions-edit-{$taxonomy}", array( self::class, 'bulk_actions' ) );
			add_filter( "handle_bulk_actions-edit-{$taxonomy}", array( self::class, 'bulk_terms' ), 10, 3 );
		}
		add_filter( 'default_hidden_columns', array( self::class, 'hidden' ) );
		add_action( 'restrict_manage_posts', array( self::class, 'filter_select' ) );
		add_filter( 'posts_clauses', array( self::class, 'post_clauses' ), 10, 2 );
		add_filter( 'terms_clauses', array( self::class, 'term_clauses' ), 10, 3 );
		add_action( 'quick_edit_custom_box', array( self::class, 'quick_box' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'quick_script' ) );
		add_filter( 'removable_query_args', static fn ( $args ) => array_merge( $args, array( 'uxs_seo_changed' ) ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	public static function columns( $columns ): array {
		return (array) $columns + array(
			'uxs_seo_score'   => __( 'SEO score', 'ux-studio' ),
			'uxs_seo_title'   => __( 'SEO title', 'ux-studio' ),
			'uxs_seo_desc'    => __( 'SEO description', 'ux-studio' ),
			'uxs_seo_robots'  => __( 'Indexing', 'ux-studio' ),
			'uxs_seo_keyword' => __( 'Focus keyword', 'ux-studio' ),
		);
	}

	public static function hidden( $hidden ): array {
		return array_merge( (array) $hidden, array( 'uxs_seo_desc', 'uxs_seo_keyword' ) );
	}

	public static function sortable( $columns ): array {
		foreach ( array_keys( self::SORT ) as $key ) {
			$columns[ $key ] = $key;
		}
		return $columns;
	}

	public static function post_column( $column, $post_id ): void {
		if ( str_starts_with( (string) $column, 'uxs_seo_' ) ) {
			echo self::cell( (string) $column, 'post', (int) $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in cell().
		}
	}

	public static function term_column( $content, $column, $term_id ) {
		return str_starts_with( (string) $column, 'uxs_seo_' ) ? self::cell( (string) $column, 'term', (int) $term_id ) : $content;
	}

	/** Escaped HTML of one cell. */
	private static function cell( string $column, string $type, int $id ): string {
		static $resolvers = array();
		$key      = $type . ':' . $id;
		$meta     = Meta::get( $type, $id );
		$resolver = $resolvers[ $key ] ??= new Resolver( 'post' === $type ? Context::for_post( $id ) : Context::for_term( $id ) );
		switch ( $column ) {
			case 'uxs_seo_score':
				$score = (int) $meta['score'];
				$color = $score >= 80 ? '#15803d' : ( $score >= 50 ? '#b45309' : '#b91c1c' );
				return $score ? '<strong style="color:' . $color . '">' . $score . '</strong>' : '<span aria-hidden="true">-</span>';
			case 'uxs_seo_title':
			case 'uxs_seo_desc':
				$field = 'uxs_seo_title' === $column ? 'title' : 'description';
				$text  = 'title' === $field ? $resolver->title() : $resolver->description();
				$html  = esc_html( wp_html_excerpt( $text, 90, '…' ) );
				if ( '' === $meta[ $field ] ) {
					$html = '<span style="opacity:.65" title="' . esc_attr__( 'From the template', 'ux-studio' ) . '">' . $html . '</span>';
				}
				if ( 'title' === $field && 'post' === $type ) {
					$index = $meta['robots']['index'];
					$html .= sprintf(
						'<span class="uxs-seo-inline" hidden data-title="%s" data-description="%s" data-index="%s"></span>',
						esc_attr( $meta['title'] ),
						esc_attr( $meta['description'] ),
						null === $index ? '' : ( $index ? '1' : '0' )
					);
				}
				return $html;
			case 'uxs_seo_robots':
				return $resolver->robots()['index'] ? esc_html__( 'Index', 'ux-studio' ) : '<strong style="color:#b45309">' . esc_html__( 'Noindex', 'ux-studio' ) . '</strong>';
			case 'uxs_seo_keyword':
				return esc_html( (string) ( $meta['keywords'][0] ?? '-' ) );
		}
		return '';
	}

	public static function filter_select( $post_type ): void {
		if ( ! in_array( $post_type, Objects::post_types(), true ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		$current = isset( $_GET['uxs_seo'] ) ? sanitize_key( wp_unslash( $_GET['uxs_seo'] ) ) : '';
		echo '<label class="screen-reader-text" for="uxs-seo-filter">' . esc_html__( 'Filter by SEO', 'ux-studio' ) . '</label><select name="uxs_seo" id="uxs-seo-filter">';
		foreach ( self::filters() as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $current, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/** @return array<string, string> */
	private static function filters(): array {
		return array(
			''                    => __( 'All SEO states', 'ux-studio' ),
			'missing_title'       => __( 'Title from the template', 'ux-studio' ),
			'missing_description' => __( 'Description from the template', 'ux-studio' ),
			'noindex'             => __( 'Hidden from search engines', 'ux-studio' ),
			'low_score'           => __( 'Low score', 'ux-studio' ),
			'no_score'            => __( 'Not scored yet', 'ux-studio' ),
		);
	}

	/** SQL condition on the index alias `uxsi`, '' for an unknown filter. */
	public static function condition( string $filter ): string {
		return array(
			'missing_title'       => 'uxsi.has_title = 0',
			'missing_description' => 'uxsi.has_description = 0',
			'noindex'             => 'uxsi.noindex = 1',
			'low_score'           => 'uxsi.score > 0 AND uxsi.score < ' . self::LOW_SCORE,
			'no_score'            => 'uxsi.score = 0',
		)[ $filter ] ?? '';
	}

	public static function post_clauses( $clauses, $query ) {
		if ( ! $query->is_main_query() ) {
			return $clauses;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		$filter  = self::condition( isset( $_GET['uxs_seo'] ) ? sanitize_key( wp_unslash( $_GET['uxs_seo'] ) ) : '' );
		$orderby = $query->get( 'orderby' );
		$sort    = is_string( $orderby ) ? ( self::SORT[ $orderby ] ?? '' ) : '';
		if ( '' === $filter && '' === $sort ) {
			return $clauses;
		}
		global $wpdb;
		Index::ensure();
		$join              = '' !== $filter ? 'INNER' : 'LEFT';
		$clauses['join']  .= " {$join} JOIN {$wpdb->prefix}uxstudio_seo_index uxsi ON uxsi.object_type = 'post' AND uxsi.object_id = {$wpdb->posts}.ID";
		$clauses['where'] .= '' !== $filter ? " AND {$filter}" : '';
		if ( '' !== $sort ) {
			$order              = 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC';
			$clauses['orderby'] = "uxsi.{$sort} {$order}, {$wpdb->posts}.ID DESC";
		}
		return $clauses;
	}

	public static function term_clauses( $clauses, $taxonomies, $args ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list sorting.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		$screen  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! isset( self::SORT[ $orderby ] ) || ! $screen || 'edit-tags' !== $screen->base || 'count' === ( $args['fields'] ?? '' ) ) {
			return $clauses;
		}
		global $wpdb;
		Index::ensure();
		$clauses['join']   .= " LEFT JOIN {$wpdb->prefix}uxstudio_seo_index uxsi ON uxsi.object_type = 'term' AND uxsi.object_id = t.term_id";
		$clauses['orderby'] = 'ORDER BY uxsi.' . self::SORT[ $orderby ];
		return $clauses;
	}

	public static function quick_box( $column, $post_type ): void {
		if ( 'uxs_seo_title' !== $column || ! in_array( $post_type, Objects::post_types(), true ) ) {
			return;
		}
		$sections = Access::sections();
		echo '<fieldset class="inline-edit-col-left"><div class="inline-edit-col">';
		if ( $sections['general'] ) {
			echo '<label><span class="title">' . esc_html__( 'SEO title', 'ux-studio' ) . '</span><span class="input-text-wrap"><input type="text" name="uxs_seo_title" value=""></span></label>';
			echo '<label><span class="title">' . esc_html__( 'SEO description', 'ux-studio' ) . '</span><span class="input-text-wrap"><textarea name="uxs_seo_description" rows="2"></textarea></span></label>';
		}
		if ( $sections['advanced'] ) {
			echo '<label><span class="title">' . esc_html__( 'Indexing', 'ux-studio' ) . '</span><select name="uxs_seo_index"><option value="">' . esc_html__( 'From the template', 'ux-studio' ) . '</option><option value="1">' . esc_html__( 'Index', 'ux-studio' ) . '</option><option value="0">' . esc_html__( 'Noindex', 'ux-studio' ) . '</option></select></label>';
		}
		echo '</div></fieldset>';
	}

	public static function quick_script( $hook ): void {
		if ( 'edit.php' !== $hook ) {
			return;
		}
		wp_add_inline_script(
			'inline-edit-post',
			'(function($){if(!window.inlineEditPost){return;}var edit=inlineEditPost.edit;inlineEditPost.edit=function(id){edit.apply(this,arguments);var n=typeof id==="object"?this.getId(id):id;var s=$("#post-"+n+" .uxs-seo-inline");var r=$("#edit-"+n);'
			. 'if(!s.length){r.find("[name^=uxs_seo_]").closest("label").remove();return;}'
			. 'r.find("[name=uxs_seo_title]").val(s.attr("data-title"));r.find("[name=uxs_seo_description]").val(s.attr("data-description"));r.find("[name=uxs_seo_index]").val(s.attr("data-index"));};})(jQuery);'
		);
	}

	public static function quick_save( $post_id ): void {
		if ( ! isset( $_POST['_inline_edit'] ) || ( ! isset( $_POST['uxs_seo_title'] ) && ! isset( $_POST['uxs_seo_index'] ) )
			|| ! isset( $_POST['post_ID'] ) || (int) $_POST['post_ID'] !== (int) $post_id
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_inline_edit'] ) ), 'inlineeditnonce' )
			|| wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$patch = array();
		foreach ( array( 'title', 'description' ) as $key ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised in Meta.
			if ( isset( $_POST[ 'uxs_seo_' . $key ] ) ) {
				$patch[ $key ] = (string) wp_unslash( $_POST[ 'uxs_seo_' . $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}
		if ( isset( $_POST['uxs_seo_index'] ) ) {
			$index           = sanitize_key( wp_unslash( $_POST['uxs_seo_index'] ) );
			$patch['robots'] = array( 'index' => '' === $index ? null : '1' === $index );
		}
		Saving::apply( 'post', (int) $post_id, $patch );
	}

	public static function bulk_actions( $actions ): array {
		$sections = Access::sections();
		if ( $sections['advanced'] ) {
			$actions['uxs_seo_index']   = __( 'SEO: allow indexing', 'ux-studio' );
			$actions['uxs_seo_noindex'] = __( 'SEO: set noindex', 'ux-studio' );
			$actions['uxs_seo_inherit'] = __( 'SEO: indexing from the template', 'ux-studio' );
		}
		if ( $sections['general'] ) {
			$actions['uxs_seo_clear_title']       = __( 'SEO: use the template title', 'ux-studio' );
			$actions['uxs_seo_clear_description'] = __( 'SEO: use the template description', 'ux-studio' );
		}
		return (array) $actions;
	}

	/** Patch of a bulk action, null for actions of others. */
	public static function bulk_patch( string $action ): ?array {
		return array(
			'uxs_seo_index'             => array( 'robots' => array( 'index' => true ) ),
			'uxs_seo_noindex'           => array( 'robots' => array( 'index' => false ) ),
			'uxs_seo_inherit'           => array( 'robots' => array( 'index' => null ) ),
			'uxs_seo_clear_title'       => array( 'title' => null ),
			'uxs_seo_clear_description' => array( 'description' => null ),
		)[ $action ] ?? null;
	}

	public static function bulk_posts( $redirect, $action, $ids ) {
		return self::bulk( $redirect, (string) $action, (array) $ids, 'post' );
	}

	public static function bulk_terms( $redirect, $action, $ids ) {
		return self::bulk( $redirect, (string) $action, (array) $ids, 'term' );
	}

	/** WordPress has verified the nonce of the list form before this filter runs. */
	private static function bulk( $redirect, string $action, array $ids, string $type ) {
		$patch = self::bulk_patch( $action );
		if ( null === $patch ) {
			return $redirect;
		}
		$changed = 0;
		foreach ( array_map( 'intval', $ids ) as $id ) {
			if ( current_user_can( 'edit_' . $type, $id ) && Saving::apply( $type, $id, $patch ) ) {
				++$changed;
			}
		}
		return add_query_arg( 'uxs_seo_changed', $changed, $redirect );
	}

	public static function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only a count.
		if ( isset( $_GET['uxs_seo_changed'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$count = (int) $_GET['uxs_seo_changed'];
			/* translators: %d: number of items. */
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( __( 'SEO settings changed: %d', 'ux-studio' ), $count ) ) . '</p></div>';
		}
	}
}
