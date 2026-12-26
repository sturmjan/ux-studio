<?php
/**
 * CSV export and import of SEO data of posts, terms and users.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Tools;

use UxStudio\Core\Csv;
use UxStudio\Seo\Clean;
use UxStudio\Seo\Meta;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * An empty cell leaves the value as it is, "!clear" removes it. The columns name and url are information only.
 */
final class CsvData {

	public const CLEAR   = '!clear';
	public const COLUMNS = array( 'id', 'name', 'url', 'title', 'description', 'canonical', 'keywords', 'noindex', 'nofollow', 'og_title', 'og_description', 'og_image_url', 'breadcrumb' );

	public const BATCH     = 200;
	public const MAX_BYTES = 2097152;

	public static function line( array $cells ): string {
		$handle = fopen( 'php://temp', 'r+' );
		fputcsv( $handle, $cells, ',', '"', '' );
		rewind( $handle );
		$line = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $line;
	}

	/** One row of an object, formula safe. */
	public static function row( string $type, int $id, string $name, string $url ): array {
		$meta = Meta::get( $type, $id );
		$bool = static fn ( ?bool $v ): string => null === $v ? '' : ( $v ? 'no' : 'yes' );
		return Csv::safe_row(
			array(
				$id,
				$name,
				$url,
				$meta['title'],
				$meta['description'],
				$meta['canonical'],
				implode( '|', $meta['keywords'] ),
				$bool( $meta['robots']['index'] ),
				$bool( $meta['robots']['follow'] ),
				$meta['og']['title'],
				$meta['og']['description'],
				$meta['og']['image_url'],
				$meta['breadcrumb'],
			)
		);
	}

	/**
	 * Next batch of an export.
	 *
	 * @return array{csv:string,cursor:int,rows:int}
	 */
	public static function export( string $type, int $cursor ): array {
		global $wpdb;
		if ( 'term' === $type ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE term_id > %d ORDER BY term_id LIMIT %d", $cursor, self::BATCH ) );
		} elseif ( 'user' === $type ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID > %d ORDER BY ID LIMIT %d", $cursor, self::BATCH ) );
		} else {
			$type  = 'post';
			$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
			$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			$ids = $types ? $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$in}) AND post_status IN ('publish','draft','pending','future','private') ORDER BY ID LIMIT %d", array_merge( array( $cursor ), $types, array( self::BATCH ) ) ) ) : array();
		}
		$ids = array_map( 'intval', (array) $ids );
		$csv = 0 === $cursor ? self::line( self::COLUMNS ) : '';
		if ( 'post' === $type && $ids && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, true );
		}
		$rows = 0;
		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_' . $type, $id ) && ! self::cli() ) {
				continue;
			}
			if ( 'post' === $type ) {
				$name = (string) get_the_title( $id );
				$url  = (string) get_permalink( $id );
			} elseif ( 'term' === $type ) {
				$term = get_term( $id );
				$name = $term && ! is_wp_error( $term ) ? (string) $term->name : '';
				$url  = $term && ! is_wp_error( $term ) ? get_term_link( $term ) : '';
				$url  = is_string( $url ) ? $url : '';
			} else {
				$user = get_userdata( $id );
				$name = $user ? (string) $user->display_name : '';
				$url  = $user ? (string) get_author_posts_url( $id ) : '';
			}
			$csv .= self::line( self::row( $type, $id, html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ), $url ) );
			++$rows;
		}
		return array( 'csv' => $csv, 'cursor' => count( $ids ) < self::BATCH ? 0 : (int) end( $ids ), 'rows' => $rows );
	}

	private static function cli(): bool {
		return defined( 'WP_CLI' ) && WP_CLI;
	}

	/** Reverse of the formula guard. */
	private static function cell( string $value ): string {
		return preg_match( "/^'[=+\\-@\t\r]/", $value ) ? substr( $value, 1 ) : $value;
	}

	/**
	 * @return array<int, array<string, string>>|WP_Error Rows keyed by column.
	 */
	public static function parse( string $csv ) {
		$bad = new WP_Error( 'uxstudio_seo_bad_csv', __( 'The file is not a readable CSV with an id column.', 'ux-studio' ), array( 'status' => 400 ) );
		if ( strlen( $csv ) > self::MAX_BYTES ) {
			return new WP_Error( 'uxstudio_seo_csv_large', __( 'The file is larger than 2 MB, split it.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$csv = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
		if ( '' === trim( $csv ) || ! mb_check_encoding( $csv, 'UTF-8' ) ) {
			return $bad;
		}
		$handle = fopen( 'php://temp', 'r+' );
		fwrite( $handle, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $handle );
		// Spreadsheets of some locales save with semicolons.
		$first     = (string) strtok( $csv, "\r\n" );
		$delimiter = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
		$header    = fgetcsv( $handle, null, $delimiter, '"', '' );
		$header    = array_map( static fn ( $h ): string => strtolower( trim( (string) $h ) ), (array) $header );
		$rows      = array();
		if ( in_array( 'id', $header, true ) ) {
			while ( false !== ( $cells = fgetcsv( $handle, null, $delimiter, '"', '' ) ) ) {
				if ( array( null ) === $cells ) {
					continue;
				}
				$row = array();
				foreach ( $header as $i => $column ) {
					if ( in_array( $column, self::COLUMNS, true ) ) {
						$row[ $column ] = self::cell( (string) ( $cells[ $i ] ?? '' ) );
					}
				}
				$rows[] = $row;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return in_array( 'id', $header, true ) ? $rows : $bad;
	}

	/** Meta patch of one row and the problems found in it. */
	public static function patch( array $row ): array {
		$patch  = array();
		$errors = array();
		$set    = static function ( array $path, $value ) use ( &$patch ): void {
			if ( 1 === count( $path ) ) {
				$patch[ $path[0] ] = $value;
			} else {
				$patch[ $path[0] ][ $path[1] ] = $value;
			}
		};
		$fields = array(
			'title'          => array( 'title' ),
			'description'    => array( 'description' ),
			'canonical'      => array( 'canonical' ),
			'keywords'       => array( 'keywords' ),
			'noindex'        => array( 'robots', 'index' ),
			'nofollow'       => array( 'robots', 'follow' ),
			'og_title'       => array( 'og', 'title' ),
			'og_description' => array( 'og', 'description' ),
			'og_image_url'   => array( 'og', 'image_url' ),
			'breadcrumb'     => array( 'breadcrumb' ),
		);
		foreach ( $fields as $column => $path ) {
			$value = trim( (string) ( $row[ $column ] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			if ( self::CLEAR === $value ) {
				$set( $path, null );
				continue;
			}
			if ( 'noindex' === $column || 'nofollow' === $column ) {
				$yes = in_array( strtolower( $value ), array( 'yes', '1', 'true', 'ano' ), true );
				if ( ! $yes && ! in_array( strtolower( $value ), array( 'no', '0', 'false', 'ne' ), true ) ) {
					$errors[] = $column;
					continue;
				}
				$set( $path, ! $yes );
				continue;
			}
			if ( ( 'canonical' === $column || 'og_image_url' === $column ) && '' === Clean::url( $value ) ) {
				$errors[] = $column;
				continue;
			}
			$set( $path, 'keywords' === $column ? array_values( array_filter( array_map( 'trim', explode( '|', $value ) ), 'strlen' ) ) : $value );
		}
		return array( 'patch' => $patch, 'errors' => $errors );
	}

	/**
	 * @param callable|null $can fn( string $type, int $id ): bool.
	 * @return array{total:int,offset:int,next:int,changed:int,skipped:array}|WP_Error next 0 = done.
	 */
	public static function import( string $type, string $csv, bool $dry_run = true, int $offset = 0, ?callable $can = null ) {
		if ( ! in_array( $type, Meta::TYPES, true ) ) {
			return new WP_Error( 'uxstudio_seo_bad_type', __( 'Unknown object type.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		$rows = self::parse( $csv );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$can     = $can ?? static fn ( string $t, int $id ): bool => current_user_can( 'edit_' . $t, $id );
		$changed = 0;
		$skipped = array();
		$offset  = max( 0, $offset );
		foreach ( array_slice( $rows, $offset, self::BATCH ) as $i => $row ) {
			$line = $offset + $i + 2;
			$id   = (int) ( $row['id'] ?? 0 );
			$skip = static function ( string $reason ) use ( &$skipped, $line, $id ): void {
				$skipped[] = array( 'line' => $line, 'id' => $id, 'reason' => $reason );
			};
			$exists = 'post' === $type ? (bool) get_post( $id ) : ( 'term' === $type ? (bool) get_term( $id ) : (bool) get_userdata( $id ) );
			if ( $id <= 0 || ! $exists ) {
				$skip( __( 'Not found.', 'ux-studio' ) );
				continue;
			}
			if ( ! $can( $type, $id ) ) {
				$skip( __( 'You cannot edit this content.', 'ux-studio' ) );
				continue;
			}
			$patch = self::patch( $row );
			if ( $patch['errors'] ) {
				/* translators: %s: column names. */
				$skip( sprintf( __( 'Invalid value in: %s', 'ux-studio' ), implode( ', ', $patch['errors'] ) ) );
				continue;
			}
			if ( ! $patch['patch'] ) {
				continue;
			}
			// Unchanged rows of a re-imported export must not count or touch the history.
			$before = Meta::get( $type, $id );
			$after  = Meta::preview( $type, $id, $patch['patch'], static fn (): array => Meta::get( $type, $id ) );
			if ( $before === $after ) {
				continue;
			}
			if ( ! $dry_run ) {
				Meta::update( $type, $id, $patch['patch'], 'import' );
			}
			++$changed;
		}
		$next = $offset + self::BATCH;
		return array(
			'total'   => count( $rows ),
			'offset'  => $offset,
			'next'    => $next < count( $rows ) ? $next : 0,
			'changed' => $changed,
			'skipped' => $skipped,
		);
	}
}
