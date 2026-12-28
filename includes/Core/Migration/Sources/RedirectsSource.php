<?php
/**
 * Source: Redirection, Safe Redirect Manager, Simple 301 Redirects, 301 Redirects.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration\Sources;

use UxStudio\Core\Migration\AbstractSource;
use UxStudio\Core\Migration\Activatable;
use UxStudio\Core\Migration\Catalog;
use UxStudio\Core\Migration\Mapping;
use UxStudio\Core\Migration\MigrationMap;
use UxStudio\Core\Migration\RedirectOn;
use UxStudio\Core\Migration\Staging;
use UxStudio\Modules\Redirects\Conditions;
use UxStudio\Modules\Redirects\Importer;
use UxStudio\Modules\Redirects\Module as RedirectsModule;
use UxStudio\Modules\Redirects\NotFoundLog;
use UxStudio\Modules\Redirects\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Target module `redirects` (table `uxstudio_redirects`, every write through Repository::save(),
 * so imported rules get the same loop and chain checks as hand-made ones).
 *
 * BEHAVIOUR-CHANGING: a redirect rule takes over a URL. With the module OFF the rules are stored
 * as the old plugin had them (they do nothing until the module is switched on). With the module
 * ON they are created INACTIVE and Staging::apply() switches on the ones that were active in the
 * old plugin (Activatable::activate).
 *
 *  - Redirection: tables `redirection_items` + `redirection_groups` (the reader is
 *    Importer::redirection_page, shared with the one-click import).
 *  - Safe Redirect Manager: posts of type `redirect_rule`, meta `_redirect_rule_from|to|status_code|
 *    from_regex|notes`, a trailing `*` is a wildcard; status = published.
 *  - Simple 301 Redirects: option `301_redirects` (from => to), wildcard `*` only when option
 *    `301_redirects_wildcard` is `true`.
 *  - 301 Redirects: table `ts_redirects` (old_link, new_link).
 *  - Rank Math (Redirections module): table `rank_math_redirections`, `sources` is a serialized list of
 *    { pattern, comparison: exact|contains|start|end|regex, ignore: case }. The plugin itself is never
 *    deactivated by the switch, only its redirects move.
 */
final class RedirectsSource extends AbstractSource implements Activatable {

	private const MODULE = 'redirects';

	/** @var array{items:array<int, array<string, mixed>>,skipped:array<string, int>,flags:array<string, int>}|null */
	private ?array $collected = null;

	private const RANK_MATH = 'seo-by-rank-math';

	public function target_module(): string {
		// The catalog lists Rank Math under its other overlaps too, the first one would win.
		return self::MODULE;
	}

	public function match_type(): string {
		return self::RANK_MATH === $this->slug ? Catalog::TYPE_PARTIAL : parent::match_type();
	}

	public function plugin_slugs(): array {
		return self::RANK_MATH === $this->slug ? array() : parent::plugin_slugs();
	}

	public function detect(): array {
		$out = parent::detect();
		// Most Rank Math sites have no redirects: do not offer an empty source.
		if ( self::RANK_MATH === $this->slug && ! $this->has_foreign_rows() ) {
			$out['status']   = 'absent';
			$out['has_data'] = false;
		}
		return $out;
	}

	protected function option_names(): array {
		switch ( $this->slug ) {
			case 'simple-301-redirects':
				return array( '301_redirects' );
			default:
				return array();
		}
	}

	protected function has_data(): bool {
		return $this->has_foreign_rows() || parent::has_data();
	}

	/** Is there at least one row in the foreign storage? (LIMIT 1 instead of counting.) */
	private function has_foreign_rows(): bool {
		global $wpdb;
		switch ( $this->slug ) {
			case 'redirection':
				return Importer::redirection_available() && null !== $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}redirection_items LIMIT 1" ); // phpcs:ignore WordPress.DB
			case '301-redirects':
				return $this->table_exists( $wpdb->prefix . 'ts_redirects' ) && null !== $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}ts_redirects LIMIT 1" ); // phpcs:ignore WordPress.DB
			case self::RANK_MATH:
				return $this->table_exists( $wpdb->prefix . 'rank_math_redirections' ) && null !== $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}rank_math_redirections WHERE status <> 'trashed' LIMIT 1" ); // phpcs:ignore WordPress.DB
			default:
				return $this->collect_count() > 0;
		}
	}

	/** Rows in the foreign storage, cheap (no normalising). */
	private function collect_count(): int {
		global $wpdb;
		switch ( $this->slug ) {
			case 'redirection':
				return Importer::redirection_available() ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}redirection_items" ) : 0; // phpcs:ignore WordPress.DB
			case '301-redirects':
				return $this->table_exists( $wpdb->prefix . 'ts_redirects' ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}ts_redirects" ) : 0; // phpcs:ignore WordPress.DB
			case 'safe-redirect-manager':
				return count( $this->srm_posts() );
			default:
				return 0;
		}
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Every convertible rule of the foreign plugin, plus counts of what has no equivalent.
	 *
	 * @return array{items:array<int, array<string, mixed>>,skipped:array<string, int>,flags:array<string, int>}
	 */
	private function collect(): array {
		if ( null !== $this->collected ) {
			return $this->collected;
		}
		$out = array(
			'items'   => array(),
			'skipped' => array(),
			'flags'   => array(),
		);
		switch ( $this->slug ) {
			case 'redirection':
				$after = 0;
				do {
					$page = Importer::redirection_page( $after, 1000 );
					foreach ( $page['items'] as $item ) {
						$out['items'][] = $item;
						if ( ! empty( $item['conditions'] ) ) {
							$out['flags']['conditions'] = ( $out['flags']['conditions'] ?? 0 ) + 1;
						}
						// Match flags the module cannot express exactly (the ones it can are transferred, see rule_input()).
						foreach ( array( 'query_unmapped', 'query_order', 'trailing_slash' ) as $name ) {
							if ( ! empty( $item[ $name ] ) ) {
								$out['flags'][ $name ] = ( $out['flags'][ $name ] ?? 0 ) + 1;
							}
						}
						if ( 'exact' === ( $item['query_mode'] ?? '' ) && 'exact' === $item['match_type'] && ! str_contains( (string) $item['source'], '?' ) ) {
							$out['flags']['query_strict'] = ( $out['flags']['query_strict'] ?? 0 ) + 1;
						}
						if ( ! empty( $item['case_sensitive'] ) ) {
							$out['flags']['case_sensitive'] = ( $out['flags']['case_sensitive'] ?? 0 ) + 1;
						}
						if ( (int) ( $item['hits'] ?? 0 ) > 0 ) {
							$out['flags']['hits'] = ( $out['flags']['hits'] ?? 0 ) + 1;
						}
					}
					foreach ( $page['skipped'] as $reason => $n ) {
						$out['skipped'][ $reason ] = ( $out['skipped'][ $reason ] ?? 0 ) + $n;
					}
					$after = $page['last'];
				} while ( ! $page['done'] );
				break;
			case 'safe-redirect-manager':
				$this->collect_srm( $out );
				break;
			case 'simple-301-redirects':
				$this->collect_simple( $out );
				break;
			case '301-redirects':
				$this->collect_ts( $out );
				break;
			case self::RANK_MATH:
				$this->collect_rank_math( $out );
				break;
		}
		$out['items'] = $this->first_wins( $out['items'], $out['skipped'] );
		$this->collected = $out;
		return $out;
	}

	/**
	 * The module keeps one rule per address AND set of conditions (several rules per address are fine when their
	 * conditions differ). When the old plugin had several exact rules for the same address with the same conditions
	 * (usually none), only the first one that applies could ever match, so only that one is migrated (an enabled
	 * rule wins over a disabled one); the others are counted as `duplicate`.
	 *
	 * @param array<int, array<string, mixed>> $items   Rules in the plugin's order.
	 * @param array<string, int>               $skipped Counts of left-out rules (extended).
	 * @return array<int, array<string, mixed>>
	 */
	private function first_wins( array $items, array &$skipped ): array {
		usort(
			$items,
			static fn( array $a, array $b ): int => array( (int) $a['position'], $a['key'] ) <=> array( (int) $b['position'], $b['key'] )
		);
		$chosen = array();
		foreach ( $items as $i => $item ) {
			if ( 'exact' !== $item['match_type'] ) {
				continue;
			}
			$k = $this->rule_identity( $item );
			if ( ! isset( $chosen[ $k ] ) || ( ! $items[ $chosen[ $k ] ]['enabled'] && $item['enabled'] ) ) {
				$chosen[ $k ] = $i;
			}
		}
		$out = array();
		foreach ( $items as $i => $item ) {
			if ( 'exact' === $item['match_type'] && $chosen[ $this->rule_identity( $item ) ] !== $i ) {
				$skipped['duplicate'] = ( $skipped['duplicate'] ?? 0 ) + 1;
				continue;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Address plus the set of conditions: two rules with the same identity cannot both exist in the module.
	 *
	 * @param array<string, mixed> $item Normalized rule.
	 */
	private function rule_identity( array $item ): string {
		$conditions = Conditions::normalize( $item['conditions'] ?? array() )['conditions'];
		return $this->address_key( (string) $item['source'] ) . '|' . Conditions::key( $conditions );
	}

	/**
	 * Approximation of the module's match key: path and query without host, decoded, lower case, no trailing slash.
	 *
	 * @param string $source Source as the plugin stored it.
	 */
	private function address_key( string $source ): string {
		$parts = parse_url( trim( $source ) );
		$path  = false === $parts ? $source : (string) ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		$path  = strtolower( rawurldecode( str_replace( '+', ' ', $path ) ) );
		return '/' === $path ? '/' : rtrim( $path, '/' );
	}

	/**
	 * Safe Redirect Manager rule posts (any status but trash).
	 *
	 * @return array<int, \WP_Post|object>
	 */
	private function srm_posts(): array {
		if ( ! function_exists( 'get_posts' ) ) {
			return array();
		}
		return (array) get_posts(
			array(
				'post_type'        => 'redirect_rule',
				'post_status'      => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
			)
		);
	}

	/**
	 * Turn `/path/*` into a regex rule (`^/path/(.*)`) and `/to/*` into `/to/$1`.
	 *
	 * @param string $from  Source with a trailing `*`.
	 * @param string $to    Target.
	 * @return array{0:string,1:string} Regex and target.
	 */
	private function wildcard( string $from, string $to ): array {
		$base  = rtrim( $from, '*' );
		$regex = '^' . ( '/' === substr( $base, 0, 1 ) ? '' : '/' ) . preg_quote( $base, '@' ) . '(.*)';
		$base_to = rtrim( $to, '*' );
		return array( $regex, $base_to !== $to ? $base_to . '$1' : $to );
	}

	/**
	 * @param array<string, mixed> $out Collector.
	 */
	private function collect_srm( array &$out ): void {
		foreach ( $this->srm_posts() as $post ) {
			$id   = (int) $post->ID;
			$from = trim( (string) get_post_meta( $id, '_redirect_rule_from', true ) );
			$to   = trim( (string) get_post_meta( $id, '_redirect_rule_to', true ) );
			$code = (int) get_post_meta( $id, '_redirect_rule_status_code', true );
			$code = $code > 0 ? $code : 302; // The plugin's default.
			if ( '' === $from ) {
				$out['skipped']['empty'] = ( $out['skipped']['empty'] ?? 0 ) + 1;
				continue;
			}
			if ( in_array( $code, array( 403, 404 ), true ) ) {
				$out['skipped']['status:' . $code] = ( $out['skipped'][ 'status:' . $code ] ?? 0 ) + 1;
				continue;
			}
			$regex = (bool) get_post_meta( $id, '_redirect_rule_from_regex', true );
			$type  = 'exact';
			if ( ! $regex && '*' === substr( $from, -1 ) ) {
				list( $from, $to ) = $this->wildcard( $from, $to );
				$type              = 'regex';
			} elseif ( $regex ) {
				$type = 'regex';
			}
			if ( get_post_meta( $id, '_force_https', true ) ) {
				$out['flags']['https'] = ( $out['flags']['https'] ?? 0 ) + 1;
			}
			$out['items'][] = array(
				'key'        => 'srm:' . $id,
				'label'      => (string) get_post_meta( $id, '_redirect_rule_from', true ),
				'source'     => $from,
				'match_type' => $type,
				'target'     => 410 === $code ? '' : $to,
				'code'       => 303 === $code ? 302 : ( in_array( $code, Repository::CODES, true ) ? $code : 301 ),
				'enabled'    => 'publish' === $post->post_status,
				'note'       => (string) get_post_meta( $id, '_redirect_rule_notes', true ),
				'position'   => 0,
			);
		}
	}

	/**
	 * @param array<string, mixed> $out Collector.
	 */
	private function collect_simple( array &$out ): void {
		$rules    = $this->opt( '301_redirects' );
		$wildcard = 'true' === (string) $this->opt( '301_redirects_wildcard' );
		foreach ( is_array( $rules ) ? $rules : array() as $from => $to ) {
			$from = trim( (string) $from );
			$to   = trim( (string) $to );
			if ( '' === $from || '' === $to ) {
				$out['skipped']['empty'] = ( $out['skipped']['empty'] ?? 0 ) + 1;
				continue;
			}
			$type = 'exact';
			if ( false !== strpos( $from, '*' ) ) {
				if ( ! $wildcard ) {
					// With wildcards off the plugin compared the text literally, so the rule never matched.
					$out['skipped']['wildcard_off'] = ( $out['skipped']['wildcard_off'] ?? 0 ) + 1;
					continue;
				}
				$parts = array_map( static fn( string $p ): string => preg_quote( $p, '@' ), explode( '*', rtrim( $from, '/' ) ) );
				$from  = '^' . ( '/' === substr( $from, 0, 1 ) ? '' : '/' ) . implode( '(.*)', $parts );
				$to    = str_replace( '*', '$1', $to );
				$type  = 'regex';
			}
			$out['items'][] = array(
				'key'        => 'simple:' . md5( (string) $from . '>' . (string) $to ),
				'label'      => $from,
				'source'     => $from,
				'match_type' => $type,
				'target'     => $to,
				'code'       => 301,
				'enabled'    => true,
				'note'       => '',
				'position'   => 0,
			);
		}
	}

	/**
	 * @param array<string, mixed> $out Collector.
	 */
	private function collect_ts( array &$out ): void {
		global $wpdb;
		if ( ! $this->table_exists( $wpdb->prefix . 'ts_redirects' ) ) {
			return;
		}
		$rows = $wpdb->get_results( "SELECT id, title, new_link, old_link FROM {$wpdb->prefix}ts_redirects ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$from = trim( (string) $row['old_link'] );
			$to   = trim( (string) $row['new_link'] );
			if ( '' === $from || '' === $to ) {
				$out['skipped']['empty'] = ( $out['skipped']['empty'] ?? 0 ) + 1;
				continue;
			}
			$out['items'][] = array(
				'key'        => 'ts:' . (int) $row['id'],
				'label'      => $from,
				'source'     => $from,
				'match_type' => 'exact',
				'target'     => $to,
				'code'       => 301,
				'enabled'    => true,
				'note'       => (string) ( $row['title'] ?? '' ),
				'position'   => 0,
			);
		}
	}

	/**
	 * Rank Math compares the path without its leading slash and without the query string, and appends the query
	 * string to the target. Exact rules keep that; the other comparisons become regular expressions.
	 *
	 * @param array<string, mixed> $out Collector.
	 */
	private function collect_rank_math( array &$out ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( ! $this->table_exists( $table ) ) {
			return;
		}
		$skip = static function ( string $reason ) use ( &$out ): void {
			$out['skipped'][ $reason ] = ( $out['skipped'][ $reason ] ?? 0 ) + 1;
		};
		// The newest rule wins in the plugin.
		$rows     = (array) $wpdb->get_results( "SELECT id, sources, url_to, header_code, hits, status, last_accessed FROM {$table} WHERE status <> 'trashed' ORDER BY updated DESC, id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB
		$position = 0;
		// With the Redirections module switched off none of the rules redirects anything today.
		$module_on = in_array( 'redirections', (array) get_option( 'rank_math_modules', array() ), true );
		foreach ( $rows as $row ) {
			$code    = (int) $row['header_code'];
			$sources = @unserialize( (string) $row['sources'], array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- the plugin's own storage format, no objects allowed.
			if ( 451 === $code ) {
				$skip( 'status:451' );
				continue;
			}
			foreach ( is_array( $sources ) ? array_values( $sources ) : array() as $n => $source ) {
				$pattern    = (string) ( $source['pattern'] ?? '' );
				$comparison = (string) ( $source['comparison'] ?? 'exact' );
				$type       = 'regex';
				$sensitive  = true;
				if ( '' === $pattern ) {
					$skip( 'empty' );
					continue;
				}
				if ( 'exact' === $comparison ) {
					if ( false !== strpos( $pattern, '?' ) ) {
						$skip( 'query_pattern' );
						continue;
					}
					$type      = 'exact';
					$sensitive = 'case' !== ( $source['ignore'] ?? '' );
					$from      = '/' . trim( $pattern, '/' );
				} elseif ( 'start' === $comparison ) {
					$from = '^/' . preg_quote( rtrim( $pattern, '/' ) );
				} elseif ( 'end' === $comparison ) {
					$from = preg_quote( rtrim( $pattern, '/' ) ) . '(?=\?|$)';
				} elseif ( 'contains' === $comparison ) {
					$from = '^/[^?]*' . preg_quote( rtrim( $pattern, '/' ) );
				} elseif ( 'regex' === $comparison ) {
					$from = self::rank_math_regex( stripslashes( $pattern ) );
					if ( '' === $from ) {
						$skip( 'regex_anchor' );
						continue;
					}
					if ( '^' !== substr( $pattern, 0, 1 ) || '$' !== substr( $pattern, -1 ) ) {
						$out['flags']['partial_regex'] = ( $out['flags']['partial_regex'] ?? 0 ) + 1;
					}
				} else {
					$skip( 'comparison' );
					continue;
				}
				if ( ! $module_on && 'active' === $row['status'] ) {
					$out['flags']['module_off'] = ( $out['flags']['module_off'] ?? 0 ) + 1;
				}
				if ( 'regex' === $type && 410 !== $code ) {
					$out['flags']['query_dropped'] = ( $out['flags']['query_dropped'] ?? 0 ) + 1;
				}
				$out['items'][] = array(
					'key'            => 'rm:' . (int) $row['id'] . ':' . $n,
					'label'          => $pattern,
					'source'         => $from,
					'match_type'     => $type,
					'target'         => 410 === $code ? '' : (string) $row['url_to'],
					'code'           => in_array( $code, Repository::CODES, true ) ? $code : 301,
					'enabled'        => $module_on && 'active' === $row['status'],
					'note'           => '',
					'position'       => $position++,
					'case_sensitive' => $sensitive,
					'query_mode'     => 'exact' === $type ? 'pass' : 'default',
					'hits'           => (int) $row['hits'],
					'last_hit'       => 0 === strpos( (string) $row['last_accessed'], '0000' ) ? '' : (string) $row['last_accessed'],
				);
			}
		}
	}

	/**
	 * A Rank Math expression (path without the leading slash, without the query) for the module (path with the
	 * slash, query included). Empty when the anchors cannot be translated safely.
	 *
	 * @param string $pattern Expression.
	 */
	public static function rank_math_regex( string $pattern ): string {
		$start = '^' === substr( $pattern, 0, 1 );
		$end   = '$' === substr( $pattern, -1 ) && '\\' !== substr( $pattern, -2, 1 );
		$body  = substr( $pattern, $start ? 1 : 0, $end ? -1 : null );
		// Further anchors, or an alternative outside brackets, would change meaning.
		$flat  = (string) preg_replace( array( '/\\\\./', '/\[[^\]]*\]/' ), '', $body );
		$outer = $flat;
		do {
			$outer = (string) preg_replace( '/\([^()]*\)/', '', $outer, -1, $count );
		} while ( $count );
		if ( preg_match( '/[\^$]/', $flat ) || ( ( $start || $end ) && false !== strpos( $outer, '|' ) ) ) {
			return '';
		}
		return ( $start ? '^/' : '' ) . $body . ( $end ? '(?=\?|$)' : '' );
	}

	public function smoke_checks(): array {
		if ( self::RANK_MATH === $this->slug ) {
			return array();
		}
		$paths = array();
		foreach ( $this->collect()['items'] as $item ) {
			// Rules with conditions depend on the visitor, the loopback check is anonymous.
			if ( 'exact' !== ( $item['match_type'] ?? '' ) || empty( $item['enabled'] ) || 410 === (int) ( $item['code'] ?? 0 ) || ! empty( $item['conditions'] ) ) {
				continue;
			}
			$parsed = \UxStudio\Modules\Redirects\Url::parse_source( (string) $item['source'] );
			if ( '' === $parsed['path'] || '' !== $parsed['query'] || '/' === $parsed['path'] ) {
				continue;
			}
			$paths[ $parsed['path'] ] = true;
			if ( count( $paths ) >= 20 ) {
				break;
			}
		}
		if ( ! $paths ) {
			return array();
		}
		return array(
			array(
				'id'    => 'redirects',
				'label' => __( 'Sample of redirects behaves like the old plugin', 'ux-studio' ),
				'type'  => 'redirect_sample',
				'paths' => array_keys( $paths ),
			),
		);
	}

	protected function map( bool $active ): Mapping {
		$m = new Mapping();
		$c = $this->collect();
		if ( ! $c['items'] && ! $c['skipped'] ) {
			$m->note( __( 'The plugin has no redirect rules stored, there is nothing to transfer.', 'ux-studio' ) );
			return $m;
		}

		$labels = array(
			'match:language'   => __( 'rules that depend on the language', 'ux-studio' ),
			'match:custom'     => __( 'rules with a custom filter', 'ux-studio' ),
			'match:page'       => __( 'rules that depend on the page type', 'ux-studio' ),
			'match:http'       => __( 'rules that depend on the HTTP request', 'ux-studio' ),
			'action:random'    => __( 'rules that pick a random target', 'ux-studio' ),
			'action:pass'      => __( 'pass-through rules', 'ux-studio' ),
			'action:error'     => __( 'rules that answer with an error other than 410', 'ux-studio' ),
			'action:nothing'   => __( 'rules that do nothing', 'ux-studio' ),
			'action:url'       => __( 'rules without a target', 'ux-studio' ),
			'status:403'       => __( 'rules answering 403 Forbidden', 'ux-studio' ),
			'status:404'       => __( 'rules answering 404 Not Found', 'ux-studio' ),
			'wildcard_off'     => __( 'rules with * that never matched, because wildcards were turned off in the plugin', 'ux-studio' ),
			'empty'            => __( 'rules with an empty source or target', 'ux-studio' ),
			'status:451'       => __( 'rules answering 451 Unavailable For Legal Reasons', 'ux-studio' ),
			'query_pattern'    => __( 'rules with a query string in the old address, which never matched in Rank Math', 'ux-studio' ),
			'regex_anchor'     => __( 'regular expressions with anchors that cannot be translated safely', 'ux-studio' ),
			'comparison'       => __( 'rules with an unknown kind of comparison', 'ux-studio' ),
			'duplicate'        => __( 'rules with the same address and the same conditions as an earlier rule (only the first one could ever match)', 'ux-studio' ),
		);
		foreach ( $c['skipped'] as $reason => $n ) {
			$m->lossy(
				sprintf(
					/* translators: 1: number of rules, 2: kind of rules. */
					__( '%1$d %2$s have no equivalent in the module and are not transferred.', 'ux-studio' ),
					$n,
					$labels[ $reason ] ?? $reason
				)
			);
		}
		if ( ! empty( $c['flags']['conditions'] ) ) {
			$m->note(
				sprintf(
					/* translators: %d: number of rules. */
					_n(
						'%d rule depends on who is asking (logged in, role, referrer, browser, cookie, IP address, domain or HTTP header). It becomes a rule with conditions. A rule with a "not matched" target becomes a second rule with the opposite condition.',
						'%d rules depend on who is asking (logged in, role, referrer, browser, cookie, IP address, domain or HTTP header). They become rules with conditions. A rule with a "not matched" target becomes a second rule with the opposite condition.',
						$c['flags']['conditions'],
						'ux-studio'
					),
					$c['flags']['conditions']
				)
			);
		}
		if ( 'redirection' === $this->slug ) {
			$m->note( __( 'Letter case and query string handling are transferred rule by rule (the plugin\'s own default applies to rules without their own settings): case sensitive or not, and for the query string exact match, ignore, or ignore and pass on to the target.', 'ux-studio' ) );
		}
		if ( ! empty( $c['flags']['query_strict'] ) ) {
			$m->note(
				sprintf(
					/* translators: %d: number of rules. */
					__( '%d rules match only an address WITHOUT extra parameters, exactly as in the plugin: a link like /old?utm_source=x does not redirect. Change the rule to "Ignore" or "Ignore and pass on" if it should.', 'ux-studio' ),
					$c['flags']['query_strict']
				)
			);
		}
		if ( ! empty( $c['flags']['query_unmapped'] ) ) {
			$m->lossy(
				sprintf(
					/* translators: %d: number of rules. */
					__( '%d rules name parameters in the old address and let other parameters through (ignore or pass on). The module compares the parameters exactly for such a rule.', 'ux-studio' ),
					$c['flags']['query_unmapped']
				)
			);
		}
		if ( ! empty( $c['flags']['query_order'] ) ) {
			$m->lossy(
				sprintf(
					/* translators: %d: number of rules. */
					__( '%d rules compared the parameters in the order written. The module compares them in any order.', 'ux-studio' ),
					$c['flags']['query_order']
				)
			);
		}
		if ( ! empty( $c['flags']['trailing_slash'] ) ) {
			$m->lossy(
				sprintf(
					/* translators: %d: number of rules. */
					__( '%d rules treated an address with a slash at the end as a different address. The module ignores the trailing slash.', 'ux-studio' ),
					$c['flags']['trailing_slash']
				)
			);
		}
		if ( ! empty( $c['flags']['https'] ) ) {
			$m->lossy(
				sprintf(
					/* translators: %d: number of rules. */
					__( '%d rules forced https. The module redirects to the address as written.', 'ux-studio' ),
					$c['flags']['https']
				)
			);
		}
		if ( 'redirection' === $this->slug ) {
			if ( ! empty( $c['flags']['hits'] ) ) {
				$m->note(
					sprintf(
						/* translators: %d: number of rules. */
						__( 'The hit counter and the time of the last hit of %d rules are transferred, so you can see which old addresses still get traffic.', 'ux-studio' ),
						$c['flags']['hits']
					)
				);
			}
			$m->lossy( __( 'The redirect log and the 404 log of the plugin are not transferred.', 'ux-studio' ) );
		}
		if ( 'safe-redirect-manager' === $this->slug ) {
			$m->note( __( 'Rules ending with * become regular-expression rules (the part after the prefix is passed to the target as $1).', 'ux-studio' ) );
		}
		if ( self::RANK_MATH === $this->slug ) {
			$m->note( __( 'Rank Math stays active, only its redirects are copied. Turn off its Redirections module yourself after the switch.', 'ux-studio' ) );
			if ( ! empty( $c['flags']['module_off'] ) ) {
				$m->lossy(
					sprintf(
						/* translators: %d: number of rules. */
						__( 'The Redirections module of Rank Math is off, so %d rules are created turned off.', 'ux-studio' ),
						$c['flags']['module_off']
					)
				);
			}
			if ( ! empty( $c['flags']['query_dropped'] ) ) {
				$m->lossy(
					sprintf(
						/* translators: %d: number of rules. */
						__( 'Rank Math added the query string of the visitor (?utm=...) to the target. The module does not do that for %d rules that became regular expressions.', 'ux-studio' ),
						$c['flags']['query_dropped']
					)
				);
			}
			if ( ! empty( $c['flags']['partial_regex'] ) ) {
				$m->lossy(
					sprintf(
						/* translators: %d: number of rules. */
						__( '%d regular expressions match only a part of the address. Rank Math kept the rest of the address in the target, the module uses the target as written: check them.', 'ux-studio' ),
						$c['flags']['partial_regex']
					)
				);
			}
		}
		if ( $this->module_enabled( self::MODULE ) ) {
			$m->warn( __( 'The module "Redirects" is already on, so the rules are created turned off. They are turned on at the switch, after the safe preview, so two plugins never redirect the same address.', 'ux-studio' ) );
		}
		return $m;
	}

	public function options(): array {
		return array(
			array(
				'key'     => 'use_source',
				'label'   => __( 'When UX1 Studio already has a different rule for the same address, use the rule from the old plugin', 'ux-studio' ),
				'help'    => __( 'Off (default): the existing UX1 Studio rule is kept, the old one is skipped and the report shows both targets side by side. On: the existing rule is replaced by the one from the old plugin. A rule that is turned off in the old plugin is never transferred over an existing one.', 'ux-studio' ),
				'default' => false,
			),
		);
	}

	protected function data_kind(): string {
		return 'redirect';
	}

	protected function data_label(): string {
		return __( 'Redirects', 'ux-studio' );
	}

	protected function data_total( array $options ): int {
		return count( $this->collect()['items'] );
	}

	protected function data_plan( array $options ): array {
		$items    = $this->collect()['items'];
		$inactive = 0;
		$regex    = 0;
		$gone     = 0;
		foreach ( $items as $item ) {
			$inactive += $item['enabled'] ? 0 : 1;
			$regex    += 'regex' === $item['match_type'] ? 1 : 0;
			$gone     += 410 === (int) $item['code'] ? 1 : 0;
		}
		return array(
			array(
				'key'   => 'redirect',
				'label' => __( 'Redirects', 'ux-studio' ),
				'count' => count( $items ),
			),
			array(
				'key'   => 'inactive',
				'label' => __( 'of them turned off in the plugin', 'ux-studio' ),
				'count' => $inactive,
			),
			array(
				'key'   => 'regex',
				'label' => __( 'of them regular expressions', 'ux-studio' ),
				'count' => $regex,
			),
			array(
				'key'   => 'gone',
				'label' => __( 'of them 410 Gone', 'ux-studio' ),
				'count' => $gone,
			),
		);
	}

	protected function read_batch( $position, int $limit, array $options ): array {
		$all    = $this->collect()['items'];
		$offset = (int) $position;
		return array(
			'items' => array_slice( $all, $offset, $limit ),
			'next'  => $offset + $limit,
			'done'  => $offset + $limit >= count( $all ),
		);
	}

	public function target_tables(): array {
		global $wpdb;
		$strip = static fn( string $table ): string => substr( $table, strlen( $wpdb->prefix ) );
		return array( $strip( Repository::table() ), $strip( NotFoundLog::table() ) );
	}

	protected function extra_target_options(): array {
		return array( 'uxstudio_redirects_state' );
	}

	protected function prepare_data(): void {
		RedirectsModule::ensure_tables();
	}

	/**
	 * The input Repository::save() takes for an item.
	 *
	 * @param array<string, mixed> $item    Normalized rule.
	 * @param bool                 $enabled Whether the rule starts switched on.
	 * @return array<string, mixed>
	 */
	private function rule_input( array $item, bool $enabled ): array {
		return array(
			'source'     => $item['source'],
			'match_type' => $item['match_type'],
			'target'     => $item['target'],
			'code'       => $item['code'],
			'enabled'    => $enabled,
			'note'       => $item['note'],
			'position'   => $item['position'],
			'conditions' => $item['conditions'] ?? array(),
			'origin'     => 'import',
			// The target stays exactly as the old plugin had it: no chain is flattened, no other rule is repointed.
			'flatten'    => false,
			// Redirection only: the rule's match flags and its counters (other sources have none, the defaults apply).
			'case_sensitive' => ! empty( $item['case_sensitive'] ),
			'query_mode'     => (string) ( $item['query_mode'] ?? 'default' ),
			'hits'           => (int) ( $item['hits'] ?? 0 ),
			'last_hit'       => (string) ( $item['last_hit'] ?? '' ),
		);
	}

	/**
	 * Does UX1 Studio already have exactly this rule (regardless of its on / off state)?
	 *
	 * Status `inactive`: the rule is turned off in the old plugin and the module would refuse it (a loop, a live
	 * page...). That is no error, a turned-off rule does nothing, so it is just left out.
	 *
	 * @param array<string, mixed> $item Normalized rule.
	 * @return array{status:string,message:string,id:int}
	 */
	private function compare( array $item ): array {
		$first = array(
			'status'  => 'error',
			'message' => '',
			'id'      => 0,
		);
		// The state the old plugin had decides the verdict; the opposite state is tried only to find an identical rule.
		foreach ( array( (bool) $item['enabled'], ! $item['enabled'] ) as $n => $enabled ) {
			$res = Repository::save( $this->rule_input( $item, $enabled ), 'update', true );
			if ( 'unchanged' === $res['status'] ) {
				return array(
					'status'  => 'unchanged',
					'message' => '',
					'id'      => (int) ( $res['id'] ?? 0 ),
				);
			}
			if ( 0 === $n ) {
				$first = array(
					'status'  => $res['status'],
					'message' => (string) ( $res['errors'][0]['message'] ?? '' ),
					'id'      => (int) ( $res['id'] ?? 0 ),
				);
				if ( 'would_update' === $res['status'] && empty( $item['enabled'] ) ) {
					// Off in the old plugin and UX1 Studio has its own rule for the address: nothing to decide, nothing to move.
					return array(
						'status'  => 'inactive',
						'message' => __( 'Turned off in the old plugin, not transferred (UX1 Studio already has a rule for this address)', 'ux-studio' ),
						'id'      => $first['id'],
					);
				}
				if ( 'error' === $res['status'] || 'would_create' === $res['status'] ) {
					if ( 'error' === $res['status'] && empty( $item['enabled'] ) ) {
						$first['status']  = 'inactive';
						$first['message'] = sprintf(
							/* translators: %s: why the module would refuse the rule. */
							__( 'Turned off in the old plugin, not transferred (%s)', 'ux-studio' ),
							rtrim( $first['message'], '. ' )
						);
					}
					return $first;
				}
			}
		}
		return $first;
	}

	/**
	 * Both targets side by side for a rule that differs from the one UX1 Studio already has.
	 *
	 * @param array<string, mixed> $item Normalized rule.
	 * @param int                  $id   Id of the existing UX1 Studio rule.
	 */
	private function conflict_message( array $item, int $id ): string {
		$existing = $id > 0 ? Repository::get( $id ) : null;
		$describe = static function ( string $target, int $code ): string {
			return ( 410 === $code ? __( '410 Gone', 'ux-studio' ) : $target ) . ( 410 === $code ? '' : ' (' . $code . ')' );
		};
		return sprintf(
			/* translators: 1: target in the old plugin, 2: target of the rule already in UX1 Studio. */
			__( 'UX1 Studio already has a different rule for this address. Old plugin: %1$s. UX1 Studio: %2$s. The existing rule is kept; to use the old plugin\'s rule, turn on the option "use the rule from the old plugin".', 'ux-studio' ),
			$describe( (string) $item['target'], (int) $item['code'] ),
			$existing ? $describe( (string) $existing['target'], (int) $existing['code'] ) : '?'
		);
	}

	/**
	 * Whether the run replaces differing UX1 Studio rules by the old plugin's rules.
	 *
	 * @param array<string, mixed> $options Options of the run.
	 * @param array<string, mixed> $item    Normalized rule (a rule that is off in the old plugin never replaces anything).
	 */
	private function use_source( array $options, array $item ): bool {
		return ! empty( $options['use_source'] ) && ! empty( $item['enabled'] );
	}

	protected function preview_item( array $item, array $ctx ): array {
		if ( ! $this->table_exists( Repository::table() ) ) {
			return $this->validate_without_table( $item );
		}
		$res = $this->compare( $item );
		switch ( $res['status'] ) {
			case 'unchanged':
				return array( 'status' => 'unchanged' );
			case 'would_create':
				return array( 'status' => 'created' );
			case 'would_update':
				if ( $this->use_source( (array) ( $ctx['options'] ?? array() ), $item ) ) {
					return array( 'status' => 'updated' );
				}
				return array(
					'status'  => 'skipped',
					'message' => $this->conflict_message( $item, $res['id'] ),
				);
			default:
				return array(
					'status'  => 'skipped',
					'message' => $res['message'],
				);
		}
	}

	/**
	 * Dry run before the rules table exists: only the checks that need no table.
	 *
	 * @param array<string, mixed> $item Normalized rule.
	 * @return array{status:string,message?:string}
	 */
	private function validate_without_table( array $item ): array {
		if ( 'regex' === $item['match_type'] && false === @preg_match( Repository::delimit( (string) $item['source'] ), '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return array(
				'status'  => 'skipped',
				'message' => __( 'Source is not a valid regular expression.', 'ux-studio' ),
			);
		}
		if ( 410 !== (int) $item['code'] && '' === trim( (string) $item['target'] ) ) {
			return array(
				'status'  => 'skipped',
				'message' => __( 'Target (URL or target_post_id) is required unless code is 410.', 'ux-studio' ),
			);
		}
		return array( 'status' => 'created' );
	}

	protected function apply_item( array $item, array $ctx ): array {
		$cmp     = $this->compare( $item );
		$replace = false;
		if ( 'unchanged' === $cmp['status'] ) {
			return array( 'status' => 'unchanged' ) + $this->waiting_activation( $item, $cmp['id'] );
		}
		if ( 'would_update' === $cmp['status'] ) {
			if ( ! $this->use_source( (array) ( $ctx['options'] ?? array() ), $item ) ) {
				return array(
					'status'  => 'skipped',
					'message' => $this->conflict_message( $item, $cmp['id'] ),
				) + $this->waiting_activation( $item, $cmp['id'] );
			}
			$replace = true;
		} elseif ( 'would_create' !== $cmp['status'] ) {
			return array(
				'status'  => 'skipped',
				'message' => $cmp['message'],
			);
		}

		// Module on: the rule is created OFF and switched on at the switch (if it was on in the plugin).
		$staged = Staging::module_enabled( self::MODULE );
		$res    = Repository::save( $this->rule_input( $item, ! $staged && $item['enabled'] ), $replace ? 'update' : 'skip', false );
		if ( ! in_array( $res['status'], array( 'created', 'updated' ), true ) || empty( $res['id'] ) ) {
			return array(
				'status'  => 'skipped',
				'message' => (string) ( $res['errors'][0]['message'] ?? __( 'The rule could not be saved.', 'ux-studio' ) ),
			);
		}
		$out = array(
			'status' => $replace ? 'updated' : 'created',
		);
		if ( ! $replace ) {
			// Only created rules are recorded for the rollback; a replaced rule comes back with the table snapshot.
			$out['map_type'] = 'redirect';
			$out['map_id']   = (string) $res['id'];
		}
		if ( $staged && $item['enabled'] ) {
			$out['activate'] = (string) $res['id'];
		}
		return $out;
	}

	/**
	 * A rule an earlier run created (the mapping table says so; the origin `import` alone is also used by the CSV
	 * import) that still waits for its first switch has to be listed for the switch of this run too.
	 *
	 * @param array<string, mixed> $item Normalized rule.
	 * @param int                  $id   Id of the rule in UX1 Studio.
	 * @return array{activate?:string}
	 */
	private function waiting_activation( array $item, int $id ): array {
		if ( empty( $item['enabled'] ) || $id < 1 || MigrationMap::get( $this->slug, (string) $item['key'], 'redirect' ) !== (string) $id ) {
			return array();
		}
		return RedirectOn::waiting( Repository::get( $id ) ) ? array( 'activate' => (string) $id ) : array();
	}

	protected function verify_item( array $item ): array {
		if ( ! $this->table_exists( Repository::table() ) ) {
			return array(
				'ok'     => false,
				'detail' => __( 'The rules table does not exist yet.', 'ux-studio' ),
			);
		}
		$cmp = $this->compare( $item );
		if ( 'unchanged' === $cmp['status'] ) {
			return array(
				'ok'     => true,
				'detail' => '',
			);
		}
		if ( 'inactive' === $cmp['status'] ) {
			// Informative only: the rule is off in the old plugin, so it is not missing.
			return array(
				'ok'     => true,
				'detail' => $cmp['message'],
			);
		}
		if ( 'error' === $cmp['status'] && '' !== $cmp['message'] ) {
			// A rule the module refuses (loop, reserved path) was skipped on purpose, say why.
			return array(
				'ok'     => false,
				'detail' => $cmp['message'],
			);
		}
		if ( 'would_update' === $cmp['status'] ) {
			return array(
				'ok'     => false,
				'detail' => $this->conflict_message( $item, $cmp['id'] ),
			);
		}
		return array(
			'ok'     => false,
			'detail' => __( 'The rule is not in UX1 Studio.', 'ux-studio' ),
		);
	}

	public function activate( string $kind, array $ids, array $data = array() ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( 'redirect' !== $kind || ! $ids ) {
			return 0;
		}
		$table = Repository::table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$count = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET enabled = 1, updated_at = %s WHERE id IN ({$in}) AND enabled = 0", current_time( 'mysql' ), ...$ids ) );
		Repository::refresh_state();
		RedirectOn::mark( RedirectOn::enabled_of( $ids ) );
		// Rules that were already on count as switched on too.
		return max( $count, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id IN ({$in}) AND enabled = 1", ...$ids ) ) ); // phpcs:ignore WordPress.DB
	}

	public function deactivate( string $kind, array $ids, array $data = array() ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( 'redirect' !== $kind || ! $ids ) {
			return 0;
		}
		$table = Repository::table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$was_on = RedirectOn::enabled_of( $ids );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$count = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET enabled = 0, updated_at = %s WHERE id IN ({$in}) AND enabled = 1", current_time( 'mysql' ), ...$ids ) );
		Repository::refresh_state();
		RedirectOn::forget( $was_on );
		return $count;
	}
}
