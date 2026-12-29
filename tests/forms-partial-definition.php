<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Test that a form saved with keys left out (a blank form, a template, the preview, the REST API) gets the defaults
 * without PHP warnings and without null values.
 *
 *   wp --skip-plugins=wp-mail-smtp eval-file tests/forms-partial-definition.php
 *
 * Writes nothing.
 *
 * @package UxStudio
 */

defined( 'ABSPATH' ) || exit;

$dir = dirname( __DIR__ ) . '/includes/Modules/Forms/';
foreach ( array( 'Availability', 'ScaleFields', 'Fields', 'AfterSubmit', 'EmailTemplateRenderer', 'Module' ) as $class ) {
	if ( ! class_exists( 'UxStudio\\Modules\\Forms\\' . $class ) ) {
		require_once $dir . $class . '.php';
	}
}

$warnings = array();
set_error_handler(
	static function ( int $level, string $message ) use ( &$warnings ): bool {
		$warnings[] = $message;
		return true;
	}
);

$fields   = \UxStudio\Modules\Forms\Fields::sanitize_fields(
	array(
		array( 'type' => 'radio', 'key' => 'a' ),
		array( 'type' => 'text', 'key' => 'b', 'conditions' => array( array( 'field' => 'a' ) ) ),
	)
);
$module   = ( new ReflectionClass( \UxStudio\Modules\Forms\Module::class ) )->newInstanceWithoutConstructor();
$settings = $module->sanitize_settings( array() );
restore_error_handler();

$got = array( $fields[0]['choice_style'], $fields[0]['label_display'], $fields[0]['logic'], $fields[1]['conditions'][0]['operator'], $settings['label_display'], $settings['progress_style'], $settings['layout'] );
$ok  = ! $warnings && array( 'list', 'inherit', 'all', 'equals', 'visible', 'steps', 'plain' ) === $got;

echo ( $ok ? 'PASS ' : 'FAIL ' ) . 'left out keys get the defaults' . ( $ok ? '' : ' => ' . wp_json_encode( array( $got, $warnings ) ) ) . PHP_EOL;
if ( ! $ok ) {
	exit( 1 );
}
