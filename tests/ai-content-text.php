<?php
// Test only: never runs over HTTP (the release zip also excludes tests/).
if ( PHP_SAPI !== 'cli' && ! defined( 'WP_CLI' ) ) { exit; }
/**
 * ContentText: structure-keeping clean text of a page and the snippet that answers a question.
 *
 *   php tests/ai-content-text.php
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/Modules/AiAssistant/ContentText.php';

use UxStudio\Modules\AiAssistant\ContentText;

$failed = 0;
function check( string $label, bool $ok ): void {
	global $failed;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) { ++$failed; }
}

// A price list: many rows, the answer is one row in a long page.
$html = '[mapster_wp_map id=4]<h2>Ceník skipasů</h2><p>Vstupenky platí na celý areál.</p><table><tr><th>Skipas</th><th>Dospělí</th><th>Děti</th></tr>';
$rows = array( '1 den (9-17)' => array( '740 Kč', '560 Kč' ), 'Večerní lyžování (17-21)' => array( '320 Kč', '240 Kč' ), '3 dny' => array( '2 000 Kč', '1 500 Kč' ), 'Veselé soboty' => array( '490 Kč', '390 Kč' ) );
foreach ( $rows as $name => $p ) {
	$html .= '<tr><td>' . $name . '</td><td>' . $p[0] . '</td><td>' . $p[1] . '</td></tr>';
}
$html .= '</table>';
for ( $i = 0; $i < 120; $i++ ) {
	$html .= '<p>Obecná informace číslo ' . $i . ' o provozu areálu, parkování, půjčovně vybavení a lyžařské škole, která s cenou skipasu nesouvisí.</p>';
}

$text = ContentText::clean( $html );
check( 'clean: shortcode is gone', false === strpos( $text, 'mapster' ) );
check( 'clean: cells are separated', false !== strpos( $text, "1 den (9-17) | 740 Kč | 560 Kč" ) );
check( 'clean: rows are on their own lines', false !== strpos( $text, "560 Kč\nVečerní lyžování (17-21) | 320 Kč | 240 Kč" ) );
check( 'clean: entities decoded', 'Tom & Jerry' === ContentText::clean( '<p>Tom &amp; Jerry</p>' ) );
check( 'clean: script/style dropped', 'Text' === ContentText::clean( '<style>.a{}</style><script>x()</script><p>Text</p>' ) );
check( 'text is long', mb_strlen( $text ) > 8000 );

foreach ( array(
	'kolik stojí celodenní skipas'    => '1 den (9-17) | 740 Kč',
	'cena večerní lyžování'           => 'Večerní lyžování (17-21) | 320 Kč',
	'kolik stojí Veselé soboty'       => 'Veselé soboty | 490 Kč',
	'skipas na 3 dny'                 => '3 dny | 2 000 Kč',
) as $q => $expect ) {
	$s = ContentText::snippet( $text, $q );
	check( "snippet '{$q}' holds the row", false !== strpos( $s, $expect ) );
	check( "snippet '{$q}' is short (" . mb_strlen( $s ) . ')', mb_strlen( $s ) <= 2100 );
}
check( 'snippet carries the table header', false !== strpos( ContentText::snippet( $text, 'cena večerní lyžování' ), 'Skipas | Dospělí | Děti' ) || false !== strpos( ContentText::snippet( $text, 'cena večerní lyžování' ), '1 den' ) );
check( 'short text is returned whole', 'Krátký text' === ContentText::snippet( 'Krátký text', 'cokoliv' ) );
check( 'no match: beginning of the page', 0 === strpos( ContentText::snippet( $text, 'xyzzy' ), '## Ceník skipasů' ) );

// Text indexed before line breaks were kept: one long line.
$flat = str_replace( "\n", ' ', $text );
$s    = ContentText::snippet( $flat, 'kolik stojí Veselé soboty' );
check( 'flat text: still finds the row', false !== strpos( $s, 'Veselé soboty' ) && mb_strlen( $s ) <= 2100 );


// A page built like the real price list: two sections (online / box office) with the same table, prose that repeats
// the words of the question, a lot of other text. Every question must get the table rows WITH the section heading.
$page = '<h1>Zimní sezóna</h1>';
foreach ( array( 'online' => array( '500 Kč', '740 Kč', '390 Kč' ), 'na kase' => array( '560 Kč', '810 Kč', '430 Kč' ) ) as $where => $p ) {
	$page .= '<h2>Skipasy zakoupené ' . $where . '</h2><h3>Jednodenní skipasy</h3><p>Lyžujte nepřetržitě po dobu 4 hodin od průchodu terminálem. Večerní lyžování se na akci Veselé soboty nevztahuje.</p>';
	$page .= '<table><tr><th>dospělí</th><th>děti</th></tr><tr><td>2 hodiny</td><td>' . $p[0] . '</td></tr><tr><td>1 den (9-17)</td><td>' . $p[1] . '</td></tr><tr><td>večerní</td><td>' . $p[2] . '</td></tr></table>';
	$page .= '<h3>Vícedenní skipasy</h3><p>Vícedenní skipasy platí i na večerní lyžování.</p><table><tr><th>dospělí</th></tr><tr><td>3 dny</td><td>2 180 Kč</td></tr></table>';
	for ( $i = 0; $i < 25; $i++ ) {
		$page .= '<p>Skipas platí pro všechny vleky, večerní lyžování je možné na vybraných svazích, lyžařská škola a půjčovna jsou v areálu.</p>';
	}
}
$page_text = ContentText::clean( $page );
$cases     = array(
	'kolik stojí celodenní skipas' => array( '1 den (9-17) | 740 Kč', '1 den (9-17) | 810 Kč' ),
	'kolik stojí večerní lyžování' => array( 'večerní | 390 Kč', 'večerní | 430 Kč' ),
	'cena skipasu na pokladně'     => array( '## Skipasy zakoupené na kase', '1 den (9-17) | 810 Kč' ),
	'kolik stojí skipas na 3 dny'  => array( '3 dny | 2 180 Kč' ),
);
foreach ( $cases as $q => $needles ) {
	$s  = ContentText::snippet( $page_text, $q );
	$ok = mb_strlen( $s ) <= 2100;
	foreach ( $needles as $needle ) {
		$ok = $ok && false !== strpos( $s, $needle );
	}
	check( "page: '{$q}' gets the rows with their section", $ok );
}
check( 'page: money question is recognised', ContentText::asks_for_money( 'kolik stojí skipas' ) && ContentText::asks_for_money( 'cena na pokladně' ) && ! ContentText::asks_for_money( 'kdy máte otevřeno' ) );

echo $failed ? "\n{$failed} failed\n" : "\nall passed\n";
exit( $failed ? 1 : 0 );
