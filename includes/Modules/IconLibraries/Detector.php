<?php
/**
 * Finds icon libraries the site already loads, by reading its rendered pages.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\IconLibraries;

defined( 'ABSPATH' ) || exit;

/**
 * The script registry alone is not enough: optimisation plugins merge stylesheets and lose the handles. So the pages
 * are rendered and the linked and inline CSS is searched for the icon font families. Never runs for a visitor.
 */
final class Detector {

	public const OPTION = 'uxstudio_icon_scan';

	/** Query parameter that keeps our own library stylesheets out of the scanned page. */
	public const PARAM = 'uxs_icon_scan';

	private const MAX_CSS = 3145728;

	/** Unfinished scan: the pages still to read and what was found so far. */
	public const JOB = 'uxstudio_icon_scan_job';

	/** One page per request, so a slow page may take long and still stay under common gateway limits. */
	private const PAGE_TIMEOUT = 45;
	/** The second try usually meets a warm cache. */
	private const TRIES   = 2;
	private const JOB_TTL = 3600;

	private const CSS_SIGNATURES = array(
		'font-awesome' => '/font-family\s*:\s*["\']?(?:Font ?Awesome ?(\d)?|FontAwesome\b)/i',
		'lucide'       => '/font-family\s*:\s*["\']?lucide\b/i',
		'tabler'       => '/font-family\s*:\s*["\']?tabler-icons\b/i',
		'bootstrap'    => '/font-family\s*:\s*["\']?bootstrap-icons\b/i',
		'phosphor'     => '/font-family\s*:\s*["\']?Phosphor\b/i',
		'material'     => '/font-family\s*:\s*["\']?Material (?:Icons|Symbols)\b/i',
	);

	private const URL_SIGNATURES = array(
		'font-awesome' => '#font-?awesome|fontawesome\.com#i',
		'lucide'       => '#/lucide[^/]*(\.min)?\.(js|css)\b|/npm/lucide#i',
		'tabler'       => '#tabler-icons|@tabler/icons#i',
		'bootstrap'    => '#bootstrap-icons#i',
		'phosphor'     => '#phosphor-icons#i',
		'material'     => '#family=Material(\+|%20)(Icons|Symbols)|material-(icons|symbols)#i',
		'simple'       => '#simple-icons#i',
	);

	/**
	 * The whole scan at once (command line, tests).
	 *
	 * @return array{time:int,pages:array<int,array{url:string,ok:bool}>,found:array<string,array>,fingerprint:string}
	 */
	public static function scan(): array {
		self::start();
		do {
			$step = self::step();
		} while ( ! $step['done'] );
		return $step['scan'];
	}

	/**
	 * Begin a new scan; nothing is requested yet and the last result stays until this one is finished.
	 */
	public static function start(): void {
		$queue = array();
		foreach ( self::targets() as $url ) {
			$queue[] = array( 'url' => $url, 'tries' => 0 );
		}
		update_option( self::JOB, array( 'started' => time(), 'total' => count( $queue ), 'queue' => $queue, 'pages' => array(), 'found' => array() ), false );
	}

	/**
	 * Is a scan unfinished?
	 */
	public static function running(): bool {
		$job = get_option( self::JOB );
		return is_array( $job ) && ! empty( $job['queue'] ) && time() - (int) ( $job['started'] ?? 0 ) < self::JOB_TTL;
	}

	/**
	 * Read one page of the running scan (starts one when there is none).
	 *
	 * @return array{done:bool,checked:int,total:int,scan:array|null}
	 */
	public static function step(): array {
		if ( ! self::running() ) {
			self::start();
		}
		$job  = get_option( self::JOB );
		$item = array_shift( $job['queue'] );
		if ( null !== $item ) {
			$url = (string) $item['url'];
			// Counted before the request: a page that kills the process cannot be retried for ever.
			++$item['tries'];
			update_option( self::JOB, array_merge( $job, array( 'queue' => array_merge( array( $item ), $job['queue'] ) ) ), false );
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( self::PAGE_TIMEOUT + 45 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
			}
			$html = $item['tries'] <= self::TRIES ? self::fetch( $url ) : null;
			if ( null !== $html ) {
				$job['pages'][] = array( 'url' => $url, 'ok' => true );
				$job['found']   = self::merge( $job['found'], self::analyze( $html, array( self::class, 'read_local_css' ) ), $url );
			} elseif ( $item['tries'] < self::TRIES ) {
				$job['queue'][] = $item;
			} else {
				$job['pages'][] = array( 'url' => $url, 'ok' => false );
			}
		}

		if ( $job['queue'] ) {
			update_option( self::JOB, $job, false );
			return array( 'done' => false, 'checked' => count( $job['pages'] ), 'total' => (int) $job['total'], 'scan' => null );
		}

		$found = $job['found'];
		foreach ( $found as &$entry ) {
			$entry = array_map( 'array_values', $entry );
		}
		unset( $entry );
		ksort( $found );

		$result = array(
			'time'        => time(),
			'pages'       => $job['pages'],
			'found'       => $found,
			'fingerprint' => self::fingerprint( $found ),
		);
		update_option( self::OPTION, $result, false );
		delete_option( self::JOB );
		return array( 'done' => true, 'checked' => count( $job['pages'] ), 'total' => (int) $job['total'], 'scan' => $result );
	}

	/**
	 * Add the hits of one page to the findings.
	 *
	 * @param array<string, array> $found Findings so far.
	 * @param array<int, array>    $hits  Result of analyze().
	 * @param string               $url   Page address.
	 * @return array<string, array>
	 */
	private static function merge( array $found, array $hits, string $url ): array {
		foreach ( $hits as $hit ) {
			$entry = $found[ $hit['library'] ] ?? array( 'versions' => array(), 'sources' => array(), 'pages' => array() );
			if ( '' !== $hit['version'] ) {
				$entry['versions'][ $hit['version'] ] = $hit['version'];
			}
			$entry['sources'][ $hit['source'] ] = $hit['source'];
			$entry['pages'][ $url ]             = $url;
			$found[ $hit['library'] ]           = $entry;
		}
		return $found;
	}

	/**
	 * @return array{time:int,pages:array,found:array,fingerprint:string}|null
	 */
	public static function last(): ?array {
		$result = get_option( self::OPTION );
		return is_array( $result ) && isset( $result['found'] ) ? $result : null;
	}

	/**
	 * Did at least one page load? Without that "nothing found" means nothing.
	 *
	 * @param array $scan Stored scan.
	 */
	public static function readable( array $scan ): bool {
		return (bool) array_filter( (array) ( $scan['pages'] ?? array() ), static fn( $page ) => ! empty( $page['ok'] ) );
	}

	/**
	 * Same libraries from the same places = same fingerprint.
	 *
	 * @param array<string, array> $found Scan findings.
	 */
	public static function fingerprint( array $found ): string {
		$parts = array();
		foreach ( $found as $library => $entry ) {
			$versions = (array) ( $entry['versions'] ?? array() );
			$sources  = (array) ( $entry['sources'] ?? array() );
			sort( $versions );
			sort( $sources );
			$parts[] = $library . ':' . implode( ',', $versions ) . ':' . implode( ',', $sources );
		}
		sort( $parts );
		return md5( implode( '|', $parts ) );
	}

	/**
	 * Icon libraries in one page.
	 *
	 * @param string   $html     Page markup.
	 * @param callable $read_css fn( string $url ): string - content of a stylesheet of this site, '' otherwise.
	 * @return array<int, array{library:string,version:string,source:string}>
	 */
	public static function analyze( string $html, callable $read_css ): array {
		$hits = array();
		$add  = static function ( string $library, string $version, string $source ) use ( &$hits ): void {
			$key = $library . '|' . $source;
			if ( ! isset( $hits[ $key ] ) || '' === $hits[ $key ]['version'] ) {
				$hits[ $key ] = array( 'library' => $library, 'version' => $version, 'source' => $source );
			}
		};
		$css = static function ( string $text, string $source ) use ( $add ): void {
			foreach ( self::CSS_SIGNATURES as $library => $pattern ) {
				if ( preg_match_all( $pattern, $text, $m ) ) {
					$version = '';
					if ( 'font-awesome' === $library ) {
						$numbers = array_filter( $m[1] ?? array() );
						// Version 5 and newer keep the old "FontAwesome" name as an alias; the number wins.
						$version = $numbers ? (string) max( $numbers ) : '4';
					}
					$add( $library, $version, $source );
				}
			}
		};

		$urls = array();
		if ( preg_match_all( '#<(link|script)\b[^>]*>#i', $html, $tags, PREG_SET_ORDER ) ) {
			foreach ( $tags as $tag ) {
				// Our own output is marked and must not count.
				if ( false !== stripos( $tag[0], 'uxs-icons-' ) || false !== stripos( $tag[0], 'uxstudio-icons' ) ) {
					continue;
				}
				// Optimisation plugins delay assets into data-href / data-src.
				if ( preg_match( '#\s(?:data-)?(?:href|src|litespeed-src)\s*=\s*(["\'])(.*?)\1#i', $tag[0], $m ) ) {
					$url = html_entity_decode( $m[2], ENT_QUOTES );
					if ( preg_match( '#\.(css|js)(\?|$)|/css\d?\?|fontawesome\.com#i', $url ) ) {
						$urls[ $url ] = true;
					}
				}
			}
		}
		foreach ( array_keys( $urls ) as $url ) {
			$source = self::owner( $url );
			foreach ( self::URL_SIGNATURES as $library => $pattern ) {
				if ( preg_match( $pattern, $url ) ) {
					$add( $library, '', $source );
				}
			}
			if ( preg_match( '#\.css(\?|$)#i', $url ) ) {
				$css( (string) $read_css( $url ), $source );
			}
		}

		if ( preg_match_all( '#<style\b[^>]*>(.*?)</style>#is', $html, $styles ) ) {
			$css( implode( "\n", $styles[1] ), 'inline' );
		}
		if ( preg_match( '#lucide\.createIcons\s*\(#', $html ) ) {
			$add( 'lucide', '', 'inline' );
		}
		return array_values( $hits );
	}

	/**
	 * Who ships a file: "plugin:elementor", "theme:woodmart", "cache", "core" or the foreign host.
	 *
	 * @param string $url Asset address.
	 */
	public static function owner( string $url ): string {
		if ( preg_match( '#/wp-content/(cache|litespeed)/#i', $url ) ) {
			return 'cache';
		}
		if ( preg_match( '#/wp-content/(plugins|themes)/([^/?]+)/#i', $url, $m ) ) {
			return ( 'plugins' === strtolower( $m[1] ) ? 'plugin:' : 'theme:' ) . $m[2];
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' !== $host && strtolower( $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return $host;
		}
		if ( preg_match( '#/wp-(includes|admin)/#', $url ) ) {
			return 'core';
		}
		return preg_match( '#/uploads/([^/?]+)/#', $url, $m ) ? 'uploads:' . $m[1] : 'site';
	}

	/**
	 * Content of a stylesheet that is a file of this installation; no network.
	 *
	 * @param string $url Stylesheet address.
	 */
	public static function read_local_css( string $url ): string {
		$clean = (string) strtok( $url, '?#' );
		if ( 0 === strpos( $clean, '//' ) ) {
			$clean = 'https:' . $clean;
		}
		$roots = array( content_url() => WP_CONTENT_DIR, site_url() => untrailingslashit( ABSPATH ) );
		foreach ( $roots as $base => $dir ) {
			$base = preg_replace( '#^https?:#i', '', untrailingslashit( $base ) );
			$rest = preg_replace( '#^https?:#i', '', $clean );
			// A root-relative address is compared against the path part of the base.
			if ( 0 === strpos( $rest, '/' ) && 0 !== strpos( $rest, '//' ) ) {
				$base = untrailingslashit( (string) wp_parse_url( 'https:' . $base, PHP_URL_PATH ) );
			}
			if ( 0 !== strpos( $rest, $base . '/' ) ) {
				continue;
			}
			// No "..", so the path cannot leave the folder. Not realpath(): symlinked plugins and themes are normal.
			$path = rawurldecode( substr( $rest, strlen( $base ) ) );
			if ( preg_match( '#(^|[/\\\\])\.\.([/\\\\]|$)|\x00#', $path ) ) {
				continue;
			}
			$file = $dir . $path;
			if ( '.css' === strtolower( substr( $file, -4 ) ) && is_file( $file ) && filesize( $file ) <= self::MAX_CSS ) {
				return (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			}
		}
		return '';
	}

	/**
	 * Home page and the newest page, post and product; plus a contact page.
	 *
	 * @return string[]
	 */
	private static function targets(): array {
		$urls = array( home_url( '/' ) );
		foreach ( array( 'page', 'post', 'product' ) as $type ) {
			if ( ! post_type_exists( $type ) ) {
				continue;
			}
			$ids = get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'has_password' => false ) );
			if ( $ids ) {
				$urls[] = (string) get_permalink( $ids[0] );
			}
		}
		foreach ( array( 'kontakt', 'kontakty', 'contact' ) as $slug ) {
			$page = get_page_by_path( $slug );
			if ( $page && 'publish' === $page->post_status ) {
				$urls[] = (string) get_permalink( $page );
				break;
			}
		}
		return array_values( array_unique( array_filter( $urls ) ) );
	}

	/**
	 * Page markup as a visitor gets it, or null. Only addresses of this site are requested.
	 *
	 * @param string $url Page address.
	 */
	private static function fetch( string $url ): ?string {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		for ( $hop = 0; $hop < 3; $hop++ ) {
			if ( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $host ) {
				return null;
			}
			$response = wp_remote_get(
				add_query_arg( self::PARAM, '1', $url ),
				array(
					'timeout'             => self::PAGE_TIMEOUT,
					'redirection'         => 0,
					'limit_response_size' => 3145728,
					'sslverify'           => apply_filters( 'https_local_ssl_verify', false ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return null;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) {
				$url = (string) \WP_Http::make_absolute_url( (string) wp_remote_retrieve_header( $response, 'location' ), $url );
				continue;
			}
			return 200 === $code ? (string) wp_remote_retrieve_body( $response ) : null;
		}
		return null;
	}
}
