<?php
/**
 * Which parts of the SEO fields a user may change.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Editor;

use UxStudio\Seo\Config;

defined( 'ABSPATH' ) || exit;

/**
 * Sections: general (title, description, keywords), social, schema, advanced (robots, canonical, breadcrumb,
 * primary term, pillar, date lock), links (redirects). This only narrows what a user with edit rights on the
 * object may change; it never grants anything.
 */
final class Access {

	public const SECTIONS = array( 'general', 'social', 'schema', 'advanced', 'links' );

	/** Meta key => section. Keys not listed here belong to `advanced`. */
	public const FIELDS = array(
		'title'         => 'general',
		'description'   => 'general',
		'keywords'      => 'general',
		'score'         => 'general',
		'og'            => 'social',
		'x'             => 'social',
		'schema'        => 'schema',
		'robots'        => 'advanced',
		'canonical'     => 'advanced',
		'breadcrumb'    => 'advanced',
		'primary'       => 'advanced',
		'pillar'        => 'advanced',
		'lock_modified' => 'advanced',
	);

	/** Defaults of a role that has nothing saved: the fields of the object only. */
	private const DEFAULTS = array(
		'general'  => true,
		'social'   => true,
		'schema'   => false,
		'advanced' => false,
		'links'    => false,
	);

	/** @return array<string, string> */
	public static function labels(): array {
		return array(
			'general'  => __( 'Title, description and keywords', 'ux-studio' ),
			'social'   => __( 'Sharing on social networks', 'ux-studio' ),
			'schema'   => __( 'Structured data', 'ux-studio' ),
			'advanced' => __( 'Indexing, canonical and other advanced settings', 'ux-studio' ),
			'links'    => __( 'Redirects', 'ux-studio' ),
		);
	}

	/**
	 * Sections of a user.
	 *
	 * @param \WP_User|null $user Null: the current user.
	 * @return array<string, bool>
	 */
	public static function sections( $user = null ): array {
		$user = $user ?? wp_get_current_user();
		if ( user_can( $user, 'manage_options' ) ) {
			$out = array_fill_keys( self::SECTIONS, true );
		} else {
			$saved = (array) Config::get( 'editor.roles', array() );
			$out   = array_fill_keys( self::SECTIONS, false );
			foreach ( (array) ( $user->roles ?? array() ) as $role ) {
				$own = array_merge( self::DEFAULTS, (array) ( $saved[ $role ] ?? array() ) );
				foreach ( self::SECTIONS as $section ) {
					$out[ $section ] = $out[ $section ] || ! empty( $own[ $section ] );
				}
			}
		}
		/**
		 * Sections of the SEO panel a user may change.
		 *
		 * @param array<string, bool> $out  Section => allowed.
		 * @param \WP_User            $user User.
		 */
		return (array) apply_filters( 'uxstudio_seo_capabilities', $out, $user );
	}

	public static function can( string $section ): bool {
		return ! empty( self::sections()[ $section ] );
	}

	/**
	 * Keep only the keys the current user may write.
	 *
	 * @param array $patch Meta patch.
	 * @return array<string, mixed>
	 */
	public static function filter_patch( array $patch ): array {
		$sections = self::sections();
		$out      = array();
		foreach ( $patch as $key => $value ) {
			if ( 'source' === $key || '_source' === $key ) {
				continue;
			}
			// Keys of other parts (news, video, product) count as advanced.
			$section = self::FIELDS[ $key ] ?? 'advanced';
			if ( ! empty( $sections[ $section ] ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}
}
