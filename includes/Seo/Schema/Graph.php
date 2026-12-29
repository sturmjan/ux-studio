<?php
/**
 * The one JSON-LD @graph of a page.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Schema;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Resolver;
use UxStudio\Seo\Social\Image as SocialImage;
use UxStudio\Seo\Social\OgImages;

defined( 'ABSPATH' ) || exit;

/**
 * Nodes and their stable @id:
 * {home}#website, #organization or #person, #logo; {page}#webpage, #primaryimage, #breadcrumb, #schema-<id>;
 * {home}#/schema/person/<user id> for authors.
 *
 * Schemas of a page: those stored with the object, plus matching templates, else the default of the post type;
 * plus what the FAQ, How-to and Schema blocks of the content show.
 */
final class Graph {

	/** Post meta with the author data, so that a public request needs no user query. */
	public const AUTHOR_CACHE = '_uxstudio_seo_author';

	private const ARTICLES = array( 'Article', 'BlogPosting', 'NewsArticle' );

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public static function build( Context $c, ?Resolver $resolver = null ): array {
		$resolver ??= new Resolver( $c );
		$nodes      = 'other' === $c->kind ? array() : self::page_nodes( $c, $resolver );

		/**
		 * Business locations (the Opening Hours module adds its own).
		 *
		 * @param array $nodes LocalBusiness nodes.
		 */
		foreach ( (array) apply_filters( 'uxstudio_seo_schema_local_business', array() ) as $business ) {
			if ( ! is_array( $business ) || empty( $business['@type'] ) ) {
				continue;
			}
			unset( $business['@context'] );
			if ( $nodes && 'organization' === self::entity_type() ) {
				$business['parentOrganization'] = array( '@id' => self::entity_id() );
			}
			$nodes[] = $business;
		}

		return array_values( (array) apply_filters( 'uxstudio_seo_schema_graph', $nodes, $c ) );
	}

	/** The script body; safe inside <script>. */
	public static function json( array $nodes ): string {
		return (string) wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => $nodes,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	private static function page_nodes( Context $c, Resolver $resolver ): array {
		$language = str_replace( '_', '-', (string) get_locale() );
		$entity   = self::entity();
		$website  = self::website( $resolver, $language );
		$nodes    = array( $website, $entity );
		foreach ( Templates::compiled( 'navigation' ) as $i => $item ) {
			$nodes[] = array(
				'@type' => 'SiteNavigationElement',
				'@id'   => home_url( '/#navigation-' . ( $i + 1 ) ),
				'name'  => $item['name'],
				'url'   => $item['url'],
			);
		}
		if ( '404' === $c->kind ) {
			return $nodes;
		}

		$url = self::page_url( $c, $resolver );
		if ( '' === $url ) {
			return $nodes;
		}
		$post      = $c->object instanceof \WP_Post && empty( $c->extra['posts_page'] ) ? $c->object : null;
		$protected = $post && '' !== (string) $post->post_password;
		$canonical = $resolver->canonical();
		$page      = array(
			'@type'      => self::page_type( $c ),
			'@id'        => $url . '#webpage',
			'url'        => '' !== $canonical ? $canonical : $url,
			'name'       => $resolver->title(),
			'isPartOf'   => array( '@id' => $website['@id'] ),
			'inLanguage' => $language,
		);
		$description = $resolver->description();
		if ( '' !== $description ) {
			$page['description'] = $description;
		}
		if ( 'home' === $c->kind ) {
			$page['about'] = array( '@id' => $entity['@id'] );
		}
		if ( $post ) {
			$page['datePublished'] = (string) get_post_time( 'c', true, $post );
			$page['dateModified']  = (string) get_post_modified_time( 'c', true, $post );
		}

		$image = $protected ? null : self::page_image( $c, $resolver );
		if ( $image ) {
			$node = array(
				'@type'      => 'ImageObject',
				'@id'        => $url . '#primaryimage',
				'url'        => $image['url'],
				'contentUrl' => $image['url'],
				'width'      => $image['width'],
				'height'     => $image['height'],
				'caption'    => $image['alt'],
				'inLanguage' => $language,
			);
			$nodes[]                    = array_filter( $node );
			$page['primaryImageOfPage'] = array( '@id' => $node['@id'] );
		}

		$trail = self::breadcrumbs( $c, $url );
		if ( $trail ) {
			$nodes[]            = $trail;
			$page['breadcrumb'] = array( '@id' => $trail['@id'] );
		}

		$author = null;
		if ( $post && 'page' !== $post->post_type ) {
			$author = self::author( (int) $post->ID, (int) $post->post_author );
		} elseif ( 'author' === $c->kind && $c->object instanceof \WP_User ) {
			$author = self::person( $c->id, (string) $c->object->display_name, (string) get_author_posts_url( $c->id ) );
			if ( $author ) {
				$page['mainEntity'] = array( '@id' => $author['@id'] );
			}
		}

		$schemas    = $protected ? array() : self::schemas( $c, $url, $page, $author );
		$uses_author = 'author' === $c->kind;
		foreach ( $schemas as $schema ) {
			$uses_author = $uses_author || ( $author && ( $schema['author']['@id'] ?? '' ) === $author['@id'] );
		}
		if ( $author && ( $uses_author || $post ) ) {
			$nodes[] = $author;
			if ( $post ) {
				$page['author'] = array( '@id' => $author['@id'] );
			}
		}

		array_splice( $nodes, 2, 0, array( $page ) );
		return array_merge( $nodes, $schemas );
	}

	/**
	 * Image of the page itself: the original featured image, else the image it is shared with before any 1200x630
	 * copy or template picture is made of it (those are for og:image only).
	 */
	private static function page_image( Context $c, Resolver $resolver ): ?array {
		$featured = SocialImage::own_attachment( $c );
		if ( $featured > 0 ) {
			$image = SocialImage::custom( $c, $featured, '' );
			if ( $image ) {
				return $image + array(
					'width'  => 0,
					'height' => 0,
					'alt'    => '',
				);
			}
		}
		return OgImages::original( $c );
	}

	private static function page_url( Context $c, Resolver $resolver ): string {
		if ( 'search' === $c->kind ) {
			return home_url( '/?s=' . rawurlencode( (string) ( $c->extra['search'] ?? '' ) ) );
		}
		$url = $resolver->permalink();
		return '' !== $url ? $url : $resolver->canonical();
	}

	private static function page_type( Context $c ): string {
		if ( 'search' === $c->kind ) {
			return 'SearchResultsPage';
		}
		if ( 'author' === $c->kind ) {
			return 'ProfilePage';
		}
		if ( $c->is_listing() ) {
			return 'CollectionPage';
		}
		if ( $c->object instanceof \WP_Post ) {
			if ( (int) Config::runtime( 'schema.about_page', 0 ) === (int) $c->object->ID ) {
				return 'AboutPage';
			}
			if ( (int) Config::runtime( 'schema.contact_page', 0 ) === (int) $c->object->ID ) {
				return 'ContactPage';
			}
		}
		return 'WebPage';
	}

	/** Schema nodes of the page; page variants change $page instead. */
	private static function schemas( Context $c, string $url, array &$page, ?array &$author ): array {
		$entries = array();
		$own     = '' !== $c->meta_type() ? (array) Meta::get( $c->meta_type(), $c->id )['schema'] : array();
		foreach ( $own as $i => $item ) {
			$entries[] = array(
				'id'      => '' !== (string) ( $item['id'] ?? '' ) ? (string) $item['id'] : 'o' . $i,
				'type'    => (string) $item['type'],
				'data'    => (array) ( $item['data'] ?? array() ),
				'primary' => ! empty( $item['primary'] ),
				'context' => $c,
			);
		}
		foreach ( Templates::matching( $c ) as $template ) {
			$entries[] = array(
				'id'      => (string) $template['id'],
				'type'    => (string) $template['type'],
				'data'    => (array) $template['data'],
				'primary' => false,
				'context' => $c,
			);
		}

		$post = $c->object instanceof \WP_Post && empty( $c->extra['posts_page'] ) ? $c->object : null;
		if ( ! $entries && $post && in_array( $c->kind, array( 'post', 'home' ), true ) ) {
			$default = (string) Config::runtime( 'titles.pt.' . $post->post_type . '.schema', Registry::default_for( $post->post_type ) );
			// The front page is not an article.
			if ( '' !== $default && 'none' !== strtolower( $default ) && 'home' !== $c->kind ) {
				$entries[] = array(
					'id'      => 'default',
					'type'    => $default,
					'data'    => array(),
					'primary' => true,
					'context' => $c,
				);
			}
		}
		if ( $post ) {
			foreach ( Blocks::schema_entries( $post ) as $entry ) {
				$entries[] = $entry + array(
					'primary' => false,
					'context' => null,
				);
			}
		}

		$nodes     = array();
		$questions = array();
		$primary   = null;
		foreach ( $entries as $entry ) {
			$node = Builder::node( $entry['type'], $entry['data'], $entry['context'] );
			if ( ! $node ) {
				continue;
			}
			$type = $node['@type'];
			if ( Registry::get( $type )['page'] ?? false ) {
				$page['@type'] = $type;
				$page         += $node;
				continue;
			}
			if ( 'JobPosting' === $type && self::expired( $node ) ) {
				continue;
			}
			if ( 'FAQPage' === $type ) {
				$questions = array_merge( $questions, $node['mainEntity'] ?? array() );
				continue;
			}
			$node['@id'] = $url . '#schema-' . $entry['id'];
			if ( in_array( $type, self::ARTICLES, true ) ) {
				$node['isPartOf']  = array( '@id' => $page['@id'] );
				$node['publisher'] = array( '@id' => self::entity_id() );
				$node['inLanguage'] = $page['inLanguage'];
				if ( $post ) {
					// Pages have no author and dates in the graph until an article type is chosen for them.
					$author ??= self::author( (int) $post->ID, (int) $post->post_author );
					$node += array(
						'datePublished' => $page['datePublished'],
						'dateModified'  => $page['dateModified'],
					);
				}
				if ( $author && '' === (string) ( $entry['data']['author'] ?? '' ) ) {
					$node['author'] = array( '@id' => $author['@id'] );
				}
			}
			if ( ! Config::author_public() ) {
				$node = self::without_author( $node );
			}
			if ( null === $primary || $entry['primary'] ) {
				$primary = count( $nodes );
			}
			$nodes[] = $node;
		}
		if ( null !== $primary ) {
			$nodes[ $primary ]['mainEntityOfPage'] = array( '@id' => $page['@id'] );
		}
		if ( $questions ) {
			$nodes[] = array(
				'@type'      => 'FAQPage',
				'@id'        => $url . '#faq',
				'isPartOf'   => array( '@id' => $page['@id'] ),
				'mainEntity' => $questions,
			);
		}
		return $nodes;
	}

	/**
	 * With the author unpublished, the types that need one name the entity of the site. An author typed into the
	 * schema by hand is already in the node and stays.
	 */
	private static function without_author( array $node ): array {
		$site = array( '@id' => self::entity_id() );
		if ( ! isset( $node['author'] ) && ( in_array( $node['@type'], self::ARTICLES, true ) || 'Review' === $node['@type'] ) ) {
			$node['author'] = $site;
		}
		if ( isset( $node['review'] ) && is_array( $node['review'] ) && ! array_is_list( $node['review'] ) && ! isset( $node['review']['author'] ) ) {
			$node['review']['author'] = $site;
		}
		return $node;
	}

	/** A job offer past its last day. */
	public static function expired( array $node ): bool {
		$until = (string) ( $node['validThrough'] ?? '' );
		if ( '' === $until ) {
			return false;
		}
		// A date alone is valid until the end of that day.
		$time = strtotime( strlen( $until ) <= 10 ? $until . ' 23:59:59' : $until );
		return false !== $time && $time < time();
	}

	private static function entity(): array {
		$entity = (array) Config::runtime( 'entity', array() );
		$person = 'person' === self::entity_type();
		$type   = $person ? 'Person' : 'Organization';
		$local  = (string) ( $entity['business_type'] ?? '' );
		if ( ! $person && ( 'Restaurant' === $local || in_array( $local, Registry::LOCAL_TYPES, true ) ) ) {
			$type = $local;
		}
		$node = array(
			'@type' => $type,
			'@id'   => self::entity_id(),
			'name'  => (string) ( $entity['name'] ?? '' ) ?: trim( html_entity_decode( wp_strip_all_tags( get_bloginfo( 'name' ) ), ENT_QUOTES, 'UTF-8' ) ),
			'url'   => (string) ( $entity['url'] ?? '' ) ?: home_url( '/' ),
		);
		if ( ! empty( $entity['alternate_name'] ) ) {
			$node['alternateName'] = $entity['alternate_name'];
		}
		if ( ! empty( $entity['logo']['url'] ) ) {
			$logo                                  = array_filter(
				array(
					'@type'      => 'ImageObject',
					'@id'        => home_url( '/#logo' ),
					'url'        => $entity['logo']['url'],
					'contentUrl' => $entity['logo']['url'],
					'width'      => $entity['logo']['width'] ?? 0,
					'height'     => $entity['logo']['height'] ?? 0,
				)
			);
			$node[ $person ? 'image' : 'logo' ] = $logo;
			if ( ! $person ) {
				$node['image'] = array( '@id' => $logo['@id'] );
			}
		}
		foreach ( array( 'email' => 'email', 'phone' => 'telephone' ) as $key => $property ) {
			if ( ! empty( $entity[ $key ] ) ) {
				$node[ $property ] = $entity[ $key ];
			}
		}
		$address = array();
		foreach ( array( 'street' => 'streetAddress', 'city' => 'addressLocality', 'region' => 'addressRegion', 'zip' => 'postalCode', 'country' => 'addressCountry' ) as $key => $property ) {
			if ( ! empty( $entity['address'][ $key ] ) ) {
				$address[ $property ] = $entity['address'][ $key ];
			}
		}
		if ( $address ) {
			$node['address'] = array( '@type' => 'PostalAddress' ) + $address;
		}
		if ( $type === $local ) {
			$lat = str_replace( ',', '.', (string) ( $entity['geo']['lat'] ?? '' ) );
			$lng = str_replace( ',', '.', (string) ( $entity['geo']['lng'] ?? '' ) );
			if ( is_numeric( $lat ) && is_numeric( $lng ) ) {
				$node['geo'] = array(
					'@type'     => 'GeoCoordinates',
					'latitude'  => (float) $lat,
					'longitude' => (float) $lng,
				);
			}
			if ( ! empty( $entity['price_range'] ) ) {
				$node['priceRange'] = $entity['price_range'];
			}
		}
		if ( ! empty( $entity['profiles'] ) ) {
			$node['sameAs'] = array_values( (array) $entity['profiles'] );
		}
		return $node;
	}

	private static function entity_type(): string {
		return 'person' === Config::runtime( 'entity.type', 'organization' ) ? 'person' : 'organization';
	}

	private static function entity_id(): string {
		return home_url( '/#' . self::entity_type() );
	}

	private static function website( Resolver $resolver, string $language ): array {
		$node = array(
			'@type'      => 'WebSite',
			'@id'        => home_url( '/#website' ),
			'url'        => home_url( '/' ),
			'name'       => trim( html_entity_decode( wp_strip_all_tags( (string) Config::runtime( 'site_name', '' ) ?: get_bloginfo( 'name' ) ), ENT_QUOTES, 'UTF-8' ) ),
			'publisher'  => array( '@id' => self::entity_id() ),
			'inLanguage' => $language,
		);
		$other = (string) Config::runtime( 'site_alternate_name', '' );
		if ( '' !== $other ) {
			$node['alternateName'] = $other;
		}
		$tagline = trim( html_entity_decode( wp_strip_all_tags( get_bloginfo( 'description' ) ), ENT_QUOTES, 'UTF-8' ) );
		if ( '' !== $tagline ) {
			$node['description'] = $tagline;
		}
		if ( Config::runtime( 'schema.website_search', true ) ) {
			$node['potentialAction'] = array(
				'@type'       => 'SearchAction',
				'target'      => array(
					'@type'       => 'EntryPoint',
					'urlTemplate' => home_url( '/?s={search_term_string}' ),
				),
				'query-input' => 'required name=search_term_string',
			);
		}
		return $node;
	}

	private static function person( int $id, string $name, string $url ): ?array {
		return '' === $name ? null : array_filter(
			array(
				'@type' => 'Person',
				'@id'   => home_url( '/#/schema/person/' . $id ),
				'name'  => $name,
				'url'   => $url,
			)
		);
	}

	private static function author( int $post_id, int $user_id ): ?array {
		if ( $user_id <= 0 || ! Config::author_public() ) {
			return null;
		}
		$cache = get_metadata( 'post', $post_id, self::AUTHOR_CACHE, true );
		if ( ! is_array( $cache ) || (int) ( $cache['id'] ?? 0 ) !== $user_id ) {
			$cache = self::author_data( $user_id );
		}
		return $cache ? self::person( $user_id, (string) $cache['name'], (string) $cache['url'] ) : null;
	}

	/** @return array{id:int,name:string,url:string}|null */
	public static function author_data( int $user_id ): ?array {
		$user = get_userdata( $user_id );
		return $user ? array(
			'id'   => $user_id,
			'name' => (string) $user->display_name,
			'url'  => (string) get_author_posts_url( $user_id ),
		) : null;
	}

	/** BreadcrumbList from the breadcrumbs part when present, else a short trail without queries. */
	private static function breadcrumbs( Context $c, string $url ): ?array {
		$items = array();
		$class = 'UxStudio\\Seo\\Breadcrumbs\\Trail';
		if ( class_exists( $class ) ) {
			foreach ( (array) $class::for( $c ) as $item ) {
				$item    = (array) $item;
				$items[] = array( (string) ( $item['name'] ?? $item['title'] ?? $item['label'] ?? '' ), (string) ( $item['url'] ?? '' ) );
			}
		} elseif ( 'home' !== $c->kind && 'search' !== $c->kind ) {
			$items[] = array( __( 'Home', 'ux-studio' ), home_url( '/' ) );
			$post    = $c->object instanceof \WP_Post ? $c->object : null;
			if ( $post && 'post' === $post->post_type ) {
				$terms = get_the_terms( $post, 'category' );
				if ( is_array( $terms ) && $terms ) {
					$primary = (int) ( Meta::get( 'post', (int) $post->ID )['primary']['category'] ?? 0 );
					$term    = reset( $terms );
					foreach ( $terms as $candidate ) {
						$term = (int) $candidate->term_id === $primary ? $candidate : $term;
					}
					$link    = get_term_link( $term );
					$items[] = array( html_entity_decode( (string) $term->name, ENT_QUOTES, 'UTF-8' ), is_string( $link ) ? $link : '' );
				}
			} elseif ( $post && 'page' !== $post->post_type ) {
				$type = get_post_type_object( $post->post_type );
				$link = get_post_type_archive_link( $post->post_type );
				if ( $type && $link ) {
					$items[] = array( (string) $type->labels->name, (string) $link );
				}
			}
			$name = '';
			if ( $post ) {
				$name = get_the_title( $post );
			} elseif ( $c->object instanceof \WP_Term ) {
				$name = $c->object->name;
			} elseif ( $c->object instanceof \WP_User ) {
				$name = $c->object->display_name;
			} elseif ( 'archive' === $c->kind ) {
				$name = (string) ( $c->object->labels->name ?? '' );
			}
			$items[] = array( trim( html_entity_decode( wp_strip_all_tags( (string) $name ), ENT_QUOTES, 'UTF-8' ) ), $url );
		}

		$items = array_values( array_filter( $items, static fn ( array $i ): bool => '' !== $i[0] ) );
		if ( count( $items ) < 2 ) {
			return null;
		}
		$list = array();
		foreach ( $items as $i => $item ) {
			$list[] = array_filter(
				array(
					'@type'    => 'ListItem',
					'position' => $i + 1,
					'name'     => $item[0],
					'item'     => $item[1],
				)
			);
		}
		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $url . '#breadcrumb',
			'itemListElement' => $list,
		);
	}
}
