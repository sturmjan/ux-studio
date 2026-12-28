<?php
/**
 * Shared behaviour of the sources of SEO plugins.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Core\Migration\AbstractStreamSource;
use UxStudio\Core\Migration\Activatable;
use UxStudio\Core\Migration\ComparesPages;
use UxStudio\Core\Migration\Mapping;
use UxStudio\Core\Migration\MigrationMap;
use UxStudio\Core\Migration\PluginInfo;
use UxStudio\Core\Migration\RedirectOn;
use UxStudio\Core\Migration\ReportsReadiness;
use UxStudio\Core\Migration\Runner;
use UxStudio\Core\Migration\Smoke;
use UxStudio\Core\Migration\Staging;
use UxStudio\Modules\Redirects\Importer;
use UxStudio\Modules\Redirects\Module as RedirectsModule;
use UxStudio\Modules\Redirects\Repository;
use UxStudio\Seo\Coexist;
use UxStudio\Seo\Compat\Blocks;
use UxStudio\Seo\Compat\SwitchState;
use UxStudio\Seo\Compat\Usage;
use UxStudio\Seo\Compat\VariableConverter;
use UxStudio\Seo\Config;
use UxStudio\Seo\Context;
use UxStudio\Seo\Local\Entity;
use UxStudio\Seo\Meta;
use UxStudio\Seo\Resolver;
use UxStudio\Seo\Schema\Edd;
use UxStudio\Seo\Schema\Graph;
use UxStudio\Seo\Schema\SchemaPart;
use UxStudio\Seo\Video\VideoPart;
use UxStudio\Seo\Woo\ProductOutput;
use UxStudio\Seo\Woo\WooPart;

defined( 'ABSPATH' ) || exit;

/**
 * Data goes into `_uxstudio_seo`, the SEO settings (master switch stays off) and, for sections of parts that do not
 * exist yet, into `uxstudio_seo_deferred`. Nothing of the old plugin is changed. The output is switched on by the
 * switch step (Activatable), together with the deactivation of the old plugin, and switched off by its undo.
 *
 * A value UX1 Studio already has is kept, unless the option `replace` is chosen.
 */
abstract class AbstractSeoSource extends AbstractStreamSource implements Activatable, ReportsReadiness, ComparesPages {

	private const META_KEY      = '_uxstudio_seo';
	private const BACKUP_PREFIX = '_uxstudio_seo_before_';
	private const INDEXNOW      = 'uxstudio_indexnow_key';
	private const TEMPLATES     = 'uxstudio_seo_schema_templates';
	private const COMPARE_CTX   = 'uxstudio_seo_compare_ctx';
	/** Most objects of one type the readiness report looks into. */
	private const KEPT_LIMIT = 2000;

	/** @var array<string, bool> Options of the call in progress. */
	private array $run_options = array();

	private string $run_id = '';

	/** @var array<string, array>|null */
	private ?array $sections_cache = null;

	/** @var array<string, int> Variables without equivalent met while converting. */
	protected array $unknown = array();

	/** @var array<string, int> Variables that behave a bit differently. */
	protected array $differs = array();

	/** Id of the run being executed. */
	protected function current_run(): string {
		return $this->run_id;
	}

	/* ── To implement ── */

	/** VariableConverter::RANK_MATH, YOAST or an id of Compat\Foreign\Registry (also the redirect origin). */
	abstract protected function flavor(): string;

	/** Meta key prefix of a meta type. */
	abstract protected function prefix( string $type ): string;

	/**
	 * Global settings as section => nested values, ours names.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	abstract protected function build_sections(): array;

	/**
	 * Data of one object as a patch of the `_uxstudio_seo` shape.
	 *
	 * @param string               $type post|term|user.
	 * @param int                  $id   Object id.
	 * @param array<string, mixed> $meta Meta of the old plugin.
	 * @return array<string, mixed>
	 */
	abstract protected function object_patch( string $type, int $id, array $meta ): array;

	/**
	 * Parts to switch on with the output.
	 *
	 * @return array<string, bool>
	 */
	abstract protected function parts(): array;

	/** Number of redirect items. */
	abstract protected function count_redirects(): int;

	/**
	 * Redirect items: cursor, key, label, rows (of Importer::import_rows).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	abstract protected function read_redirects( int $after, int $limit ): array;

	/** IndexNow key of the old plugin, '' when not used. */
	abstract protected function indexnow_key(): string;

	/**
	 * Findings specific to the plugin (same shape as readiness()).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	abstract protected function plugin_findings(): array;

	/* ── Module, options ── */

	protected function module_id(): string {
		return 'ai-markdown';
	}

	public function options(): array {
		return array(
			array(
				'key'     => 'replace',
				'label'   => __( 'Replace values UX1 Studio already has', 'ux-studio' ),
				'help'    => __( 'Off: existing titles, descriptions and settings of UX1 Studio are kept and only empty ones are filled.', 'ux-studio' ),
				'default' => false,
			),
			array(
				'key'     => 'redirects',
				'label'   => __( 'Redirects', 'ux-studio' ),
				'help'    => __( 'Imported switched off, they start working at the switch.', 'ux-studio' ),
				'default' => true,
			),
		);
	}

	public function extra_modules(): array {
		$modules = array();
		if ( $this->can_redirect() && $this->count_redirects() > 0 ) {
			$modules[] = 'redirects';
		}
		if ( '' !== $this->indexnow_key() ) {
			$modules[] = 'indexing-notice';
		}
		return $modules;
	}

	protected function extra_target_options(): array {
		return array( Config::OPTION, Config::RUNTIME_OPTION, SwitchState::DEFERRED, self::TEMPLATES, self::INDEXNOW, Usage::OPTION, 'uxstudio_redirects_state' );
	}

	protected function map( bool $active ): Mapping {
		$mapping = new Mapping();
		$mapping->note( __( 'The settings, titles and descriptions are copied into the SEO module. Its output stays switched off until the switch, the old plugin and its data are not changed.', 'ux-studio' ) );
		return $mapping;
	}

	public function forget(): void {
		$this->sections_cache = null;
		parent::forget();
	}

	/** @return array<string, array<string, mixed>> */
	private function sections(): array {
		return $this->sections_cache ??= array_filter( $this->build_sections() );
	}

	private function can_redirect(): bool {
		return class_exists( Importer::class ) && method_exists( Importer::class, 'import_rows' );
	}

	private function replacing(): bool {
		return ! empty( ( $this->run_options ?: Runner::options_of( $this->slug ) )['replace'] );
	}

	/** Template or text of the old plugin in our variable syntax. */
	protected function convert( string $text ): string {
		return VariableConverter::convert( $text, $this->flavor(), $this->unknown, $this->differs );
	}

	/**
	 * Image chosen by id and / or address. When the two disagree (file replaced or deleted) the address is what the
	 * old plugin printed, so it wins.
	 *
	 * @return array{image_id?:int,image_url?:string}
	 */
	protected function image_pair( int $id, string $url ): array {
		$url = trim( $url );
		if ( $id > 0 ) {
			$real = function_exists( 'wp_get_attachment_url' ) ? (string) wp_get_attachment_url( $id ) : '';
			if ( '' !== $real && ( '' === $url || self::same_file( $real, $url ) ) ) {
				return array( 'image_id' => $id );
			}
		}
		return '' !== $url ? array( 'image_url' => $url ) : array();
	}

	private static function same_file( string $a, string $b ): bool {
		$clean = static function ( string $url ): string {
			$path = (string) parse_url( $url, PHP_URL_PATH );
			return strtolower( (string) preg_replace( '/(-\d+x\d+|-scaled)(?=\.[a-z0-9]+$)/i', '', $path ) );
		};
		return $clean( $a ) === $clean( $b );
	}

	/** Attachment id of an image address of this site, 0 when unknown. */
	protected function attachment_of( string $url ): int {
		return '' !== $url && function_exists( 'attachment_url_to_postid' ) ? (int) attachment_url_to_postid( $url ) : 0;
	}

	/* ── Streams ── */

	protected function streams( array $options ): array {
		$this->run_options = $options;
		$streams           = array(
			'settings' => __( 'Settings sections', 'ux-studio' ),
			'posts'    => __( 'Content with SEO data', 'ux-studio' ),
			'terms'    => __( 'Categories and tags with SEO data', 'ux-studio' ),
			'users'    => __( 'Authors with SEO data', 'ux-studio' ),
		);
		if ( ! empty( $options['redirects'] ) && $this->can_redirect() ) {
			$streams['redirects'] = __( 'Redirects', 'ux-studio' );
		}
		return $streams + $this->extra_streams( $options );
	}

	/**
	 * Further streams of a source.
	 *
	 * @param array<string, bool> $options Options.
	 * @return array<string, string>
	 */
	protected function extra_streams( array $options ): array {
		return array();
	}

	protected function count_stream( string $stream, array $options ): int {
		switch ( $stream ) {
			case 'settings':
				return count( $this->setting_items() );
			case 'posts':
			case 'terms':
			case 'users':
				$type = rtrim( $stream, 's' );
				return $this->count_meta_objects( $type, $this->prefix( $type ) );
			case 'redirects':
				return $this->count_redirects();
		}
		return 0;
	}

	protected function read_stream( string $stream, int $after, int $limit, array $options ): array {
		$this->run_options = $options;
		switch ( $stream ) {
			case 'settings':
				return array_slice( $this->setting_items(), $after, $limit );
			case 'posts':
			case 'terms':
			case 'users':
				$type = rtrim( $stream, 's' );
				return $this->read_meta_objects( $type, $this->prefix( $type ), $after, $limit );
			case 'redirects':
				return $this->read_redirects( $after, $limit );
		}
		return array();
	}

	/** @return array<int, array<string, mixed>> */
	private function setting_items(): array {
		$items = array();
		foreach ( $this->sections() as $section => $values ) {
			$items[] = array(
				'cursor'  => count( $items ) + 1,
				'key'     => (string) $section,
				'label'   => (string) $section,
				'section' => (string) $section,
				'values'  => $values,
			);
		}
		if ( '' !== $this->indexnow_key() ) {
			$items[] = array(
				'cursor'  => count( $items ) + 1,
				'key'     => 'indexnow',
				'label'   => 'IndexNow',
				'section' => 'indexnow',
				'values'  => array( 'key' => $this->indexnow_key() ),
			);
		}
		return $items;
	}

	protected function prepare_data(): void {
		if ( $this->can_redirect() && class_exists( RedirectsModule::class ) ) {
			RedirectsModule::ensure_tables();
		}
	}

	protected function inspect_item( string $stream, array $item ): array {
		switch ( $stream ) {
			case 'settings':
				$plan = $this->plan_settings( $item );
				return array( 'status' => $plan['status'], 'maps' => array() );
			case 'posts':
			case 'terms':
			case 'users':
				return $this->inspect_object( rtrim( $stream, 's' ), $item );
			case 'redirects':
				return $this->inspect_redirect( $item );
		}
		return array( 'status' => 'skip' );
	}

	protected function write_item( string $stream, array $item ): void {
		switch ( $stream ) {
			case 'settings':
				$this->write_settings( $item );
				break;
			case 'posts':
			case 'terms':
			case 'users':
				$this->write_object( rtrim( $stream, 's' ), $item );
				break;
			case 'redirects':
				$this->write_redirect( $item );
				break;
		}
	}

	protected function verify_stream_item( string $stream, array $item ): array {
		$result = $this->inspect_item( $stream, $item );
		$status = (string) ( $result['status'] ?? 'skip' );
		// A redirect that cannot be imported is missing, whereas a deleted object has nothing to miss.
		$missing = 'create' === $status || ( 'redirects' === $stream && 'skip' === $status );
		// A kept value of UX1 Studio is the chosen result, not a failed transfer.
		return array(
			'ok'     => ! $missing,
			'detail' => ! $missing ? '' : ( (string) ( $result['message'] ?? '' ) ?: __( 'The value is not in UX1 Studio.', 'ux-studio' ) ),
		);
	}

	public function migrate( array $state, bool $dry_run ): array {
		$this->run_id      = (string) ( $state['run_id'] ?? '' );
		$this->run_options = (array) ( $state['options'] ?? array() ) + $this->default_options();
		if ( ! $dry_run && null === ( $state['cursor'] ?? null ) && '' !== $this->run_id ) {
			update_option( Usage::OPTION, Usage::scan( $this->flavor() ), true );
			Staging::put_activation( $this->run_id, $this->slug, 'seo', array( 'output' ), array( 'output' => $this->parts() ) );
		}
		return parent::migrate( $state, $dry_run );
	}

	/* ── Reading without a migration ── */

	/** The paid edition of a plugin can live in a folder of its own. */
	public function detect(): array {
		$state = parent::detect();
		foreach ( $state['active'] ? array() : $this->plugin_slugs() as $slug ) {
			foreach ( PluginInfo::active_family( (string) $slug ) as $info ) {
				return array_merge(
					$state,
					array(
						'installed' => true,
						'active'    => true,
						'status'    => 'active',
						'version'   => (string) $info['version'],
						'basename'  => (string) $info['basename'],
					)
				);
			}
		}
		return $state;
	}

	/** @return string[] Variables of the old plugin left in a converted text because UX1 Studio has no equivalent. */
	public function leftovers( string $text ): array {
		$unknown = array();
		VariableConverter::convert( $text, $this->flavor(), $unknown );
		return array_map( 'strval', array_keys( $unknown ) );
	}

	/**
	 * Data of the old plugin in our shape, nothing is written (export of a site to EmDash).
	 *
	 * @param string $stream posts|terms|users.
	 * @return array<int, array{cursor:int,id:int,data:array<string,mixed>}> Empty = no more rows.
	 */
	public function normalized( string $stream, int $after, int $limit ): array {
		$out = array();
		foreach ( $this->read_stream( $stream, $after, $limit, $this->default_options() ) as $item ) {
			$type  = rtrim( $stream, 's' );
			$id    = (int) $item['id'];
			$out[] = array(
				'cursor' => (int) $item['cursor'],
				'id'     => $id,
				'data'   => '' === $this->object_state( $type, $id ) && ! isset( $item['meta']['__stale'] ) ? Meta::sanitize( $this->object_patch( $type, $id, (array) $item['meta'] ) ) : array(),
			);
		}
		return $out;
	}

	/** @return array<string, array<string, mixed>> Global settings in our shape. */
	public function normalized_settings(): array {
		return $this->sections();
	}

	/**
	 * Redirects as rows of the Redirects importer.
	 *
	 * @return array<int, array{cursor:int,rows:array<int, array<string,mixed>>}>
	 */
	public function normalized_redirects( int $after, int $limit ): array {
		return array_map(
			static fn ( array $item ): array => array( 'cursor' => (int) $item['cursor'], 'rows' => (array) $item['rows'] ),
			$this->read_redirects( $after, $limit )
		);
	}

	/* ── Settings ── */

	/**
	 * Leaves of a nested array as "a.b.c" => value. Robots and lists are one value.
	 *
	 * @return array<string, mixed>
	 */
	private static function leaves( array $values, string $prefix = '' ): array {
		$out = array();
		foreach ( $values as $key => $value ) {
			if ( null === $value || array() === $value ) {
				continue;
			}
			$path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $value ) && ! array_is_list( $value ) && 'robots' !== $key && 'robots_default' !== $key ) {
				$out += self::leaves( $value, $path );
			} else {
				$out[ $path ] = $value;
			}
		}
		return $out;
	}

	/** @return array<string, mixed> */
	private static function nest( array $leaves ): array {
		$out = array();
		foreach ( $leaves as $path => $value ) {
			$node = &$out;
			foreach ( explode( '.', (string) $path ) as $key ) {
				$node = &$node[ $key ];
			}
			$node = $value;
			unset( $node );
		}
		return $out;
	}

	/** @return mixed */
	private static function dig( array $data, string $path ) {
		foreach ( explode( '.', $path ) as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return null;
			}
			$data = $data[ $key ];
		}
		return $data;
	}

	/**
	 * @return array{status:string,patch:array<string, mixed>,known:bool}
	 */
	private function plan_settings( array $item ): array {
		$section = (string) $item['section'];
		$replace = $this->replacing();
		if ( 'indexnow' === $section ) {
			$current = (string) get_option( self::INDEXNOW, '' );
			$new     = (string) $item['values']['key'];
			$status  = $current === $new ? 'same' : ( '' === $current || $replace ? 'create' : 'conflict' );
			return array( 'status' => $status, 'patch' => array(), 'known' => false );
		}
		$schema = Config::schema( $section );
		$values = (array) $item['values'];
		$all    = (array) get_option( Config::OPTION, array() );
		$stored = (array) ( $all[ $section ] ?? array() );
		$fields = $schema ? $schema : SwitchState::definition( $section );
		if ( $fields ) {
			$values = Config::clean( $values, $fields );
		}
		if ( ! $schema ) {
			// The part is off: its values wait for the switch, or an earlier switch (since reverted) has saved them.
			$stored = array_replace_recursive( $stored, (array) ( get_option( SwitchState::DEFERRED, array() )[ $section ] ?? array() ) );
		}
		// Values equal to the default are not stored, so a missing one may still be right.
		$defaults = $schema ? array() : Config::defaults_of( $fields );
		$missing  = array();
		$differs  = array();
		foreach ( self::leaves( $values ) as $path => $value ) {
			$current = self::dig( $stored, $path );
			if ( null === $current ) {
				$default = $schema ? Config::get( $section . '.' . $path ) : self::dig( $defaults, $path );
				if ( null === $default || ! Mapping::same_deep( $default, $value ) ) {
					$missing[ $path ] = $value;
				}
			} elseif ( ! Mapping::same_deep( $current, $value ) ) {
				$differs[ $path ] = $value;
			}
		}
		$pick = $replace ? $missing + $differs : $missing;
		return array(
			'status' => $pick ? 'create' : ( $differs ? 'conflict' : 'same' ),
			'patch'  => self::nest( $pick ),
			'known'  => (bool) $schema,
		);
	}

	private function write_settings( array $item ): void {
		if ( 'indexnow' === $item['section'] ) {
			update_option( self::INDEXNOW, (string) $item['values']['key'], false );
			return;
		}
		$plan = $this->plan_settings( $item );
		if ( ! $plan['patch'] ) {
			return;
		}
		if ( $plan['known'] ) {
			$result = Config::update( (string) $item['section'], $plan['patch'] );
			if ( $result instanceof \WP_Error ) {
				throw new \RuntimeException( $result->get_error_message() );
			}
			return;
		}
		$all                                = (array) get_option( SwitchState::DEFERRED, array() );
		$all[ (string) $item['section'] ]   = array_replace_recursive( (array) ( $all[ (string) $item['section'] ] ?? array() ), $plan['patch'] );
		update_option( SwitchState::DEFERRED, $all, false );
	}

	/* ── Objects ── */

	/** Does the object still exist and may carry SEO data? '' = yes, otherwise the status to report. */
	private function object_state( string $type, int $id ): string {
		if ( 'post' === $type ) {
			$post_type = get_post_type( $id );
			if ( ! $post_type ) {
				return 'skip';
			}
			return in_array( $post_type, array( 'revision', 'rank_math_schema' ), true ) ? 'same' : '';
		}
		if ( 'term' === $type ) {
			return get_term( $id ) instanceof \WP_Term ? '' : 'skip';
		}
		return get_userdata( $id ) ? '' : 'skip';
	}

	/**
	 * @return array{status:string,pick:array<string, mixed>}
	 */
	private function plan_object( string $type, array $item ): array {
		$id    = (int) $item['id'];
		$state = $this->object_state( $type, $id );
		if ( '' !== $state ) {
			return array( 'status' => $state, 'pick' => array() );
		}
		$new = Meta::sanitize( $this->object_patch( $type, $id, (array) $item['meta'] ) );
		unset( $new['source'] );
		if ( ! $new ) {
			return array( 'status' => 'same', 'pick' => array() );
		}
		$current = Meta::get( $type, $id );
		$shape   = Meta::get( 'post', 0 );
		$missing = array();
		$differs = array();
		foreach ( self::meta_leaves( $new ) as $path => $value ) {
			$now = self::dig( $current, $path );
			if ( $now === self::dig( $shape, $path ) ) {
				$missing[ $path ] = $value;
			} elseif ( ! Mapping::same_deep( $now, $value ) ) {
				$differs[ $path ] = $value;
			}
		}
		$pick = $this->replacing() ? $missing + $differs : $missing;
		return array(
			'status'  => $pick ? 'create' : ( $differs ? 'conflict' : 'same' ),
			'pick'    => $pick,
			'differs' => (bool) $differs,
		);
	}

	/** Leaves of a meta row: robots, og, x, primary and the part data one level deep, the rest whole. */
	private static function meta_leaves( array $row ): array {
		$out = array();
		foreach ( $row as $key => $value ) {
			if ( is_array( $value ) && ! array_is_list( $value ) ) {
				foreach ( $value as $sub => $inner ) {
					$out[ $key . '.' . $sub ] = $inner;
				}
			} else {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	private function inspect_object( string $type, array $item ): array {
		$plan = $this->plan_object( $type, $item );
		if ( 'skip' === $plan['status'] ) {
			return array(
				'status'  => 'skip',
				'message' => __( 'The object no longer exists.', 'ux-studio' ),
			);
		}
		$maps = array();
		if ( 'create' === $plan['status'] ) {
			$id     = (int) $item['id'];
			$maps[] = Meta::raw( $type, $id )
				// Keyed by run: a later run must not take this run's row away, each rollback restores its own.
				? array( 'seorestore', $type . '|' . $id . '|' . $this->run_id, '@' . $this->run_id )
				: array( $type . 'meta', $id . '|' . self::META_KEY );
		}
		return array(
			'status' => $plan['status'],
			'maps'   => $maps,
		);
	}

	private function write_object( string $type, array $item ): void {
		$plan = $this->plan_object( $type, $item );
		if ( 'create' !== $plan['status'] ) {
			return;
		}
		$id    = (int) $item['id'];
		$base  = Meta::raw( $type, $id );
		$patch = self::nest( $plan['pick'] );
		$next  = Meta::sanitize( Meta::merge( $base, $patch ) );
		if ( isset( $patch['title'] ) || isset( $patch['description'] ) ) {
			$next['source'] = 'import';
			// The one source flag covers both texts: a hand written one that stays keeps them protected from bulk jobs.
			$current = Meta::get( $type, $id );
			if ( in_array( $current['source'], array( '', 'manual' ), true ) ) {
				foreach ( array( 'title', 'description' ) as $field ) {
					if ( ! isset( $patch[ $field ] ) && '' !== (string) $current[ $field ] ) {
						$next['source'] = 'manual';
					}
				}
			}
		}
		if ( $base && ! add_metadata( $type, $id, self::BACKUP_PREFIX . $this->run_id, wp_slash( $base ), true ) && ! get_metadata( $type, $id, self::BACKUP_PREFIX . $this->run_id, true ) ) {
			throw new \RuntimeException( __( 'The previous value could not be saved.', 'ux-studio' ) );
		}
		if ( false === update_metadata( $type, $id, self::META_KEY, wp_slash( $next ) ) ) {
			throw new \RuntimeException( __( 'The SEO data could not be saved.', 'ux-studio' ) );
		}
	}

	public function revert_row( string $type, string $id ): bool {
		if ( 'seorestore' !== $type ) {
			return parent::revert_row( $type, $id );
		}
		$parts = explode( '|', $id, 3 );
		if ( 3 !== count( $parts ) || ! in_array( $parts[0], Meta::TYPES, true ) ) {
			return false;
		}
		$key    = self::BACKUP_PREFIX . $parts[2];
		$backup = get_metadata( $parts[0], (int) $parts[1], $key, true );
		if ( ! is_array( $backup ) || ! $backup ) {
			return false; // The run stopped before the row was changed.
		}
		update_metadata( $parts[0], (int) $parts[1], self::META_KEY, wp_slash( $backup ) );
		delete_metadata( $parts[0], (int) $parts[1], $key );
		return true;
	}

	/* ── Redirects ── */

	/**
	 * A regular expression of the old plugins is matched against the path without the leading slash, ours with it.
	 */
	protected static function anchor_regex( string $pattern ): string {
		if ( ! str_starts_with( $pattern, '^' ) || str_starts_with( $pattern, '^/' ) || str_starts_with( $pattern, '^\/' ) ) {
			return $pattern;
		}
		return '^/' . substr( $pattern, 1 );
	}

	/** @return array<string, mixed> */
	private function import( array $item, bool $dry ): array {
		return Importer::import_rows(
			(array) $item['rows'],
			$this->flavor(),
			array(
				'dry_run'     => $dry,
				'on_conflict' => 'skip',
				'enabled'     => false,
			)
		);
	}

	private function inspect_redirect( array $item ): array {
		if ( ! $item['rows'] ) {
			return array( 'status' => 'same' );
		}
		$this->prepare_data();
		$result = $this->import( $item, true );
		// A dry run of the importer reports `would_create`.
		if ( ! empty( $result['summary']['would_create'] ) || ! empty( $result['summary']['created'] ) ) {
			return array( 'status' => 'create', 'maps' => array() );
		}
		$waiting = $this->waiting_rules( $result );
		if ( ! empty( $result['summary']['error'] ) ) {
			return array(
				'status'   => 'skip',
				'message'  => (string) ( $result['results'][0]['errors'][0]['message'] ?? __( 'The redirect cannot be imported.', 'ux-studio' ) ),
				'activate' => $waiting,
			);
		}
		return array(
			'status'   => 'same',
			'activate' => $waiting,
		);
	}

	/**
	 * Rules of an earlier run that the old plugin has on and that still wait for their first switch.
	 *
	 * @param array<string, mixed> $result Result of the importer.
	 * @return int[]
	 */
	private function waiting_rules( array $result ): array {
		$ids = array();
		foreach ( (array) ( $result['skipped_ids'] ?? array() ) as $id ) {
			$rule = Repository::get( (int) $id );
			if ( $rule && $this->flavor() === ( $rule['origin'] ?? '' ) && RedirectOn::waiting( $rule ) ) {
				$ids[] = (int) $id;
			}
		}
		return $ids;
	}

	protected function keep_item( string $stream, array $item, array $result, string $run_id ): void {
		if ( 'redirects' === $stream && ! empty( $result['activate'] ) ) {
			Staging::put_activation( $run_id, $this->slug, 'redirect', (array) $result['activate'] );
		}
	}

	private function write_redirect( array $item ): void {
		$result = $this->import( $item, false );
		foreach ( array_values( (array) $result['created_ids'] ) as $n => $id ) {
			MigrationMap::put( $this->slug, 'redirects:' . $item['key'] . '#' . $n, 'tablerow', 'uxstudio_redirects|' . (int) $id, $this->run_id );
		}
		$activate = array_merge( (array) $result['activate_ids'], $this->waiting_rules( $result ) );
		if ( $activate ) {
			Staging::put_activation( $this->run_id, $this->slug, 'redirect', $activate );
		}
		if ( empty( $result['created_ids'] ) && ! empty( $result['summary']['error'] ) ) {
			throw new \RuntimeException( (string) ( $result['results'][0]['errors'][0]['message'] ?? 'redirect' ) );
		}
	}

	/* ── Switch ── */

	public function activate( string $kind, array $ids, array $data = array() ): int {
		if ( 'seo' === $kind ) {
			SwitchState::enable( (array) ( $data['output'] ?? $this->parts() ) );
			return 1;
		}
		return 'redirect' === $kind ? $this->set_redirects( $ids, 1 ) : 0;
	}

	public function deactivate( string $kind, array $ids, array $data = array() ): int {
		if ( 'seo' === $kind ) {
			SwitchState::disable();
			return 1;
		}
		return 'redirect' === $kind ? $this->set_redirects( $ids, 0 ) : 0;
	}

	private function set_redirects( array $ids, int $enabled ): int {
		global $wpdb;
		$changed = array();
		foreach ( $ids as $id ) {
			if ( $wpdb->update( Repository::table(), array( 'enabled' => $enabled ), array( 'id' => (int) $id, 'enabled' => 1 - $enabled ), array( '%d' ), array( '%d', '%d' ) ) ) {
				$changed[] = (int) $id;
			}
		}
		Repository::refresh_state();
		if ( ! $enabled ) {
			// Only what this undo turns off waits again; a rule a person had turned off stays marked.
			RedirectOn::forget( $changed );
			return count( $changed );
		}
		// Rules that were already on count as switched on too.
		$on = array_unique( array_merge( $changed, RedirectOn::enabled_of( $ids ) ) );
		RedirectOn::mark( $on );
		return count( $on );
	}

	/* ── Readiness ── */

	/**
	 * @param string[] $examples Examples.
	 * @return array<string, mixed>
	 */
	protected static function finding( string $id, string $status, string $label, string $detail = '', int $count = 0, array $examples = array() ): array {
		return array(
			'id'       => $id,
			'status'   => $status,
			'label'    => $label,
			'detail'   => $detail,
			'count'    => $count,
			'examples' => array_slice( array_values( array_map( 'strval', $examples ) ), 0, 5 ),
		);
	}

	public function readiness(): array {
		$options = Runner::options_of( $this->slug ) + $this->default_options();
		$rows    = array();
		$streams = $this->streams( $options );
		foreach ( $streams as $stream => $label ) {
			$count = $this->count_stream( (string) $stream, $options );
			if ( $count > 0 ) {
				$rows[] = self::finding( 'stream-' . $stream, 'moved', (string) $label, '', $count );
			}
		}

		// Variables of the templates (object values are converted the same way).
		$this->unknown = array();
		$this->differs = array();
		$this->sections_cache = null;
		$this->sections();
		if ( $this->unknown ) {
			$rows[] = self::finding( 'variables', 'cannot', __( 'Variables without an equivalent', 'ux-studio' ), __( 'They stay in the text as written and are left out on the public page.', 'ux-studio' ), count( $this->unknown ), array_keys( $this->unknown ) );
		}
		if ( $this->differs ) {
			$rows[] = self::finding( 'variables-differ', 'differs', __( 'Variables that behave a little differently', 'ux-studio' ), '', count( $this->differs ), array_keys( $this->differs ) );
		}

		if ( ! $this->can_redirect() && $this->count_redirects() > 0 ) {
			$rows[] = self::finding( 'redirects', 'cannot', __( 'Redirects', 'ux-studio' ), __( 'This version of the Redirects module cannot import them.', 'ux-studio' ), $this->count_redirects() );
		}
		$waiting = array_keys( array_filter( $this->sections(), static fn ( string $s ): bool => ! Config::schema( $s ), ARRAY_FILTER_USE_KEY ) );
		$later   = array_values( array_filter( $waiting, array( SwitchState::class, 'knows' ) ) );
		if ( $later ) {
			$rows[] = self::finding( 'deferred', 'moved', __( 'Settings applied at the switch', 'ux-studio' ), __( 'They are kept now and saved when the SEO output is switched on.', 'ux-studio' ), count( $later ), $later );
		}
		if ( array_diff( $waiting, $later ) ) {
			$rows[] = self::finding( 'unavailable', 'differs', __( 'Settings of parts that are not available yet', 'ux-studio' ), __( 'They are kept and applied as soon as the part exists.', 'ux-studio' ), count( array_diff( $waiting, $later ) ), array_diff( $waiting, $later ) );
		}
		if ( empty( $options['replace'] ) ) {
			list( $kept, $examples, $more ) = $this->kept_objects();
			if ( $kept ) {
				$rows[] = self::finding( 'kept', 'differs', __( 'Content that keeps its UX1 Studio value', 'ux-studio' ), $more ? __( 'Only the first objects were checked, there may be more. Their titles or other data differ; choose to replace them to take over the old ones.', 'ux-studio' ) : __( 'Their titles or other data differ; choose to replace them to take over the old ones.', 'ux-studio' ), $kept, $examples );
			}
		}

		$usage = Usage::scan( $this->flavor() );
		if ( $usage['unsupported'] ) {
			$examples = array();
			foreach ( $usage['unsupported'] as $name => $file ) {
				$examples[] = $name . ' (' . $file . ')';
			}
			$rows[] = self::finding( 'code', 'cannot', __( 'Code of the theme or mu-plugins that UX1 Studio does not translate', 'ux-studio' ), __( 'Check these places, they stop having an effect after the switch.', 'ux-studio' ), count( $examples ), $examples );
		}
		if ( $usage['hooks'] ) {
			$rows[] = self::finding( 'code-hooks', 'moved', __( 'Filters of the theme or mu-plugins that keep working', 'ux-studio' ), '', count( $usage['hooks'] ), array_keys( $usage['hooks'] ) );
		}
		if ( defined( 'ABSPATH' ) && is_file( ABSPATH . 'robots.txt' ) ) {
			$rows[] = self::finding( 'robots-file', 'differs', __( 'A robots.txt file exists on the server', 'ux-studio' ), __( 'The server sends the file, settings for robots.txt have no effect.', 'ux-studio' ) );
		}
		return array_merge( $rows, $this->plugin_findings() );
	}

	/**
	 * Objects that hold data of UX1 Studio (also under the old keys) which differ from those of the plugin.
	 *
	 * @return array{0:int,1:string[],2:bool} Count, examples, whether the check stopped early.
	 */
	private function kept_objects(): array {
		global $wpdb;
		$this->prepare_data();
		$count    = 0;
		$examples = array();
		$more     = false;
		foreach ( array( 'post' => array( 'post_id', $wpdb->postmeta ?? '' ), 'term' => array( 'term_id', $wpdb->termmeta ?? '' ), 'user' => array( 'user_id', $wpdb->usermeta ?? '' ) ) as $type => $spec ) {
			list( $column, $table ) = $spec;
			if ( '' === $table ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed core table and column.
			$ids  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT {$column} FROM {$table} WHERE meta_key IN (%s, %s, %s) LIMIT %d", self::META_KEY, '_uxstudio_ai_seo_title', '_uxstudio_ai_seo_description', self::KEPT_LIMIT ) );
			$more = $more || count( $ids ) >= self::KEPT_LIMIT;
			foreach ( $ids as $id ) {
				$meta = array();
				foreach ( (array) get_metadata( $type, (int) $id ) as $key => $values ) {
					if ( str_starts_with( (string) $key, $this->prefix( $type ) ) ) {
						$value        = is_array( $values ) ? reset( $values ) : $values;
						$meta[ $key ] = self::decode( (string) $value );
					}
				}
				$item = array( 'id' => (int) $id, 'meta' => $this->kept_meta( $type, (int) $id, $meta ) );
				if ( $item['meta'] && ! empty( $this->plan_object( $type, $item )['differs'] ) ) {
					++$count;
					if ( count( $examples ) < 5 ) {
						$examples[] = $type . ' ' . (int) $id;
					}
				}
			}
		}
		return array( $count, $examples, $more );
	}

	/**
	 * Data of the plugin for one object, when it does not live in meta.
	 *
	 * @param array<string, mixed> $meta Meta with the prefix of the plugin.
	 * @return array<string, mixed>
	 */
	protected function kept_meta( string $type, int $id, array $meta ): array {
		return $meta;
	}

	/* ── Page comparison ── */

	public function compare_urls(): array {
		$pages = array();
		$add   = static function ( $url, string $label, string $type, int $id, string $subtype = '' ) use ( &$pages ): void {
			if ( is_string( $url ) && '' !== $url && ! isset( $pages[ $url ] ) && count( $pages ) < 50 ) {
				$pages[ $url ] = array( $label, $type, $id, $subtype );
			}
		};
		$add( home_url( '/' ), __( 'Home page', 'ux-studio' ), 'home', 0 );
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' === $type ) {
				continue;
			}
			foreach ( get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => 'product' === $type ? 4 : 2 ) ) as $post ) {
				$add( get_permalink( $post ), $type, 'post', (int) $post->ID );
			}
			$add( get_post_type_archive_link( $type ), $type . ' archive', 'archive', 0, (string) $type );
		}
		foreach ( get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
			$terms = get_terms( array( 'taxonomy' => $taxonomy, 'number' => 2, 'orderby' => 'count', 'order' => 'DESC', 'hide_empty' => true ) );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$add( get_term_link( $term ), $taxonomy, 'term', (int) $term->term_id );
			}
		}
		foreach ( get_users( array( 'number' => 2, 'has_published_posts' => true, 'fields' => 'ID' ) ) as $user_id ) {
			$add( get_author_posts_url( (int) $user_id ), __( 'Author', 'ux-studio' ), 'author', (int) $user_id );
		}
		update_option( self::COMPARE_CTX, $pages, false );
		$out = array();
		foreach ( $pages as $url => $page ) {
			$out[] = array(
				'url'   => (string) $url,
				'label' => (string) $page[0],
			);
		}
		return $out;
	}

	public function capture_page( string $url, string $phase ): array {
		if ( 'before' === $phase || ( Config::enabled() && '' === Coexist::other_plugin() ) ) {
			$res = Smoke::fetch( $url, null );
			if ( '' !== (string) $res['error'] || (int) $res['code'] >= 500 ) {
				throw new \RuntimeException( '' !== (string) $res['error'] ? (string) $res['error'] : 'HTTP ' . $res['code'] );
			}
			return self::read_head( (string) $res['body'] );
		}

		// Before the switch the new output does not exist yet, so it is computed the way the head would print it.
		$page = get_option( self::COMPARE_CTX, array() )[ $url ] ?? null;
		if ( ! $page ) {
			throw new \RuntimeException( __( 'This address was not recorded before.', 'ux-studio' ) );
		}
		list( , $type, $id, $subtype ) = $page;
		$context  = 'post' === $type ? Context::for_post( $id ) : ( 'term' === $type ? Context::for_term( $id ) : ( 'author' === $type ? Context::for_user( $id ) : ( 'archive' === $type ? Context::for_archive( $subtype ) : Context::for_home() ) ) );
		$resolver = new Resolver( $context );
		$og       = $resolver->og();
		$robots   = $resolver->robots();
		$flags    = array( $robots['index'] ? 'index' : 'noindex', $robots['follow'] ? 'follow' : 'nofollow' );
		foreach ( array( 'noarchive', 'noimageindex', 'nosnippet' ) as $flag ) {
			if ( ! empty( $robots[ $flag ] ) ) {
				$flags[] = $flag;
			}
		}
		foreach ( array( 'max_snippet', 'max_video_preview', 'max_image_preview' ) as $limit ) {
			if ( isset( $robots[ $limit ] ) ) {
				$flags[] = str_replace( '_', '-', $limit ) . ':' . $robots[ $limit ];
			}
		}
		return array(
			'title'       => $resolver->title(),
			'description' => $resolver->description(),
			'canonical'   => $robots['index'] ? $resolver->canonical() : '',
			'robots'      => self::robots_text( implode( ',', $flags ) ),
			'og'          => array_filter(
				array(
					'og:title'       => (string) $og['title'],
					'og:description' => (string) $og['description'],
					'og:url'         => (string) $og['url'],
					'og:type'        => (string) $og['type'],
					'og:image'       => (string) ( $og['image']['url'] ?? '' ),
				)
			),
			'schema'      => $this->computed_types( $context, $resolver ),
		);
	}

	/**
	 * The @type list the structured data of a page will have after the switch.
	 *
	 * @return string[]
	 */
	private function computed_types( Context $context, Resolver $resolver ): array {
		$parts = $this->parts();
		if ( empty( $parts['schema'] ) ) {
			return array();
		}
		// With the SEO module off nothing is booted: take the public values and additions of the parts for this once.
		$runtime = array( array( Entity::class, 'runtime' ), array( SchemaPart::class, 'runtime' ) );
		if ( false === has_filter( 'uxstudio_seo_runtime', $runtime[1] ) ) {
			foreach ( $runtime as $callback ) {
				add_filter( 'uxstudio_seo_runtime', $callback, 10, 2 );
			}
			Config::compile();
		}
		$wanted = array( array( array( Edd::class, 'graph' ), 10 ) );
		if ( ! empty( $parts['woo'] ) && WooPart::active() ) {
			$wanted[] = array( array( ProductOutput::class, 'graph' ), 10 );
		}
		if ( ! empty( $parts['video'] ) ) {
			$wanted[] = array( array( VideoPart::class, 'graph' ), 20 );
		}
		if ( ! empty( $parts['compat'] ) ) {
			$wanted[] = array( array( Blocks::class, 'schema_graph' ), 20 );
		}
		$added = array();
		foreach ( $wanted as list( $callback, $priority ) ) {
			if ( false === has_filter( 'uxstudio_seo_schema_graph', $callback ) ) {
				add_filter( 'uxstudio_seo_schema_graph', $callback, $priority, 2 );
				$added[] = array( $callback, $priority );
			}
		}
		$types = array();
		self::schema_types( Graph::build( $context, $resolver ), $types );
		foreach ( $added as list( $callback, $priority ) ) {
			remove_filter( 'uxstudio_seo_schema_graph', $callback, $priority );
		}
		return array_values( array_unique( $types ) );
	}

	/**
	 * Every @type of a structured data tree, one node may have several.
	 *
	 * @param array<mixed> $data  Tree.
	 * @param string[]     $types Collected, by reference.
	 */
	private static function schema_types( array $data, array &$types ): void {
		foreach ( $data as $key => $value ) {
			if ( '@type' === $key ) {
				foreach ( (array) $value as $type ) {
					$types[] = (string) $type;
				}
			} elseif ( is_array( $value ) ) {
				self::schema_types( $value, $types );
			}
		}
	}

	/** Directives that matter, in one order (limits such as max-snippet differ only in writing). */
	private static function robots_text( string $content ): string {
		$given = array_map( static fn ( string $d ): string => str_replace( ' ', '', $d ), explode( ',', strtolower( $content ) ) );
		// Saying nothing means index, follow.
		$found = array( in_array( 'noindex', $given, true ) || in_array( 'none', $given, true ) ? 'noindex' : 'index', in_array( 'nofollow', $given, true ) || in_array( 'none', $given, true ) ? 'nofollow' : 'follow' );
		$found = array_merge( $found, array_intersect( array( 'noarchive', 'noimageindex', 'nosnippet' ), $given ) );
		$limits = array_filter( $given, static fn ( string $d ): bool => str_starts_with( $d, 'max-' ) && ! in_array( $d, array( 'max-snippet:-1', 'max-video-preview:-1', 'max-image-preview:large' ), true ) );
		sort( $limits );
		return implode( ', ', array_merge( $found, array_unique( $limits ) ) );
	}

	/**
	 * The head of a page.
	 *
	 * @return array{title:string,description:string,canonical:string,robots:string,og:array<string,string>,schema:string[]}
	 */
	public static function read_head( string $html ): array {
		$decode = static fn ( string $v ): string => trim( html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$attrs  = static function ( string $tag ) use ( $decode ): array {
			preg_match_all( '/\b([a-z:-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $m, PREG_SET_ORDER );
			$out = array();
			foreach ( $m as $a ) {
				$out[ strtolower( $a[1] ) ] = $decode( '' !== $a[2] ? $a[2] : ( $a[3] ?? '' ) );
			}
			return $out;
		};
		$page = array(
			'title'       => preg_match( '/<title[^>]*>(.*?)<\/title>/is', $html, $m ) ? $decode( $m[1] ) : '',
			'description' => '',
			'canonical'   => '',
			'robots'      => '',
			'og'          => array(),
			'schema'      => array(),
		);
		$robots = array();
		preg_match_all( '/<(?:meta|link)\b[^>]*>/i', $html, $tags );
		foreach ( $tags[0] as $tag ) {
			$a = $attrs( $tag );
			if ( 'canonical' === ( $a['rel'] ?? '' ) ) {
				$page['canonical'] = $a['href'] ?? '';
			} elseif ( 'description' === ( $a['name'] ?? '' ) ) {
				$page['description'] = $a['content'] ?? '';
			} elseif ( 'robots' === ( $a['name'] ?? '' ) ) {
				$robots[] = $a['content'] ?? '';
			} elseif ( in_array( $a['property'] ?? '', array( 'og:title', 'og:description', 'og:url', 'og:type', 'og:image' ), true ) ) {
				$page['og'][ $a['property'] ] ??= $a['content'] ?? '';
			}
		}
		$page['robots'] = self::robots_text( implode( ',', $robots ) );
		if ( preg_match_all( '/<script[^>]*application\/ld\+json[^>]*>(.*?)<\/script>/is', $html, $blocks ) ) {
			foreach ( $blocks[1] as $json ) {
				$data = json_decode( trim( $json ), true );
				if ( is_array( $data ) ) {
					self::schema_types( $data, $page['schema'] );
				}
			}
		}
		$page['schema'] = array_values( array_unique( $page['schema'] ) );
		return $page;
	}
}
