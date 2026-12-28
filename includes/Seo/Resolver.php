<?php
/**
 * Final SEO values of one page. Nobody builds titles elsewhere.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * title, description, robots, canonical, og and x for a Context: object data first, then the template of its
 * kind, then the built-in default.
 */
final class Resolver {

	private Context $context;

	/** @var array<string, mixed> Computed values. */
	private array $cache = array();

	public function __construct( Context $context ) {
		$this->context = $context;
	}

	public function context(): Context {
		return $this->context;
	}

	/**
	 * What a template that is not saved yet would print on the given page.
	 *
	 * @param array $entry Template entry used instead of the saved one.
	 * @param bool  $own   Do the texts of the page itself still win? False for a page shown only as a sample.
	 */
	public static function preview( Context $context, array $entry, bool $own ): self {
		$resolver                 = new self( $context );
		$resolver->cache['entry'] = $entry;
		if ( ! $own ) {
			$resolver->cache['meta'] = Meta::get( 'post', 0 );
		}
		return $resolver;
	}

	/** Object data, empty shape when the page has none. */
	private function meta(): array {
		return $this->cache['meta'] ??= ( '' !== $this->context->meta_type()
			? Meta::get( $this->context->meta_type(), $this->context->id )
			: Meta::get( 'post', 0 ) );
	}

	/** @return array{0:string,1:string} Template kind and name. */
	private function kind(): array {
		$c = $this->context;
		switch ( $c->kind ) {
			case 'home':
				return array( 'home', '' );
			case 'post':
				return array( 'pt', $c->subtype );
			case 'term':
				return array( 'tax', $c->subtype );
			case 'archive':
				return array( 'archive', $c->subtype );
			case 'author':
			case 'date':
			case 'search':
				return array( $c->kind, '' );
			case '404':
				return array( 'error404', '' );
			default:
				return array( 'pt', '' );
		}
	}

	private function entry(): array {
		return $this->cache['entry'] ??= Config::template( ...$this->kind() );
	}

	/** Which layer the title or description comes from: object|template|default. */
	public function source( string $field ): string {
		$field = 'description' === $field ? 'description' : 'title';
		if ( '' !== $this->meta()[ $field ] ) {
			return 'object';
		}
		$saved = Config::runtime( 'titles.' . implode( '.', array_filter( $this->kind() ) ), array() );
		return is_array( $saved ) && array_key_exists( $field, $saved ) ? 'template' : 'default';
	}

	public function title(): string {
		return $this->cache['title'] ??= (string) apply_filters( 'uxstudio_seo_title', $this->build_title(), $this->context );
	}

	private function build_title(): string {
		$c = $this->context;
		if ( 'other' === $c->kind ) {
			return '';
		}
		$own   = (string) $this->meta()['title'];
		$title = '' !== $own ? Variables::replace( $own, $c ) : '';
		if ( '' !== $title && $c->page > 1 && false === stripos( $own, '%page' ) ) {
			$title = trim( $title . ' ' . Variables::replace( '%page%', $c ) );
		}
		if ( '' === $title ) {
			$title = Variables::replace( (string) $this->entry()['title'], $c );
		}
		if ( '' === $title ) {
			$title = Variables::replace( Config::entry_defaults( $this->kind()[0] )['title'], $c );
		}
		if ( Config::runtime( 'titles.capitalize', false ) ) {
			$title = (string) preg_replace_callback( '/(^|\s)(\p{Ll})/u', static fn ( array $m ): string => $m[1] . mb_strtoupper( $m[2] ), $title );
		}
		return $title;
	}

	public function description(): string {
		if ( ! isset( $this->cache['description'] ) ) {
			$own   = (string) $this->meta()['description'];
			$value = 'other' === $this->context->kind ? '' : Variables::replace( '' !== $own ? $own : (string) $this->entry()['description'], $this->context );
			$this->cache['description'] = (string) apply_filters( 'uxstudio_seo_description', $value, $this->context );
		}
		return $this->cache['description'];
	}

	/**
	 * @return array{index:bool,follow:bool,noarchive:bool,noimageindex:bool,nosnippet:bool,max_snippet:int,max_video_preview:int,max_image_preview:string}
	 */
	public function robots(): array {
		return $this->cache['robots'] ??= $this->build_robots( true );
	}

	/**
	 * What the index stores: without the automatic noindex of empty terms. Counts change without the term being
	 * saved, so the sitemap applies that rule itself when it is built.
	 */
	public function index_robots(): array {
		return $this->build_robots( false );
	}

	private function build_robots( bool $empty_terms ): array {
		$c      = $this->context;
		$robots = array(
			'index'             => true,
			'follow'            => true,
			'noarchive'         => false,
			'noimageindex'      => false,
			'nosnippet'         => false,
			'max_snippet'       => -1,
			'max_video_preview' => -1,
			'max_image_preview' => 'large',
		);
		$own    = Clean::robots( $this->meta()['robots'] );
		$robots = array_merge(
			$robots,
			Clean::robots( Config::runtime( 'titles.robots_default', array() ) ),
			Clean::robots( $this->entry()['robots'] ?? array() )
		);

		$flag = static fn ( string $key, bool $default ): bool => (bool) Config::runtime( 'titles.' . $key, $default );
		if (
			( 'search' === $c->kind && $flag( 'noindex_search', true ) )
			|| ( $c->page > 1 && $flag( 'noindex_paged', false ) )
			|| ( $c->page > 1 && $c->is_listing() && $flag( 'noindex_subpages', false ) )
			|| ( $c->object instanceof \WP_Post && '' !== (string) $c->object->post_password && $flag( 'noindex_protected', true ) )
			|| ( $empty_terms && $c->object instanceof \WP_Term && 0 === (int) $c->object->count && $flag( 'noindex_empty_terms', true ) && TermContent::is_empty( $c->object ) )
		) {
			$robots['index'] = false;
		}
		// The object's own choice beats templates and automatic rules.
		$robots = array_merge( $robots, $own );
		if ( '404' === $c->kind || '0' === (string) get_option( 'blog_public', '1' ) ) {
			$robots['index'] = false;
		}
		return (array) apply_filters( 'uxstudio_seo_robots', $robots, $c );
	}

	/** Did the object itself ask to be indexed? */
	public function forced_index(): bool {
		return true === ( $this->meta()['robots']['index'] ?? null );
	}

	/** Address of the page itself (page 2 and further included), '' when it has none. */
	public function permalink(): string {
		$c = $this->context;
		switch ( $c->kind ) {
			case 'home':
				// A static front page has its own address, also the translated one.
				if ( $c->object instanceof \WP_Post ) {
					return $this->paged( (string) get_permalink( $c->object ) );
				}
				return $this->paged( $this->home_address() );
			case 'post':
				if ( ! $c->object instanceof \WP_Post ) {
					return '';
				}
				if ( ! empty( $c->extra['posts_page'] ) ) {
					return $this->paged( (string) get_permalink( $c->object ) );
				}
				$url = (string) get_permalink( $c->object );
				if ( $c->page > 1 && '' !== $url ) {
					return str_contains( $url, '?' ) ? add_query_arg( 'page', $c->page, $url ) : trailingslashit( $url ) . user_trailingslashit( (string) $c->page, 'single_paged' );
				}
				return $url;
			case 'term':
				$url = $c->object ? get_term_link( $c->object ) : '';
				return is_string( $url ) && '' !== $url ? $this->paged( $url ) : '';
			case 'author':
				return $this->paged( (string) get_author_posts_url( $c->id ) );
			case 'archive':
				$url = get_post_type_archive_link( $c->subtype );
				return $url ? $this->paged( $url ) : '';
			case 'date':
				$year  = (int) ( $c->extra['year'] ?? 0 );
				$month = (int) ( $c->extra['month'] ?? 0 );
				$day   = (int) ( $c->extra['day'] ?? 0 );
				if ( ! $year ) {
					return '';
				}
				return $this->paged( (string) ( $day ? get_day_link( $year, $month, $day ) : ( $month ? get_month_link( $year, $month ) : get_year_link( $year ) ) ) );
			default:
				return '';
		}
	}

	/** Home of the current language (latest posts on the front page). */
	private function home_address(): string {
		$url = function_exists( 'pll_home_url' ) ? (string) pll_home_url() : (string) apply_filters( 'wpml_home_url', home_url( '/' ) );
		if ( '' === $url ) {
			return home_url( '/' );
		}
		return str_contains( $url, '?' ) ? $url : trailingslashit( $url );
	}

	/** Address of the given page of a listing. */
	public function paged( string $url, ?int $page = null ): string {
		$page = $page ?? $this->context->page;
		if ( $page < 2 || '' === $url ) {
			return $url;
		}
		global $wp_rewrite;
		if ( ! $wp_rewrite || ! $wp_rewrite->using_permalinks() || str_contains( $url, '?' ) ) {
			return add_query_arg( 'paged', $page, $url );
		}
		$url = trailingslashit( $url );
		// With "index.php" permalinks the home address is the only one that lacks it.
		if ( method_exists( $wp_rewrite, 'using_index_permalinks' ) && $wp_rewrite->using_index_permalinks() && ! str_contains( $url, '/' . $wp_rewrite->index . '/' ) ) {
			$url .= $wp_rewrite->index . '/';
		}
		return $url . user_trailingslashit( $wp_rewrite->pagination_base . '/' . $page, 'paged' );
	}

	public function canonical(): string {
		if ( ! isset( $this->cache['canonical'] ) ) {
			$own = (string) $this->meta()['canonical'];
			$url = '' !== $own && $this->context->page < 2 ? $own : $this->permalink();
			$this->cache['canonical'] = (string) apply_filters( 'uxstudio_seo_canonical', $url, $this->context );
		}
		return $this->cache['canonical'];
	}

	/** Image for sharing: {url,width,height,alt,type} or null. Replaceable by the filter uxstudio_seo_og_image. */
	public function image(): ?array {
		if ( ! array_key_exists( 'image', $this->cache ) ) {
			$this->cache['image'] = Social\Image::resolve( $this->context, $this->meta(), $this->entry() );
		}
		return $this->cache['image'];
	}

	/** Open Graph values. */
	public function og(): array {
		if ( isset( $this->cache['og'] ) ) {
			return $this->cache['og'];
		}
		$c     = $this->context;
		$own   = $this->meta()['og'];
		$entry = $this->entry();
		$pick  = function ( string $key, string $template_key, string $fallback ) use ( $own, $entry, $c ): string {
			$template = '' !== (string) $own[ $key ] ? (string) $own[ $key ] : (string) ( $entry[ $template_key ] ?? '' );
			$value    = '' !== $template ? Variables::replace( $template, $c ) : '';
			return '' !== $value ? $value : $fallback;
		};
		$article = 'post' === $c->kind && empty( $c->extra['posts_page'] ) && $c->object instanceof \WP_Post && 'page' !== $c->object->post_type;
		$og      = array(
			'type'        => $article ? ( 'product' === $c->subtype ? 'product' : 'article' ) : 'website',
			'locale'      => (string) get_locale(),
			'title'       => $pick( 'title', 'og_title', $this->title() ),
			'description' => $pick( 'description', 'og_description', $this->description() ?: $this->excerpt() ),
			'url'         => $this->canonical(),
			'site_name'   => trim( html_entity_decode( wp_strip_all_tags( (string) Config::runtime( 'site_name', '' ) ?: get_bloginfo( 'name' ) ), ENT_QUOTES, 'UTF-8' ) ),
			'image'       => $this->image(),
		);
		return $this->cache['og'] = (array) apply_filters( 'uxstudio_seo_og', $og, $c );
	}

	/** Sharing text of a page without a description of its own or of its template; the meta tag stays empty. */
	private function excerpt(): string {
		$c = $this->context;
		if ( 'other' === $c->kind || ! $c->object instanceof \WP_Post || ! empty( $c->extra['posts_page'] ) ) {
			return '';
		}
		return Variables::replace( '%excerpt%', $c );
	}

	/** Card of X. */
	public function x(): array {
		if ( isset( $this->cache['x'] ) ) {
			return $this->cache['x'];
		}
		$og  = $this->og();
		$own = $this->meta()['x'];
		$x   = array(
			'card'        => '' !== $own['card'] ? $own['card'] : (string) Config::runtime( 'social.twitter_card', 'summary_large_image' ),
			'title'       => $og['title'],
			'description' => $og['description'],
			'image'       => $og['image'],
			'site'        => (string) Config::runtime( 'social.twitter_site', '' ),
		);
		if ( ! $own['use_og'] ) {
			foreach ( array( 'title', 'description' ) as $key ) {
				if ( '' !== $own[ $key ] ) {
					$x[ $key ] = Variables::replace( $own[ $key ], $this->context );
				}
			}
			$image = Social\Image::custom( $this->context, (int) $own['image_id'], (string) $own['image_url'] );
			if ( $image ) {
				$x['image'] = $image;
			}
		}
		if ( '' !== $x['site'] ) {
			$x['site'] = '@' . ltrim( (string) preg_replace( '#^.*/#', '', $x['site'] ), '@' );
		}
		return $this->cache['x'] = (array) apply_filters( 'uxstudio_seo_x', $x, $this->context );
	}
}
