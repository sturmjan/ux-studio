<?php
/**
 * Maintenance actions.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo\Tools;

use UxStudio\Seo\Bootstrap;
use UxStudio\Seo\Config;
use UxStudio\Seo\Index;
use UxStudio\Seo\Links\Changes;
use UxStudio\Seo\Links\LinkIndex;
use UxStudio\Seo\Links\Schema;
use UxStudio\Seo\Parts;
use UxStudio\Seo\Queue;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Maintenance {

	public const ACTIONS = array( 'rebuild_index', 'clear_sitemap', 'clean_queue', 'recreate_tables', 'purge_history' );

	public static function status(): array {
		global $wpdb;
		Index::ensure();
		Queue::ensure();
		return array(
			'enabled' => (bool) Config::get( 'enabled', false ),
			'indexed' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}uxstudio_seo_index" ),
			'queued'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}uxstudio_seo_queue" ),
			'links'   => (array) get_option( LinkIndex::STATE, array() ),
		);
	}

	/** @return array{done:string}|WP_Error */
	public static function run( string $action ) {
		global $wpdb;
		switch ( $action ) {
			case 'rebuild_index':
				if ( ! Config::get( 'enabled', false ) ) {
					return new WP_Error( 'uxstudio_seo_off', __( 'Switch SEO output on first, the background queue runs only then.', 'ux-studio' ), array( 'status' => 400 ) );
				}
				Queue::push( Bootstrap::REBUILD_JOB, 'all', array( 'type' => 'post', 'cursor' => 0 ) );
				if ( Parts::enabled( 'links' ) ) {
					LinkIndex::start_scan();
				}
				break;
			case 'clear_sitemap':
				if ( method_exists( 'UxStudio\\Seo\\Sitemap\\SitemapPart', 'flush' ) ) {
					call_user_func( array( 'UxStudio\\Seo\\Sitemap\\SitemapPart', 'flush' ) );
				}
				do_action( 'uxstudio_seo_clear_sitemap_cache' );
				break;
			case 'clean_queue':
				Queue::ensure();
				$wpdb->query( "DELETE FROM {$wpdb->prefix}uxstudio_seo_queue" );
				break;
			case 'recreate_tables':
				// Forgetting the versions makes dbDelta() run again; existing rows stay.
				$versions = (array) get_option( 'uxstudio_module_db_versions', array() );
				foreach ( array_keys( $versions ) as $key ) {
					if ( str_starts_with( (string) $key, 'seo' ) ) {
						unset( $versions[ $key ] );
					}
				}
				update_option( 'uxstudio_module_db_versions', $versions );
				Index::ensure();
				Queue::ensure();
				Schema::ensure();
				break;
			case 'purge_history':
				Changes::purge();
				break;
			default:
				return new WP_Error( 'uxstudio_seo_bad_action', __( 'Unknown action.', 'ux-studio' ), array( 'status' => 400 ) );
		}
		return array( 'done' => $action );
	}
}
