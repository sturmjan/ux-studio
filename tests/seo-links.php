<?php
/**
 * Links of the SEO module: scanner, attributes, rewriting, keywords. Needs no WordPress: php tests/seo-links.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Links\Html;
use UxStudio\Seo\Links\Keywords;
use UxStudio\Seo\Links\Output;
use UxStudio\Seo\Links\Parser;
use UxStudio\Seo\Links\Related;
use UxStudio\Seo\Links\Rewriter;
use UxStudio\Seo\Links\Url;

$base = 'https://example.test/blog/post/';

// Scanner: lossless also on broken markup.
foreach ( array(
	'<p>a <a href="x">b</a></p>',
	'<a href="x>unclosed quote <b>y</b>',
	'<<a href=x>> </ <!-- <a href="no"> --> <script>var a="<a href=no>";</script>',
	'<!-- unclosed <a href="no">',
	'text < 3 and > 2 <img src=a.jpg alt=\'q>\'>',
	str_repeat( '<p>' . str_repeat( 'x<', 2000 ) . '</p>', 20 ),
) as $i => $html ) {
	is_same( "lossless {$i}", $html, Html::join( Html::tokens( $html ) ) );
}
is_same( 'attribute decoded', 'a?b=1&c=2', Html::attribute( '<a data-x href = "a?b=1&amp;c=2">', 'href' ) );
is_same( 'attribute replaced', '<a href="y" class=z>', Html::set_attribute( '<a href=x class=z>', 'href', 'y' ) );
is_same( 'attribute added to self closed', '<img src="a" alt="b" />', Html::set_attribute( '<img src="a" />', 'alt', 'b' ) );
is_same( 'attribute removed', '<a class="c">', Html::remove_attribute( '<a href="u" class="c">', 'href' ) );

is_same( 'relative', 'https://example.test/blog/post/x', Url::normalize( 'x', $base ) );
is_same( 'root relative without fragment', 'https://example.test/a?b=1', Url::normalize( '/a?b=1#c', $base ) );
is_same( 'mailto', '', Url::normalize( 'mailto:a@b.cz', $base ) );
is_same( 'host lower case', 'https://other.test/', Url::normalize( 'HTTPS://Other.TEST', $base ) );

$parsed = Parser::extract( '<a href="/a">One <b>two</b></a><a href="https://o.test/p.jpg" rel="nofollow"><img alt="Pic"></a><!-- <a href="/no">n</a> --><a href="#x">x</a><a href="/open">tail', $base, 'example.test' );
is_same( 'parsed links', 3, count( $parsed ) );
is_same( 'anchor text', 'One two', $parsed[0]['anchor'] );
is_same( 'image alt as anchor', 'Pic', $parsed[1]['anchor'] );
is_same( 'external', 'external', $parsed[1]['kind'] );
is_same( 'unclosed link', 'tail', $parsed[2]['anchor'] );

// Attributes at output.
$o   = array( 'home_host' => 'example.test', 'nofollow_external' => true, 'new_tab_external' => true, 'sponsored_domains' => array( '*.shop.test' ), 'exclude_domains' => array( 'friend.test' ) );
$in  = '<p><a href="https://o.test/">x</a> <a href="/in">i</a> <a href="https://friend.test/">f</a> <a href="https://a.shop.test/" rel="me" target="_self">s</a> <a class="uxstudio-keep-link" href="https://o.test/">k</a> <a href="mailto:a@b.cz">m</a></p>';
$out = Output::process( $in, $o );
check( 'external', str_contains( $out, '<a href="https://o.test/" target="_blank" rel="nofollow noopener">x</a>' ), $out );
check( 'internal and excluded untouched', str_contains( $out, '<a href="/in">i</a> <a href="https://friend.test/">f</a>' ) );
check( 'rel kept, target kept, sponsored', str_contains( $out, 'rel="me nofollow sponsored" target="_self"' ), $out );
check( 'keep class and mailto', str_contains( $out, '<a class="uxstudio-keep-link" href="https://o.test/">k</a> <a href="mailto:a@b.cz">m</a>' ) );
is_same( 'idempotent', $out, Output::process( $out, $o ) );
is_same( 'nothing to do is byte identical', '<a  href = /x >y</a>', Output::process( '<a  href = /x >y</a>', $o ) );
check( 'include list', ! str_contains( Output::process( '<a href="https://o.test/">x</a>', $o + array( 'only_domains' => array( 'only.test' ) ) ), 'nofollow' ) );
check( 'image link', str_contains( Output::process( '<a href="/p.PNG">x</a>', array( 'home_host' => 'example.test', 'new_tab_images' => true ) ), 'target="_blank"' ) );
check( 'comment', str_contains( Output::process( '<a href="https://o.test/">x</a>', array( 'home_host' => 'example.test', 'comment' => true, 'comments_ugc' => true ) ), 'rel="nofollow ugc"' ) );

// Rewriting stored content keeps blocks valid.
$block = '<!-- wp:paragraph -->' . "\n" . '<p>See <a href="https://old.test/page#sec">the page</a> and <a href="https://old.test/other"><strong>bold</strong></a>.</p>' . "\n" . '<!-- /wp:paragraph -->'
	. '<!-- wp:acme/card {"url":"https://old.test/page#sec"} /-->';
$r = Rewriter::change_url( $block, $base, 'https://old.test/page', 'https://new.test/x' );
is_same( 'one link changed', 1, $r['count'] );
check( 'fragment kept, comment attribute follows', str_contains( $r['content'], '<a href="https://new.test/x#sec">' ) && str_contains( $r['content'], '{"url":"https://new.test/x#sec"}' ), $r['content'] );
is_same( 'only the address differs', $block, str_replace( 'https://new.test/x', 'https://old.test/page', $r['content'] ) );
$r = Rewriter::change_url( $block, $base, 'https://old.test/', 'https://new.test/', 'prefix' );
check( 'prefix', 2 === $r['count'] && str_contains( $r['content'], 'https://new.test/other' ), $r['content'] );
$r = Rewriter::unlink( $block, $base, 'https://old.test/other' );
check( 'unlink keeps inner markup', str_contains( $r['content'], 'and <strong>bold</strong>.</p>' ), $r['content'] );
$button = '<div class="wp-block-button"><a class="wp-block-button__link" href="https://old.test/b" target="_blank">Go</a></div>';
is_same( 'button keeps its element', '<div class="wp-block-button"><a class="wp-block-button__link">Go</a></div>', Rewriter::unlink( $button, $base, 'https://old.test/b' )['content'] );
$r = Rewriter::change_anchor( $block, $base, 'https://old.test/page', 'the page', 'a <new> & page' );
check( 'anchor escaped', str_contains( $r['content'], '>a &lt;new&gt; &amp; page</a>' ), $r['content'] );
$r = Rewriter::change_anchor( $block, $base, 'https://old.test/other', '', 'plain' );
check( 'markup in anchor is skipped', 0 === $r['count'] && 1 === $r['skipped'] && $r['content'] === $block );
is_same( 'nothing found is identical', $block, Rewriter::unlink( $block, $base, 'https://none.test/' )['content'] );

// Keywords.
$map  = Keywords::compile( array( array( 'phrase' => 'horské kolo', 'url' => '/kola/' ), array( 'phrase' => 'kolo', 'url' => '/kolo/' ), array( 'phrase' => 'C++', 'url' => '/cpp/', 'forms' => array() ) ), true );
$html = '<h2>horské kolo</h2><p>Nové <a href="/x">kolo</a> a horské kolo, další horské kolo. Kolotoč ne. C++ ano.</p><pre>kolo</pre>[gallery title="kolo"]';
$r    = Keywords::apply( $html, $map, array( 'base' => $base, 'max_total' => 5 ) );
check( 'longest phrase first, once per address', 1 === substr_count( $r['content'], '<a href="/kola/">horské kolo</a>' ), $r['content'] );
check( 'not in heading, link, pre, shortcode, inside a word', str_contains( $r['content'], '<h2>horské kolo</h2>' ) && str_contains( $r['content'], '<pre>kolo</pre>[gallery title="kolo"]' ) && str_contains( $r['content'], 'Kolotoč ne' ), $r['content'] );
check( 'special characters', str_contains( $r['content'], '<a href="/cpp/">C++</a>' ), $r['content'] );
is_same( 'idempotent', $r['content'], Keywords::apply( $r['content'], $map, array( 'base' => $base, 'max_total' => 5 ) )['content'] );
is_same( 'page limit', 1, Keywords::apply( $html, $map, array( 'base' => $base, 'max_total' => 1 ) )['count'] );
is_same( 'never to itself', 0, Keywords::apply( '<p>C++</p>', $map, array( 'base' => $base, 'current_url' => 'https://example.test/cpp/' ) )['count'] );
$czech = Keywords::compile( array( array( 'phrase' => 'horská chata', 'url' => '/ch/' ) ), true );
is_same( 'inflected', 1, Keywords::apply( '<p>Byli jsme na horské chatě.</p>', $czech )['count'] );
is_same( 'no inflection when off', 0, Keywords::apply( '<p>na horské chatě</p>', Keywords::compile( array( array( 'phrase' => 'horská chata', 'url' => '/ch/' ) ) ) )['count'] );
is_same( 'write mode needs a paragraph', 0, Keywords::apply( '<div>C++</div>', $map, array( 'write' => true ) )['count'] );
is_same( 'write mode leaves unknown blocks', 0, Keywords::apply( '<!-- wp:acme/box --><p>C++</p><!-- /wp:acme/box -->', $map, array( 'write' => true ) )['count'] );
is_same( 'write mode paragraph block', '<!-- wp:paragraph --><p><a href="/cpp/">C++</a></p><!-- /wp:paragraph -->', Keywords::apply( '<!-- wp:paragraph --><p>C++</p><!-- /wp:paragraph -->', $map, array( 'write' => true ) )['content'] );
is_same( 'empty map', 'kolo', Keywords::apply( 'kolo', Keywords::compile( array() ) )['content'] );

is_same( 'related score', array( 2, 1 ), array_keys( Related::score( array( 1 => 1, 2 => 1, 3 => 0 ), array( 1 => 'Other', 2 => 'Red bike', 3 => 'Nothing' ), Related::words( 'My red bike' ) ) ) );
done();
