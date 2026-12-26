<?php
/**
 * Own tables of the statistics and the analyzer.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Stats;

use UxStudio\Core\DB;

defined( 'ABSPATH' ) || exit;

/**
 * Positions are stored as `pos_sum` = average position times impressions, so that sums over days stay exact.
 * Addresses and queries are stored once in `stats_terms`, the fact tables keep their md5.
 */
final class Schema {

	/** Fact tables with a `day` column (retention). */
	public const DAILY = array( 'stats_days', 'stats_pages', 'stats_queries', 'stats_ga' );

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'uxstudio_seo_' . $name;
	}

	public static function ensure(): void {
		DB::ensure_module_tables(
			'seo-stats',
			1,
			static function (): void {
				global $wpdb;
				$charset = $wpdb->get_charset_collate();
				$t       = static fn ( string $n ): string => self::table( $n );
				$facts   = 'clicks INT UNSIGNED NOT NULL DEFAULT 0,
						impressions INT UNSIGNED NOT NULL DEFAULT 0,
						pos_sum DOUBLE NOT NULL DEFAULT 0';
				dbDelta(
					"CREATE TABLE {$t('stats_days')} (
						day DATE NOT NULL,
						dim VARCHAR(8) NOT NULL,
						value VARCHAR(40) NOT NULL DEFAULT '',
						{$facts},
						PRIMARY KEY  (day,dim,value),
						KEY dim_day (dim,day)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$t('stats_pages')} (
						day DATE NOT NULL,
						page_hash CHAR(32) NOT NULL,
						{$facts},
						PRIMARY KEY  (day,page_hash),
						KEY page_day (page_hash,day)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$t('stats_queries')} (
						day DATE NOT NULL,
						page_hash CHAR(32) NOT NULL,
						query_hash CHAR(32) NOT NULL,
						{$facts},
						PRIMARY KEY  (day,page_hash,query_hash),
						KEY query_day (query_hash,day),
						KEY page_day (page_hash,day)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$t('stats_ga')} (
						day DATE NOT NULL,
						page_hash CHAR(32) NOT NULL,
						sessions INT UNSIGNED NOT NULL DEFAULT 0,
						PRIMARY KEY  (day,page_hash),
						KEY page_day (page_hash,day)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$t('stats_terms')} (
						hash CHAR(32) NOT NULL,
						kind VARCHAR(5) NOT NULL,
						value TEXT NOT NULL,
						PRIMARY KEY  (hash),
						KEY kind (kind)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$t('stats_summary')} (
						period SMALLINT UNSIGNED NOT NULL,
						kind VARCHAR(5) NOT NULL,
						hash CHAR(32) NOT NULL,
						{$facts},
						prev_clicks INT UNSIGNED NOT NULL DEFAULT 0,
						prev_impressions INT UNSIGNED NOT NULL DEFAULT 0,
						prev_pos_sum DOUBLE NOT NULL DEFAULT 0,
						sessions INT UNSIGNED NOT NULL DEFAULT 0,
						prev_sessions INT UNSIGNED NOT NULL DEFAULT 0,
						pages INT UNSIGNED NOT NULL DEFAULT 0,
						PRIMARY KEY  (period,kind,hash),
						KEY by_clicks (period,kind,clicks),
						KEY by_pages (period,kind,pages)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$t('stats_inspect')} (
						page_hash CHAR(32) NOT NULL,
						url TEXT NOT NULL,
						verdict VARCHAR(24) NOT NULL DEFAULT '',
						coverage VARCHAR(191) NOT NULL DEFAULT '',
						robots VARCHAR(40) NOT NULL DEFAULT '',
						indexing VARCHAR(40) NOT NULL DEFAULT '',
						fetch_state VARCHAR(40) NOT NULL DEFAULT '',
						google_canonical TEXT NULL,
						crawled_at DATETIME NULL,
						checked_at DATETIME NOT NULL,
						PRIMARY KEY  (page_hash),
						KEY checked_at (checked_at)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$t('stats_psi')} (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						page_hash CHAR(32) NOT NULL,
						url TEXT NOT NULL,
						strategy VARCHAR(8) NOT NULL,
						score TINYINT UNSIGNED NOT NULL DEFAULT 0,
						lcp INT UNSIGNED NOT NULL DEFAULT 0,
						cls DECIMAL(6,3) NOT NULL DEFAULT 0,
						tbt INT UNSIGNED NOT NULL DEFAULT 0,
						fcp INT UNSIGNED NOT NULL DEFAULT 0,
						speed_index INT UNSIGNED NOT NULL DEFAULT 0,
						field VARCHAR(12) NOT NULL DEFAULT '',
						checked_at DATETIME NOT NULL,
						PRIMARY KEY  (id),
						KEY page (page_hash,strategy,checked_at)
					) {$charset};"
				);
				dbDelta(
					"CREATE TABLE {$t('analysis')} (
						id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
						kind VARCHAR(5) NOT NULL,
						url TEXT NOT NULL,
						score TINYINT UNSIGNED NOT NULL DEFAULT 0,
						failed SMALLINT UNSIGNED NOT NULL DEFAULT 0,
						warnings SMALLINT UNSIGNED NOT NULL DEFAULT 0,
						passed SMALLINT UNSIGNED NOT NULL DEFAULT 0,
						results LONGTEXT NOT NULL,
						created_at DATETIME NOT NULL,
						PRIMARY KEY  (id),
						KEY kind_id (kind,id)
					) {$charset};"
				);
			}
		);
	}
}
