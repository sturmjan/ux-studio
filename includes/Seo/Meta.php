<?php
/**
 * Per-object SEO data.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * One meta row `_uxstudio_seo` for posts, terms and users. A missing key means "inherit"; defaults are never
 * stored. The old `_uxstudio_ai_seo_*` keys are read as a fallback and, for posts, kept in step with the new row
 * (MCP tools, the bulk fixer and the old score panel still use them).
 */
final class Meta {

	public const KEY     = '_uxstudio_seo';
	public const HISTORY = '_uxstudio_seo_history';

	public const TYPES = array( 'post', 'term', 'user' );

	/** Legacy key => new key. */
	private const LEGACY = array(
		'_uxstudio_ai_seo_title'       => 'title',
		'_uxstudio_ai_seo_description' => 'description',
		'_uxstudio_ai_seo_keywords'    => 'keywords',
	);

	/** Keys only the old score panel writes. */
	private const FOCUS = '_uxstudio_ai_seo_focus_keyword';
	private const SCORE = '_uxstudio_ai_seo_score';

	/** @var array<string, array> Unsaved values used for previews, "type:id" => stored shape. */
	private static array $override = array();

	/** Guard against the mirror hooks reacting to our own writes. */
	private static bool $writing = false;

	/**
	 * May the current user read and change the SEO data of this object? The only rule for it. Everybody may
	 * `edit_user` their own account, so an author page also needs somebody who writes content.
	 *
	 * @param string $type post|term|user.
	 * @param int    $id   Object id.
	 */
	public static function can_edit( string $type, int $id ): bool {
		if ( $id <= 0 || ! in_array( $type, self::TYPES, true ) ) {
			return false;
		}
		return current_user_can( 'edit_' . $type, $id ) && ( 'user' !== $type || current_user_can( 'edit_posts' ) );
	}

	/**
	 * Follow writes to the legacy keys (the old editor panel saves them directly).
	 */
	public static function init(): void {
		foreach ( array( 'added_post_meta', 'updated_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'on_legacy_write' ), 10, 4 );
		}
	}

	/**
	 * A legacy key was written: copy it into the new row, if the object has one (otherwise the fallback reads it).
	 *
	 * @param mixed  $meta_id Meta row id.
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @param mixed  $value   New value.
	 */
	public static function on_legacy_write( $meta_id, $post_id, $key, $value ): void {
		if ( self::$writing || ( ! isset( self::LEGACY[ $key ] ) && self::FOCUS !== $key && self::SCORE !== $key ) || ! is_scalar( $value ) ) {
			return;
		}
		$stored = self::raw( 'post', (int) $post_id );
		if ( ! $stored ) {
			return;
		}
		if ( self::SCORE === $key ) {
			$field = 'score';
			$patch = array( 'score' => (int) $value );
		} elseif ( self::FOCUS === $key ) {
			// The focus keyword is the first one; the others stay.
			$field = 'keywords';
			$focus = trim( (string) $value );
			$rest  = array_slice( (array) ( $stored['keywords'] ?? array() ), 1 );
			$patch = array( 'keywords' => '' === $focus ? $rest : array_values( array_unique( array_merge( array( $focus ), $rest ) ) ) );
		} else {
			$field = self::LEGACY[ $key ];
			$patch = array( $field => 'keywords' === $field ? self::split_keywords( (string) $value ) : (string) $value );
		}
		$next = self::sanitize( self::merge( $stored, $patch ) );
		if ( $next !== $stored ) {
			// A person typed it: bulk AI jobs must not take it for their own text.
			if ( ( 'title' === $field || 'description' === $field ) && isset( $next['source'] ) ) {
				$next['source'] = 'manual';
			}
			self::$writing = true;
			self::write( 'post', (int) $post_id, $next );
			self::$writing = false;
			Index::touch( 'post', (int) $post_id );
		}
	}

	/**
	 * The stored row as it is (without fallback).
	 *
	 * @param string $type post|term|user.
	 * @param int    $id   Object id.
	 * @return array<string, mixed>
	 */
	public static function raw( string $type, int $id ): array {
		if ( isset( self::$override[ $type . ':' . $id ] ) ) {
			return self::$override[ $type . ':' . $id ];
		}
		if ( $id <= 0 || ! in_array( $type, self::TYPES, true ) ) {
			return array();
		}
		$value = get_metadata( $type, $id, self::KEY, true );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Every key of the shape, with "inherit" values filled in.
	 *
	 * @param string $type post|term|user.
	 * @param int    $id   Object id.
	 * @return array<string, mixed>
	 */
	public static function get( string $type, int $id ): array {
		$stored = self::raw( $type, $id );
		if ( $id > 0 && 'post' === $type && ! isset( self::$override[ $type . ':' . $id ] ) ) {
			$stored += self::legacy( $type, $id, $stored );
		}

		$shape = self::shape();
		$out   = array_merge( $shape, array_intersect_key( $stored, $shape ) );
		foreach ( array( 'robots', 'og', 'x' ) as $key ) {
			$out[ $key ] = array_merge( $shape[ $key ], (array) $out[ $key ] );
		}
		return $out;
	}

	/**
	 * Values of the old keys for what the new row does not hold.
	 *
	 * @param string $type   Object type.
	 * @param int    $id     Object id.
	 * @param array  $stored New row.
	 * @return array<string, mixed>
	 */
	private static function legacy( string $type, int $id, array $stored ): array {
		$out = array();
		foreach ( array( 'title', 'description' ) as $key ) {
			if ( ! isset( $stored[ $key ] ) ) {
				$value = (string) get_metadata( $type, $id, '_uxstudio_ai_seo_' . $key, true );
				if ( '' !== $value ) {
					$out[ $key ] = $value;
				}
			}
		}
		if ( ! isset( $stored['keywords'] ) ) {
			$keywords = self::split_keywords( (string) get_metadata( $type, $id, '_uxstudio_ai_seo_keywords', true ) );
			$focus    = trim( (string) get_metadata( $type, $id, '_uxstudio_ai_seo_focus_keyword', true ) );
			if ( '' !== $focus ) {
				$keywords = array_values( array_unique( array_merge( array( $focus ), $keywords ) ) );
			}
			if ( $keywords ) {
				$out['keywords'] = $keywords;
			}
		}
		if ( ! isset( $stored['score'] ) ) {
			$score = get_metadata( $type, $id, '_uxstudio_ai_seo_score', true );
			if ( is_numeric( $score ) ) {
				$out['score'] = max( 0, min( 100, (int) $score ) );
			}
		}
		return $out;
	}

	/** The full shape with its "inherit" values. */
	private static function shape(): array {
		return array(
			'title'         => '',
			'description'   => '',
			'canonical'     => '',
			'robots'        => array(
				'index'             => null,
				'follow'            => null,
				'noarchive'         => false,
				'noimageindex'      => false,
				'nosnippet'         => false,
				'max_snippet'       => null,
				'max_video_preview' => null,
				'max_image_preview' => null,
			),
			'keywords'      => array(),
			'score'         => 0,
			'og'            => array(
				'title'       => '',
				'description' => '',
				'image_id'    => 0,
				'image_url'   => '',
				'focal'       => null,
				'template'    => '',
			),
			'x'             => array(
				'title'       => '',
				'description' => '',
				'image_id'    => 0,
				'image_url'   => '',
				'card'        => '',
				'use_og'      => true,
			),
			'primary'       => array(),
			'breadcrumb'    => '',
			'pillar'        => false,
			'schema'        => array(),
			'news'          => array(),
			'video'         => array(),
			'product'       => array(),
			'lock_modified' => false,
			'source'        => '',
		);
	}

	/**
	 * Deep merge a patch into the row, sanitise and save it.
	 *
	 * @param string $type   post|term|user.
	 * @param int    $id     Object id.
	 * @param array  $patch  Partial values; null removes a key.
	 * @param string $source manual|ai|import|rule.
	 * @return array<string, mixed> The object's data after the update.
	 */
	public static function update( string $type, int $id, array $patch, string $source = 'manual' ): array {
		if ( $id <= 0 || ! in_array( $type, self::TYPES, true ) ) {
			return self::shape();
		}
		$old = self::get( $type, $id );
		// Start from what is effective now, so that legacy values move into the new row on the first write.
		$base = self::raw( $type, $id );
		if ( 'post' === $type ) {
			$base += self::legacy( $type, $id, $base );
		}
		$next = self::sanitize( self::merge( $base, $patch ) );

		$changed = ( $old['title'] !== ( $next['title'] ?? '' ) ) || ( $old['description'] !== ( $next['description'] ?? '' ) );
		if ( $changed ) {
			$next['source'] = in_array( $source, array( 'manual', 'ai', 'import', 'rule' ), true ) ? $source : 'manual';
			if ( '' === ( $next['title'] ?? '' ) && '' === ( $next['description'] ?? '' ) ) {
				unset( $next['source'] );
			}
			self::remember( $type, $id, $old );
		}

		self::$writing = true;
		self::write( $type, $id, $next );
		if ( 'post' === $type ) {
			self::mirror( $id, $patch, $next );
		}
		self::$writing = false;

		Index::touch( $type, $id );
		$new = self::get( $type, $id );
		do_action( 'uxstudio_seo_meta_updated', $type, $id, $old, $new );
		return $new;
	}

	private static function write( string $type, int $id, array $data ): void {
		if ( $data ) {
			update_metadata( $type, $id, self::KEY, wp_slash( $data ) );
		} else {
			delete_metadata( $type, $id, self::KEY );
		}
	}

	/**
	 * Keep the legacy post keys in step for the fields the patch touched.
	 */
	private static function mirror( int $id, array $patch, array $next ): void {
		// The old panel reads these two; keep them only where it has been used or has something to show.
		foreach ( array( 'keywords' => array( self::FOCUS, (string) ( $next['keywords'][0] ?? '' ) ), 'score' => array( self::SCORE, (string) ( $next['score'] ?? '' ) ) ) as $field => $pair ) {
			if ( ! array_key_exists( $field, $patch ) ) {
				continue;
			}
			if ( '' === $pair[1] ) {
				delete_post_meta( $id, $pair[0] );
			} else {
				update_post_meta( $id, $pair[0], wp_slash( $pair[1] ) );
			}
		}
		foreach ( self::LEGACY as $legacy => $field ) {
			if ( ! array_key_exists( $field, $patch ) ) {
				continue;
			}
			$value = 'keywords' === $field ? implode( ', ', $next['keywords'] ?? array() ) : (string) ( $next[ $field ] ?? '' );
			// Readers of the old keys expect plain text (and their sanitiser would break %variables%).
			if ( 'keywords' !== $field && str_contains( $value, '%' ) ) {
				$value = Variables::replace( $value, Context::for_post( $id ) );
			}
			if ( '' === $value ) {
				delete_post_meta( $id, $legacy );
			} else {
				update_post_meta( $id, $legacy, wp_slash( $value ) );
			}
		}
	}

	/**
	 * Keep the previous title and description, newest first, ten at most.
	 */
	private static function remember( string $type, int $id, array $old ): void {
		if ( '' === $old['title'] && '' === $old['description'] ) {
			return;
		}
		$history = self::history( $type, $id );
		array_unshift(
			$history,
			array(
				'title'       => $old['title'],
				'description' => $old['description'],
				'source'      => $old['source'],
				'time'        => time(),
				'user'        => get_current_user_id(),
			)
		);
		update_metadata( $type, $id, self::HISTORY, wp_slash( array_slice( $history, 0, 10 ) ) );
	}

	/**
	 * Previous values of title and description.
	 *
	 * @return array<int, array{title:string,description:string,source:string,time:int,user:int}>
	 */
	public static function history( string $type, int $id ): array {
		$value = get_metadata( $type, $id, self::HISTORY, true );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Run a callback with unsaved values in place (previews). Nothing is written.
	 *
	 * @param string   $type     Object type.
	 * @param int      $id       Object id.
	 * @param array    $patch    Unsaved values.
	 * @param callable $callback Work to do.
	 * @return mixed Result of the callback.
	 */
	public static function preview( string $type, int $id, array $patch, callable $callback ) {
		$base = self::raw( $type, $id );
		if ( 'post' === $type && $id > 0 ) {
			$base += self::legacy( $type, $id, $base );
		}
		self::$override[ $type . ':' . $id ] = self::sanitize( self::merge( $base, $patch ) );
		try {
			return $callback();
		} finally {
			unset( self::$override[ $type . ':' . $id ] );
		}
	}

	/**
	 * Associative arrays merge recursively, lists and scalars replace, null removes.
	 *
	 * @param array $base  Stored row.
	 * @param array $patch Patch.
	 * @return array<string, mixed>
	 */
	public static function merge( array $base, array $patch ): array {
		foreach ( $patch as $key => $value ) {
			if ( array() === $value && is_array( $base[ $key ] ?? null ) && ! array_is_list( $base[ $key ] ) ) {
				continue; // An empty object changes nothing.
			}
			if ( null === $value ) {
				unset( $base[ $key ] );
			} elseif ( is_array( $value ) && $value && ! array_is_list( $value ) && is_array( $base[ $key ] ?? null ) ) {
				$base[ $key ] = self::merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	/**
	 * Validate a row and drop everything that equals "inherit".
	 *
	 * @param array $data Raw row.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $data ): array {
		$out = array();

		foreach ( array( 'title' => 300, 'description' => 600, 'breadcrumb' => 200 ) as $key => $max ) {
			$value = Clean::template( $data[ $key ] ?? '', $max );
			if ( '' !== $value ) {
				$out[ $key ] = $value;
			}
		}
		$canonical = Clean::url( $data['canonical'] ?? '' );
		if ( '' !== $canonical ) {
			$out['canonical'] = $canonical;
		}
		$robots = Clean::robots( $data['robots'] ?? array() );
		if ( $robots ) {
			$out['robots'] = $robots;
		}
		$keywords = $data['keywords'] ?? array();
		$keywords = is_string( $keywords ) ? self::split_keywords( $keywords ) : (array) $keywords;
		$keywords = array_slice( array_values( array_unique( array_filter( array_map( static fn ( $k ): string => Clean::template( $k, 100 ), $keywords ), 'strlen' ) ) ), 0, 20 );
		if ( $keywords ) {
			$out['keywords'] = $keywords;
		}
		if ( isset( $data['score'] ) && is_numeric( $data['score'] ) && (int) $data['score'] > 0 ) {
			$out['score'] = min( 100, (int) $data['score'] );
		}

		foreach ( array( 'og', 'x' ) as $network ) {
			$in    = (array) ( $data[ $network ] ?? array() );
			$clean = array_filter(
				array(
					'title'       => Clean::template( $in['title'] ?? '', 300 ),
					'description' => Clean::template( $in['description'] ?? '', 600 ),
					'image_id'    => max( 0, (int) ( $in['image_id'] ?? 0 ) ),
					'image_url'   => Clean::url( $in['image_url'] ?? '' ),
				)
			);
			if ( 'og' === $network ) {
				$template = sanitize_key( (string) ( $in['template'] ?? '' ) );
				if ( '' !== $template ) {
					$clean['template'] = $template;
				}
				$focal = $in['focal'] ?? null;
				if ( is_array( $focal ) && 2 === count( $focal ) && array_is_list( $focal ) ) {
					$clean['focal'] = array( max( 0.0, min( 1.0, (float) $focal[0] ) ), max( 0.0, min( 1.0, (float) $focal[1] ) ) );
				}
			} else {
				if ( isset( $in['card'] ) && in_array( $in['card'], array( 'summary', 'summary_large_image' ), true ) ) {
					$clean['card'] = $in['card'];
				}
				if ( isset( $in['use_og'] ) && ! filter_var( $in['use_og'], FILTER_VALIDATE_BOOLEAN ) ) {
					$clean['use_og'] = false;
				}
			}
			if ( $clean ) {
				$out[ $network ] = $clean;
			}
		}

		$primary = array();
		foreach ( (array) ( $data['primary'] ?? array() ) as $taxonomy => $term_id ) {
			if ( sanitize_key( (string) $taxonomy ) && (int) $term_id > 0 ) {
				$primary[ sanitize_key( (string) $taxonomy ) ] = (int) $term_id;
			}
		}
		if ( $primary ) {
			$out['primary'] = $primary;
		}
		foreach ( array( 'pillar', 'lock_modified' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && filter_var( $data[ $key ], FILTER_VALIDATE_BOOLEAN ) ) {
				$out[ $key ] = true;
			}
		}
		$schema = array();
		foreach ( array_slice( (array) ( $data['schema'] ?? array() ), 0, 20 ) as $item ) {
			if ( ! is_array( $item ) || empty( $item['type'] ) ) {
				continue;
			}
			$schema[] = array(
				'id'      => sanitize_key( (string) ( $item['id'] ?? '' ) ),
				'type'    => (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $item['type'] ),
				'data'    => Clean::deep( (array) ( $item['data'] ?? array() ) ),
				'primary' => ! empty( $item['primary'] ),
				'source'  => 'template' === ( $item['source'] ?? '' ) ? 'template' : 'custom',
			);
		}
		if ( $schema ) {
			$out['schema'] = $schema;
		}
		foreach ( array( 'news', 'video', 'product' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				$out[ $key ] = Clean::deep( $data[ $key ] );
			}
		}
		if ( isset( $data['source'] ) && in_array( $data['source'], array( 'manual', 'ai', 'import', 'rule' ), true ) && ( isset( $out['title'] ) || isset( $out['description'] ) ) ) {
			$out['source'] = $data['source'];
		}
		return $out;
	}

	/**
	 * @param string $keywords Comma separated.
	 * @return string[]
	 */
	public static function split_keywords( string $keywords ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $keywords ) ), 'strlen' ) );
	}
}
