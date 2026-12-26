<?php
/**
 * Contract of one switchable part of the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * A part registers hooks and nothing else. It is loaded only when it is switched on.
 */
interface Part {

	/**
	 * Register hooks.
	 */
	public static function boot(): void;
}
