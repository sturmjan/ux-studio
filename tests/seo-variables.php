<?php
/**
 * Template variables of the SEO module. Needs no WordPress: php tests/seo-variables.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-stubs.php';

use UxStudio\Seo\Context;
use UxStudio\Seo\Variables;

seed();
$post = Context::for_post( 10 );
$r    = static fn ( string $tpl, ?Context $c = null ): string => Variables::replace( $tpl, $c ?? $post );

is_same( 'basic', 'Hello world - Acme & Co', $r( '%title% %sep% %sitename%' ) );
is_same( 'case-insensitive and double percent', 'Hello world - We make things', $r( '%Title% %sep% %%sitedesc%%' ) );
is_same( 'literal percent stays', 'Sleva 50 % na vše', $r( 'Sleva 50 % na vše' ) );
is_same( 'literal percents around words', '50%-70% off 20%', $r( '50%-70% off 20%' ) );
is_same( 'unknown token removed', 'A B', $r( 'A %nonsense% B' ) );
is_same( 'unknown reported', array( 'nonsense' ), Variables::unknown( '%title% %nonsense% %sep% %date(Y)%' ) );
is_same( 'empty in the middle', 'Hello world - Acme & Co', $r( '%title% %sep% %wc_sku% %sep% %sitename%' ) );
is_same( 'empty at the start', 'Acme & Co', $r( '%term% %sep% %sitename%' ) );
is_same( 'empty at the end', 'Hello world', $r( '%title% | %term%' ) );
is_same( 'two empty in a row', 'Hello world - Acme & Co', $r( '%title% %sep% %term% %sep% %page% %sep% %sitename%' ) );
is_same( 'literal separator collapses', 'Hello world | Acme & Co', $r( '%title% | %term% - %sitename%' ) );
is_same( 'nothing empty: text untouched', '- Hello world -', $r( '- %title% -' ) );
is_same( 'value is never tidied', 'A - - B - Acme & Co', Variables::replace( '%title% %sep% %term% %sep% %sitename%', new Context( 'post', 11, 'post', 1, new WP_Post( array( 'ID' => 11, 'post_title' => 'A - - B' ) ) ) ) );
is_same( 'value containing a token is not expanded', '%sitename%', Variables::replace( '%title%', new Context( 'post', 12, 'post', 1, new WP_Post( array( 'ID' => 12, 'post_title' => '%sitename%' ) ) ) ) );

is_same( 'category and primary', 'News & more', $r( '%category%' ) );
\UxStudio\Seo\Meta::update( 'post', 10, array( 'primary' => array( 'category' => 6 ), 'keywords' => array( 'greeting', 'world' ) ) );
is_same( 'primary term wins', 'Offers', $r( '%category%' ) );
is_same( 'categories with arguments', 'News & more / Offers', $r( '%categories(separator= / )%' ) );
is_same( 'categories limit and exclude', 'Offers', $r( '%categories(limit=1&exclude=5)%' ) );
is_same( 'custom taxonomy', 'Offers', $r( '%customterm(category)%' ) );
is_same( 'keywords', 'greeting / greeting, world', $r( '%focuskw% / %keywords%' ) );
is_same( 'excerpt from content without shortcodes', 'First paragraph of the article. Second.', $r( '%excerpt%' ) );
is_same( 'manual excerpt only', '', $r( '%excerpt_only%' ) );
is_same( 'dates with format', '2026 / 04.2026', $r( '%date(Y)% / %modified(m.Y)%' ) );
is_same( 'current date parts', '2026 May 17', $r( '%currentyear% %currentmonth% %currentday%' ) );
is_same( 'author', 'Jane Doe 3', $r( '%name% %userid%' ) );
is_same( 'post type labels', 'Post Posts', $r( '%pt_single% %pt_plural%' ) );
is_same( 'url', 'https://example.test/10/', $r( '%url%' ) );
is_same( 'randomword is stable', $r( '%randomword(a|b|c)%' ), $r( '%randomword(a|b|c)%' ) );
update_post_meta( 10, 'price_note', 'from 5' );
update_post_meta( 10, '_secret', 'x' );
is_same( 'custom field, protected ones hidden', 'from 5', trim( $r( '%customfield(price_note)% %customfield(_secret)%' ) ) );
$protected = new Context( 'post', 13, 'post', 1, new WP_Post( array( 'ID' => 13, 'post_password' => 'x', 'post_content' => 'Secret text' ) ) );
is_same( 'no excerpt of protected content', '', Variables::replace( '%excerpt%', $protected ) );

$term = Context::for_term( 5 );
is_same( 'term', 'News & more | All the news | 4', $r( '%term% | %term_description% | %count%', $term ) );

$page2 = new Context( 'term', 5, 'category', 2, $GLOBALS['t']['terms'][5] );
$GLOBALS['wp_query'] = (object) array( 'max_num_pages' => 3 );
is_same( 'page variable', 'News & more - Page 2 of 3 - Acme & Co', $r( '%term% %page% %sep% %sitename%', $page2 ) );
is_same( 'page number and total', '2/3', $r( '%pagenumber%/%pagetotal%', $page2 ) );
is_same( 'search', 'shoes', $r( '%search_query%', new Context( 'search', 0, '', 1, null, array( 'search' => 'shoes' ) ) ) );
is_same( 'date archive', 'May 2026', $r( '%date%', new Context( 'date', 0, '', 1, null, array( 'year' => 2026, 'month' => 5 ) ) ) );

Variables::register( 'shout', static fn ( Context $c, string $args ): string => strtoupper( $args ), 'Shout' );
is_same( 'registered variable', 'HI', $r( '%shout(hi)%' ) );
check( 'listed', in_array( 'shout', array_column( Variables::list(), 'name' ), true ) );
foreach ( array_column( Variables::list(), 'name' ) as $name ) {
	check( "listed variable %{$name}% is implemented", array() === Variables::unknown( "%{$name}%" ) );
}
done();
