<?php
/**
 * Videos of the content: detection on save, data in the background, VideoObject and the video sitemap.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Video;

use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Part;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Rest\VideoController;
use UxStudio\Seo\Sitemap\Xml;

defined( 'ABSPATH' ) || exit;

/**
 * Meta `_uxstudio_seo_videos` = list of { provider, id, url, poster, name?, description?, thumbnail?, duration?,
 * uploaded?, embed?, content?, fetched: bool }. A public request only reads it.
 */
final class VideoPart implements Part {

	public const KEY      = '_uxstudio_seo_videos';
	public const JOB      = 'video_meta';
	public const SCAN_JOB = 'video_scan';

	private const NAMESPACE = 'http://www.google.com/schemas/sitemap-video/1.1';
	private const PER_FILE  = 500;

	public static function boot(): void {
		if ( Config::enabled() ) {
			add_action( 'wp_after_insert_post', array( self::class, 'on_save' ), 20, 2 );
		}
		add_filter( 'uxstudio_seo_schema_graph', array( self::class, 'graph' ), 20, 2 );
		add_filter( 'uxstudio_seo_sitemaps', array( self::class, 'sitemaps' ) );
		add_action( 'rest_api_init', array( self::class, 'rest' ) );
		Queue::handler( self::JOB, array( self::class, 'job' ), 10 );
		Queue::handler( self::SCAN_JOB, array( self::class, 'scan' ), 5 );
	}

	public static function rest(): void {
		( new VideoController() )->register_routes();
	}

	private static function wanted( object $post ): bool {
		return 'revision' !== $post->post_type && 'attachment' !== $post->post_type && is_post_type_viewable( $post->post_type );
	}

	public static function on_save( $post_id, $post = null ): void {
		if ( $post && ! wp_is_post_revision( $post_id ) && ! wp_is_post_autosave( $post_id ) && self::wanted( $post ) ) {
			self::detect( $post );
		}
	}

	/** Compare the content with what is stored; ask the services in the background for what is new. */
	public static function detect( object $post ): void {
		$id    = (int) $post->ID;
		$old   = self::stored( $id );
		$known = array();
		foreach ( $old as $video ) {
			$known[ $video['provider'] . ':' . $video['url'] ] = $video;
		}
		$videos  = array();
		$pending = false;
		foreach ( Detector::find( (string) $post->post_content ) as $video ) {
			$kept    = $known[ $video['provider'] . ':' . $video['url'] ] ?? null;
			$videos[] = $kept ? array_merge( $kept, $video ) : $video + array( 'fetched' => false );
			$pending = $pending || empty( $kept['fetched'] );
		}
		if ( $videos !== $old ) {
			self::store( $id, $videos );
		}
		if ( $pending ) {
			Queue::push( self::JOB, 'p:' . $id, array( 'id' => $id ) );
		}
	}

	/** @return array<int, array<string, mixed>> */
	public static function stored( int $post_id ): array {
		$value = get_post_meta( $post_id, self::KEY, true );
		return is_array( $value ) ? $value : array();
	}

	private static function store( int $post_id, array $videos ): void {
		if ( $videos ) {
			update_post_meta( $post_id, self::KEY, wp_slash( $videos ) );
		} else {
			delete_post_meta( $post_id, self::KEY );
		}
		do_action( 'uxstudio_seo_sitemap_invalidate', 'video', 0 );
	}

	/** Queue: ask for the videos of one post that have no data yet. */
	public static function job( array $payload ) {
		$id     = (int) ( $payload['id'] ?? 0 );
		$videos = self::stored( $id );
		$failed = false;
		$change = false;
		foreach ( $videos as $i => $video ) {
			if ( ! empty( $video['fetched'] ) ) {
				continue;
			}
			$data = Metadata::fetch( $video );
			if ( null === $data ) {
				$failed = true;
				continue;
			}
			$videos[ $i ] = array_merge( $video, $data, array( 'fetched' => true ) );
			$change       = true;
		}
		if ( $change ) {
			self::store( $id, $videos );
		}
		// The queue tries a failed item again.
		return ! $failed;
	}

	/** Queue: look through existing content, batch by batch. */
	public static function scan( array $payload ): void {
		global $wpdb;
		$types = array_values( array_filter( get_post_types( array( 'public' => true ) ), static fn ( $t ): bool => 'attachment' !== $t ) );
		if ( ! $types ) {
			return;
		}
		$in  = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$in}) AND post_status = 'publish' AND ID > %d ORDER BY ID LIMIT %d", array_merge( $types, array( (int) ( $payload['cursor'] ?? 0 ), 100 ) ) ) );
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post ) {
				self::detect( $post );
			}
		}
		if ( 100 === count( $ids ) ) {
			Queue::push( self::SCAN_JOB, 'all', array( 'cursor' => (int) end( $ids ) ) );
		}
	}

	/**
	 * Complete data of one video, null when a required value is missing.
	 *
	 * @return array{name:string,description:string,thumbnail:string,uploaded:string,duration:int,embed:string,content:string}|null
	 */
	public static function complete( array $video, object $post, string $fallback_image ): ?array {
		$thumbnail = (string) ( $video['thumbnail'] ?? '' );
		$thumbnail = '' !== $thumbnail ? $thumbnail : $fallback_image;
		$title     = trim( html_entity_decode( wp_strip_all_tags( (string) $post->post_title ), ENT_QUOTES, 'UTF-8' ) );
		$name      = (string) ( $video['name'] ?? '' ) ?: $title;
		$embed     = (string) ( $video['embed'] ?? Detector::embed_url( $video['provider'], $video['id'] ) );
		$content   = (string) ( $video['content'] ?? ( 'file' === $video['provider'] ? $video['url'] : '' ) );
		if ( '' === $name || ! preg_match( '#^https?://#i', $thumbnail ) || ( '' === $embed && '' === $content ) ) {
			return null;
		}
		$description = (string) ( $video['description'] ?? '' );
		if ( '' === $description ) {
			$description = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( '' !== trim( (string) $post->post_excerpt ) ? $post->post_excerpt : (string) $post->post_content ) ) ) );
			$description = mb_substr( $description, 0, 300 );
		}
		return array(
			'name'        => $name,
			'description' => '' !== $description ? $description : $name,
			'thumbnail'   => $thumbnail,
			'uploaded'    => (string) ( $video['uploaded'] ?? '' ) ?: (string) get_post_time( 'c', true, $post ),
			'duration'    => (int) ( $video['duration'] ?? 0 ),
			'embed'       => $embed,
			'content'     => $content,
		);
	}

	/**
	 * @param array   $nodes   Graph.
	 * @param Context $context Page.
	 * @return array
	 */
	public static function graph( $nodes, $context ): array {
		$nodes = (array) $nodes;
		$post  = $context->object instanceof \WP_Post && empty( $context->extra['posts_page'] ) ? $context->object : null;
		if ( ! $post || ! in_array( $context->kind, array( 'post', 'home' ), true ) || '' !== (string) $post->post_password ) {
			return $nodes;
		}
		$videos = self::stored( (int) $post->ID );
		if ( ! $videos ) {
			return $nodes;
		}
		$url      = (string) get_permalink( $post );
		$fallback = '';
		$known    = array();
		$page     = '';
		foreach ( $nodes as $node ) {
			if ( 'ImageObject' === ( $node['@type'] ?? '' ) && str_ends_with( (string) ( $node['@id'] ?? '' ), '#primaryimage' ) ) {
				$fallback = (string) $node['url'];
			} elseif ( 'VideoObject' === ( $node['@type'] ?? '' ) ) {
				$known[] = (string) ( $node['embedUrl'] ?? '' );
				$known[] = (string) ( $node['contentUrl'] ?? '' );
			} elseif ( ( $node['@id'] ?? '' ) === $url . '#webpage' ) {
				$page = $node['@id'];
			}
		}
		foreach ( $videos as $i => $video ) {
			$data = self::complete( $video, $post, $fallback );
			if ( ! $data || ( '' !== $data['embed'] && in_array( $data['embed'], $known, true ) ) || ( '' !== $data['content'] && in_array( $data['content'], $known, true ) ) ) {
				continue;
			}
			$node    = array_filter(
				array(
					'@type'        => 'VideoObject',
					'@id'          => $url . '#video-' . ( $i + 1 ),
					'name'         => $data['name'],
					'description'  => $data['description'],
					'thumbnailUrl' => $data['thumbnail'],
					'uploadDate'   => $data['uploaded'],
					'duration'     => Metadata::duration( $data['duration'] ),
					'embedUrl'     => $data['embed'],
					'contentUrl'   => $data['content'],
				)
			);
			if ( '' !== $page ) {
				$node['isPartOf'] = array( '@id' => $page );
			}
			$nodes[] = $node;
		}
		return $nodes;
	}

	/** FROM and WHERE of the published posts that have videos. */
	private static function from(): string {
		global $wpdb;
		return "{$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id LEFT JOIN {$wpdb->prefix}uxstudio_seo_index i ON i.object_type = 'post' AND i.object_id = p.ID"
			. " WHERE m.meta_key = '" . self::KEY . "' AND p.post_status = 'publish' AND p.post_password = '' AND COALESCE(i.noindex, 0) = 0";
	}

	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::from() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literals.
	}

	/** @return int[] Posts with videos after the given ID. */
	public static function ids( int $after, int $limit ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT p.ID FROM ' . self::from() . ' AND p.ID > %d ORDER BY p.ID LIMIT %d', $after, $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literals.
	}

	/** @return array<int, array<string, mixed>> */
	public static function entries( int $after, int $per_page ): array {
		$ids = self::ids( $after, $per_page );
		if ( $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_map( 'intval', $ids ), false, true );
		}
		$out = array();
		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );
			if ( ! $post ) {
				continue;
			}
			$image = (string) get_the_post_thumbnail_url( $post, 'full' );
			$extra = '';
			foreach ( self::stored( (int) $id ) as $video ) {
				$data = self::complete( $video, $post, $image );
				if ( ! $data ) {
					continue;
				}
				$extra .= '<video:video><video:thumbnail_loc>' . Xml::escape( $data['thumbnail'] ) . '</video:thumbnail_loc>'
					. '<video:title>' . Xml::escape( $data['name'] ) . '</video:title>'
					. '<video:description>' . Xml::escape( mb_substr( $data['description'], 0, 2048 ) ) . '</video:description>'
					. ( '' !== $data['content'] ? '<video:content_loc>' . Xml::escape( $data['content'] ) . '</video:content_loc>' : '' )
					. ( '' !== $data['embed'] ? '<video:player_loc>' . Xml::escape( $data['embed'] ) . '</video:player_loc>' : '' )
					. ( $data['duration'] > 0 && $data['duration'] <= 28800 ? '<video:duration>' . $data['duration'] . '</video:duration>' : '' )
					. '<video:publication_date>' . Xml::escape( $data['uploaded'] ) . '</video:publication_date></video:video>';
			}
			if ( '' !== $extra ) {
				$out[] = array(
					'loc'     => (string) get_permalink( $post ),
					'lastmod' => (string) $post->post_modified_gmt,
					'extra'   => $extra,
				);
			}
		}
		return $out;
	}

	/** @param array $sitemaps Sitemaps of other parts. */
	public static function sitemaps( $sitemaps ): array {
		$sitemaps          = (array) $sitemaps;
		$sitemaps['video'] = array(
			'count'      => static fn (): int => self::count(),
			'per_page'   => self::PER_FILE,
			'ids'        => static fn ( int $after, int $limit ): array => self::ids( $after, $limit ),
			'entries'    => static fn ( int $after, int $per_page ): array => self::entries( $after, $per_page ),
			'namespaces' => array( 'video' => self::NAMESPACE ),
		);
		return $sitemaps;
	}
}
