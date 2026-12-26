<?php
/**
 * Schema templates: saving, compiling and display conditions.
 * Needs no WordPress: php tests/seo-schema-conditions.php
 *
 * @package UxStudio
 */

// phpcs:disable
require __DIR__ . '/fixtures/seo-schema-stubs.php';

use UxStudio\Seo\Context;
use UxStudio\Seo\Schema\Graph;
use UxStudio\Seo\Schema\Templates;

seed();
$GLOBALS['t']['posts'][20] = new WP_Post( array( 'ID' => 20, 'post_type' => 'page', 'post_title' => 'About' ) );

$m = static fn ( array $include, array $exclude, Context $c ): bool => Templates::matches( array( 'include' => $include, 'exclude' => $exclude ), $c );
$r = static fn ( string $type, string $value = '' ): array => array( 'type' => $type, 'value' => $value );
$post = Context::for_post( 10 );
$page = Context::for_post( 20 );
$term = Context::for_term( 5 );
$arch = Context::for_archive( 'book' );

check( 'all', $m( array( $r( 'all' ) ), array(), $post ) );
check( 'empty include matches nothing', ! $m( array(), array(), $post ) );
check( 'post type', $m( array( $r( 'post_type', 'post' ) ), array(), $post ) && ! $m( array( $r( 'post_type', 'post' ) ), array(), $page ) );
check( 'singular', $m( array( $r( 'singular' ) ), array(), $page ) && ! $m( array( $r( 'singular' ) ), array(), $term ) );
check( 'single object', $m( array( $r( 'post', '20' ) ), array(), $page ) && ! $m( array( $r( 'post', '20' ) ), array(), $post ) );
check( 'exclude wins', ! $m( array( $r( 'all' ) ), array( $r( 'post', '10' ) ), $post ) );
check( 'term: archive and content', $m( array( $r( 'term', '5' ) ), array(), $term ) && $m( array( $r( 'term', '5' ) ), array(), $post ) && ! $m( array( $r( 'term', '5' ) ), array(), $page ) );
check( 'taxonomy', $m( array( $r( 'taxonomy', 'category' ) ), array(), $term ) && $m( array( $r( 'taxonomy', 'category' ) ), array(), $post ) && ! $m( array( $r( 'taxonomy', 'category' ) ), array(), $page ) );
check( 'archive of a type', $m( array( $r( 'archive', 'book' ) ), array(), $arch ) && ! $m( array( $r( 'archive', 'post' ) ), array(), $arch ) );
check( 'any archive', $m( array( $r( 'archive' ) ), array(), $term ) && ! $m( array( $r( 'archive' ) ), array(), $post ) );
check( 'home', $m( array( $r( 'home' ) ), array(), new Context( 'home' ) ) && ! $m( array( $r( 'home' ) ), array(), $post ) );
check( 'unknown rule', ! $m( array( $r( 'nonsense' ) ), array(), $post ) );

$saved = Templates::save( array( 'name' => 'Service on posts', 'type' => 'Service', 'data' => array( 'serviceType' => '<b>Repair</b>' ), 'include' => array( $r( 'post_type', 'post' ), $r( 'bad', 'x' ), $r( 'post' ) ), 'exclude' => array( $r( 'term', '6' ) ) ) );
check( 'saved', is_array( $saved ) && '' !== $saved['id'] );
is_same( 'invalid rules dropped', 1, count( $saved['include'] ) );
is_same( 'data cleaned', 'Repair', $saved['data']['serviceType'] );
is_same( 'term taxonomy remembered', 'category', $saved['exclude'][0]['taxonomy'] );
is_same( 'compiled and autoloaded', array( true, 1 ), array( $GLOBALS['t']['autoload'][ Templates::COMPILED ], count( Templates::compiled( 'templates' ) ) ) );
is_same( 'template list not autoloaded', false, $GLOBALS['t']['autoload'][ Templates::OPTION ] );
is_same( 'excluded by term of the post', 0, count( Templates::matching( $post ) ) );

$saved['exclude'] = array();
Templates::save( $saved );
is_same( 'update keeps one', 1, count( Templates::all() ) );
$queries = count( $GLOBALS['wpdb']->log );
is_same( 'matches', 1, count( Templates::matching( $post ) ) );
is_same( 'no query', $queries, count( $GLOBALS['wpdb']->log ) );
$types = array_column( Graph::build( $post ), '@type' );
check( 'template in the graph instead of the default', in_array( 'Service', $types, true ) && ! in_array( 'BlogPosting', $types, true ), $types );

$saved['enabled'] = false;
Templates::save( $saved );
is_same( 'disabled is not compiled', 0, count( Templates::compiled( 'templates' ) ) );

$big = Templates::save( array( 'type' => 'Service', 'data' => array( 'description' => str_repeat( 'x', 5000 ) ), 'include' => array( $r( 'all' ) ) ) );
check( 'too large is refused', is_wp_error( $big ) );
is_same( 'refused one not stored', 1, count( Templates::all() ) );
check( 'type required', is_wp_error( Templates::save( array( 'type' => '<>' ) ) ) );
check( 'delete', Templates::delete( $saved['id'] ) && ! Templates::delete( 'nothing' ) );
is_same( 'gone', 0, count( Templates::all() ) );

done();
