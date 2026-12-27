<?php
/**
 * Tells caches, Facebook and search engines when the preview of a page changed.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Social;

use UxStudio\Core\ActivityLog;
use UxStudio\Core\Security;
use UxStudio\Modules\IndexingNotice\Dispatcher;
use UxStudio\Modules\IndexingNotice\Eligibility;
use UxStudio\Modules\IndexingNotice\FacebookScraper;
use UxStudio\Modules\IndexingNotice\IndexNow;
use UxStudio\Modules\IndexingNotice\SocialQueue;
use UxStudio\Plugin;
use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Index;
use UxStudio\Seo\Queue;
use UxStudio\Seo\Resolver;

defined( 'ABSPATH' ) || exit;

/**
 * Order for one page: derivative image, fingerprint, page cache, then (from the send queue, later) Facebook and
 * IndexNow. Nothing is sent when the fingerprint did not change. Always with the site's own keys.
 */
final class Refresh {

	public const SECRET = 'uxstudio_secret_seo_fb_app_secret';
	public const STATE  = 'uxstudio_seo_social_queue';

	/** A sweep waits while this many addresses are still waiting to be sent. */
	public const BACKLOG = 100;

	/** Seconds after a change before the page is looked at (the editor saves meta after the post). */
	private const SETTLE = 60;

	/** Seconds one send run may spend on network calls. */
	private const BUDGET = 15;

	public static function init(): void {
		add_action( 'uxstudio_seo_settings_saved', array( self::class, 'on_settings' ), 20 );
		add_filter( 'uxstudio_indexing_auto_steps', array( self::class, 'legacy_steps' ) );

		Queue::handler( 'social_object', array( self::class, 'handle_object' ), 10 );
		Queue::handler( 'social_send', array( self::class, 'handle_send' ), 1 );
		Queue::handler( 'social_sweep', array( self::class, 'handle_sweep' ), 2 );
		Queue::handler( 'og_cleanup', array( self::class, 'handle_cleanup' ), 1 );

		// Changes of content are followed only while SEO is on.
		if ( ! Config::enabled() ) {
			return;
		}
		add_action( 'wp_after_insert_post', array( self::class, 'on_post' ), 30, 1 );
		add_action( 'added_post_meta', array( self::class, 'on_thumbnail' ), 20, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_thumbnail' ), 20, 3 );
		add_action( 'deleted_post_meta', array( self::class, 'on_thumbnail' ), 20, 3 );
		add_action( 'uxstudio_seo_meta_updated', array( self::class, 'on_meta' ), 10, 2 );
		add_action( 'created_term', array( self::class, 'on_term' ), 30 );
		add_action( 'edited_term', array( self::class, 'on_term' ), 30 );
		add_action( 'before_delete_post', array( self::class, 'on_deleted_post' ) );
		add_action( 'pre_delete_term', array( self::class, 'on_deleted_term' ) );
		foreach ( array( 'blogname', 'blogdescription', 'show_on_front', 'page_on_front' ) as $option ) {
			add_action( 'update_option_' . $option, array( self::class, 'on_home' ) );
		}
		add_action( 'uxstudio_media_replaced', array( self::class, 'on_media' ) );
	}

	/** Is the automatic refresh on? */
	public static function enabled(): bool {
		return Config::enabled() && (bool) Config::get( 'social.refresh_enabled', true ) && Coexist::output_allowed();
	}

	/* ── Triggers ── */

	public static function request( string $ref, string $reason = 'save', int $delay = self::SETTLE ): void {
		if ( '' !== $ref && self::enabled() ) {
			Queue::push( 'social_object', $ref, array( 'ref' => $ref, 'reason' => $reason ), $delay );
		}
	}

	public static function on_post( $post_id ): void {
		$post = get_post( $post_id );
		if ( $post && 'publish' === $post->post_status && is_post_type_viewable( $post->post_type )
			&& ! wp_is_post_revision( $post_id ) && ! wp_is_post_autosave( $post_id ) ) {
			self::request( Store::ref( Context::for_post( (int) $post_id ) ) );
		}
	}

	public static function on_thumbnail( $meta_id, $post_id, $key ): void {
		if ( '_thumbnail_id' === $key ) {
			self::on_post( $post_id );
		}
	}

	public static function on_meta( $type, $id ): void {
		self::request( $type . ':' . (int) $id );
	}

	public static function on_term( $term_id ): void {
		self::request( 'term:' . (int) $term_id );
	}

	public static function on_deleted_post( $post_id ): void {
		OgImages::forget( 'post:' . (int) $post_id );
	}

	public static function on_deleted_term( $term_id ): void {
		OgImages::forget( 'term:' . (int) $term_id );
	}

	public static function on_home(): void {
		self::request( Store::ref( Context::for_home() ) );
	}

	/** Titles, templates or the default image changed: walk the whole site. */
	public static function on_settings( $section ): void {
		if ( in_array( $section, array( 'titles', 'social' ), true ) && self::enabled() ) {
			self::sweep();
		}
	}

	/** A media file was replaced: the pages that use it, and everything when it is a site-wide image. */
	public static function on_media( $attachment_id ): void {
		global $wpdb;
		$id     = (int) $attachment_id;
		$shared = array_map( 'intval', array( Config::get( 'social.default_image_id', 0 ), Config::get( 'social.template.logo_id', 0 ), Config::get( 'social.template.watermark_id', 0 ) ) );
		if ( in_array( $id, $shared, true ) ) {
			Config::compile();
			self::sweep();
			return;
		}
		foreach ( array( 'post' => array( $wpdb->postmeta ?? '', 'post_id' ), 'term' => array( $wpdb->termmeta ?? '', 'term_id' ) ) as $type => $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names of WordPress.
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT {$table[1]} FROM {$table[0]} WHERE meta_key IN ('_thumbnail_id','thumbnail_id') AND meta_value = %s LIMIT 200", (string) $id ) );
			foreach ( (array) $ids as $object_id ) {
				self::request( $type . ':' . (int) $object_id, 'media', 5 );
			}
			// An image chosen for the page is inside the serialised SEO data.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT {$table[1]} FROM {$table[0]} WHERE meta_key = '_uxstudio_seo' AND meta_value LIKE %s LIMIT 200", '%"image_id";i:' . $id . ';%' ) );
			foreach ( (array) $ids as $object_id ) {
				self::request( $type . ':' . (int) $object_id, 'media', 5 );
			}
		}
	}

	/** Start the walk over posts, terms and the pages without an object. */
	public static function sweep( bool $missing_only = false ): void {
		Queue::push(
			'social_sweep',
			$missing_only ? 'missing' : 'all',
			array(
				'type'    => 'post',
				'cursor'  => 0,
				'missing' => $missing_only,
			)
		);
	}

	/* ── Queue handlers ── */

	public static function handle_object( array $payload ): void {
		self::process( (string) ( $payload['ref'] ?? '' ), false, (string) ( $payload['reason'] ?? 'save' ) );
	}

	public static function handle_cleanup(): void {
		OgImages::cleanup();
	}

	public static function handle_send(): void {
		self::drain();
	}

	/**
	 * One batch of the walk, then itself again.
	 *
	 * @param array $payload type, cursor, missing.
	 */
	public static function handle_sweep( array $payload, string $key = 'all' ): void {
		global $wpdb;
		$type    = (string) ( $payload['type'] ?? 'post' );
		$cursor  = (int) ( $payload['cursor'] ?? 0 );
		$missing = ! empty( $payload['missing'] );
		if ( count( self::state()['items'] ) >= self::BACKLOG ) {
			Queue::push( 'social_sweep', $key, $payload, 10 * MINUTE_IN_SECONDS );
			return;
		}
		$batch = 20;
		if ( 'term' === $type ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_id > %d ORDER BY term_id LIMIT %d", $cursor, $batch ) );
		} elseif ( 'post' === $type ) {
			$types = array_values( get_post_types( array( 'public' => true ) ) );
			$in    = implode( ',', array_fill( 0, max( 1, count( $types ) ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status = 'publish' AND post_type IN ({$in}) ORDER BY ID LIMIT %d", array_merge( array( $cursor ), $types ? $types : array( '' ), array( $batch ) ) ) );
		} else {
			$ids = array();
			self::one( Store::ref( Context::for_home() ), $missing );
			foreach ( get_post_types( array( 'public' => true ) ) as $name ) {
				if ( get_post_type_archive_link( $name ) && 'post' !== $name ) {
					self::one( 'archive:' . $name, $missing );
				}
			}
			return;
		}
		$ids = array_map( 'intval', (array) $ids );
		if ( 'post' === $type && $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids );
		}
		foreach ( $ids as $id ) {
			self::one( $type . ':' . $id, $missing );
		}
		if ( count( $ids ) === $batch ) {
			$payload['cursor'] = (int) end( $ids );
		} else {
			$payload['type']   = 'post' === $type ? 'term' : 'static';
			$payload['cursor'] = 0;
		}
		Queue::push( 'social_sweep', $key, $payload, 5 );
	}

	/** One page of a walk; "missing" only draws images for pages that have none of their own. */
	private static function one( string $ref, bool $missing ): void {
		if ( $missing ) {
			$source = OgImages::source( Store::context( $ref ) )['source'];
			if ( ! in_array( $source, array( 'template', 'none', 'default', 'content' ), true ) ) {
				return;
			}
		}
		self::process( $ref, false, 'sweep' );
	}

	/* ── One page ── */

	/** What a network would see of the page. */
	public static function fingerprint( Context $context ): string {
		$resolver = new Resolver( $context );
		$og       = $resolver->og();
		$url      = (string) ( $og['image']['url'] ?? '' );
		$content  = '';
		// A derivative carries the hash of its content in the address already.
		if ( '' !== $url && ! str_contains( $url, '/' . OgImages::DIR . '/' ) ) {
			$file    = OgImages::local_file( $og['image'] );
			$content = '' !== $file ? (string) md5_file( $file ) : '';
		}
		return sha1( (string) wp_json_encode( array( $og['title'], $og['description'], $url, $content, $resolver->canonical() ) ) );
	}

	/** Why the page must not be announced, '' when it may. */
	private static function reason( Context $context ): string {
		$post  = $context->object instanceof \WP_Post ? $context->object : null;
		$facts = array(
			'blog_public' => (int) get_option( 'blog_public', 1 ),
			'status'      => $post ? (string) $post->post_status : 'publish',
			'viewable'    => $post ? is_post_type_viewable( $post->post_type ) : ( ! $context->object instanceof \WP_Term || is_taxonomy_viewable( $context->object->taxonomy ) ),
			'password'    => $post && '' !== (string) $post->post_password,
			'noindex'     => ! ( new Resolver( $context ) )->robots()['index'],
		);
		if ( $post ) {
			$full = Dispatcher::facts_for( $post, false );
			$facts['maintenance'] = $full['maintenance'];
			$facts['paused']      = $full['paused'];
		}
		return Eligibility::reason( $facts );
	}

	/**
	 * Image, fingerprint, cache, send queue.
	 *
	 * @param bool   $force  "Refresh now": send even when nothing changed, at once.
	 * @param string $reason save|media|sweep|manual.
	 * @return array{state:string,reason:string}
	 */
	public static function process( string $ref, bool $force = false, string $reason = 'save' ): array {
		$context = Store::context( $ref );
		$result  = static fn ( string $state, string $why = '' ): array => array(
			'state'  => $state,
			'reason' => $why,
		);
		if ( '' === Store::ref( $context ) ) {
			return $result( 'skipped', 'not_found' );
		}
		$ref  = Store::ref( $context );
		$why  = self::reason( $context );
		if ( '' !== $why ) {
			return $result( 'skipped', $why );
		}

		// Has the preview changed since the index last saw the page? Asked before the image is made, so that the
		// first copy of an unchanged picture does not count as a change.
		$before  = 'sweep' === $reason ? self::indexed_fingerprint( $ref ) : '';
		$differs = '' !== $before && self::index_format( $context ) !== $before;

		$built = OgImages::build( $ref );
		if ( is_wp_error( $built ) ) {
			// The original image is shared instead, the refresh goes on.
			error_log( 'UX1 Studio SEO, sharing image of ' . $ref . ': ' . $built->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		list( $type, $id ) = Store::split( $ref );
		if ( 'post' === $type || 'term' === $type ) {
			Index::touch( $type, (int) $id );
		}

		$resolver    = new Resolver( $context );
		$url         = $resolver->permalink();
		$fingerprint = self::fingerprint( $context );
		$modified    = $context->object instanceof \WP_Post ? (string) $context->object->post_modified_gmt : '';
		$status      = Store::get( $ref, Store::STATUS );
		$changed     = $force || ( $status['fp'] ?? '' ) !== $fingerprint;
		$page        = sha1( $fingerprint . $modified );
		// The content changed (not necessarily the preview): search engines want to know.
		$announce = 'sweep' !== $reason && ( $status['page'] ?? '' ) !== $page;

		if ( ! $changed && ! $announce ) {
			return $result( 'unchanged' );
		}
		$record = array_merge(
			$status,
			array(
				'fp'   => $fingerprint,
				'page' => $page,
				'url'  => $url,
				'time' => time(),
			)
		);
		// A walk over a site that was never tracked only takes note, it does not announce thousands of pages.
		if ( ! $force && 'sweep' === $reason && ! isset( $status['fp'] ) && ! $differs ) {
			Store::set( $ref, Store::STATUS, array_merge( $record, array( 'state' => 'baseline' ) ) );
			return $result( 'baseline' );
		}

		CachePurge::url( $url, $type, (int) $id );

		$steps = self::steps( $context, $changed );
		if ( $changed ) {
			$record['facebook'] = array( 'status' => in_array( SocialQueue::STEP_SOCIAL, $steps['queue'], true ) ? 'queued' : $steps['facebook'] );
			$record['state']    = $steps['queue'] ? 'queued' : $steps['facebook'];
		} elseif ( $steps['queue'] ) {
			$record['state'] = 'queued';
		}
		if ( in_array( SocialQueue::STEP_INDEXNOW, $steps['queue'], true ) ) {
			$record['indexnow'] = array( 'status' => 'queued' );
		}
		Store::set( $ref, Store::STATUS, $record );
		if ( ! $steps['queue'] ) {
			return $result( (string) ( $record['state'] ?? 'unchanged' ) );
		}

		$now      = time();
		$previous = self::state();
		$queue    = SocialQueue::add( $previous, $url, 'post' === $type ? (int) $id : 0, $now, $steps['queue'] );
		if ( $force ) {
			$queue['items'][ $url ]['due'] = $now;
		}
		$queue['refs'] = array( $url => $ref ) + $previous['refs'];
		self::save_state( $queue );
		if ( $force ) {
			self::drain( $url );
			return $result( (string) ( Store::get( $ref, Store::STATUS )['state'] ?? 'queued' ) );
		}
		self::schedule();
		return $result( 'queued' );
	}

	/** The fingerprint in the shape Index::touch() stores it. */
	private static function index_format( Context $context ): string {
		$resolver = new Resolver( $context );
		$og       = $resolver->og();
		return sha1( implode( '|', array( $og['title'], $og['description'], $og['url'], $og['image']['url'] ?? '', $resolver->canonical() ) ) );
	}

	private static function indexed_fingerprint( string $ref ): string {
		global $wpdb;
		list( $type, $id ) = Store::split( $ref );
		if ( ( 'post' !== $type && 'term' !== $type ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return '';
		}
		Index::ensure();
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT og_fingerprint FROM {$wpdb->prefix}uxstudio_seo_index WHERE object_type = %s AND object_id = %d", $type, (int) $id ) );
	}

	/* ── Who sends what ── */

	/** Keys for Facebook: the SEO ones, else the own keys of Indexing & Sharing. */
	public static function keys(): array {
		$id     = (string) Config::get( 'social.facebook_app_id', '' );
		$secret = Security::get_secret( self::SECRET );
		if ( '' === $secret ) {
			$legacy = self::legacy();
			$secret = $legacy['secret'];
			$id     = '' !== $secret && '' !== $legacy['app_id'] ? $legacy['app_id'] : $id;
		}
		return FacebookScraper::is_app_id( $id ) && '' !== $secret ? array( $id, $secret ) : array( '', '' );
	}

	/**
	 * State of the module Indexing & Sharing.
	 *
	 * @return array{social:bool,indexnow:bool,source:string,app_id:string,secret:string}
	 */
	public static function legacy(): array {
		$out     = array(
			'social'   => false,
			'indexnow' => false,
			'source'   => 'ca',
			'app_id'   => '',
			'secret'   => '',
		);
		$modules = class_exists( Plugin::class ) ? ( Plugin::instance()->modules ?? null ) : null;
		if ( null === $modules || ! in_array( 'indexing-notice', $modules->enabled_ids(), true ) ) {
			return (array) apply_filters( 'uxstudio_seo_legacy_sharing', $out );
		}
		$module = $modules->instance( 'indexing-notice' );
		if ( $module ) {
			$out = array(
				'social'   => (bool) $module->setting( 'social_refresh_enabled', false ),
				'indexnow' => (bool) $module->setting( 'indexnow_enabled', true ),
				'source'   => (string) $module->setting( 'social_key_source', 'ca' ),
				'app_id'   => (string) $module->setting( 'social_fb_app_id', '' ),
				'secret'   => $module->fb_secret(),
			);
		}
		return (array) apply_filters( 'uxstudio_seo_legacy_sharing', $out );
	}

	/**
	 * @return array{queue:string[],facebook:string} Steps to queue; what Facebook gets otherwise (manual|handled|off).
	 */
	private static function steps( Context $context, bool $preview_changed ): array {
		$legacy   = self::legacy();
		$post     = $context->object instanceof \WP_Post;
		$queue    = array();
		$facebook = 'off';
		if ( $preview_changed ) {
			if ( $post && $legacy['social'] && 'ca' === $legacy['source'] ) {
				// The site has the Network app mode switched on; do not send the same page twice.
				$facebook = 'handled';
			} elseif ( '' !== self::keys()[0] ) {
				$queue[] = SocialQueue::STEP_SOCIAL;
			} else {
				$facebook = 'manual';
			}
		}
		if ( Config::get( 'social.refresh_indexnow', true ) && ! ( $post && $legacy['indexnow'] ) && ! IndexNow::foreign_senders() ) {
			$queue[] = SocialQueue::STEP_INDEXNOW;
		}
		return array(
			'queue'    => $queue,
			'facebook' => $facebook,
		);
	}

	/**
	 * Filter uxstudio_indexing_auto_steps: with own keys this module refreshes the preview (after the caches are
	 * emptied), so Indexing & Sharing must not do it too.
	 */
	public static function legacy_steps( $steps ): array {
		$steps  = (array) $steps;
		$legacy = self::legacy();
		if ( self::enabled() && 'own' === $legacy['source'] && '' !== self::keys()[0] ) {
			$steps = array_values( array_diff( $steps, array( SocialQueue::STEP_SOCIAL ) ) );
		}
		return $steps;
	}

	/* ── Send queue ── */

	/** @return array{items:array,sent:array,refs:array<string,string>} */
	public static function state(): array {
		$raw = get_option( self::STATE, array() );
		return SocialQueue::normalize( $raw ) + array( 'refs' => (array) ( $raw['refs'] ?? array() ) );
	}

	private static function save_state( array $queue ): void {
		$queue['refs'] = array_intersect_key( (array) ( $queue['refs'] ?? array() ), $queue['items'] );
		update_option( self::STATE, $queue, false );
	}

	private static function schedule(): void {
		$next = SocialQueue::next_due( self::state() );
		if ( null !== $next ) {
			Queue::push( 'social_send', 'all', array(), max( 5, $next - time() ) );
		}
	}

	/**
	 * Send what is due.
	 *
	 * @param string $only Only this address ("refresh now").
	 */
	public static function drain( string $only = '' ): void {
		$state = self::state();
		$due   = SocialQueue::due( $state, time(), SocialQueue::BATCH_OWN );
		if ( '' !== $only ) {
			$due = array_intersect_key( $due, array( $only => true ) );
		}
		list( $app_id, $secret ) = self::keys();

		$start   = microtime( true );
		$wait    = false;
		$reports = array();
		$results = array();
		foreach ( $due as $url => $item ) {
			// The rest waits for the next run, no attempt is spent on it.
			if ( $reports && microtime( true ) - $start > self::BUDGET ) {
				break;
			}
			$reports[ $url ] = array();
			$results[ $url ] = array();
			if ( ! in_array( SocialQueue::STEP_SOCIAL, $item['steps'], true ) ) {
				continue;
			}
			if ( '' === $app_id ) {
				$results[ $url ][ SocialQueue::STEP_SOCIAL ] = 'drop';
				$reports[ $url ]['facebook']                 = array( 'status' => 'manual' );
				continue;
			}
			if ( $wait ) {
				// A rate limit answer applies to the whole app.
				$results[ $url ][ SocialQueue::STEP_SOCIAL ] = 900;
				$reports[ $url ]['facebook']                 = array(
					'status' => 'retry',
					'error'  => __( 'Facebook asked to wait (too many calls).', 'ux-studio' ),
				);
				continue;
			}
			$answer = FacebookScraper::scrape( $url, $app_id, $secret );
			if ( $answer['ok'] ) {
				$results[ $url ][ SocialQueue::STEP_SOCIAL ] = 'done';
				$reports[ $url ]['facebook']                 = array(
					'status' => 'ok',
					'title'  => sanitize_text_field( (string) ( $answer['og_title'] ?? '' ) ),
					'image'  => esc_url_raw( (string) ( $answer['og_image'] ?? '' ) ),
				);
			} else {
				$wait                                        = $answer['rate'];
				$results[ $url ][ SocialQueue::STEP_SOCIAL ] = $wait ? 900 : 600;
				$reports[ $url ]['facebook']                 = array(
					'status' => 'retry',
					'error'  => (string) ( $answer['error'] ?? '' ),
				);
			}
		}

		$index = array();
		foreach ( array_keys( $reports ) as $url ) {
			if ( in_array( SocialQueue::STEP_INDEXNOW, $due[ $url ]['steps'], true ) ) {
				$index[] = $url;
			}
		}
		foreach ( $index ? self::send_indexnow( $index ) : array() as $url => $row ) {
			$results[ $url ][ SocialQueue::STEP_INDEXNOW ] = $row['outcome'];
			$reports[ $url ]['indexnow']                   = $row['report'];
		}

		$queue = self::state();
		$refs  = $queue['refs'];
		foreach ( $results as $url => $row ) {
			$attempts = (int) ( $queue['items'][ $url ]['attempts'] ?? 0 );
			$queue    = SocialQueue::settle( $queue, $url, $row, time() ) + array( 'refs' => $refs );
			$ref      = (string) ( $refs[ $url ] ?? '' );
			if ( '' === $ref ) {
				continue;
			}
			$report = $reports[ $url ];
			$waits  = isset( $queue['items'][ $url ] );
			foreach ( $report as $network => $data ) {
				if ( 'retry' === $data['status'] && ( ! $waits || $attempts + 1 >= SocialQueue::MAX_ATTEMPTS ) ) {
					$report[ $network ]['status'] = 'failed';
				}
			}
			$status   = array_merge( Store::get( $ref, Store::STATUS ), $report );
			$problems = array_filter( $report, static fn ( array $r ): bool => 'failed' === $r['status'] );
			$status['state'] = $waits ? 'queued' : ( $problems ? 'error' : ( 'manual' === ( $status['facebook']['status'] ?? '' ) ? 'manual' : 'sent' ) );
			$status['time']  = time();
			Store::set( $ref, Store::STATUS, $status );
			if ( class_exists( ActivityLog::class ) && ( $problems || '' !== $only ) ) {
				ActivityLog::log( 'ai-markdown', 'sharing_refresh', '', 0, array( 'url' => $url, 'result' => $report ) );
			}
		}
		self::save_state( $queue );
		self::schedule();
	}

	/** @return array<string, array{outcome:string|int,report:array}> */
	private static function send_indexnow( array $urls ): array {
		$result = IndexNow::submit( $urls );
		if ( is_wp_error( $result ) ) {
			$outcome = 'uxstudio_indexnow_empty' === $result->get_error_code() ? 'drop' : 600;
			$report  = array(
				'status' => 'drop' === $outcome ? 'failed' : 'retry',
				'error'  => $result->get_error_message(),
			);
		} else {
			$map     = array(
				'ok'    => array( 'done', 'ok' ),
				'rate'  => array( 900, 'retry' ),
				'error' => array( 600, 'retry' ),
			);
			$pair    = $map[ $result['status'] ] ?? array( 'drop', 'failed' );
			$outcome = $pair[0];
			$report  = array(
				'status' => $pair[1],
				'http'   => $result['http'],
			);
		}
		return array_fill_keys( $urls, array( 'outcome' => $outcome, 'report' => $report ) );
	}

	/* ── For the panel ── */

	/** Status of a page per network, with the manual tools. */
	public static function status( string $ref ): array {
		$context = Store::context( $ref );
		$url     = '' === Store::ref( $context ) ? '' : ( new Resolver( $context ) )->permalink();
		$status  = Store::get( $ref, Store::STATUS );
		$keys    = '' !== self::keys()[0];
		$legacy  = self::legacy();
		$handled = $context->object instanceof \WP_Post && $legacy['social'] && 'ca' === $legacy['source'];
		$encoded = rawurlencode( $url );
		$manual  = static fn ( string $id, string $label, string $note, string $link = '' ): array => array(
			'id'     => $id,
			'label'  => $label,
			'mode'   => 'manual',
			'status' => 'manual',
			'note'   => $note,
			'link'   => $link,
		);
		$facebook = (array) ( $status['facebook'] ?? array() );
		return array(
			'url'      => $url,
			'state'    => (string) ( $status['state'] ?? 'never' ),
			'time'     => (int) ( $status['time'] ?? 0 ),
			'networks' => array(
				array(
					'id'     => 'facebook',
					'label'  => 'Facebook, Messenger',
					'mode'   => $handled ? 'handled' : ( $keys ? 'auto' : 'manual' ),
					'status' => (string) ( $facebook['status'] ?? 'never' ),
					'error'  => (string) ( $facebook['error'] ?? '' ),
					'title'  => (string) ( $facebook['title'] ?? '' ),
					'image'  => (string) ( $facebook['image'] ?? '' ),
					'note'   => $handled ? __( 'Refreshed by Indexing & Sharing through UX1 Network app.', 'ux-studio' ) : ( $keys ? '' : __( 'Without your own Facebook app keys use the Sharing Debugger.', 'ux-studio' ) ),
					'link'   => 'https://developers.facebook.com/tools/debug/?q=' . $encoded,
				),
				array(
					'id'     => 'indexnow',
					'label'  => 'Bing, Seznam, Yandex (IndexNow)',
					'mode'   => 'auto',
					'status' => (string) ( $status['indexnow']['status'] ?? 'never' ),
					'error'  => (string) ( $status['indexnow']['error'] ?? '' ),
					'note'   => '',
					'link'   => '',
				),
				$manual( 'instagram', 'Instagram, Threads, WhatsApp', __( 'Meta documents no way to refresh these. A new image address helps.', 'ux-studio' ) ),
				$manual( 'linkedin', 'LinkedIn', __( 'No automatic refresh. The Post Inspector fetches the page again when you open it.', 'ux-studio' ), 'https://www.linkedin.com/post-inspector/inspect/' . $encoded ),
				$manual( 'pinterest', 'Pinterest', __( 'No automatic refresh.', 'ux-studio' ), 'https://developers.pinterest.com/tools/url-debugger/?link=' . $encoded ),
				$manual( 'other', 'X, Slack, Discord', __( 'No way to force it. The old preview expires by itself.', 'ux-studio' ) ),
			),
		);
	}
}
