<?php
/**
 * REST routes of the editor part: bulk editor, content for scoring, keyword uniqueness.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Rest;

use UxStudio\Rest\Controller;
use UxStudio\Seo\Context;
use UxStudio\Seo\Editor\Access;
use UxStudio\Seo\Editor\Content;
use UxStudio\Seo\Editor\Objects;
use UxStudio\Seo\Editor\Saving;
use UxStudio\Seo\Index;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Resolver;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Base uxstudio/v1/seo/editor/. edit_posts opens the door, every object is checked on its own.
 *
 * GET  bulk      kind post|term, subtype, filter, search, after (cursor), limit
 * POST bulk      items [{type,id,title?,description?,score?}]
 * GET  content   kind, ids (comma separated, 50 at most) - what scoring needs
 * GET  keyword   keyword, type, id - is it used by another object
 * GET  options   content types and roles for the settings   (manage_options)
 */
final class EditorController extends Controller {

	/** Characters after which search results usually cut. */
	public const LONG_TITLE       = 60;
	public const LONG_DESCRIPTION = 160;

	private const PAGE  = 25;
	private const SCANS = 8;

	public function register_routes(): void {
		$this->route( '/seo/editor/bulk', 'GET', array( $this, 'list_rows' ), array(), 'edit_posts' );
		$this->route( '/seo/editor/bulk', 'POST', array( $this, 'save_rows' ), array(), 'edit_posts' );
		$this->route( '/seo/editor/content', 'GET', array( $this, 'content' ), array(), 'edit_posts' );
		$this->route( '/seo/editor/keyword', 'GET', array( $this, 'keyword' ), array(), 'edit_posts' );
		$this->route( '/seo/editor/options', 'GET', array( $this, 'options' ) );
	}

	private function kind( WP_REST_Request $request ): string {
		return 'term' === $request->get_param( 'kind' ) ? 'term' : 'post';
	}

	/**
	 * Ids after the cursor, newest first (keyset paging).
	 *
	 * @return int[]
	 */
	private function ids( string $kind, string $subtype, string $filter, string $search, int $after, int $limit ): array {
		global $wpdb;
		Index::ensure();
		$index = $wpdb->prefix . 'uxstudio_seo_index';
		$args  = array();
		if ( 'term' === $kind ) {
			$sql    = "SELECT t.term_id FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id";
			$column = 't.term_id';
			$name   = 't.name';
			$where  = 'tt.taxonomy = %s';
			$args[] = $subtype;
		} else {
			$sql    = "SELECT p.ID FROM {$wpdb->posts} p";
			$column = 'p.ID';
			$name   = 'p.post_title';
			$where  = "p.post_type = %s AND p.post_status IN ('publish','draft','pending','future','private')";
			$args[] = $subtype;
		}
		$conditions = array(
			'missing_title'       => 'uxsi.has_title = 0',
			'missing_description' => 'uxsi.has_description = 0',
			'noindex'             => 'uxsi.noindex = 1',
			'duplicate_title'     => "uxsi.title_hash <> '' AND uxsi.title_hash IN (SELECT title_hash FROM {$index} WHERE noindex = 0 GROUP BY title_hash HAVING COUNT(*) > 1)",
			'duplicate_description' => "uxsi.description_hash <> '' AND uxsi.description_hash IN (SELECT description_hash FROM {$index} WHERE noindex = 0 GROUP BY description_hash HAVING COUNT(*) > 1)",
		);
		if ( isset( $conditions[ $filter ] ) ) {
			$sql   .= " INNER JOIN {$index} uxsi ON uxsi.object_type = '{$kind}' AND uxsi.object_id = {$column}";
			$where .= ' AND ' . $conditions[ $filter ];
		}
		if ( '' !== $search ) {
			$where .= " AND {$name} LIKE %s";
			$args[] = '%' . $wpdb->esc_like( $search ) . '%';
		}
		if ( $after > 0 ) {
			$where .= " AND {$column} < %d";
			$args[] = $after;
		}
		$args[] = $limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- only own literals are interpolated.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "{$sql} WHERE {$where} ORDER BY {$column} DESC LIMIT %d", $args ) ) );
	}

	private function prime( string $kind, array $ids ): void {
		if ( 'post' === $kind ) {
			_prime_post_caches( $ids );
		} else {
			_prime_term_caches( $ids );
		}
	}

	private function row( string $kind, int $id ): array {
		$context  = 'post' === $kind ? Context::for_post( $id ) : Context::for_term( $id );
		$resolver = new Resolver( $context );
		$meta     = Meta::get( $kind, $id );
		$object   = $context->object;
		return array(
			'type'                => $kind,
			'id'                  => $id,
			'subtype'             => $context->subtype,
			'name'                => $object instanceof \WP_Term ? $object->name : ( $object instanceof \WP_Post ? $object->post_title : '' ),
			'status'              => $object instanceof \WP_Post ? $object->post_status : '',
			'url'                 => $resolver->permalink(),
			'editUrl'             => (string) ( 'post' === $kind ? get_edit_post_link( $id, 'raw' ) : get_edit_term_link( $id ) ),
			'title'               => $meta['title'],
			'description'         => $meta['description'],
			'resolvedTitle'       => $resolver->title(),
			'resolvedDescription' => $resolver->description(),
			'keyword'             => (string) ( $meta['keywords'][0] ?? '' ),
			'score'               => (int) $meta['score'],
			'noindex'             => ! $resolver->robots()['index'],
		);
	}

	private static function too_long( array $row ): bool {
		return mb_strlen( $row['resolvedTitle'] ) > self::LONG_TITLE || mb_strlen( $row['resolvedDescription'] ) > self::LONG_DESCRIPTION;
	}

	public function list_rows( WP_REST_Request $request ) {
		$kind    = $this->kind( $request );
		$subtype = sanitize_key( (string) $request->get_param( 'subtype' ) );
		$allowed = 'post' === $kind ? Objects::post_types() : Objects::taxonomies();
		if ( ! in_array( $subtype, $allowed, true ) ) {
			return new WP_Error( 'uxstudio_seo_bad_type', __( 'Unknown content type.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$filter = sanitize_key( (string) $request->get_param( 'filter' ) );
		$search = sanitize_text_field( (string) $request->get_param( 'search' ) );
		$limit  = max( 1, min( 500, (int) ( $request->get_param( 'limit' ) ?: self::PAGE ) ) );
		$after  = max( 0, (int) $request->get_param( 'after' ) );
		$rows   = array();
		$next   = 0;

		// Length is not stored, so "too long" reads batches until the page is full or the scan budget is used.
		for ( $scan = 0; $scan < self::SCANS && count( $rows ) < $limit; $scan++ ) {
			$batch = 'too_long' === $filter ? 100 : $limit;
			$ids   = $this->ids( $kind, $subtype, $filter, $search, $after, $batch );
			$this->prime( $kind, $ids );
			$next = 0;
			foreach ( $ids as $position => $id ) {
				$after = $id;
				if ( current_user_can( 'edit_' . $kind, $id ) ) {
					$row = $this->row( $kind, $id );
					if ( 'too_long' !== $filter || self::too_long( $row ) ) {
						$rows[] = $row;
					}
				}
				if ( count( $rows ) >= $limit ) {
					$next = $position < count( $ids ) - 1 || count( $ids ) === $batch ? $id : 0;
					break 2;
				}
			}
			if ( count( $ids ) < $batch ) {
				break;
			}
			$next = $after;
		}
		return $this->ok( array( 'rows' => $rows, 'next' => $next ) );
	}

	public function save_rows( WP_REST_Request $request ) {
		$items = array_slice( (array) $request->get_param( 'items' ), 0, 100 );
		$saved = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$kind = 'term' === ( $item['type'] ?? '' ) ? 'term' : 'post';
			$id   = (int) ( $item['id'] ?? 0 );
			if ( $id <= 0 || ! current_user_can( 'edit_' . $kind, $id ) ) {
				continue;
			}
			$patch = array_intersect_key( $item, array( 'title' => 1, 'description' => 1, 'score' => 1 ) );
			if ( Saving::apply( $kind, $id, $patch ) ) {
				// A score alone does not change the row the user sees.
				$saved[] = array_keys( $patch ) === array( 'score' ) ? array( 'type' => $kind, 'id' => $id ) : $this->row( $kind, $id );
			}
		}
		return $this->ok( $saved );
	}

	public function content( WP_REST_Request $request ) {
		$kind = $this->kind( $request );
		$ids  = array_slice( array_filter( array_map( 'intval', explode( ',', (string) $request->get_param( 'ids' ) ) ) ), 0, 50 );
		$this->prime( $kind, $ids );
		$ids  = array_values( array_filter( $ids, static fn ( int $id ): bool => current_user_can( 'edit_' . $kind, $id ) ) );
		$meta = array();
		foreach ( $ids as $id ) {
			$meta[ $id ] = Meta::get( $kind, $id );
		}
		$thumbnails = array();
		if ( 'post' === $kind ) {
			foreach ( $ids as $id ) {
				$thumbnails[ $id ] = (int) get_post_thumbnail_id( get_post( $id ) );
			}
			_prime_post_caches( array_values( array_filter( $thumbnails ) ), false, true );
		}
		$used = $this->used_keywords( $kind, $meta );

		// The same input the panel gives the analysis, so both arrive at the same score.
		$out = array();
		foreach ( $ids as $id ) {
			$row     = $this->row( $kind, $id );
			$object  = 'post' === $kind ? get_post( $id ) : get_term( $id );
			$type    = 'term' === $kind ? 'term' : ( in_array( $row['subtype'], array( 'page', 'product' ), true ) ? $row['subtype'] : 'post' );
			$image   = empty( $thumbnails[ $id ] ) ? '' : (string) wp_get_attachment_url( $thumbnails[ $id ] );
			$keyword = (string) ( $meta[ $id ]['keywords'][0] ?? '' );
			$item    = array(
				'id'          => $id,
				'type'        => $type,
				'title'       => $row['resolvedTitle'],
				'description' => $row['resolvedDescription'],
				'url'         => (string) ( $meta[ $id ]['canonical'] ?: $row['url'] ),
				'keywords'    => $meta[ $id ]['keywords'],
				'content'     => 'post' === $kind ? (string) $object->post_content . Content::acf( $id ) : (string) $object->description,
				'score'       => $row['score'],
				'locale'      => get_locale(),
				'siteUrl'     => home_url( '/' ),
				'images'      => '' === $image ? array() : array(
					array(
						'src' => $image,
						'alt' => (string) get_post_meta( $thumbnails[ $id ], '_wp_attachment_image_alt', true ),
					),
				),
			);
			if ( '' !== $keyword ) {
				$item['keywordUsedElsewhere'] = ! empty( $used[ $id ] );
			}
			if ( 'product' === $type ) {
				$item['product'] = array( 'reviewsEnabled' => 'open' === $object->comment_status );
				if ( in_array( 'Product', array_column( (array) $meta[ $id ]['schema'], 'type' ), true ) ) {
					$item['product']['hasSchema'] = true;
				}
			}
			$out[] = $item;
		}
		return $this->ok( $out );
	}

	/**
	 * Which of these objects share their first keyword with another one. One query for the whole batch.
	 *
	 * @param string $kind post|term.
	 * @param array  $meta Id => meta of the object.
	 * @return array<int, bool>
	 */
	private function used_keywords( string $kind, array $meta ): array {
		global $wpdb;
		$hashes = array();
		foreach ( $meta as $id => $data ) {
			$keyword = mb_strtolower( sanitize_text_field( (string) ( $data['keywords'][0] ?? '' ) ) );
			if ( '' !== $keyword ) {
				$hashes[ $id ] = md5( $keyword );
			}
		}
		if ( ! $hashes ) {
			return array();
		}
		Index::ensure();
		$unique  = array_values( array_unique( $hashes ) );
		$holders = implode( ',', array_fill( 0, count( $unique ), '%s' ) );
		$found   = (array) $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->prepare( "SELECT keyword_hash, COUNT(*) AS total, MIN(CONCAT(object_type, ':', object_id)) AS first FROM {$wpdb->prefix}uxstudio_seo_index WHERE keyword_hash IN ({$holders}) GROUP BY keyword_hash", $unique ),
			ARRAY_A
		);
		$by_hash = array_column( $found, null, 'keyword_hash' );
		$out     = array();
		foreach ( $hashes as $id => $hash ) {
			$row        = $by_hash[ $hash ] ?? null;
			$out[ $id ] = $row && ( (int) $row['total'] > 1 || "{$kind}:{$id}" !== $row['first'] );
		}
		return $out;
	}

	public function keyword( WP_REST_Request $request ) {
		global $wpdb;
		$keyword = mb_strtolower( sanitize_text_field( (string) $request->get_param( 'keyword' ) ) );
		if ( '' === $keyword ) {
			return $this->ok( array( 'used' => false ) );
		}
		Index::ensure();
		$type  = sanitize_key( (string) $request->get_param( 'type' ) );
		$id    = (int) $request->get_param( 'id' );
		$found = $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}uxstudio_seo_index WHERE keyword_hash = %s AND NOT (object_type = %s AND object_id = %d) LIMIT 1", md5( $keyword ), $type, $id )
		);
		return $this->ok( array( 'used' => (bool) $found ) );
	}

	public function options() {
		$roles = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			if ( ! empty( $role['capabilities']['edit_posts'] ) && empty( $role['capabilities']['manage_options'] ) ) {
				$roles[] = array( 'slug' => $slug, 'name' => translate_user_role( $role['name'] ) );
			}
		}
		$list = static fn ( array $types ): array => array_map( static fn ( $name, $label ): array => array( 'name' => $name, 'label' => $label ), array_keys( $types ), array_values( $types ) );
		return $this->ok(
			array(
				'roles'      => $roles,
				'sections'   => Access::labels(),
				'postTypes'  => $list( Objects::all_post_types() ),
				'taxonomies' => $list( Objects::all_taxonomies() ),
				'postTypesOn'  => Objects::post_types(),
				'taxonomiesOn' => Objects::taxonomies(),
			)
		);
	}
}
