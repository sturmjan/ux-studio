<?php
/**
 * Forced auto-update of UX1 Studio: only this plugin is forced; a switched-off updater stays off for the rest.
 * php tests/force-auto-update.php
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'UXSTUDIO_FILE', 'ux-studio/ux-studio.php' );

$filters = array();
$options = array();
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { global $filters; $filters[ $hook ] = $callback; }
function apply_filters( $hook, $value ) { return $value; }
function get_option( $name, $default = false ) { global $options; return $options[ $name ] ?? $default; }
function update_option( $name, $value ) { global $options; $options[ $name ] = $value; return true; }
function plugin_basename( $file ) { return $file; }

require dirname( __DIR__ ) . '/includes/Core/GithubUpdater.php';

use UxStudio\Core\GithubUpdater;

$failed = 0;
function check( $label, $ok ) { global $failed; echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n"; $failed += $ok ? 0 : 1; }

$ours  = (object) array( 'plugin' => UXSTUDIO_FILE, 'new_version' => '9.9.9' );
$other = (object) array( 'plugin' => 'other/other.php', 'new_version' => '2.0' );

check( 'a fresh version waits', false === GithubUpdater::force_auto_update( null, $ours ) );
$options['uxstudio_update_first_seen'] = array( '9.9.9' => time() - 4 * DAY_IN_SECONDS );
check( 'after the delay it installs', true === GithubUpdater::force_auto_update( false, $ours ) );
check( 'updater not disabled: others untouched', null === GithubUpdater::force_auto_update( null, $other ) );
check( 'no kill switch: nothing else is refused', false === GithubUpdater::lift_updater_disabled( false ) && ! isset( $filters['auto_update_core'] ) );
check( 'kill switch is lifted', false === GithubUpdater::lift_updater_disabled( true ) );
check( 'core, themes and translations stay off', isset( $filters['auto_update_core'], $filters['auto_update_theme'], $filters['auto_update_translation'] ) );
check( 'other plugins stay off', false === GithubUpdater::force_auto_update( true, $other ) );
check( 'ours still installs', true === GithubUpdater::force_auto_update( false, $ours ) );

echo $failed ? "\n$failed FAILED\n" : "\nAll passed\n";
exit( $failed ? 1 : 0 );
