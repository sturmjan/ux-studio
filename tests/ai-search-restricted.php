<?php
/**
 * AI Search never quotes members-only parts of the content.
 * php tests/ai-search-restricted.php
 */

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/Modules/AiSearch/SearchService.php';

use UxStudio\Modules\AiSearch\SearchService;

$cases = array(
	'enclosing shortcode'      => array( 'a [members_access level="1"]SECRET[/members_access] b', false ),
	'shortcode never closed'   => array( 'a [restrict]SECRET', false ),
	'restricted block'         => array( 'a <!-- wp:pms/restrict {"x":1} --><p>SECRET</p><!-- /wp:pms/restrict --> b', false ),
	'page builder stays'       => array( 'a [vc_row][vc_column_text]SECRET[/vc_column_text][/vc_row] b', true ),
	'ordinary text stays'      => array( 'a [login_form /] SECRET', true ),
);
$failed = 0;
foreach ( $cases as $label => $case ) {
	$ok      = ( false !== strpos( SearchService::without_restricted( $case[0] ), 'SECRET' ) ) === $case[1];
	$failed += $ok ? 0 : 1;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
}
exit( $failed ? 1 : 0 );
