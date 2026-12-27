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

	public function __construct( SiteWriter $out ) {
		$this->out = $out;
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
		$entity = $this->settings['entity'];
		if ( ! empty( $entity['logo_id'] ) ) {
			$entity['logo_url'] = (string) wp_get_attachment_url( (int) $entity['logo_id'] );
		}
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
	 * Entries without SEO data whose whole type is hidden from search engines: on the new site only the entry can say so.
	 *
	 * @param array<int, true> $seen Ids already written.
	 */
	private function hidden( string $type, array $seen ): void {
		global $wpdb;
		foreach ( (array) ( $this->settings['titles'][ 'post' === $type ? 'pt' : 'tax' ] ?? array() ) as $subtype => $template ) {
			if ( false !== ( $template['robots']['index'] ?? null ) || 'attachment' === $subtype ) {
				continue;
			}
			$last = 0;
			do {
				$sql = 'post' === $type
					? "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft','inherit') AND ID > %d ORDER BY ID LIMIT %d"
					: "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND term_id > %d ORDER BY term_id LIMIT %d";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- one of the two fixed queries above.
				$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, (string) $subtype, $last, self::BATCH ) ) );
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
			if ( '' === $subtype || in_array( $subtype, array( 'revision', 'rank_math_schema' ), true ) ) {
				return;
			}
		} else {
			$term = get_term( $id );
			if ( ! $term instanceof \WP_Term ) {
				return;
			}
			$subtype = $term->taxonomy;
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
		$home = rtrim( home_url(), '/' );
		if ( str_starts_with( (string) ( $data['canonical'] ?? '' ), $home . '/' ) ) {
			$data['canonical'] = substr( $data['canonical'], strlen( $home ) );
		}
		// EmDash has no switch for a whole type, so what the template hides is said by each entry.
		$template = $this->settings['titles'][ 'post' === $type ? 'pt' : 'tax' ][ $subtype ]['robots']['index'] ?? null;
		if ( false === $template && ! isset( $data['robots']['index'] ) ) {
			$data['robots']['index'] = false;
		}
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
		if ( false === strpos( $text, '%' ) ) {
			return $text;
		}
		$unknown = Variables::unknown( $text );
		if ( $unknown ) {
			$this->out->note( 'seo-variables', 'Variables without an equivalent are left out of SEO texts: ' . implode( ', ', array_map( 'strval', $unknown ) ), 1 );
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
