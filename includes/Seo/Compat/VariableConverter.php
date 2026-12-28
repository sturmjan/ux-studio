<?php
/**
 * Template variables of Rank Math and Yoast rewritten into our syntax.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Compat;

use UxStudio\Seo\Compat\Foreign\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * A tokenizer, never a plain string replacement: "Sleva 50 %" and "100 % off" stay as they are, because a token
 * is `%name%`, `%name(args)%` or (Yoast) `%%name%%` with a name that starts with a letter directly after the
 * percent sign. Tokens without an equivalent are kept unchanged and reported.
 */
final class VariableConverter {

	public const RANK_MATH = 'rank-math';
	public const YOAST     = 'yoast';

	/** Variables of Seo\Variables (names that need no change). */
	private const KNOWN = array(
		'sep', 'sitename', 'sitedesc', 'org_name', 'org_url', 'org_logo', 'title', 'parent_title', 'excerpt', 'excerpt_only',
		'seo_title', 'seo_description', 'url', 'post_thumbnail', 'filename', 'id', 'pt_single', 'pt_plural', 'focuskw',
		'keywords', 'customfield', 'category', 'categories', 'tag', 'tags', 'primary_term', 'primary_taxonomy_terms',
		'term', 'term_description', 'customterm', 'customterm_desc', 'count', 'date', 'modified', 'currentdate',
		'currentday', 'currentmonth', 'currentyear', 'currenttime', 'name', 'userid', 'user_description', 'page',
		'pagenumber', 'pagetotal', 'search_query', 'randomword', 'wc_price', 'wc_sku', 'wc_shortdesc', 'wc_brand',
	);

	/** Rank Math names that differ from ours. */
	private const RANK_MATH_MAP = array(
		'post_author'  => 'name',
		'searchphrase' => 'search_query',
		'time'         => 'currenttime',
		'year'         => 'currentyear',
		'postname'     => 'title',
		'product_cat'  => 'customterm(product_cat)',
		'product_tag'  => 'customterm(product_tag)',
	);

	/** Yoast name => ours. A list value: [ replacement, note ] for a variable that behaves a bit differently. */
	private const YOAST_MAP = array(
		'title'                => 'title',
		'parent_title'         => 'parent_title',
		'sitename'             => 'sitename',
		'sitedesc'             => 'sitedesc',
		'sep'                  => 'sep',
		'excerpt'              => 'excerpt',
		'excerpt_only'         => 'excerpt_only',
		'tag'                  => 'tags',
		'category'             => 'categories',
		'primary_category'     => 'category',
		'category_description' => 'term_description',
		'tag_description'      => 'term_description',
		'term_description'     => 'term_description',
		'term_title'           => 'term',
		'term_hierarchy'       => array( 'term', 'differs' ),
		'searchphrase'         => 'search_query',
		'date'                 => 'date',
		'modified'             => 'modified',
		'currentdate'          => 'currentdate',
		'currentday'           => 'currentday',
		'currentmonth'         => 'currentmonth',
		'currentyear'          => 'currentyear',
		'currenttime'          => 'currenttime',
		'currentweekday'       => 'currentdate(l)',
		'post_year'            => 'date(Y)',
		'post_month'           => 'date(F)',
		'post_day'             => 'date(j)',
		'archive_title'        => 'title',
		'caption'              => array( 'excerpt_only', 'differs' ),
		'post_content'         => array( 'excerpt', 'differs' ),
		'permalink'            => 'url',
		'name'                 => 'name',
		'user_description'     => 'user_description',
		'userid'               => 'userid',
		'id'                   => 'id',
		'page'                 => 'page',
		'pagenumber'           => 'pagenumber',
		'pagetotal'            => 'pagetotal',
		'pt_single'            => 'pt_single',
		'pt_plural'            => 'pt_plural',
		'focuskw'              => 'focuskw',
		'organization_name'    => 'org_name',
		'organization_logo'    => 'org_logo',
		'organization_url'     => 'org_url',
		'wc_price'             => 'wc_price',
		'wc_sku'               => 'wc_sku',
		'wc_shortdesc'         => 'wc_shortdesc',
		'wc_brand'             => 'wc_brand',
	);

	/**
	 * @param string               $text    Template or value.
	 * @param string               $flavor  RANK_MATH, YOAST or an id of Foreign\Registry.
	 * @param array<string, int>   $unknown Tokens without equivalent => how often (appended).
	 * @param array<string, int>   $differs Tokens that were mapped to something slightly different (appended).
	 */
	public static function convert( string $text, string $flavor, array &$unknown = array(), array &$differs = array() ): string {
		$foreign = Registry::get( $flavor );
		if ( $foreign ) {
			return $foreign::convert( $text, $unknown, $differs );
		}
		if ( false === strpos( $text, '%' ) ) {
			return $text;
		}
		$regex = self::YOAST === $flavor
			? '/%%([A-Za-z][A-Za-z0-9_\-]*)%%/'
			: '/(%%?)([A-Za-z][A-Za-z0-9_\-]*)(?:\(((?:(?!\)%).)*)\))?\1/';

		return (string) preg_replace_callback(
			$regex,
			static function ( array $m ) use ( $flavor, &$unknown, &$differs ): string {
				if ( self::YOAST === $flavor ) {
					$new = self::yoast( strtolower( $m[1] ), $m[1], $differs, $m[0] );
				} else {
					$new = self::rank_math( strtolower( $m[2] ), $m[3] ?? '' );
				}
				if ( null === $new ) {
					// Bytes of an encoded address (%C5%99) are not variables.
					if ( ! preg_match( '/^%[0-9A-F]{2}%$/', $m[0] ) ) {
						$unknown[ $m[0] ] = ( $unknown[ $m[0] ] ?? 0 ) + 1;
					}
					return $m[0];
				}
				return '%' . $new . '%';
			},
			$text
		);
	}

	/** Body of our token (without percent signs) or null. */
	private static function rank_math( string $name, string $args ): ?string {
		// count(x) of Rank Math is a running number in image attributes, not the number of items of a term.
		if ( 'count' === $name && '' !== $args ) {
			return null;
		}
		if ( isset( self::RANK_MATH_MAP[ $name ] ) ) {
			return self::RANK_MATH_MAP[ $name ];
		}
		if ( ! in_array( $name, self::KNOWN, true ) ) {
			return null;
		}
		return '' !== $args ? $name . '(' . $args . ')' : $name;
	}

	/**
	 * @param string             $name    Lower case name.
	 * @param string             $raw     Name as written (custom field and taxonomy names keep their case).
	 * @param array<string, int> $differs Appended.
	 * @param string             $token   Whole token.
	 */
	private static function yoast( string $name, string $raw, array &$differs, string $token ): ?string {
		// ct_desc_ before ct_, otherwise "desc_<taxonomy>" would be taken for a taxonomy.
		foreach ( array( 'ct_desc_' => 'customterm_desc', 'ct_' => 'customterm', 'cf_' => 'customfield' ) as $prefix => $target ) {
			if ( str_starts_with( $name, $prefix ) && strlen( $name ) > strlen( $prefix ) ) {
				return $target . '(' . substr( $raw, strlen( $prefix ) ) . ')';
			}
		}
		$mapped = self::YOAST_MAP[ $name ] ?? null;
		if ( is_array( $mapped ) ) {
			$differs[ $token ] = ( $differs[ $token ] ?? 0 ) + 1;
			return $mapped[0];
		}
		return $mapped;
	}

	/** Separator character of a Yoast separator token. */
	public static function yoast_separator( string $token ): string {
		$map = array(
			'sc-dash'   => '-',
			'sc-ndash'  => "\u{2013}",
			'sc-mdash'  => "\u{2014}",
			'sc-colon'  => ':',
			'sc-middot' => "\u{00B7}",
			'sc-bull'   => "\u{2022}",
			'sc-star'   => '*',
			'sc-smstar' => "\u{22C6}",
			'sc-pipe'   => '|',
			'sc-tilde'  => '~',
			'sc-laquo'  => "\u{00AB}",
			'sc-raquo'  => "\u{00BB}",
			// A bare "<" would be taken for the start of a tag and removed by the sanitiser.
			'sc-lt'     => "\u{2039}",
			'sc-gt'     => "\u{203A}",
		);
		return $map[ $token ] ?? '-';
	}
}
