<?php
/**
 * The scheduled events of the SEO module.
 *
 * @package UxStudio
 */

namespace UxStudio\Seo;

defined( 'ABSPATH' ) || exit;

/** Data stays on deactivation; only the events go. Each part schedules its own again when it next runs. */
final class Cron {

	public const HOOKS = array(
		Queue::HOOK,
		News\NewsPart::CRON,
		Schema\SchemaPart::CRON,
		Stats\StatsPart::DAILY_HOOK,
	);

	public static function unschedule(): void {
		foreach ( self::HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
}
