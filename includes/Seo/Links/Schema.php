<?php
/**
 * Tables of the links features.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Links;

use UxStudio\Core\DB;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'uxstudio_seo_' . $name;
	}

	public static function ensure(): void {
		DB::ensure_module_tables(
			'seo-links',
			1,
			static function (): void {
				global $wpdb;
				$charset = $wpdb->get_charset_collate();
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_seo_links (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						source_id BIGINT UNSIGNED NOT NULL,
						target_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						url TEXT NOT NULL,
						url_hash CHAR(32) NOT NULL,
						anchor VARCHAR(191) NOT NULL DEFAULT '',
						rel VARCHAR(100) NOT NULL DEFAULT '',
						kind VARCHAR(10) NOT NULL DEFAULT 'internal',
						redirected TINYINT(1) NOT NULL DEFAULT 0,
						PRIMARY KEY  (id),
						KEY source_id (source_id),
						KEY target_id (target_id),
						KEY url_hash (url_hash),
						KEY anchor (anchor)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_seo_link_checks (
						url_hash CHAR(32) NOT NULL,
						url TEXT NOT NULL,
						state VARCHAR(12) NOT NULL DEFAULT 'pending',
						code SMALLINT UNSIGNED NOT NULL DEFAULT 0,
						failures TINYINT UNSIGNED NOT NULL DEFAULT 0,
						ignored TINYINT(1) NOT NULL DEFAULT 0,
						error VARCHAR(191) NOT NULL DEFAULT '',
						checked_at DATETIME NULL,
						next_at DATETIME NOT NULL,
						PRIMARY KEY  (url_hash),
						KEY due (ignored,next_at),
						KEY state (state)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$wpdb->prefix}uxstudio_seo_link_history (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						batch CHAR(32) NOT NULL,
						post_id BIGINT UNSIGNED NOT NULL,
						summary VARCHAR(191) NOT NULL DEFAULT '',
						content_before LONGTEXT NOT NULL,
						after_hash CHAR(32) NOT NULL,
						user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
						created_at DATETIME NOT NULL,
						reverted_at DATETIME NULL,
						PRIMARY KEY  (id),
						KEY batch (batch),
						KEY created_at (created_at)
					) {$charset};"
				);
			}
		);
	}
}
