<?php
/**
 * A source whose result can be compared page by page.
 *
 * @package UxStudio
 */

namespace UxStudio\Core\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Optional interface of a Source (SEO: what each address says before and after the move).
 */
interface ComparesPages {

	/**
	 * Addresses of this site worth comparing (at most Compare::MAX_URLS are used).
	 *
	 * @return array<int, array{url:string,label?:string}>
	 */
	public function compare_urls(): array;

	/**
	 * What one address says.
	 *
	 * @param string $url   Address from compare_urls().
	 * @param string $phase `before` (the old plugin) or `after` (UX1 Studio, preview or live).
	 * @return array{title?:string,description?:string,canonical?:string,robots?:string,og?:array<string,string>,schema?:string[]}
	 */
	public function capture_page( string $url, string $phase ): array;
}
