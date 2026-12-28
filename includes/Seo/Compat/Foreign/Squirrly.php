<?php
/**
 * Squirrly SEO.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat\Foreign;

defined( 'ABSPATH' ) || exit;

/**
 * Squirrly variables are `{{name}}` and `{{customfield(<key>)}}`; it also accepts `%%name%%` of Yoast for names it
 * knows. It has no shortcodes, blocks or template functions for the content, so there is nothing to register.
 */
final class Squirrly extends ForeignPlugin {

	/** Squirrly name => ours. */
	private const MAP = array(
		'id'               => 'id',
		'date'             => 'date',
		'title'            => 'title',
		'parent_title'     => 'parent_title',
		'sitename'         => 'sitename',
		'sitedesc'         => 'sitedesc',
		'excerpt'          => 'excerpt',
		'excerpt_only'     => 'excerpt_only',
		'sep'              => 'sep',
		'pagetotal'        => 'pagetotal',
		'pagenumber'       => 'pagenumber',
		'term_title'       => 'term',
		'term_description' => 'term_description',
		'searchphrase'     => 'search_query',
		'pt_single'        => 'pt_single',
		'pt_plural'        => 'pt_plural',
		'single'           => 'pt_single',
		'plural'           => 'pt_plural',
		'name'             => 'name',
		'userid'           => 'userid',
		'user_description' => 'user_description',
		'currenttime'      => 'currenttime',
		'currentdate'      => 'currentdate',
		'currentday'       => 'currentday',
		'currentmonth'     => 'currentmonth',
		'currentyear'      => 'currentyear',
		'org_name'         => 'org_name',
		'org_url'          => 'org_url',
		'org_logo'         => 'org_logo',
	);

	/** Mapped to something that does not print quite the same. */
	private const DIFFERS = array(
		'page'                => 'page',
		'modified'            => 'modified(c)',
		'category'            => 'category',
		'primary_category'    => 'category',
		'category_description' => 'term_description',
		'tag'                 => 'tag',
		'tag_description'     => 'term_description',
		'keyword'             => 'focuskw',
		'focuskw'             => 'focuskw',
		'product_price'       => 'wc_price',
		'product_brand'       => 'wc_brand',
		'product_description' => 'wc_shortdesc',
		'product_name'        => 'title',
	);

	public static function id(): string {
		return 'squirrly';
	}

	public static function hook_prefix(): string {
		return 'sq_';
	}

	public static function calls(): string {
		return '/(?<![A-Za-z0-9_>:\$\'"])(sq_[a-z0-9_]+)\\s*\\(/';
	}

	public static function convert( string $text, array &$unknown, array &$differs ): string {
		if ( false === strpos( $text, '{{' ) && false === strpos( $text, '%%' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/\{\{([A-Za-z0-9_]+)(?:\(([^(){}]*)\))?\}\}|%%([A-Za-z_]+)%%/',
			static function ( array $m ) use ( &$unknown, &$differs ): string {
				$braces = '' !== $m[1];
				$name   = strtolower( $braces ? $m[1] : $m[3] );
				$field  = $m[2] ?? '';
				if ( 'customfield' === $name && '' !== trim( $field ) ) {
					return '%customfield(' . trim( $field ) . ')%';
				}
				if ( '' === $field && isset( self::MAP[ $name ] ) ) {
					return '%' . self::MAP[ $name ] . '%';
				}
				if ( '' === $field && isset( self::DIFFERS[ $name ] ) ) {
					self::count( $differs, $m[0] );
					return '%' . self::DIFFERS[ $name ] . '%';
				}
				// A percent pair Squirrly does not know is ordinary text to it.
				if ( $braces ) {
					self::count( $unknown, $m[0] );
				}
				return $m[0];
			},
			$text
		);
	}
}
