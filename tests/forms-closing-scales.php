<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * Test of closing a form (opening / closing date, response limit, message) and of the rating, NPS and slider fields
 * (PLAN.md 50.4).
 *
 *   wp --skip-plugins=wp-mail-smtp eval-file tests/forms-closing-scales.php
 *
 * Creates throwaway forms with their submissions and deletes them again. No e-mail is sent (the forms have no actions).
 *
 * @package UxStudio
 */

defined( 'ABSPATH' ) || exit;

$dir = dirname( __DIR__ ) . '/includes/Modules/Forms/';
foreach ( array( 'Availability', 'ScaleFields', 'Fields', 'AfterSubmit', 'EmailTemplateRenderer', 'FileStorage', 'Revisions', 'Submissions', 'PublicRenderer', 'InlineScripts', 'Module' ) as $class ) {
	require_once $dir . $class . '.php';
}

use UxStudio\Modules\Forms\Availability;
use UxStudio\Modules\Forms\EmailTemplateRenderer;
use UxStudio\Modules\Forms\Fields;
use UxStudio\Modules\Forms\Module;
use UxStudio\Modules\Forms\ScaleFields;
use UxStudio\Modules\Forms\Submissions;

$failures = 0;
$assert   = static function ( string $name, bool $ok, string $detail = '' ) use ( &$failures ): void {
	if ( ! $ok ) {
		++$failures;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : ' => ' . $detail ) . PHP_EOL;
};
$code = static fn( $r ): string => is_wp_error( $r ) ? $r->get_error_code() : 'stored';

$module = ( new ReflectionClass( Module::class ) )->newInstanceWithoutConstructor();
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
$module->migrate( 0 );
$made = array();
$make = static function ( array $closing, array $fields = array() ) use ( $module, &$made ): array {
	$form   = $module->create_form(
		array(
			'title'    => 'Closing test',
			'status'   => 'active',
			'fields'   => $fields ?: array( array( 'type' => 'text', 'key' => 'name', 'label' => 'Name' ) ),
			'settings' => array( 'closing' => $closing ),
		)
	);
	$made[] = $form['id'];
	return $form;
};
$send = static fn( array $form, array $input = array( 'name' => 'Jana' ) ) => Submissions::submit( $form, $input, array() );
$day  = static fn( int $offset ): string => ( new DateTimeImmutable( current_time( 'Y-m-d' ) ) )->modify( "$offset day" )->format( 'Y-m-d' );

/* ── sanitizing ── */

$s = Availability::sanitize( array( 'opens_on' => '2026-02-30', 'closes_on' => 'tomorrow', 'limit' => '-4', 'message' => "<b>Sold</b>\nout" ) );
$assert( 'sanitize: impossible dates and a negative limit are dropped, the message is plain text', '' === $s['opens_on'] && '' === $s['closes_on'] && null === $s['limit'] && "Sold\nout" === $s['message'], wp_json_encode( $s ) );
$assert( 'sanitize: no settings at all means always open', '' === Availability::state( array( 'id' => 0, 'settings' => array() ) ) );

/* ── dates, both ends included, site time zone ── */

$tz = get_option( 'timezone_string' );
foreach ( array( 'Pacific/Kiritimati', 'Pacific/Pago_Pago' ) as $zone ) {
	update_option( 'timezone_string', $zone );
	$assert( "$zone: open on the first and on the last day", 'stored' === $code( $send( $make( array( 'opens_on' => $day( 0 ), 'closes_on' => $day( 0 ) ) ) ) ) );
	$assert( "$zone: refused the day before it opens", 'uxstudio_forms_closed' === $code( $send( $make( array( 'opens_on' => $day( 1 ) ) ) ) ) );
	$assert( "$zone: refused the day after it ends", 'uxstudio_forms_closed' === $code( $send( $make( array( 'closes_on' => $day( -1 ) ) ) ) ) );
}
update_option( 'timezone_string', $tz );

$form = $make( array( 'opens_on' => $day( 1 ), 'message' => "Soon <script>x</script><b>ish</b>\nReally & later" ) );
$html = $module->render_shortcode( array( 'id' => $form['id'] ) );
$assert( 'render: a closed form shows the escaped message and no form', false === strpos( $html, '<form' ) && false === strpos( $html, '<script' ) && false !== strpos( $html, "Soon ish<br />\nReally &amp; later" ), $html );
$assert( 'render: page caches are told to keep out', defined( 'DONOTCACHEPAGE' ) );
$error = $send( $form );
$assert( 'submit: the error carries the own message and status 403', is_wp_error( $error ) && "Soon ish\nReally & later" === $error->get_error_message() && 403 === $error->get_error_data()['status'] );
$assert( 'default messages differ before opening and after the end', Availability::message( array( 'settings' => array() ), Availability::NOT_OPEN ) !== Availability::message( array( 'settings' => array() ), Availability::ENDED ) );

/* ── response limit ── */

$form = $make( array( 'limit' => 2 ) );
$a    = $send( $form );
$b    = $send( $form );
$assert( 'limit 2: two stored, the third refused', 'stored' === $code( $a ) && 'stored' === $code( $b ) && 'uxstudio_forms_closed' === $code( $send( $form ) ) && 2 === Availability::received_count( $form['id'] ) );
$assert( 'limit: the full form is not drawn', false === strpos( $module->render_shortcode( array( 'id' => $form['id'] ) ), '<form' ) );
Submissions::set_status( $a['id'], 'spam' );
$assert( 'limit: spam frees its place', '' === Availability::state( $form ) && 'stored' === $code( $send( $form ) ) );
$lock = Availability::reserve( $make( array( 'limit' => 5 ) ) );
$assert( 'limit: a lock is taken and can be released', is_string( $lock ) && '' !== $lock );
Availability::release( $lock );
$assert( 'no limit: no lock', '' === Availability::reserve( $make( array() ) ) );

/* ── rating, NPS, slider: definition ── */

$fields = Fields::sanitize_fields(
	array(
		array( 'type' => 'rating', 'key' => 'stars', 'label' => 'Stars', 'max' => 99, 'required' => true ),
		array( 'type' => 'nps', 'key' => 'nps', 'label' => 'Recommend', 'min_label' => '<i>No</i>', 'max_label' => 'Yes' ),
		array( 'type' => 'slider', 'key' => 'budget', 'label' => 'Budget', 'min' => 10, 'max' => 20, 'step' => 2.5, 'required' => true ),
		array( 'type' => 'slider', 'key' => 'odd', 'min' => 5, 'max' => 1, 'step' => -1 ),
		array( 'type' => 'text', 'key' => 'why', 'label' => 'Why', 'required' => true, 'conditions' => array( array( 'field' => 'stars', 'operator' => 'less', 'value' => '3' ) ) ),
	)
);
$assert( 'definition: star count is clamped, NPS is 0-10, captions are plain text', 10 === $fields[0]['max'] && 10 === $fields[1]['max'] && 'No' === $fields[1]['min_label'] );
$assert( 'definition: a broken slider range is repaired, a slider is never required', 105.0 === $fields[3]['max'] && 1.0 === $fields[3]['step'] && false === $fields[2]['required'] );
$fields[0]['max'] = 5;

/* ── values ── */

$form = $make( array(), $fields );
$ok   = array( 'stars' => '5', 'nps' => '0', 'budget' => '17.5', 'odd' => '6', 'why' => '' );
$r    = $send( $form, $ok );
$assert( 'submit: valid values are stored as numbers, NPS 0 counts as an answer', 'stored' === $code( $r ) && 5 === $r['values']['stars'] && 0 === $r['values']['nps'] && 17.5 === $r['values']['budget'], wp_json_encode( $r ) );
foreach ( array(
	array( 'stars', '0' ), array( 'stars', '6' ), array( 'stars', '2.5' ), array( 'stars', 'abc' ), array( 'stars', array( '1' ) ), array( 'stars', '' ),
	array( 'nps', '11' ), array( 'nps', '-1' ), array( 'budget', '9' ), array( 'budget', '21' ), array( 'budget', '11' ), array( 'budget', '1e999' ),
) as [ $key, $bad ] ) {
	$r = $send( $form, array_merge( $ok, array( $key => $bad ) ) );
	$assert( "submit: $key = " . wp_json_encode( $bad ) . ' is refused', is_wp_error( $r ) && isset( $r->get_error_data()['fields'][ $key ] ), $code( $r ) );
}
$r = $send( $form, array_merge( $ok, array( 'stars' => '2' ) ) );
$assert( 'conditions: two stars show the required follow-up question', is_wp_error( $r ) && array( 'why' ) === array_keys( $r->get_error_data()['fields'] ) );

/* ── markup ── */

$html = $module->render_shortcode( array( 'id' => $form['id'] ) );
$assert( 'markup: five star radios named by the group label', 5 === substr_count( $html, 'name="stars"' ) && 1 === preg_match( '/class="uxs-fp-stars" role="radiogroup" aria-labelledby="uxsf-stars-[^"]+-label"/', $html ) );
$assert( 'markup: only the first star carries required', 1 === preg_match_all( '/name="stars" value="\d+" required/', $html ) );
$assert( 'markup: eleven NPS radios with captions', 11 === substr_count( $html, 'name="nps"' ) && false !== strpos( $html, '<span>No</span><span>Yes</span>' ) );
$assert( 'markup: the slider is a native range starting in the middle', 1 === preg_match( '/<input type="range" [^>]*name="budget" min="10" max="20" step="2.5" value="15">/', $html ) );
$assert( 'slider start: a valid default wins, an invalid one does not', 12.5 === ScaleFields::slider_start( $fields[2], '12.5' ) && 15.0 === ScaleFields::slider_start( $fields[2], '13' ) );

/* ── e-mail and preview ── */

$table = EmailTemplateRenderer::submission_table(
	array( 'stars' => array( 'label' => 'Stars', 'type' => 'rating', 'max' => 5 ), 'nps' => array( 'label' => 'NPS', 'type' => 'nps', 'max' => 10 ), 'b' => array( 'label' => 'Budget', 'type' => 'slider' ) ),
	array( 'stars' => 4, 'nps' => 0, 'b' => 17.5 )
);
$assert( 'e-mail table: scores read as 4 / 5 and 0 / 10, the slider as its number', false !== strpos( $table, '>4 / 5<' ) && false !== strpos( $table, '>0 / 10<' ) && false !== strpos( $table, '>17.5<' ), $table );
$preview = $module->preview_email( $form, array( 'type' => 'email', 'include_table' => true ) );
$assert( 'e-mail preview: sample values for the new types', false !== strpos( $preview['html'], '4 / 5' ) && false !== strpos( $preview['html'], '9 / 10' ) );

foreach ( $made as $id ) {
	$module->delete_form_and_submissions( $id );
}

echo PHP_EOL . ( 0 === $failures ? 'All passed.' : "$failures FAILED." ) . PHP_EOL;
if ( $failures ) {
	exit( 1 );
}
