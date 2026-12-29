<?php
/**
 * SEO settings and the compiled runtime.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

use UxStudio\Core\Settings;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * `uxstudio_seo` (not autoloaded) holds everything the user saved, only values that differ from the defaults.
 * `uxstudio_seo_runtime` (autoloaded, max 8 KB) is what a public request needs, compiled from it.
 *
 * Sections: `general` (master switch and part switches, stored at the top level), `titles`, `social`,
 * `verification`, `entity`, plus sections added by parts (filter uxstudio_seo_settings_schema).
 *
 * Field types are those of Core\Settings plus: group (fixed sub-fields), map (dynamic keys with the same
 * sub-fields), list (strings), template (text with variables), url, robots, meta_tags, code.
 */
final class Config {

	public const OPTION         = 'uxstudio_seo';
	public const RUNTIME_OPTION = 'uxstudio_seo_runtime';
	public const RUNTIME_LIMIT  = 8192;

	/**
	 * Saved value or default, by dotted path (admin and cron).
	 *
	 * @param string $path    Dotted path.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( string $path, $default = null ) {
		$stored = (array) get_option( self::OPTION, array() );
		$value  = self::dig( $stored, $path );
		if ( null !== $value ) {
			return $value;
		}
		$parts   = explode( '.', $path );
		$section = count( $parts ) > 1 ? array_shift( $parts ) : 'general';
		$value   = self::dig( self::defaults( $section ), implode( '.', $parts ) );
		if ( null === $value && 'titles' === $section && 3 === count( $parts ) && in_array( $parts[0], array( 'pt', 'tax', 'archive' ), true ) ) {
			$value = self::entry_defaults( $parts[0] )[ $parts[2] ] ?? null;
		}
		return null !== $value ? $value : $default;
	}

	/**
	 * Value of the compiled runtime (public requests). Never queries: without the autoloaded option there is
	 * nothing to read.
	 *
	 * @param string $path    Dotted path.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function runtime( string $path, $default = null ) {
		if ( ! has_filter( 'pre_option_' . self::RUNTIME_OPTION ) && ! isset( wp_load_alloptions()[ self::RUNTIME_OPTION ] ) ) {
			return $default;
		}
		$value = self::dig( (array) get_option( self::RUNTIME_OPTION, array() ), $path );
		return null !== $value ? $value : $default;
	}

	/** Master switch. */
	public static function enabled(): bool {
		return (bool) self::runtime( 'enabled', false );
	}

	/** Has the site owner allowed the author of content to be published? Off unless switched on. */
	public static function author_public(): bool {
		return (bool) self::runtime( 'titles.show_author', false );
	}

	/**
	 * Effective template entry of one kind of page (defaults under saved values).
	 *
	 * @param string $kind home|search|error404|author|date|pt|tax|archive.
	 * @param string $name Post type or taxonomy for pt, tax and archive.
	 * @param bool   $runtime Read the compiled runtime (false: saved settings).
	 * @return array<string, mixed>
	 */
	public static function template( string $kind, string $name = '', bool $runtime = true ): array {
		$path  = 'titles.' . $kind . ( '' !== $name ? '.' . $name : '' );
		if ( '' === $name && in_array( $kind, array( 'pt', 'tax', 'archive' ), true ) ) {
			return self::entry_defaults( $kind );
		}
		$saved = $runtime ? self::runtime( $path, array() ) : self::get( $path, array() );
		return array_merge( self::entry_defaults( $kind ), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * Built-in templates.
	 *
	 * @param string $kind Kind of page.
	 * @return array{title:string,description:string,robots:?array}
	 */
	public static function entry_defaults( string $kind ): array {
		$suffix = ' %page% %sep% %sitename%';
		$map    = array(
			'home'     => array( '%sitename% %page% %sep% %sitedesc%', '%sitedesc%' ),
			'pt'       => array( '%title%' . $suffix, '%excerpt%' ),
			'tax'      => array( '%term%' . $suffix, '%term_description%' ),
			'archive'  => array( '%pt_plural%' . $suffix, '' ),
			'author'   => array( '%name%' . $suffix, '%user_description%' ),
			'date'     => array( '%date%' . $suffix, '' ),
			/* translators: %s: the searched phrase (a variable, keep it). */
			'search'   => array( sprintf( __( 'Search results for %s', 'ux-studio' ), '%search_query%' ) . $suffix, '' ),
			'error404' => array( __( 'Page not found', 'ux-studio' ) . ' %sep% %sitename%', '' ),
		);
		$pair = $map[ $kind ] ?? $map['pt'];
		return array(
			'title'       => $pair[0],
			'description' => $pair[1],
			'robots'      => null,
		);
	}

	/**
	 * Default values of a section.
	 *
	 * @param string $section Section id.
	 * @return array<string, mixed>
	 */
	public static function defaults( string $section ): array {
		$out = self::defaults_of( self::schema( $section ) );
		if ( 'titles' === $section ) {
			foreach ( array( 'home', 'search', 'error404', 'author', 'date' ) as $kind ) {
				$out[ $kind ] = self::entry_defaults( $kind );
			}
		}
		return $out;
	}

	/**
	 * @param array $fields Schema fields.
	 * @return array<string, mixed>
	 */
	public static function defaults_of( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			if ( 'group' === $field['type'] ) {
				$out[ $field['key'] ] = self::defaults_of( $field['fields'] );
			} elseif ( array_key_exists( 'default', $field ) ) {
				$out[ $field['key'] ] = $field['default'];
			}
		}
		return $out;
	}

	/**
	 * Schema of a section, empty array for an unknown one.
	 *
	 * @param string $section Section id.
	 * @return array<int, array<string, mixed>>
	 */
	public static function schema( string $section ): array {
		$fields = array();
		switch ( $section ) {
			case 'general':
				$fields = self::general_schema();
				break;
			case 'titles':
				$fields = self::titles_schema();
				break;
			case 'social':
				$fields = self::social_schema();
				break;
			case 'verification':
				$fields = self::verification_schema();
				break;
			case 'entity':
				$fields = self::entity_schema();
				break;
		}

		/**
		 * Parts add their own section here.
		 *
		 * @param array  $fields  Schema fields.
		 * @param string $section Section id.
		 */
		return (array) apply_filters( 'uxstudio_seo_settings_schema', $fields, $section );
	}

	/**
	 * @param string $key     Key.
	 * @param string $type    Type.
	 * @param string $label   Label.
	 * @param mixed  $default Default (null = none).
	 * @param array  $extra   More schema keys.
	 * @return array<string, mixed>
	 */
	private static function field( string $key, string $type, string $label, $default = null, array $extra = array() ): array {
		$field = array(
			'key'   => $key,
			'type'  => $type,
			'label' => $label,
		) + $extra;
		if ( null !== $default ) {
			$field['default'] = $default;
		}
		return $field;
	}

	/** Part labels, id => text. */
	public static function part_labels(): array {
		return array(
			'meta'        => __( 'Titles and meta tags', 'ux-studio' ),
			'social'      => __( 'Social sharing tags', 'ux-studio' ),
			'sitemap'     => __( 'XML sitemap', 'ux-studio' ),
			'urls'        => __( 'Addresses', 'ux-studio' ),
			'breadcrumbs' => __( 'Breadcrumbs', 'ux-studio' ),
			'schema'      => __( 'Structured data', 'ux-studio' ),
			'images'      => __( 'Images', 'ux-studio' ),
			'links'       => __( 'Links', 'ux-studio' ),
			'local'       => __( 'Local SEO', 'ux-studio' ),
			'woo'         => __( 'Online shop', 'ux-studio' ),
			'news'        => __( 'News', 'ux-studio' ),
			'video'       => __( 'Video', 'ux-studio' ),
			'stats'       => __( 'Statistics', 'ux-studio' ),
			'ai'          => __( 'AI suggestions', 'ux-studio' ),
			'compat'      => __( 'Compatibility', 'ux-studio' ),
			'editor'      => __( 'Editor panel', 'ux-studio' ),
			'tools'       => __( 'Tools', 'ux-studio' ),
		);
	}

	private static function general_schema(): array {
		$parts  = array();
		$labels = self::part_labels();
		foreach ( Parts::all() as $id => $part ) {
			$parts[] = self::field( $id, 'toggle', $labels[ $id ] ?? $id, $part['default'] );
		}
		return array(
			self::field( 'enabled', 'toggle', __( 'SEO output', 'ux-studio' ), false ),
			self::field( 'parts', 'group', __( 'Parts', 'ux-studio' ), null, array( 'fields' => $parts ) ),
		);
	}

	private static function entry_schema(): array {
		return array(
			self::field( 'title', 'template', __( 'Title', 'ux-studio' ) ),
			self::field( 'description', 'template', __( 'Description', 'ux-studio' ) ),
			self::field( 'robots', 'robots', __( 'Indexing', 'ux-studio' ) ),
			self::field( 'og_title', 'template', __( 'Social title', 'ux-studio' ) ),
			self::field( 'og_description', 'template', __( 'Social description', 'ux-studio' ) ),
			self::field( 'og_image', 'media', __( 'Social image', 'ux-studio' ) ),
			self::field( 'schema', 'text', __( 'Structured data type', 'ux-studio' ) ),
			self::field( 'primary_taxonomy', 'text', __( 'Primary taxonomy', 'ux-studio' ) ),
		);
	}

	private static function titles_schema(): array {
		$fields = array(
			self::field( 'separator', 'template', __( 'Title separator', 'ux-studio' ), '-' ),
			self::field( 'capitalize', 'toggle', __( 'Capitalize titles', 'ux-studio' ), false ),
			self::field( 'robots_default', 'robots', __( 'Default indexing', 'ux-studio' ) ),
			self::field( 'noindex_empty_terms', 'toggle', __( 'Hide empty categories and tags from search engines', 'ux-studio' ), true ),
			self::field( 'noindex_search', 'toggle', __( 'Hide internal search results from search engines', 'ux-studio' ), true ),
			self::field( 'noindex_paged', 'toggle', __( 'Hide page 2 and further of any content', 'ux-studio' ), false ),
			self::field( 'noindex_subpages', 'toggle', __( 'Hide page 2 and further of archives', 'ux-studio' ), false ),
			self::field( 'noindex_protected', 'toggle', __( 'Hide password protected content', 'ux-studio' ), true ),
			self::field( 'show_author', 'toggle', __( 'Publish the author (structured data, author meta tag, sharing preview)', 'ux-studio' ), false ),
		);
		foreach ( array( 'home', 'search', 'error404', 'author', 'date' ) as $kind ) {
			$fields[] = self::field( $kind, 'group', $kind, null, array( 'fields' => self::entry_schema() ) );
		}
		foreach ( array( 'pt', 'archive', 'tax' ) as $kind ) {
			$fields[] = self::field( $kind, 'map', $kind, null, array( 'fields' => self::entry_schema() ) );
		}
		return $fields;
	}

	private static function social_schema(): array {
		return array(
			self::field( 'default_image_id', 'media', __( 'Default sharing image', 'ux-studio' ), 0 ),
			self::field(
				'twitter_card',
				'select',
				__( 'Card on X', 'ux-studio' ),
				'summary_large_image',
				array(
					'options' => array(
						'summary_large_image' => __( 'Large image', 'ux-studio' ),
						'summary'             => __( 'Small image', 'ux-studio' ),
					),
				)
			),
			self::field( 'twitter_site', 'text', __( 'X account of the site', 'ux-studio' ), '' ),
			self::field( 'facebook_app_id', 'text', __( 'Facebook app ID', 'ux-studio' ), '' ),
			self::field( 'facebook_url', 'url', __( 'Facebook page', 'ux-studio' ), '' ),
			self::field( 'slack_labels', 'toggle', __( 'Reading time and author in Slack previews', 'ux-studio' ), true ),
		);
	}

	private static function verification_schema(): array {
		$fields = array();
		foreach ( array( 'google' => 'Google', 'bing' => 'Bing', 'yandex' => 'Yandex', 'baidu' => 'Baidu', 'pinterest' => 'Pinterest', 'norton' => 'Norton' ) as $key => $label ) {
			$fields[] = self::field( $key, 'code', $label, '' );
		}
		$fields[] = self::field( 'custom', 'meta_tags', __( 'Other meta tags', 'ux-studio' ), '' );
		return $fields;
	}

	private static function entity_schema(): array {
		$text = static fn ( string $key, string $label ): array => self::field( $key, 'text', $label, '' );
		return array(
			self::field(
				'type',
				'select',
				__( 'This site represents', 'ux-studio' ),
				'organization',
				array(
					'options' => array(
						'organization' => __( 'An organization', 'ux-studio' ),
						'person'       => __( 'A person', 'ux-studio' ),
					),
				)
			),
			$text( 'name', __( 'Name', 'ux-studio' ) ),
			$text( 'alternate_name', __( 'Alternative name', 'ux-studio' ) ),
			$text( 'site_name', __( 'Name of the website (empty: the site title)', 'ux-studio' ) ),
			$text( 'site_alternate_name', __( 'Alternative name of the website', 'ux-studio' ) ),
			self::field( 'logo_id', 'media', __( 'Logo', 'ux-studio' ), 0 ),
			self::field( 'url', 'url', __( 'Website address', 'ux-studio' ), '' ),
			$text( 'email', __( 'Email', 'ux-studio' ) ),
			$text( 'phone', __( 'Phone', 'ux-studio' ) ),
			self::field(
				'address',
				'group',
				__( 'Address', 'ux-studio' ),
				null,
				array(
					'fields' => array(
						$text( 'street', __( 'Street', 'ux-studio' ) ),
						$text( 'city', __( 'City', 'ux-studio' ) ),
						$text( 'region', __( 'Region', 'ux-studio' ) ),
						$text( 'zip', __( 'Postal code', 'ux-studio' ) ),
						$text( 'country', __( 'Country', 'ux-studio' ) ),
					),
				)
			),
			self::field(
				'geo',
				'group',
				__( 'Coordinates', 'ux-studio' ),
				null,
				array(
					'fields' => array(
						$text( 'lat', __( 'Latitude', 'ux-studio' ) ),
						$text( 'lng', __( 'Longitude', 'ux-studio' ) ),
					),
				)
			),
			$text( 'business_type', __( 'Business type', 'ux-studio' ) ),
			$text( 'price_range', __( 'Price range', 'ux-studio' ) ),
			self::field( 'profiles', 'list', __( 'Profiles on social networks (one address per line)', 'ux-studio' ), array() ),
		);
	}

	/**
	 * Validate, save, recompile. A null value removes the saved value (back to the default).
	 *
	 * @param string $section Section id.
	 * @param array  $values  Partial values.
	 * @return array<string, mixed>|WP_Error Saved (non-default) values of the section.
	 */
	public static function update( string $section, array $values ) {
		$stored = self::merged( (array) get_option( self::OPTION, array() ), $section, $values );
		if ( $stored instanceof WP_Error ) {
			return $stored;
		}

		$runtime = self::build_runtime( $stored );
		if ( strlen( (string) maybe_serialize( $runtime ) ) > self::RUNTIME_LIMIT ) {
			return new WP_Error( 'uxstudio_seo_too_large', __( 'The templates are too long to be saved. Shorten some of them.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		update_option( self::OPTION, $stored, false );
		update_option( self::RUNTIME_OPTION, $runtime, true );

		do_action( 'uxstudio_seo_settings_saved', $section );
		return 'general' === $section ? array_intersect_key( $stored, array_flip( array_column( self::schema( $section ), 'key' ) ) ) : $stored[ $section ];
	}

	/**
	 * The saved settings with one section changed, without saving anything.
	 *
	 * @param array  $stored  Saved settings.
	 * @param string $section Section id.
	 * @param array  $values  Partial values.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function merged( array $stored, string $section, array $values ) {
		$schema = self::schema( $section );
		if ( ! $schema ) {
			return new WP_Error( 'uxstudio_seo_unknown_section', __( 'Unknown settings section.', 'ux-studio' ), array( 'status' => 404 ) );
		}
		$own    = array_intersect_key( $stored, array_flip( array_column( $schema, 'key' ) ) );
		$before = 'general' === $section ? $own : (array) ( $stored[ $section ] ?? array() );
		$merged = self::merge( $before, self::clean( $values, $schema ) );
		$merged = self::prune( $merged, self::defaults( $section ) );
		if ( 'general' === $section ) {
			$stored = $merged + array_diff_key( $stored, $own );
		} else {
			$stored[ $section ] = $merged;
		}
		return $stored;
	}

	/**
	 * Compile the runtime again from the saved settings.
	 */
	public static function compile(): void {
		$runtime = self::build_runtime( (array) get_option( self::OPTION, array() ) );
		if ( strlen( (string) maybe_serialize( $runtime ) ) <= self::RUNTIME_LIMIT ) {
			update_option( self::RUNTIME_OPTION, $runtime, true );
		}
	}

	/**
	 * @param array $stored Saved settings.
	 * @return array<string, mixed>
	 */
	public static function build_runtime( array $stored ): array {
		$runtime = array(
			'enabled'      => ! empty( $stored['enabled'] ),
			'parts'        => (array) ( $stored['parts'] ?? array() ),
			'titles'       => (array) ( $stored['titles'] ?? array() ),
			'social'       => (array) ( $stored['social'] ?? array() ),
			'verification' => (array) ( $stored['verification'] ?? array() ),
		);

		// Images are resolved now, so that a public request needs no query for them.
		$image = Social\Image::from_attachment( (int) ( $runtime['social']['default_image_id'] ?? 0 ) );
		if ( $image ) {
			$runtime['social']['default_image'] = $image;
		}
		foreach ( array( 'home', 'search', 'error404', 'author', 'date' ) as $kind ) {
			self::resolve_entry_image( $runtime['titles'][ $kind ] );
		}
		foreach ( array( 'pt', 'tax', 'archive' ) as $kind ) {
			foreach ( array_keys( (array) ( $runtime['titles'][ $kind ] ?? array() ) ) as $name ) {
				self::resolve_entry_image( $runtime['titles'][ $kind ][ $name ] );
			}
		}

		$entity = (array) ( $stored['entity'] ?? array() );
		$logo   = Social\Image::from_attachment( (int) ( $entity['logo_id'] ?? 0 ) );
		foreach ( array( 'site_name', 'site_alternate_name' ) as $key ) {
			if ( ! empty( $entity[ $key ] ) ) {
				$runtime[ $key ] = (string) $entity[ $key ];
			}
		}
		$org    = array_filter(
			array(
				'name' => (string) ( $entity['name'] ?? '' ),
				'url'  => (string) ( $entity['url'] ?? '' ),
				'logo' => $logo['url'] ?? '',
			)
		);
		if ( $org ) {
			$runtime['org'] = $org;
		}

		/**
		 * Parts add their public values here.
		 *
		 * @param array $runtime Runtime.
		 * @param array $stored  Saved settings.
		 */
		return (array) apply_filters( 'uxstudio_seo_runtime', $runtime, $stored );
	}

	/**
	 * @param array|null $entry Template entry of the runtime, by reference.
	 */
	private static function resolve_entry_image( &$entry ): void {
		if ( empty( $entry['og_image'] ) ) {
			return;
		}
		$image = Social\Image::from_attachment( (int) $entry['og_image'] );
		if ( $image ) {
			$entry['og_image_data'] = $image;
		}
	}

	/**
	 * Sanitise a partial input against schema fields. Unknown keys are dropped, null is kept (= remove).
	 *
	 * @param array $input  Raw input.
	 * @param array $fields Schema fields.
	 * @return array<string, mixed>
	 */
	public static function clean( array $input, array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$key = $field['key'];
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = $input[ $key ];
			if ( null === $value ) {
				$out[ $key ] = null;
				continue;
			}
			switch ( $field['type'] ) {
				case 'group':
					$out[ $key ] = self::clean( (array) $value, $field['fields'] );
					break;
				case 'map':
					$map = array();
					foreach ( (array) $value as $name => $item ) {
						$name = sanitize_key( (string) $name );
						if ( '' !== $name ) {
							$map[ $name ] = null === $item ? null : self::clean( (array) $item, $field['fields'] );
						}
					}
					$out[ $key ] = $map;
					break;
				case 'list':
					$items       = is_string( $value ) ? (array) preg_split( '/\r\n|\r|\n/', $value ) : (array) $value;
					$out[ $key ] = array_slice( array_values( array_filter( array_map( array( Clean::class, 'template' ), $items ) ) ), 0, 50 );
					break;
				case 'template':
					$out[ $key ] = Clean::template( $value, 'description' === $key || 'og_description' === $key ? 600 : 300 );
					break;
				case 'url':
					$out[ $key ] = Clean::url( $value );
					break;
				case 'robots':
					$robots      = Clean::robots( $value );
					$out[ $key ] = $robots ? $robots : null;
					break;
				case 'meta_tags':
					$out[ $key ] = Clean::meta_tags( $value );
					break;
				case 'code':
					$out[ $key ] = Clean::code( $value );
					break;
				default:
					$out += Settings::clean( array( $key => $value ), array( $field ) );
			}
		}
		return $out;
	}

	/**
	 * Deep merge of associative arrays; lists and scalars are replaced, null removes.
	 *
	 * @param array $base  Saved.
	 * @param array $patch Cleaned input.
	 * @return array<string, mixed>
	 */
	private static function merge( array $base, array $patch ): array {
		foreach ( $patch as $key => $value ) {
			if ( array() === $value && ! array_is_list( (array) ( $base[ $key ] ?? array() ) ) ) {
				continue; // An empty object changes nothing.
			}
			if ( null === $value ) {
				unset( $base[ $key ] );
			} elseif ( is_array( $value ) && ! array_is_list( $value ) ) {
				// A robots value is one whole thing: unset directives must not survive from the old one.
				$base[ $key ] = 'robots' === $key || 'robots_default' === $key ? $value : self::merge( (array) ( $base[ $key ] ?? array() ), $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	/**
	 * Drop values equal to the default and empty groups.
	 *
	 * @param array $values   Values.
	 * @param array $defaults Defaults.
	 * @return array<string, mixed>
	 */
	private static function prune( array $values, array $defaults ): array {
		foreach ( $values as $key => $value ) {
			if ( is_array( $value ) && ! array_is_list( $value ) && 'robots' !== $key && 'robots_default' !== $key ) {
				$default = $defaults[ $key ] ?? array();
				if ( in_array( $key, array( 'pt', 'tax', 'archive' ), true ) ) {
					foreach ( $value as $name => $entry ) {
						$value[ $name ] = self::prune( (array) $entry, self::entry_defaults( (string) $key ) );
					}
					$value = array_filter( $value );
				} else {
					$value = self::prune( $value, (array) $default );
				}
				if ( array() === $value ) {
					unset( $values[ $key ] );
					continue;
				}
				$values[ $key ] = $value;
			} elseif (
				( array_key_exists( $key, $defaults ) && $defaults[ $key ] === $value )
				// An empty value of these means "not set"; an empty description is a choice and stays.
				|| ( empty( $value ) && in_array( $key, array( 'title', 'og_title', 'og_description', 'og_image', 'schema', 'primary_taxonomy' ), true ) )
			) {
				unset( $values[ $key ] );
			}
		}
		return $values;
	}

	/**
	 * @param array  $data Tree.
	 * @param string $path Dotted path.
	 * @return mixed Null when missing.
	 */
	private static function dig( array $data, string $path ) {
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return null;
			}
			$data = $data[ $key ];
		}
		return $data;
	}
}
