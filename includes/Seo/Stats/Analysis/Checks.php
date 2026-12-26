<?php
/**
 * What the analyzer tests, what it says about it and how the score is counted.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Only ids, statuses, counts and examples are stored; texts are added when a result is read, so they follow
 * the language of the reader.
 */
final class Checks {

	public const SAMPLES = 20;

	/** id => weight in the score. */
	public const WEIGHTS = array(
		'https'                 => 8,
		'search_visibility'     => 10,
		'status_code'           => 10,
		'redirects'             => 4,
		'title'                 => 8,
		'title_duplicate'       => 5,
		'description'           => 6,
		'description_duplicate' => 3,
		'h1'                    => 5,
		'home_h1'               => 4,
		'noindex'               => 8,
		'canonical'             => 5,
		'canonical_other'       => 2,
		'sitemap'               => 6,
		'robots_txt'            => 5,
		'schema'                => 4,
		'thin_content'          => 4,
		'orphans'               => 4,
		'broken_links'          => 6,
		'redirected_links'      => 2,
		'redirect_chains'       => 3,
		'image_alt'             => 4,
		'viewport'              => 3,
		'language'              => 2,
		'open_graph'            => 2,
		'index_data'            => 0,
	);

	/**
	 * @param array<int, array{label:string,url?:string}> $items Examples.
	 * @return array{id:string,status:string,count:int,value:string,items:array}
	 */
	public static function result( string $id, string $status, int $count = 0, array $items = array(), string $value = '' ): array {
		return array(
			'id'     => $id,
			'status' => $status,
			'count'  => $count,
			'value'  => mb_substr( $value, 0, 300 ),
			'items'  => array_slice( $items, 0, self::SAMPLES ),
		);
	}

	/**
	 * Weighted share of passed checks; a warning counts half, information does not count.
	 *
	 * @param array<int, array<string, mixed>> $results Results.
	 * @return array{score:int,passed:int,warnings:int,failed:int}
	 */
	public static function score( array $results ): array {
		$factor = array( 'pass' => 1.0, 'warn' => 0.5, 'fail' => 0.0 );
		$sum    = 0.0;
		$max    = 0;
		$n      = array( 'pass' => 0, 'warn' => 0, 'fail' => 0 );
		foreach ( $results as $r ) {
			$status = (string) $r['status'];
			if ( ! isset( $factor[ $status ] ) ) {
				continue;
			}
			++$n[ $status ];
			$weight = self::WEIGHTS[ $r['id'] ] ?? 1;
			$sum   += $weight * $factor[ $status ];
			$max   += $weight;
		}
		return array(
			'score'    => $max ? (int) round( 100 * $sum / $max ) : 0,
			'passed'   => $n['pass'],
			'warnings' => $n['warn'],
			'failed'   => $n['fail'],
		);
	}

	/** @return array<string, array{title:string,help:string,tab:string}> */
	public static function texts(): array {
		$t = static fn ( string $title, string $help, string $tab = '' ): array => array( 'title' => $title, 'help' => $help, 'tab' => $tab );
		return array(
			'https'                 => $t( __( 'Secure connection (HTTPS)', 'ux-studio' ), __( 'Browsers mark pages without HTTPS as not secure and search engines prefer the secure version. Install a certificate and use the https address of the site.', 'ux-studio' ) ),
			'search_visibility'     => $t( __( 'Search engines are allowed', 'ux-studio' ), __( 'With "Discourage search engines" switched on in Settings, Reading, the site asks not to be indexed.', 'ux-studio' ) ),
			'status_code'           => $t( __( 'The page answers correctly', 'ux-studio' ), __( 'Only a page answering with status 200 can be listed in search results.', 'ux-studio' ) ),
			'redirects'             => $t( __( 'Redirects on the way', 'ux-studio' ), __( 'One redirect is fine, a chain slows visitors down and search engines may give up. Link to the final address.', 'ux-studio' ) ),
			'title'                 => $t( __( 'Page titles', 'ux-studio' ), __( 'Every page needs a title, ideally 30 to 60 characters, it is the headline in search results.', 'ux-studio' ), 'titles' ),
			'title_duplicate'       => $t( __( 'Duplicate titles', 'ux-studio' ), __( 'Pages with the same title compete with each other. Give each one its own.', 'ux-studio' ), 'bulk' ),
			'description'           => $t( __( 'Meta descriptions', 'ux-studio' ), __( 'The description is offered to search engines as the text under the title, ideally 70 to 160 characters.', 'ux-studio' ), 'titles' ),
			'description_duplicate' => $t( __( 'Duplicate descriptions', 'ux-studio' ), __( 'The same description on several pages tells nobody how they differ.', 'ux-studio' ), 'bulk' ),
			'h1'                    => $t( __( 'Main heading (H1)', 'ux-studio' ), __( 'A page should have exactly one main heading. The theme usually prints it from the title, so headings in the text should start at level 2.', 'ux-studio' ) ),
			'home_h1'               => $t( __( 'Main heading of the front page', 'ux-studio' ), __( 'The front page should have exactly one main heading (H1) saying what the site is about.', 'ux-studio' ) ),
			'noindex'               => $t( __( 'Hidden from search engines', 'ux-studio' ), __( 'Content marked noindex never appears in search results. Check that this is intended.', 'ux-studio' ), 'titles' ),
			'canonical'             => $t( __( 'Canonical address', 'ux-studio' ), __( 'The canonical address says which version of a page counts. It is missing or points elsewhere.', 'ux-studio' ), 'titles' ),
			'canonical_other'       => $t( __( 'Canonical pointing elsewhere', 'ux-studio' ), __( 'These pages hand their ranking to another address. Check that this is intended.', 'ux-studio' ), 'bulk' ),
			'sitemap'               => $t( __( 'XML sitemap', 'ux-studio' ), __( 'A sitemap helps search engines find every page.', 'ux-studio' ), 'sitemaps' ),
			'robots_txt'            => $t( __( 'robots.txt', 'ux-studio' ), __( 'The file must exist and must not forbid the whole site.', 'ux-studio' ), 'indexing' ),
			'schema'                => $t( __( 'Structured data', 'ux-studio' ), __( 'Structured data describes the page to search engines and allows richer results.', 'ux-studio' ), 'schema' ),
			'thin_content'          => $t( __( 'Short content', 'ux-studio' ), __( 'Pages with under 300 words rarely rank. Extend them, merge them or keep them out of search. Content built by page builders may be counted only partly.', 'ux-studio' ) ),
			'orphans'               => $t( __( 'Orphaned pages', 'ux-studio' ), __( 'No internal link leads to these pages, so visitors and search engines hardly find them.', 'ux-studio' ), 'links' ),
			'broken_links'          => $t( __( 'Broken links', 'ux-studio' ), __( 'Links that lead nowhere annoy visitors. Fix or remove them.', 'ux-studio' ), 'links' ),
			'redirected_links'      => $t( __( 'Links to redirected addresses', 'ux-studio' ), __( 'Link straight to the final address.', 'ux-studio' ), 'links' ),
			'redirect_chains'       => $t( __( 'Redirect chains', 'ux-studio' ), __( 'A redirect leads to an address that redirects again. Point the first one at the final target.', 'ux-studio' ) ),
			'image_alt'             => $t( __( 'Image descriptions (alt)', 'ux-studio' ), __( 'The alternative text describes a picture to search engines and screen readers.', 'ux-studio' ), 'images' ),
			'viewport'              => $t( __( 'Mobile viewport', 'ux-studio' ), __( 'Without the viewport tag the page is not adapted to phones.', 'ux-studio' ) ),
			'language'              => $t( __( 'Page language', 'ux-studio' ), __( 'The lang attribute tells which language the page is written in.', 'ux-studio' ) ),
			'open_graph'            => $t( __( 'Sharing tags (Open Graph)', 'ux-studio' ), __( 'Without them social networks guess the title and picture of a shared link.', 'ux-studio' ), 'social' ),
			'index_data'            => $t( __( 'SEO index of the content', 'ux-studio' ), __( 'The index is empty, so tests of the content were skipped. Rebuild it in Tools.', 'ux-studio' ), 'tools' ),
		);
	}

	/**
	 * Stored results with their texts, failures first.
	 *
	 * @param array<int, array<string, mixed>> $results Results.
	 */
	public static function describe( array $results ): array {
		$texts = self::texts();
		$rank  = array( 'fail' => 0, 'warn' => 1, 'info' => 2, 'pass' => 3 );
		$out   = array();
		foreach ( $results as $r ) {
			$out[] = $r + ( $texts[ $r['id'] ] ?? array( 'title' => $r['id'], 'help' => '', 'tab' => '' ) );
		}
		usort( $out, static fn ( array $a, array $b ): int => ( $rank[ $a['status'] ] ?? 4 ) <=> ( $rank[ $b['status'] ] ?? 4 ) );
		return $out;
	}
}
