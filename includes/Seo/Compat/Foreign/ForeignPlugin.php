<?php
/**
 * What UX1 Studio has to know about an SEO plugin it can replace.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

defined( 'ABSPATH' ) || exit;

/**
 * One class per plugin (Rank Math and Yoast are older and live in VariableConverter, Shortcodes, Blocks and
 * TemplateFunctions). Loaded only by the migration and, after the switch, for the plugin the site came from.
 */
abstract class ForeignPlugin {

	/** Same value as Coexist::other_plugin() and the origin of imported redirects (at most 20 characters). */
	abstract public static function id(): string;

	/**
	 * Template or text of the plugin in the variables of UX1 Studio. A token without an equivalent stays as written
	 * and is counted.
	 *
	 * @param array<string, int> $unknown Token => how often (appended).
	 * @param array<string, int> $differs Tokens mapped to something slightly different (appended).
	 */
	abstract public static function convert( string $text, array &$unknown, array &$differs ): string;

	/** Beginning of the names of its hooks, part of a regular expression. */
	abstract public static function hook_prefix(): string;

	/** Regular expression that finds calls into the plugin in the code of a theme, last group = name. */
	abstract public static function calls(): string;

	/** @return string[] Template functions register() declares. */
	public static function functions(): array {
		return array();
	}

	/** Shortcodes, blocks and template functions that keep working without the plugin (public pages only). */
	public static function register(): void {
	}

	/** Count a token in a list of the converter. */
	protected static function count( array &$list, string $token ): void {
		$list[ $token ] = ( $list[ $token ] ?? 0 ) + 1;
	}
}
