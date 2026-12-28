<?php
/**
 * SEO data of a site for UX1 Studio on EmDash, whichever SEO plugin it comes from.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Bundle\Site;

use UxStudio\Core\Migration\SourceRegistry;
use UxStudio\Core\Migration\Sources\AbstractSeoSource;
use UxStudio\Seo\Coexist;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Variables;

defined( 'ABSPATH' ) || exit;

/**
 * Reads through the sources of the migration wizard, so every plugin the wizard knows can be exported. Values of
 * UX1 Studio win over those of the old plugin. Only reads.
 */
final class SiteSeo {

	private const BATCH = 200;

	private SiteWriter $out;

	private ?AbstractSeoSource $source = null;

	/** @var array<string, array<string, mixed>> Settings in the shape of UX1 Studio. */
	private array $settings = array();

	/** @var array<string, array<string, string>> "post:12" => values for the entry itself. */
	private array $values = array();

	/** @var array<string, string[]> Exported post types and taxonomies; everything else may be private. */
	private array $subtypes;

	/**
	 * @param string[] $types      Exported post types.
	 * @param string[] $taxonomies Exported taxonomies.
	 */
	public function __construct( SiteWriter $out, array $types, array $taxonomies ) {
		$this->out      = $out;
		$this->subtypes = array(
			'post' => array_map( 'strval', $types ),
			'term' => array_map( 'strval', $taxonomies ),
		);
	}

	/** Are the classes there? An older UX1 Studio on the site does not have them. */
	public static function available(): bool {
		return class_exists( AbstractSeoSource::class ) && method_exists( AbstractSeoSource::class, 'normalized' );
	}

	/** The SEO plugin with data: the active one, otherwise the first one that left data behind. */
	private function find_source(): ?AbstractSeoSource {
		// After the switch the old data are history: a text deleted since then must not come back.
		if ( Config::enabled() && '' === Coexist::other_plugin() ) {
			return null;
		}
		$found = null;
		foreach ( SourceRegistry::all() as $source ) {
			if ( ! $source instanceof AbstractSeoSource ) {
				continue;
			}
			$state = $source->detect();
			if ( empty( $state['has_data'] ) ) {
				continue;
			}
			if ( ! empty( $state['active'] ) ) {
				if ( $found ) {
					$this->out->note( 'seo-source:' . $found->id(), 'Data of a further SEO plugin that is not active are left out.' );
				}
				return $source;
			}
			if ( $found ) {
				$this->out->note( 'seo-source:' . $source->id(), 'Data of a further SEO plugin that is not active are left out.' );
			} else {
				$found = $source;
			}
		}
		return $found;
	}

	/** Writes seo.ndjson and seo.json and remembers what the entries need. */
	public function export(): void {
		$this->source   = $this->find_source();
		$this->settings = $this->source ? $this->source->normalized_settings() : array();
		$own            = (array) get_option( Config::OPTION, array() );
		foreach ( array( 'titles', 'social', 'entity' ) as $section ) {
			$this->settings[ $section ] = Meta::merge( (array) ( $this->settings[ $section ] ?? array() ), (array) ( $own[ $section ] ?? array() ) );
		}
		foreach ( array( 'post', 'term' ) as $type ) {
			$this->objects( $type );
		}
		$entity = $this->entity();
		$this->out->json(
			'seo',
			array(
				'format'  => 'ux1-seo',
				'version' => 1,
				'source'  => $this->source ? $this->source->id() : 'ux-studio',
				'options' => array(
					'uxstudio_seo' => array(
						'titles' => (object) $this->settings['titles'],
						'social' => (object) array_intersect_key( $this->settings['social'], array_flip( array( 'twitter_card', 'twitter_site' ) ) ),
						'entity' => (object) $entity,
					),
				),
			)
		);
	}

	/** @return array<string, mixed> Organization or person, with everything the new site cannot look up here. */
	private function entity(): array {
		$entity = $this->settings['entity'];
		if ( ! empty( $entity['logo_id'] ) ) {
			$entity['logo_url'] = (string) wp_get_attachment_url( (int) $entity['logo_id'] );
		}
		$facebook = (string) ( $this->settings['social']['facebook_url'] ?? '' );
		if ( '' !== $facebook && ! in_array( $facebook, (array) ( $entity['profiles'] ?? array() ), true ) ) {
			$entity['profiles'] = array_merge( array( $facebook ), (array) ( $entity['profiles'] ?? array() ) );
		}
		if ( $entity ) {
			// No name means the name of the site.
			$name           = $this->fill( (string) ( $entity['name'] ?? '' ), Context::for_home() );
			$entity['name'] = '' !== $name ? $name : html_entity_decode( (string) get_option( 'blogname' ), ENT_QUOTES, 'UTF-8' );
		}
		return $entity;
	}

	/**
	 * What the settings say about indexing an entry that says nothing itself. EmDash has no such setting for a whole
	 * site or type, so every entry gets it. Values search engines assume anyway are left out.
	 *
	 * @param int $id 0 = an ordinary entry of the type.
	 * @return array<string, mixed>
	 */
	private function robots( string $type, string $subtype, int $id = 0 ): array {
		$titles = $this->settings['titles'];
		$front  = 'post' === $type && $id > 0 && 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $id;
		$entry  = $front ? ( $titles['home'] ?? array() ) : ( $titles[ 'post' === $type ? 'pt' : 'tax' ][ $subtype ] ?? array() );
		$robots = array_merge( (array) ( $titles['robots_default'] ?? array() ), (array) ( $entry['robots'] ?? array() ) );
		return array_filter(
			$robots,
			static fn( $value, $key ): bool => in_array( $key, array( 'index', 'follow' ), true ) ? false === $value : ! in_array( $value, array( false, null, '', -1, '-1', 'large' ), true ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	private function objects( string $type ): void {
		$seen  = array();
		$after = 0;
		while ( $this->source ) {
			$rows = $this->source->normalized( $type . 's', $after, self::BATCH );
			foreach ( $rows as $row ) {
				$after              = max( $after, $row['cursor'] );
				$seen[ $row['id'] ] = true;
				$this->object( $type, $row['id'], $row['data'] );
			}
			if ( ! $rows ) {
				break;
			}
			$this->forget();
		}
		// Written in UX1 Studio only.
		global $wpdb;
		list( $table, $column ) = 'post' === $type ? array( $wpdb->postmeta, 'post_id' ) : array( $wpdb->termmeta, 'term_id' );
		$last                   = 0;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed core table and column.
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT {$column} FROM {$table} WHERE meta_key IN ('_uxstudio_seo','_uxstudio_ai_seo_title','_uxstudio_ai_seo_description') AND {$column} > %d ORDER BY {$column} LIMIT %d", $last, self::BATCH ) ) );
			foreach ( $ids as $id ) {
				$last = $id;
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$this->object( $type, $id, array() );
				}
			}
			$this->forget();
		} while ( count( $ids ) === self::BATCH );
		$this->hidden( $type, $seen );
	}

	/**
	 * Entries without SEO data of a type that has limits for search engines: on the new site only the entry can say so.
	 *
	 * @param array<int, true> $seen Ids already written.
	 */
	private function hidden( string $type, array $seen ): void {
		global $wpdb;
		foreach ( $this->subtypes[ $type ] as $subtype ) {
			if ( ! $this->robots( $type, $subtype ) ) {
				continue;
			}
			$last = 0;
			do {
				$sql = 'post' === $type
					? "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft','inherit') AND ID > %d ORDER BY ID LIMIT %d"
					: "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND term_id > %d ORDER BY term_id LIMIT %d";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- one of the two fixed queries above.
				$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $subtype, $last, self::BATCH ) ) );
				foreach ( $ids as $id ) {
					$last = $id;
					if ( ! isset( $seen[ $id ] ) ) {
						$this->object( $type, $id, array() );
					}
				}
				$this->forget();
			} while ( count( $ids ) === self::BATCH );
		}
	}

	private function forget(): void {
		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/** @param array<string, mixed> $data Data of the old plugin in our shape. */
	private function object( string $type, int $id, array $data ): void {
		if ( 'post' === $type ) {
			$subtype = (string) get_post_type( $id );
			if ( in_array( get_post_status( $id ), array( false, 'trash', 'auto-draft', 'inherit' ), true ) ) {
				return;
			}
		} else {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				return;
			}
			$subtype = $term->taxonomy;
		}
		if ( ! in_array( $subtype, $this->subtypes[ $type ], true ) ) {
			return;
		}
		$data = Meta::merge( $data, Meta::sanitize( Meta::get( $type, $id ) ) );
		unset( $data['score'], $data['source'] );
		$context = 'post' === $type ? Context::for_post( $id ) : Context::for_term( $id );
		$fill    = fn( $text ): string => $this->fill( (string) $text, $context );
		foreach ( array( 'title', 'description', 'breadcrumb' ) as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$data[ $key ] = $fill( $data[ $key ] );
			}
		}
		foreach ( array( 'og', 'x' ) as $key ) {
			foreach ( array( 'title', 'description' ) as $text ) {
				if ( isset( $data[ $key ][ $text ] ) ) {
					$data[ $key ][ $text ] = $fill( $data[ $key ][ $text ] );
				}
			}
			if ( ! empty( $data[ $key ]['image_id'] ) ) {
				$url = (string) wp_get_attachment_url( (int) $data[ $key ]['image_id'] );
				if ( '' !== $url ) {
					$data[ $key ]['image_url'] = $url;
				}
				// The number means nothing on the new site.
				unset( $data[ $key ]['image_id'] );
			}
		}
		// Addresses of this site move with the entries.
		if ( ! empty( $data['canonical'] ) ) {
			$data['canonical'] = SiteExport::relative( (string) $data['canonical'] );
		}
		$data['robots'] = array_merge( $this->robots( $type, $subtype, $id ), (array) ( $data['robots'] ?? array() ) );
		$data = array_filter( $data, static fn( $value ): bool => array() !== $value && '' !== $value );
		if ( ! $data ) {
			return;
		}
		$this->out->record(
			'seo',
			array(
				'kind' => $type,
				'id'   => $id,
				'type' => $subtype,
				'meta' => array( '_uxstudio_seo' => $data ),
			)
		);
		$this->values[ $type . ':' . $id ] = array_filter(
			array(
				'title'       => (string) ( $data['title'] ?? '' ),
				'description' => (string) ( $data['description'] ?? '' ),
				'canonical'   => (string) ( $data['canonical'] ?? '' ),
				'noindex'     => false === ( $data['robots']['index'] ?? null ) ? '1' : '',
				'image'       => (string) ( $data['og']['image_url'] ?? '' ),
			)
		);
	}

	/** Variables filled in, with the separator of the site that is exported. */
	private function fill( string $text, Context $context ): string {
		$unknown = Variables::unknown( $text );
		// Plugins with another syntax ({{name}}, #name) leave their variables as they were.
		$left = array_filter( $this->source ? $this->source->leftovers( $text ) : array(), static fn( string $token ): bool => false === strpos( $token, '%' ) );
		if ( $left ) {
			$text = (string) preg_replace( array( '/\s{2,}/u', '/^[\s|\-–—·•»]+|[\s|\-–—·•»]+$/u' ), array( ' ', '' ), str_replace( $left, '', $text ) );
		}
		if ( $unknown || $left ) {
			$this->out->note( 'seo-variables', 'Variables without an equivalent are left out of SEO texts: ' . implode( ', ', array_map( 'strval', array_merge( $unknown, $left ) ) ), 1 );
		}
		if ( false === strpos( $text, '%' ) ) {
			return $text;
		}
		$settings        = $this->settings;
		$settings['org'] = array_filter( array( 'name' => (string) ( $this->settings['entity']['name'] ?? '' ) ) );
		$filter          = static fn() => $settings;
		add_filter( 'pre_option_' . Config::RUNTIME_OPTION, $filter );
		try {
			return Variables::replace( $text, $context );
		} finally {
			remove_filter( 'pre_option_' . Config::RUNTIME_OPTION, $filter );
		}
	}

	/** Title, description, canonical, noindex and image of an entry, for the record of the entry itself. */
	public function of( string $type, int $id ): array {
		return $this->values[ $type . ':' . $id ] ?? array();
	}

	/**
	 * Redirects of the plugin.
	 *
	 * @param callable $add function( string $source, string $target, int $code, bool $enabled, bool $regex, string $origin ).
	 */
	public function redirects( callable $add ): void {
		$after = 0;
		while ( $this->source ) {
			$items = $this->source->normalized_redirects( $after, self::BATCH );
			if ( ! $items ) {
				return;
			}
			foreach ( $items as $item ) {
				$after = max( $after, $item['cursor'] );
				foreach ( $item['rows'] as $row ) {
					foreach ( (array) ( $row['sources'] ?? array() ) as $source ) {
						$add(
							(string) $source,
							(string) ( $row['target'] ?? '' ),
							(int) ( $row['code'] ?? 301 ),
							(bool) ( $row['enabled'] ?? true ),
							! in_array( $row['match'] ?? '', array( '', 'exact' ), true ),
							$this->source->id()
						);
					}
				}
			}
		}
	}
}
