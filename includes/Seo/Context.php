<?php
/**
 * What a request (or a given object) is.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable description of one page: kind (home|post|term|author|date|search|404|archive|other), object id,
 * subtype (post type or taxonomy), page number, the object itself and extras (search phrase, date parts).
 */
final class Context {

	public readonly string $kind;
	public readonly int $id;
	public readonly string $subtype;
	public readonly int $page;
	/** @var object|null WP_Post, WP_Term, WP_User or WP_Post_Type. */
	public readonly ?object $object;
	/** @var array<string, mixed> */
	public readonly array $extra;

	public function __construct( string $kind, int $id = 0, string $subtype = '', int $page = 1, ?object $object = null, array $extra = array() ) {
		$this->kind    = $kind;
		$this->id      = $id;
		$this->subtype = $subtype;
		$this->page    = max( 1, $page );
		$this->object  = $object;
		$this->extra   = $extra;
	}

	/** Id of the page that stands for a post type archive (0 = none). */
	private static function archive_page( string $post_type ): int {
		return max( 0, (int) apply_filters( 'uxstudio_seo_archive_page', 0, $post_type ) );
	}

	private static function archive( string $post_type, int $page ): self {
		$id = self::archive_page( $post_type );
		return new self( 'archive', $id, $post_type, $page, get_post_type_object( $post_type ), $id > 0 ? array( 'meta_post' => $id ) : array() );
	}

	/** Meta object type that holds the data of this page: post|term|user or ''. */
	public function meta_type(): string {
		if ( $this->id <= 0 ) {
			return '';
		}
		if ( ! empty( $this->extra['meta_post'] ) ) {
			return 'post';
		}
		return array(
			'post'   => 'post',
			'home'   => 'post',
			'term'   => 'term',
			'author' => 'user',
		)[ $this->kind ] ?? '';
	}

	/** Is this a list of content (which can have page 2 and further)? */
	public function is_listing(): bool {
		return in_array( $this->kind, array( 'term', 'author', 'date', 'search', 'archive' ), true ) || ( 'home' === $this->kind && 0 === $this->id ) || ! empty( $this->extra['posts_page'] );
	}

	/** The main query of the current request. */
	public static function current(): self {
		$paged = max( 1, (int) get_query_var( 'paged' ) );

		if ( is_404() ) {
			return new self( '404' );
		}
		if ( is_search() ) {
			return new self( 'search', 0, '', $paged, null, array( 'search' => (string) get_search_query( false ) ) );
		}
		if ( is_front_page() ) {
			if ( is_home() ) {
				return new self( 'home', 0, '', $paged );
			}
			$post = get_queried_object();
			if ( is_post_type_archive() ) {
				// A front page that is an archive with a page of its own (the shop).
				$id = self::archive_page( 'product' );
				if ( $id > 0 ) {
					return new self( 'home', $id, 'page', $paged, get_post( $id ) );
				}
			}
			return $post instanceof \WP_Post ? new self( 'home', (int) $post->ID, $post->post_type, max( $paged, (int) get_query_var( 'page' ) ), $post ) : new self( 'home' );
		}
		if ( is_home() ) {
			$post = get_queried_object();
			return $post instanceof \WP_Post
				? new self( 'post', (int) $post->ID, $post->post_type, $paged, $post, array( 'posts_page' => true ) )
				: new self( 'other', 0, '', $paged );
		}
		if ( is_singular() ) {
			$post = get_queried_object();
			return $post instanceof \WP_Post ? new self( 'post', (int) $post->ID, $post->post_type, (int) get_query_var( 'page' ), $post ) : new self( 'other' );
		}
		if ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			return $term instanceof \WP_Term ? new self( 'term', (int) $term->term_id, $term->taxonomy, $paged, $term ) : new self( 'other' );
		}
		if ( is_author() ) {
			$user = get_queried_object();
			return $user instanceof \WP_User ? new self( 'author', (int) $user->ID, '', $paged, $user ) : new self( 'other' );
		}
		if ( is_post_type_archive() ) {
			$type = get_query_var( 'post_type' );
			$type = (string) ( is_array( $type ) ? reset( $type ) : $type );
			return self::archive( $type, $paged );
		}
		if ( is_date() ) {
			return new self(
				'date',
				0,
				'',
				$paged,
				null,
				array(
					'year'  => (int) get_query_var( 'year' ),
					'month' => (int) get_query_var( 'monthnum' ),
					'day'   => (int) get_query_var( 'day' ),
					'm'     => (string) get_query_var( 'm' ),
				)
			);
		}
		return new self( 'other', 0, '', $paged );
	}

	public static function for_post( int $id ): self {
		$post = get_post( $id );
		if ( ! $post ) {
			return new self( 'other' );
		}
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
			return new self( 'home', (int) $post->ID, $post->post_type, 1, $post );
		}
		$extra = 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_for_posts' ) === (int) $post->ID ? array( 'posts_page' => true ) : array();
		return new self( 'post', (int) $post->ID, $post->post_type, 1, $post, $extra );
	}

	public static function for_term( int $id ): self {
		$term = get_term( $id );
		return $term instanceof \WP_Term ? new self( 'term', (int) $term->term_id, $term->taxonomy, 1, $term ) : new self( 'other' );
	}

	public static function for_user( int $id ): self {
		$user = get_userdata( $id );
		return $user ? new self( 'author', (int) $user->ID, '', 1, $user ) : new self( 'other' );
	}

	public static function for_home(): self {
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) > 0 ) {
			return self::for_post( (int) get_option( 'page_on_front' ) );
		}
		return new self( 'home' );
	}

	public static function for_archive( string $post_type ): self {
		return self::archive( $post_type, 1 );
	}
}
