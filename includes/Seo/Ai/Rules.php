<?php
/**
 * Saved sets of writing rules.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * A rule set is free text for the model plus limits that are checked without it.
 */
final class Rules {

	public const OPTION = 'uxstudio_seo_ai_rules';
	private const MAX   = 30;

	/** @return array<int, array<string, mixed>> */
	public static function all(): array {
		return array_values( (array) get_option( self::OPTION, array() ) );
	}

	/** @return array<string, mixed>|null */
	public static function find( string $id ): ?array {
		foreach ( self::all() as $set ) {
			if ( $set['id'] === $id ) {
				return $set;
			}
		}
		return null;
	}

	/** Create or replace (by id). */
	public static function save( array $input ): array {
		$set = self::clean( $input );
		if ( '' === $set['name'] ) {
			throw new AiError( 'invalid_rules', __( 'Give the rule set a name.', 'ux-studio' ) );
		}
		if ( '' === $set['id'] ) {
			$set['id'] = substr( md5( $set['name'] . microtime() ), 0, 12 );
		}
		$sets = array_filter( self::all(), static fn ( array $s ): bool => $s['id'] !== $set['id'] );
		if ( count( $sets ) >= self::MAX ) {
			throw new AiError( 'too_many_rules', __( 'Too many saved rule sets, delete one first.', 'ux-studio' ) );
		}
		$sets[] = $set;
		update_option( self::OPTION, array_values( $sets ), false );
		return $set;
	}

	public static function delete( string $id ): void {
		update_option( self::OPTION, array_values( array_filter( self::all(), static fn ( array $s ): bool => $s['id'] !== $id ) ), false );
	}

	/** @return array{id:string,name:string,instructions:string,max_title:int,max_description:int,no_exclamation:bool,title_ends_with:string} */
	public static function clean( array $input ): array {
		return array(
			'id'              => sanitize_key( (string) ( $input['id'] ?? '' ) ),
			'name'            => mb_substr( sanitize_text_field( (string) ( $input['name'] ?? '' ) ), 0, 100 ),
			'instructions'    => mb_substr( sanitize_textarea_field( (string) ( $input['instructions'] ?? '' ) ), 0, 2000 ),
			'max_title'       => max( 0, min( 300, (int) ( $input['max_title'] ?? 0 ) ) ),
			'max_description' => max( 0, min( 600, (int) ( $input['max_description'] ?? 0 ) ) ),
			'no_exclamation'  => ! empty( $input['no_exclamation'] ),
			'title_ends_with' => mb_substr( sanitize_text_field( (string) ( $input['title_ends_with'] ?? '' ) ), 0, 100 ),
		);
	}

	/** Lines added to the prompt. */
	public static function prompt_lines( array $set ): array {
		$out = array();
		if ( '' !== ( $set['instructions'] ?? '' ) ) {
			$out[] = $set['instructions'];
		}
		if ( ! empty( $set['max_title'] ) ) {
			$out[] = 'title <= ' . (int) $set['max_title'] . ' characters.';
		}
		if ( ! empty( $set['max_description'] ) ) {
			$out[] = 'description <= ' . (int) $set['max_description'] . ' characters.';
		}
		if ( ! empty( $set['no_exclamation'] ) ) {
			$out[] = 'No exclamation marks.';
		}
		if ( '' !== ( $set['title_ends_with'] ?? '' ) ) {
			$out[] = 'title ends with: ' . $set['title_ends_with'];
		}
		return $out;
	}

	/** @return array<int, array{type:string,value:string}> Broken limits of one value. */
	public static function check( array $set, string $field, string $text ): array {
		$out   = array();
		$title = in_array( $field, array( 'title', 'og_title' ), true );
		$max   = (int) ( $set[ $title ? 'max_title' : 'max_description' ] ?? 0 );
		if ( $max > 0 && in_array( $field, array( 'title', 'og_title', 'description', 'og_description' ), true ) && mb_strlen( $text ) > $max ) {
			$out[] = array(
				'type'  => 'too_long',
				'value' => mb_strlen( $text ) . '/' . $max,
			);
		}
		if ( ! empty( $set['no_exclamation'] ) && str_contains( $text, '!' ) ) {
			$out[] = array(
				'type'  => 'exclamation',
				'value' => '!',
			);
		}
		$end = (string) ( $set['title_ends_with'] ?? '' );
		if ( $title && '' !== $end && ! str_ends_with( mb_strtolower( rtrim( $text, ' .' ) ), mb_strtolower( $end ) ) ) {
			$out[] = array(
				'type'  => 'ending',
				'value' => $end,
			);
		}
		return $out;
	}
}
