<?php
/**
 * Read side of the SEO abilities: audit, list, one object, suggestions.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

use UxStudio\Seo\Config;
use UxStudio\Seo\Meta;

defined( 'ABSPATH' ) || exit;

/**
 * Callers check the capability (see Abilities).
 */
final class Catalog {

	/** Counts of the problems of the site. */
	public static function audit(): array {
		self::require_index();
		$count = static fn ( array $filter ): int => Finder::count( $filter );
		$out   = array();
		foreach ( array( 'post', 'term' ) as $type ) {
			$base          = array( 'object_type' => $type );
			$out[ $type ] = array(
				'total'                 => $count( $base ),
				'no_own_title'          => $count( $base + array( 'missing' => 'title' ) ),
				'no_own_description'    => $count( $base + array( 'missing' => 'description' ) ),
				'duplicate_title'       => $count( $base + array( 'duplicate' => 'title' ) ),
				'duplicate_description' => $count( $base + array( 'duplicate' => 'description' ) ),
				'noindex'               => $count( $base + array( 'noindex' => true ) ),
				'no_sharing_image'      => $count( $base + array( 'missing' => 'og_image' ) ),
				'score_below_50'        => $count( $base + array( 'score_below' => 50 ) ),
			);
		}
		$out['images'] = array(
			'no_alt' => $count( array( 'object_type' => 'attachment', 'missing' => 'alt' ) ),
		);
		return $out;
	}

	/**
	 * @return array{items:array,cursor:int,total:int} Cursor 0 = no more.
	 */
	public static function list( array $in ): array {
		$filter = Finder::clean( $in );
		if ( 'attachment' !== $filter['object_type'] ) {
			self::require_index();
		}
		$limit = max( 1, min( 50, (int) ( $in['limit'] ?? 20 ) ) );
		$page  = Finder::page( $filter, max( 0, (int) ( $in['cursor'] ?? 0 ) ), $limit );
		$items = array();
		foreach ( $page['ids'] as $id ) {
			if ( ! Writer::can( $filter['object_type'], $id ) ) {
				continue;
			}
			$items[] = self::row( $filter['object_type'], $id );
		}
		return array(
			'items'  => $items,
			'cursor' => $page['cursor'],
			'total'  => Finder::count( $filter ),
		);
	}

	private static function row( string $type, int $id ): array {
		if ( 'attachment' === $type ) {
			return array(
				'type'  => $type,
				'id'    => $id,
				'label' => (string) get_the_title( $id ),
				'alt'   => Writer::read( $type, $id, 'alt' ),
			);
		}
		$source   = Source::for_object( $type, $id );
		$resolved = Source::resolved( $type, $id );
		$meta     = Meta::get( $type, $id );
		return array(
			'type'               => $type,
			'id'                 => $id,
			'subtype'            => $source['kind'],
			'label'              => $source['title'],
			'url'                => $source['url'],
			'title'              => $resolved['title'],
			'title_length'       => mb_strlen( $resolved['title'] ),
			'description'        => $resolved['description'],
			'description_length' => mb_strlen( $resolved['description'] ),
			'own_title'          => '' !== $meta['title'],
			'own_description'    => '' !== $meta['description'],
			'written_by'         => (string) $meta['source'],
			'keyword'            => (string) ( $meta['keywords'][0] ?? '' ),
			'score'              => (int) $meta['score'],
		);
	}

	public static function get( string $type, int $id ): array {
		if ( 'attachment' === $type ) {
			return self::row( $type, $id );
		}
		$meta = Meta::get( $type, $id );
		return self::row( $type, $id ) + array(
			'keywords'  => $meta['keywords'],
			'canonical' => $meta['canonical'],
			'robots'    => $meta['robots'],
			'og'        => $meta['og'],
			'history'   => array_slice( Meta::history( $type, $id ), 0, 5 ),
		);
	}

	/** AI suggestions for one object; writes nothing. */
	public static function suggest( string $type, int $id, string $kind, array $opts = array() ): array {
		if ( ! in_array( $kind, Suggester::TASKS, true ) ) {
			throw new AiError( 'invalid_kind', __( 'Unknown kind of suggestion.', 'ux-studio' ) );
		}
		// The style picks a sentence of the prompt: a known one or none.
		$tone = $opts['tone'] ?? '';
		if ( '' !== $tone && ! in_array( $tone, Prompts::TONES, true ) ) {
			throw new AiError( 'invalid_tone', __( 'Unknown style of suggestion.', 'ux-studio' ) );
		}
		$source = Source::for_object( $type, $id );
		// The caller's text ends up in a paid request: only the known options, each bounded. Own rule lines
		// come from a saved rule set, never from the request.
		$text = static fn ( string $key ): string => is_string( $opts[ $key ] ?? null ) ? mb_substr( sanitize_text_field( $opts[ $key ] ), 0, 200 ) : '';
		if ( '' !== $text( 'keyword' ) ) {
			$source['keyword'] = $text( 'keyword' );
		}
		$rules_id = sanitize_key( $text( 'rules_id' ) );
		$opts     = array(
			'count' => (int) ( $opts['count'] ?? 0 ),
			'tone'  => $tone,
		);
		if ( '' !== $rules_id ) {
			$opts['rule_set'] = Rules::find( $rules_id ) ?? array();
		}
		$suggester = Jobs::suggester();
		switch ( $kind ) {
			case 'titles':
				return $suggester->titles( $source, $opts );
			case 'descriptions':
				return $suggester->descriptions( $source, $opts );
			case 'og':
				return $suggester->og( $source, $opts );
			case 'keywords':
				return $suggester->keywords( $source );
			case 'alt':
				return $suggester->alts( $source, $opts );
			case 'schema':
				return $suggester->schema( $source );
			case 'links':
				return $suggester->links( $source, self::link_candidates( $id ) );
			default:
				return $suggester->advice( $source );
		}
	}

	/** Published pages that a text may link to. */
	public static function link_candidates( int $exclude = 0, string $exclude_url = '' ): array {
		$posts = get_posts(
			array(
				'post_type'        => array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) ),
				'post_status'      => 'publish',
				'has_password'     => false,
				'numberposts'      => 61,
				'orderby'          => 'modified',
				'suppress_filters' => false,
			)
		);
		$out   = array();
		foreach ( $posts as $post ) {
			$url = (string) get_permalink( $post );
			if ( (int) $post->ID !== $exclude && ( '' === $exclude_url || untrailingslashit( $url ) !== untrailingslashit( $exclude_url ) ) ) {
				$out[] = array(
					'id'    => (int) $post->ID,
					'title' => html_entity_decode( (string) $post->post_title, ENT_QUOTES, 'UTF-8' ),
					'url'   => $url,
				);
			}
		}
		return array_slice( $out, 0, 60 );
	}

	private static function require_index(): void {
		if ( ! Config::get( 'enabled', false ) ) {
			throw new AiError( 'seo_off', __( 'Switch SEO on first: the overview is built from its index.', 'ux-studio' ), 409 );
		}
	}
}
