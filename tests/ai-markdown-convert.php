<?php
/**
 * Standalone test: HTML to markdown conversion of the AI Markdown module.
 *
 *   php tests/ai-markdown-convert.php
 *
 * Needs no WordPress. Exits non-zero when any case fails.
 *
 * @package UxStudio
 */

// phpcs:disable

define( 'ABSPATH', __DIR__ . '/' );

require __DIR__ . '/../includes/Modules/AiMarkdown/HtmlToMarkdown.php';

use UxStudio\Modules\AiMarkdown\HtmlToMarkdown;

$ok = 0; $bad = 0;
$t = function ( string $name, string $html, string $expected ) use ( &$ok, &$bad ) {
	$got = HtmlToMarkdown::convert( $html );
	if ( $got === $expected ) { ++$ok; echo "PASS $name\n"; } else { ++$bad; echo "FAIL $name\n  expected " . json_encode( $expected ) . "\n  got      " . json_encode( $got ) . "\n"; }
};

// Output that was right before stays the same.
$t( 'paragraphs', "<p>One</p>\n<p>Two</p>", "One\n\nTwo" );
$t( 'classic editor line breaks', "One line\nsecond line\n\nNew paragraph", "One line\nsecond line\n\nNew paragraph" );
$t( 'heading and bold/italic', "<h2>Title</h2>\n<p><strong>b</strong> and <em>i</em></p>", "## Title\n\n**b** and *i*" );
$t( 'br', 'a<br>b<br />c', "a\nb\nc" );
$t( 'block comments', "<!-- wp:paragraph -->\n<p>x</p>\n<!-- /wp:paragraph -->", 'x' );
$t( 'script and style dropped', '<style>a{}</style><p>x</p><script>var a = "</p>";</script>', 'x' );

// Lists.
$t( 'list is tight', "<ul>\n<li>a</li>\n<li>b</li>\n</ul>", "- a\n- b" );
$t( 'ordered list', '<ol start="3"><li>a</li><li>b</li></ol>', "3. a\n4. b" );
$t( 'nested list', "<ul>\n\t<li>a\n\t\t<ul>\n\t\t\t<li>b</li>\n\t\t</ul>\n\t</li>\n\t<li>c</li>\n</ul>", "- a\n  - b\n- c" );
$t( 'nested ordered', '<ol><li>a<ol><li>b</li></ol></li></ol>', "1. a\n   1. b" );
$t( 'list without end tags', '<ul><li>a<li>b</ul>', "- a\n- b" );
$t( 'list inside list without li', '<ul><li>a</li><ul><li>b</li></ul></ul>', "- a\n  - b" );

// Links and images.
$t( 'link', '<p>See <a href="https://e.test/a">this page</a>.</p>', 'See [this page](https://e.test/a).' );
$t( 'link spaces and parentheses', '<a href="/a b(1)">x</a>', '[x](/a%20b%281%29)' );
$t( 'anchor and javascript links keep text', '<a href="#x">a</a> <a href="javascript:alert(1)">b</a>', 'a b' );
$t( 'link with space inside', 'a<a href="/x"> b </a>c', 'a [b](/x) c' );
$t( 'entity in href', '<a href="/?a=1&amp;b=2">x</a>', '[x](/?a=1&b=2)' );
$t( 'image', '<img src="/i.jpg" alt="A [dog]">', '![A \\[dog\\]](/i.jpg)' );
$t( 'lazy image', '<img src="data:image/gif;base64,AA" data-src="/i.jpg">', '![](/i.jpg)' );
$t( 'linked image', '<a href="/p"><img src="/i.jpg" alt="x" data-x="a>b"></a>', '[![x](/i.jpg)](/p)' );
$t( 'img is not italic', '<p><img src="/i.jpg" alt="x"> and <i>y</i></p>', '![x](/i.jpg) and *y*' );
$t( 'iframe is not italic', '<iframe src="/v"></iframe><i>y</i>', '*y*' );
$t( 'br and blockquote are not bold', '<blockquote>q<br><b>x</b></blockquote>', "> q\n> **x**" );
$t( 'empty icon leaves nothing', '<i class="fa"></i> text', 'text' );
$t( 'nested same emphasis', '<strong><b>x</b></strong>', '**x**' );
$t( 'emphasis keeps spaces outside', 'a<strong> b </strong>c', 'a **b** c' );

// Code.
$t( 'inline code keeps tags as text', '<p>Use <code>&lt;div&gt;</code></p>', 'Use `<div>`' );
$t( 'inline code with backtick', '<code>a`b</code>', '``a`b``' );
$t( 'pre keeps whitespace and blank lines', "<pre class=\"wp-block-code\"><code class=\"language-php\">if ( \$a ) {\n\n\t  **x**;\n}\n</code></pre>", "```php\nif ( \$a ) {\n\n\t  **x**;\n}\n```" );
$t( 'pre inside list', "<ul><li>a<pre>x\ny</pre></li></ul>", "- a\n\n  ```\n  x\n  y\n  ```" );
$t( 'pre inside quote', "<blockquote><pre>x\ny</pre></blockquote>", "> ```\n> x\n> y\n> ```" );

// Tables.
$t( 'table', '<table><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td>1|2</td><td><strong>3</strong></td></tr></tbody></table>', "| A | B |\n| --- | --- |\n| 1\\|2 | **3** |" );
$t( 'table colspan and caption', '<table><caption>C</caption><tr><td colspan="2">x</td></tr><tr><td>a</td><td>b</td></tr></table>', "C\n\n| x |  |\n| --- | --- |\n| a | b |" );
$t( 'one column table is layout', '<table><tr><td><p>a</p></td></tr><tr><td>b</td></tr></table>', "a\n\nb" );

// Entities, blocks, broken markup.
$t( 'entities', '<p>A &amp; B &apos;c&apos; &hellip; &lt;tag&gt;</p>', "A & B 'c' … <tag>" );
$t( 'divs do not glue words', '<div>a</div><div>b</div>', "a\n\nb" );
$t( 'nbsp paragraph is empty', '<p>a</p><p>&nbsp;</p><p>b</p>', "a\n\nb" );
$t( 'quoted > in attribute', '<p title="a > b">x</p>', 'x' );
$t( 'lone less-than', 'a < b and 2<3', 'a < b and 2<3' );
$t( 'unbalanced quote', '<a href="x>text</a> after', 'text after' );
$t( 'stray closing tags', 'a</div></p></b>b', 'ab' );
$t( 'unclosed script', 'a<script>x', 'a' );
$t( 'control characters removed', "a\x00b\x01c", 'abc' );
$t( 'hr', '<p>a</p><hr><p>b</p>', "a\n\n---\n\nb" );

// Hostile input must finish quickly (no catastrophic backtracking, bounded depth).
$hostile = array(
	'unclosed tags' => str_repeat( '<strong><em><li>', 5000 ) . 'x',
	'open brackets' => str_repeat( '<', 100000 ),
	'open quotes'   => str_repeat( '<a "', 20000 ),
	'deep nesting'  => str_repeat( '<div>', 20000 ) . 'x',
	'huge heading'  => '<h1>' . str_repeat( 'a ', 100000 ),
);
foreach ( $hostile as $name => $html ) {
	$start = microtime( true );
	$out   = HtmlToMarkdown::convert( $html );
	$time  = microtime( true ) - $start;
	if ( $time < 5 && preg_last_error() === PREG_NO_ERROR ) { ++$ok; echo "PASS hostile: $name\n"; } else { ++$bad; echo "FAIL hostile: $name " . round( $time, 2 ) . " s " . preg_last_error_msg() . "\n"; }
}

echo "\n$ok passed, $bad failed\n";
exit( $bad ? 1 : 0 );
