<?php
/**
 * Standalone test of the Google connection: JWT, secret storage, request formats. `php tests/seo-stats-google.php`.
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stats-stubs.php';

use UxStudio\Core\GoogleAuth;
use UxStudio\Seo\Stats\Google;

$sa = t_service_account();

is_same( 'garbage is refused', null, GoogleAuth::parse( 'nope' ) );
is_same( 'a file without a key is refused', null, GoogleAuth::parse( '{"client_email":"a@b.cz"}' ) );
is_same( 'a broken key is refused', null, GoogleAuth::parse( '{"client_email":"a@b.cz","private_key":"x"}' ) );
$account = GoogleAuth::parse( $sa['json'] );
is_same( 'only e-mail and key are kept', array( 'client_email', 'private_key' ), array_keys( (array) $account ) );

$jwt = GoogleAuth::jwt( $account, Google::SCOPE_GSC, 1000 );
list( $h, $c, $s ) = explode( '.', $jwt );
$dec = static fn ( $v ) => base64_decode( strtr( $v, '-_', '+/' ) );
is_same( 'RS256 header', array( 'alg' => 'RS256', 'typ' => 'JWT' ), json_decode( $dec( $h ), true ) );
$claims = json_decode( $dec( $c ), true );
is_same( 'audience is the fixed token address', 'https://oauth2.googleapis.com/token', $claims['aud'] );
is_same( 'read only scope', 'https://www.googleapis.com/auth/webmasters.readonly', $claims['scope'] );
is_same( 'lifetime one hour', 3600, $claims['exp'] - $claims['iat'] );
is_same( 'signature verifies', 1, openssl_verify( "$h.$c", $dec( $s ), $sa['public'], OPENSSL_ALGO_SHA256 ) );

$bad = Google::save( '{}' );
check( 'a wrong file is not stored', is_wp_error( $bad ) && ! isset( $GLOBALS['t']['options'][ Google::SECRET ] ) );
is_same( 'stored', true, Google::save( $sa['json'] ) );
$stored = $GLOBALS['t']['options'][ Google::SECRET ];
check( 'encrypted at rest', str_starts_with( $stored, 'uxs1:' ) && ! str_contains( $stored, 'PRIVATE KEY' ) );
is_same( 'not autoloaded', false, $GLOBALS['t']['autoload'][ Google::SECRET ] );
is_same( 'e-mail is shown', 'robot@project.iam.gserviceaccount.com', Google::email() );

is_same( 'not ready without a property', false, Google::ready() );
$GLOBALS['t']['options']['uxstudio_seo'] = array( 'stats' => array( 'property' => 'sc-domain:example.test', 'ga4_property' => 'properties/123' ) );
is_same( 'ready', true, Google::ready() );
is_same( 'GA4 id is digits only', '123', Google::ga4_property() );

$GLOBALS['t']['responder'] = static function ( $url ) {
	if ( str_contains( $url, 'oauth2' ) ) {
		return t_response( array( 'access_token' => 'tok-1' ) );
	}
	if ( str_contains( $url, '/sites' ) && ! str_contains( $url, 'searchAnalytics' ) ) {
		return t_response( array( 'siteEntry' => array( array( 'siteUrl' => 'sc-domain:example.test', 'permissionLevel' => 'siteOwner' ), array( 'siteUrl' => 'https://other/', 'permissionLevel' => 'siteUnverifiedUser' ) ) ) );
	}
	if ( str_contains( $url, 'runReport' ) ) {
		return t_response( array( 'rows' => array() ) );
	}
	return t_response( array( 'rows' => array() ) );
};
$test = Google::test();
is_same( 'unverified properties are left out', 1, count( $test['sites'] ) );
is_same( 'Analytics answers', true, $test['ga4']['ok'] );
$urls = array_column( $GLOBALS['t']['http'], 'url' );
check( 'the token address of the file is never used', ! array_filter( $urls, static fn ( $u ) => str_contains( $u, 'attacker' ) ) );
is_same( 'token grant type', 'urn:ietf:params:oauth:grant-type:jwt-bearer', $GLOBALS['t']['http'][0]['args']['body']['grant_type'] );
check( 'bearer token sent', in_array( 'Bearer tok-1', array_map( static fn ( $r ) => $r['args']['headers']['Authorization'] ?? '', $GLOBALS['t']['http'] ), true ) );

$GLOBALS['t']['http'] = array();
Google::search( array( 'startDate' => '2026-01-01' ) );
is_same( 'search analytics address', 'https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aexample.test/searchAnalytics/query', end( $GLOBALS['t']['http'] )['url'] );
Google::inspect( 'https://example.test/a/' );
$last = end( $GLOBALS['t']['http'] );
is_same( 'inspection address', 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', $last['url'] );
is_same( 'inspection body', array( 'inspectionUrl' => 'https://example.test/a/', 'siteUrl' => 'sc-domain:example.test' ), json_decode( $last['args']['body'], true ) );
Google::report( array() );
is_same( 'GA4 address', 'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport', end( $GLOBALS['t']['http'] )['url'] );

$GLOBALS['t']['responder'] = static fn ( $url ) => str_contains( $url, 'oauth2' ) ? t_response( array( 'access_token' => 'tok-2' ) ) : t_response( array( 'error' => array( 'message' => 'User does not have sufficient permission' ) ), 403 );
$error = Google::sites();
check( 'API error is passed on', is_wp_error( $error ) && str_contains( $error->get_error_message(), 'sufficient permission' ) );
check( 'no token or key in the error', ! str_contains( $error->get_error_message(), 'tok-2' ) && ! str_contains( $error->get_error_message(), 'PRIVATE' ) );
$GLOBALS['t']['responder'] = static fn () => t_response( array( 'error' => 'invalid_grant', 'error_description' => 'Invalid JWT' ), 400 );
$error = Google::sites();
check( 'refused token', is_wp_error( $error ) && 'uxstudio_google_token' === $error->get_error_code() );

Google::remove();
is_same( 'removed', '', Google::email() );

done();
