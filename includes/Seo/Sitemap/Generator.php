<?php
/**
 * Plans chunks and builds the sitemap files.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Sitemap;

use UxStudio\Seo\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Chunk numbers start at 1. A chunk that was never planned is planned on demand (one small query per chunk), and
 * only the asked file is built.
 */
final class Generator {

	/**
	 * Chunks of a source starting after the given ID.
	 *
	 * @return array<int, array{from:int,to:int,count:int,lastmod:string}>
	 */
	public static function plan( array $source, int $from = 0 ): array {
		if ( 'custom' === $source['kind'] ) {
			$per    = max( 1, (int) ( $source['per_page'] ?? Sources::per_page() ) );
			$total  = (int) call_user_func( $source['count'] );
			$chunks = array();
			if ( isset( $source['ids'] ) ) {
				// Keyset paging: each file starts after the last ID of the one before.
				$after = 0;
				do {
					$ids = array_map( 'intval', (array) call_user_func( $source['ids'], $after, $per ) );
					if ( $ids ) {
						$chunks[] = array(
							'from'    => $after,
							'to'      => (int) end( $ids ),
							'count'   => count( $ids ),
							'lastmod' => '',
						);
						$after    = (int) end( $ids );
					}
				} while ( count( $ids ) === $per );
				return $chunks;
			}
			for ( $page = 1; $page <= (int) ceil( $total / $per ); $page++ ) {
				$chunks[] = array(
					'from'    => 0,
					'to'      => 0,
					'count'   => min( $per, $total - ( $page - 1 ) * $per ),
					'lastmod' => isset( $source['lastmod'] ) ? (string) call_user_func( $source['lastmod'], $page ) : '',
				);
			}
			return $chunks;
		}

		$per    = Sources::per_page();
		$chunks = array();
		$cursor = $from;
		while ( true ) {
			$stats = Sources::stats( $source, $cursor, 0, $per );
			if ( 0 === $stats['count'] ) {
				break;
			}
			$chunks[] = array(
				'from'    => $cursor,
				'to'      => $stats['last'],
				'count'   => $stats['count'],
				'lastmod' => $stats['lastmod'],
			);
			if ( $stats['count'] < $per || $stats['last'] <= $cursor ) {
				break;
			}
			$cursor = $stats['last'];
		}
		if ( $chunks ) {
			// The last chunk is open: newer content falls into it.
			$chunks[ count( $chunks ) - 1 ]['to'] = 0;
		} elseif ( 0 === $from && self::extras( $source ) ) {
			$chunks[] = array(
				'from'    => 0,
				'to'      => 0,
				'count'   => 0,
				'lastmod' => '',
			);
		}
		return $chunks;
	}

	/** Planned chunks of a source, stored the first time. */
	public static function chunks( string $name, array $source ): array {
		$manifest = Store::manifest();
		if ( isset( $manifest[ $name ] ) ) {
			return $manifest[ $name ];
		}
		$chunks = self::plan( $source );
		Store::remember( $name, $chunks );
		return $chunks;
	}

	/**
	 * Build one chunk file.
	 *
	 * @return bool False when there is no such chunk.
	 */
	public static function build( string $name, int $number ): bool {
		$source = Sources::all()[ $name ] ?? null;
		if ( ! $source ) {
			return false;
		}
		$chunk = self::chunks( $name, $source )[ $number - 1 ] ?? null;
		if ( null === $chunk ) {
			return false;
		}
		if ( 'custom' === $source['kind'] && isset( $source['document'] ) ) {
			$xml = (string) call_user_func( $source['document'], $number );
		} else {
			$entries = 'custom' === $source['kind']
				? (array) call_user_func( $source['entries'], isset( $source['ids'] ) ? (int) $chunk['from'] : $number, (int) ( $source['per_page'] ?? Sources::per_page() ) )
				: self::entries( $source, $chunk, 1 === $number );
			$xml     = Xml::urlset( $entries, (array) ( $source['namespaces'] ?? array() ), self::stylesheet() );
		}
		return Store::write( Store::file( $name, $number ), $xml );
	}

	/**
	 * Recount a chunk after a change (splitting the open one when it overflows), rebuild its file and the index.
	 */
	public static function refresh( string $name, int $number ): void {
		$source = Sources::all()[ $name ] ?? null;
		if ( ! $source ) {
			Store::remember( $name, null );
			return;
		}
		$manifest = Store::manifest();
		if ( ! isset( $manifest[ $name ] ) ) {
			return; // Never asked for: built on demand.
		}
		$chunks = $manifest[ $name ];
		$chunk  = $chunks[ $number - 1 ] ?? null;
		$before = count( $chunks );

		if ( 'custom' === $source['kind'] ) {
			// Pages of a custom source shift with every change: its files are built again when asked for.
			foreach ( array_keys( $chunks ) as $i ) {
				Store::delete( Store::file( $name, $i + 1 ) );
			}
		}
		if ( null === $chunk || 'custom' === $source['kind'] ) {
			$chunks = self::plan( $source );
			$number = max( 1, min( $number, count( $chunks ) ) );
		} elseif ( 0 === $chunk['to'] ) {
			$tail = self::plan( $source, $chunk['from'] );
			if ( ! $tail ) {
				$tail = array( array( 'from' => $chunk['from'], 'to' => 0, 'count' => 0, 'lastmod' => '' ) );
			}
			array_splice( $chunks, $number - 1, 1, $tail );
		} else {
			$stats                  = Sources::stats( $source, $chunk['from'], $chunk['to'], Sources::PROTOCOL_LIMIT );
			$chunks[ $number - 1 ]  = array( 'count' => $stats['count'], 'lastmod' => $stats['lastmod'] ) + $chunk;
		}
		Store::remember( $name, $chunks );
		// The asked chunk and the ones it was split into; other files stay as they are.
		$last = min( count( $chunks ), $number + max( 0, count( $chunks ) - $before ) );
		for ( $n = $number; $n <= $last; $n++ ) {
			self::build( $name, $n );
		}
		Store::delete( Store::file( $name, count( $chunks ) + 1 ) );
		self::build_index();
	}

	/** File name of a chunk in URLs: {name}-sitemap.xml when it is the only one, else {name}-sitemap{n}.xml. */
	public static function url( string $name, int $number, int $total ): string {
		return home_url( '/' . $name . '-sitemap' . ( $total > 1 ? $number : '' ) . '.xml' );
	}

	public static function build_index(): bool {
		$items = array();
		foreach ( Sources::all() as $name => $source ) {
			$chunks = self::chunks( $name, $source );
			foreach ( $chunks as $i => $chunk ) {
				if ( $chunk['count'] < 1 && ! ( 0 === $i && self::extras( $source ) ) ) {
					continue;
				}
				$items[] = array(
					'loc'     => self::url( $name, $i + 1, count( $chunks ) ),
					'lastmod' => $chunk['lastmod'],
				);
			}
		}
		return Store::write( Store::file( 'index' ), Xml::index( $items, self::stylesheet() ) );
	}

	public static function stylesheet(): string {
		return home_url( '/main-sitemap.xsl' );
	}

	/**
	 * Addresses of a source that are not content rows: the home page and the post type archive.
	 *
	 * @return array<int, array{loc:string}>
	 */
	public static function extras( array $source ): array {
		if ( 'post' !== $source['kind'] || ! empty( $source['forced_only'] ) ) {
			return array();
		}
		$type = $source['subtype'];
		$out  = array();
		// The front page listing posts has no post of its own.
		if ( 'page' === $type && 'posts' === get_option( 'show_on_front', 'posts' ) ) {
			$out[] = array( 'loc' => home_url( '/' ) );
		}
		if ( 'post' !== $type && 'page' !== $type && ! Sources::type_hidden( 'archive', $type ) && apply_filters( 'uxstudio_seo_sitemap_archive', true, $type ) ) {
			$url = get_post_type_archive_link( $type );
			if ( $url ) {
				$out[] = array( 'loc' => $url );
			}
		}
		return $out;
	}

	/**
	 * Entries of one chunk of a content source.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function entries( array $source, array $chunk, bool $first ): array {
		$out  = $first ? self::extras( $source ) : array();
		$rows = Sources::rows( $source, (int) $chunk['from'], (int) $chunk['to'] );
		foreach ( array_chunk( $rows, 200 ) as $batch ) {
			$ids = array_column( $batch, 'id' );
			if ( 'post' === $source['kind'] && function_exists( '_prime_post_caches' ) ) {
				_prime_post_caches( $ids, false, true );
			} elseif ( 'term' === $source['kind'] && function_exists( '_prime_term_caches' ) ) {
				_prime_term_caches( $ids, false );
			} elseif ( 'author' === $source['kind'] && function_exists( 'cache_users' ) ) {
				cache_users( $ids );
			}
			foreach ( $batch as $row ) {
				$entry = self::entry( $source, $row );
				if ( $entry ) {
					$out[] = $entry;
				}
			}
		}
		return $out;
	}

	private static function entry( array $source, array $row ): ?array {
		$id     = $row['id'];
		$images = array();
		$object = null;
		if ( 'post' === $source['kind'] ) {
			$object = get_post( $id );
			$url    = $object ? get_permalink( $object ) : '';
			if ( $object && Config::get( 'sitemap.images', true ) ) {
				$images = self::images( $object );
			}
		} elseif ( 'term' === $source['kind'] ) {
			$object = get_term( $id );
			$url    = $object instanceof \WP_Term ? get_term_link( $object ) : '';
		} else {
			$url = get_author_posts_url( $id );
		}
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}
		$entry = array(
			'loc'        => $url,
			'lastmod'    => $row['lastmod'],
			'images'     => $images,
			'alternates' => self::alternates( $source, $id ),
		);
		/**
		 * One entry of a sitemap; return null to leave it out.
		 *
		 * @param array  $entry  loc, lastmod, images, alternates, extra.
		 * @param string $kind   post|term|author.
		 * @param int    $id     Object id.
		 */
		$entry = apply_filters( 'uxstudio_seo_sitemap_entry', $entry, $source['kind'], $id );
		return is_array( $entry ) ? $entry : null;
	}

	/**
	 * Featured image, images of the content and of [gallery] shortcodes.
	 *
	 * @param object $post WP_Post.
	 * @return string[]
	 */
	public static function images( object $post ): array {
		$out = array();
		$add = static function ( $url ) use ( &$out ): void {
			$url = html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' );
			if ( str_starts_with( $url, '//' ) ) {
				$url = 'https:' . $url;
			} elseif ( str_starts_with( $url, '/' ) ) {
				$url = preg_replace( '#^(https?://[^/]+).*$#', '$1', home_url( '/' ) ) . $url;
			}
			if ( preg_match( '#^https?://#i', $url ) ) {
				$out[ $url ] = $url;
			}
		};
		$attachment = static function ( int $id ) use ( $add ): void {
			$src = $id > 0 ? wp_get_attachment_image_src( $id, 'full' ) : false;
			if ( $src ) {
				$add( $src[0] );
			}
		};
		$attachment( (int) get_post_thumbnail_id( $post ) );
		$content = (string) $post->post_content;
		if ( preg_match_all( '/<img\b[^>]*?\ssrc=["\']([^"\']+)["\']/i', $content, $m ) ) {
			array_map( $add, $m[1] );
		}
		if ( preg_match_all( '/\[gallery\b[^\]]*?\bids=["\']([0-9,\s]+)["\']/i', $content, $m ) ) {
			foreach ( $m[1] as $list ) {
				array_map( $attachment, array_slice( Sources::ids( $list ), 0, 100 ) );
			}
		}
		/**
		 * Galleries kept outside the content (product gallery, page builders) add their images here.
		 *
		 * @param string[] $images Addresses.
		 * @param object   $post   WP_Post.
		 */
		return array_values( (array) apply_filters( 'uxstudio_seo_sitemap_images', array_values( $out ), $post ) );
	}

	/**
	 * Translations of an object for hreflang (Polylang, WPML).
	 *
	 * @return array<string, string> language => address
	 */
	public static function alternates( array $source, int $id ): array {
		$out  = array();
		$kind = $source['kind'];
		if ( 'author' !== $kind && function_exists( 'pll_get_post_translations' ) ) {
			$translations = 'post' === $kind ? pll_get_post_translations( $id ) : pll_get_term_translations( $id );
			foreach ( (array) $translations as $language => $other ) {
				$url = 'post' === $kind ? ( 'publish' === get_post_status( $other ) ? get_permalink( $other ) : '' ) : get_term_link( (int) $other );
				if ( is_string( $url ) && '' !== $url ) {
					$out[ $language ] = $url;
				}
			}
		} elseif ( 'author' !== $kind && defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$type = ( 'post' === $kind ? 'post_' : 'tax_' ) . $source['subtype'];
			$trid = apply_filters( 'wpml_element_trid', null, $id, $type );
			foreach ( $trid ? (array) apply_filters( 'wpml_get_element_translations', null, $trid, $type ) : array() as $language => $translation ) {
				$other = (int) ( $translation->element_id ?? 0 );
				$url   = 'post' === $kind ? ( 'publish' === get_post_status( $other ) ? get_permalink( $other ) : '' ) : get_term_link( $other, $source['subtype'] );
				if ( is_string( $url ) && '' !== $url ) {
					$out[ $language ] = $url;
				}
			}
		}
		// One language alone says nothing.
		$out = count( $out ) > 1 ? $out : array();
		return (array) apply_filters( 'uxstudio_seo_sitemap_alternates', $out, $kind, $id );
	}
}
