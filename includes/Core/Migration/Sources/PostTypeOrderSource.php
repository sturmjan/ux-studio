<?php
/**
 * Source: Post Types Order, Intuitive Custom Post Order (and Simple Page Ordering, which has no settings).
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Core\Migration\AbstractSource;
use UxStudio\Core\Migration\Mapping;
use UxStudio\Modules\PostTypeOrder\Module as PostTypeOrderModule;

defined( 'ABSPATH' ) || exit;

/**
 * Target module `post-type-order`: setting `post_types` (the post types with drag and drop ordering). The order
 * itself is core data (`menu_order` of the posts), so there is nothing to copy - both plugins and the module read
 * and write the same field.
 *
 *  - Post Types Order: option `cpto_options` { show_reorder_interfaces { post_type: show | hide } }.
 *  - Intuitive Custom Post Order: option `hicpo_options` { objects[] post types, tags[] taxonomies }.
 *
 * Ordering of terms (taxonomies) has no equivalent in the module and is reported.
 * The setting changes how lists are sorted, so with the module on it waits in the staging area.
 */
final class PostTypeOrderSource extends AbstractSource {

	private const MODULE = 'post-type-order';

	protected function option_names(): array {
		return 'post-types-order' === $this->slug ? array( 'cpto_options' ) : array( 'hicpo_options' );
	}

	protected function map( bool $active ): Mapping {
		$m     = new Mapping();
		$types = null;
		if ( 'post-types-order' === $this->slug ) {
			$o = $this->opt( 'cpto_options' );
			if ( is_array( $o ) && isset( $o['show_reorder_interfaces'] ) && is_array( $o['show_reorder_interfaces'] ) ) {
				$types = array();
				foreach ( $o['show_reorder_interfaces'] as $type => $mode ) {
					if ( 'show' === $mode ) {
						$types[] = (string) $type;
					}
				}
			}
			if ( is_array( $o ) && ! empty( $o['archive_drag_drop'] ) ) {
				$m->lossy( __( 'Drag and drop ordering on the archive pages of the front end is not transferred; the module orders in the admin lists.', 'ux-studio' ) );
			}
		} else {
			$o = $this->opt( 'hicpo_options' );
			if ( is_array( $o ) ) {
				$types = array_values( array_map( 'strval', (array) ( $o['objects'] ?? array() ) ) );
				if ( ! empty( $o['tags'] ) ) {
					$m->lossy(
						sprintf(
							/* translators: %s: list of taxonomies. */
							__( 'Ordering of terms (%s) has no equivalent in the module. The term order stays in the database but is not used.', 'ux-studio' ),
							implode( ', ', array_map( 'strval', (array) $o['tags'] ) )
						)
					);
				}
			}
		}
		if ( null === $types ) {
			$m->note( __( 'The plugin has no stored settings, there is nothing to transfer.', 'ux-studio' ) );
			return $m;
		}
		$resolved = $this->resolve_types( $types );
		$types    = $resolved['types'];
		if ( $resolved['unknown'] ) {
			$m->lossy(
				sprintf(
					/* translators: %s: list of entries from the old plugin. */
					__( 'These entries of the plugin are not post types the module can order and are not transferred: %s.', 'ux-studio' ),
					implode( ', ', $resolved['unknown'] )
				)
			);
		}
		$m->set( self::MODULE, 'post_types', $types, __( 'Post types', 'ux-studio' ), $this->option_names()[0] );
		$m->note( __( 'The order of the posts itself is not copied, because the module uses the same menu order field as the plugin.', 'ux-studio' ) );
		return $m;
	}

	/**
	 * The plugin stores menu labels ("Posts"), admin URLs ("edit.php?post_type=page") or slugs. The module needs the
	 * slugs of public post types it can order; everything else is left out and reported.
	 *
	 * @param string[] $entries Values as the plugin stored them.
	 * @return array{types:string[],unknown:string[]}
	 */
	private function resolve_types( array $entries ): array {
		// Without the WordPress post type registry (tests, CLI without WP) any slug-like entry passes.
		$registry = function_exists( 'get_post_types' );
		$allowed  = $registry ? PostTypeOrderModule::selectable_post_types() : array();
		$names    = array();
		foreach ( $allowed as $slug => $label ) {
			$names[ $this->fold( (string) $label ) ] = (string) $slug;
			$names[ $this->fold( (string) $slug ) ]  = (string) $slug;
		}
		// Labels of built-in menu items the plugin may have saved (English and the site language).
		foreach ( array(
			'post' => array( 'Posts', __( 'Posts' ), 'Příspěvky' ),
			'page' => array( 'Pages', __( 'Pages' ), 'Stránky' ),
		) as $slug => $labels ) {
			foreach ( $labels as $label ) {
				$names[ $this->fold( (string) $label ) ] = $slug;
			}
		}
		if ( function_exists( 'get_post_types' ) ) {
			foreach ( get_post_types( array(), 'objects' ) as $type ) {
				$labels = (array) ( $type->labels ?? new \stdClass() );
				foreach ( array( $type->label ?? '', $labels['name'] ?? '', $labels['menu_name'] ?? '', $labels['singular_name'] ?? '' ) as $label ) {
					if ( '' !== (string) $label && isset( $allowed[ $type->name ] ) ) {
						$names[ $this->fold( (string) $label ) ] ??= (string) $type->name;
					}
				}
			}
		}

		$types   = array();
		$unknown = array();
		foreach ( $entries as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}
			$slug = null;
			if ( preg_match( '/[?&]post_type=([^&#]+)/', $entry, $hit ) ) {
				$slug = rawurldecode( $hit[1] );
			} elseif ( 'edit.php' === $entry ) {
				$slug = 'post';
			} elseif ( isset( $names[ $this->fold( $entry ) ] ) ) {
				$slug = $names[ $this->fold( $entry ) ];
			} else {
				$slug = $entry;
			}
			if ( $registry ? isset( $allowed[ $slug ] ) : 1 === preg_match( '/^[a-z0-9_-]{1,20}$/', (string) $slug ) ) {
				$types[ $slug ] = $slug;
			} else {
				$unknown[ $entry ] = $entry;
			}
		}
		return array(
			'types'   => array_values( $types ),
			'unknown' => array_values( $unknown ),
		);
	}

	/**
	 * Lower-case text for comparing labels.
	 *
	 * @param string $text Text.
	 */
	private function fold( string $text ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $text ) ) : strtolower( trim( $text ) );
	}
}
