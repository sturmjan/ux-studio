<?php
/**
 * Optional conversion of FAQ and HowTo blocks of the old plugins into core blocks.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Meta;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * The content becomes core blocks (details, headings), the structured data moves into the SEO data of the post, and the
 * previous content stays as a revision. Posts without revisions are not converted.
 */
final class BlockConverter {

	private const NAMES = array( 'rank-math/faq-block', 'rank-math/howto-block', 'yoast/faq-block', 'yoast/how-to-block' );

	/**
	 * @param string $content Post content.
	 * @return array{content:string,converted:int,schema:array<int, array<string, mixed>>}
	 */
	public static function convert_content( string $content ): array {
		$count  = 0;
		$schema = array();
		$walk   = static function ( array $blocks ) use ( &$walk, &$count, &$schema ): array {
			$out = array();
			foreach ( $blocks as $block ) {
				if ( in_array( $block['blockName'] ?? '', self::NAMES, true ) ) {
					$markup = self::markup( $block );
					if ( '' !== $markup ) {
						foreach ( Blocks::nodes( array( $block ) ) as $node ) {
							$type = (string) $node['@type'];
							unset( $node['@type'] );
							$schema[] = array(
								'id'     => 'converted-' . strtolower( $type ) . '-' . $count,
								'type'   => $type,
								'data'   => SchemaData::fields( $type, $node ),
								'source' => 'custom',
							);
						}
						++$count;
						// A freeform block is written out as it is.
						$out[] = array( 'blockName' => null, 'attrs' => array(), 'innerBlocks' => array(), 'innerHTML' => $markup, 'innerContent' => array( $markup ) );
						continue;
					}
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$block['innerBlocks'] = $walk( $block['innerBlocks'] );
				}
				$out[] = $block;
			}
			return $out;
		};
		$blocks = $walk( parse_blocks( $content ) );
		return array(
			'content'   => $count ? serialize_blocks( $blocks ) : $content,
			'converted' => $count,
			'schema'    => $schema,
		);
	}

	private static function markup( array $block ): string {
		$a    = (array) ( $block['attrs'] ?? array() );
		$name = (string) $block['blockName'];
		$out  = '';
		$html = static fn ( string $inner ): string => '' === trim( $inner ) ? '' : "<!-- wp:html -->\n" . wp_kses_post( wpautop( $inner ) ) . "\n<!-- /wp:html -->\n";
		$img  = static fn ( string $url ): string => '' === $url ? '' : '<img src="' . esc_url( $url ) . '" alt="" />';
		$src  = static function ( array $item ) use ( $img ): string {
			$url = (string) ( $item['imageUrl'] ?? '' );
			if ( '' === $url && ! empty( $item['imageID'] ) ) {
				$url = (string) wp_get_attachment_url( (int) $item['imageID'] );
			}
			return $img( $url );
		};
		if ( str_ends_with( $name, 'faq-block' ) ) {
			foreach ( (array) ( $a['questions'] ?? array() ) as $q ) {
				$question = (string) ( $q['title'] ?? $q['jsonQuestion'] ?? '' );
				$answer   = (string) ( $q['content'] ?? $q['jsonAnswer'] ?? '' );
				if ( '' !== $question && ( ! str_starts_with( $name, 'rank-math' ) || ! empty( $q['visible'] ) ) ) {
					$out .= "<!-- wp:details -->\n<details class=\"wp-block-details\"><summary>" . wp_kses_post( $question ) . '</summary>' . $html( $src( (array) $q ) . $answer ) . "</details>\n<!-- /wp:details -->\n";
				}
			}
			return $out;
		}
		$out = $html( (string) ( $a['description'] ?? $a['jsonDescription'] ?? '' ) );
		foreach ( (array) ( $a['steps'] ?? array() ) as $step ) {
			if ( str_starts_with( $name, 'rank-math' ) && empty( $step['visible'] ) ) {
				continue;
			}
			$title = (string) ( $step['title'] ?? $step['jsonName'] ?? '' );
			if ( '' !== $title ) {
				$out .= "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">" . wp_kses_post( $title ) . "</h3>\n<!-- /wp:heading -->\n";
			}
			$out .= $html( $src( (array) $step ) . $img( (string) ( $step['jsonImageSrc'] ?? '' ) ) . (string) ( $step['content'] ?? $step['jsonText'] ?? '' ) );
		}
		return $out;
	}

	/**
	 * @return array{id:int,converted:int,dry_run:bool}|WP_Error
	 */
	public static function convert_post( int $id, bool $dry_run = false ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'uxstudio_seo_no_post', __( 'The content does not exist.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$result = self::convert_content( (string) $post->post_content );
		// Also in the dry run, so that counting does not promise what cannot be done.
		if ( $result['converted'] && ! wp_revisions_enabled( $post ) ) {
			return new WP_Error( 'uxstudio_seo_no_revisions', __( 'Revisions are switched off for this content, it is not converted.', 'ux-studio' ), array( 'status' => 409 ) );
		}
		if ( $result['converted'] && ! $dry_run ) {
			wp_save_post_revision( $id );
			$saved = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $result['content'] ) ), true );
			if ( $saved instanceof WP_Error ) {
				return $saved;
			}
			if ( $result['schema'] ) {
				Meta::update( 'post', $id, array( 'schema' => array_merge( Meta::get( 'post', $id )['schema'], $result['schema'] ) ), 'import' );
			}
		}
		return array( 'id' => $id, 'converted' => $result['converted'], 'dry_run' => $dry_run );
	}

	/**
	 * Next posts that hold such blocks (keyset).
	 *
	 * @return int[]
	 */
	private static function candidates( int $after, int $limit ): array {
		global $wpdb;
		$like = array();
		foreach ( self::NAMES as $name ) {
			$like[] = '%' . $wpdb->esc_like( '<!-- wp:' . $name ) . '%';
		}
		$where = implode( ' OR ', array_fill( 0, count( $like ), 'post_content LIKE %s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_status <> 'trash' AND ({$where}) ORDER BY ID LIMIT %d", array_merge( array( $after ), $like, array( $limit ) ) ) ) );
	}

	public static function register_routes(): void {
		register_rest_route(
			'uxstudio/v1',
			'/seo/compat/convert',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_batch' ),
				'permission_callback' => static fn (): bool => current_user_can( 'manage_options' ),
			)
		);
	}

	public static function rest_batch( WP_REST_Request $request ) {
		$limit = max( 1, min( 20, (int) ( $request->get_param( 'limit' ) ?? 10 ) ) );
		$dry   = rest_sanitize_boolean( $request->get_param( 'dry_run' ) ?? true );
		$ids   = self::candidates( max( 0, (int) $request->get_param( 'cursor' ) ), $limit );
		$rows  = array();
		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$result = self::convert_post( $id, $dry );
			$rows[] = $result instanceof WP_Error ? array( 'id' => $id, 'error' => $result->get_error_message() ) : $result;
		}
		return rest_ensure_response(
			array(
				'data' => array(
					'items'  => $rows,
					'cursor' => $ids ? end( $ids ) : 0,
					'done'   => count( $ids ) < $limit,
				),
			)
		);
	}
}
