// State and logic of the SEO panel. node tests/seo-editor-state.mjs (Node 22.15+)
import assert from 'node:assert/strict';
import './helpers/seo-ts.mjs';

const { createStore, subtractPatch } = await import( '../src/seo-editor/store.ts' );
const logic = await import( '../src/seo-editor/logic.ts' );

let ran = 0;
const test = ( name, fn ) => {
	try {
		fn();
		ran++;
	} catch ( e ) {
		console.error( 'FAIL ' + name );
		throw e;
	}
};

test( 'preview route, width states and unverified values', () => {
	assert.equal( logic.schemaPreviewPath( 'post', 12 ), 'seo/schema/preview/post/12' );
	assert.equal( logic.schemaPreviewPath( 'term', 0 ), null );
	assert.deepEqual( [ 0, 298, 500, 581 ].map( ( w ) => logic.widthState( w, 580 ) ), [ 'empty', 'short', 'good', 'long' ] );
	assert.deepEqual( logic.unverifiedValues( [ { type: 'price', value: '990 Kč' }, { type: 'too_long', value: '70/60' } ] ), [ '990 Kč' ] );
	assert.deepEqual( logic.unverifiedValues( [] ), [] );
	assert.deepEqual( logic.unverifiedValues( undefined ), [] );
} );

test( 'only changes are sent', () => {
	const store = createStore( { title: 'Old', robots: { index: false } } );
	assert.deepEqual( store.patch(), {} );
	store.set( 'title', 'New' );
	store.set( 'og.title', 'Social' );
	assert.deepEqual( store.patch(), { title: 'New', og: { title: 'Social' } } );
	assert.equal( store.values().robots.index, false );
	assert.equal( store.values().og.description, '' );
} );

test( 'back to the stored value is no change', () => {
	const store = createStore( { title: 'Old' } );
	store.set( 'title', 'New' );
	store.set( 'title', 'Old' );
	store.set( 'description', 'x' );
	store.set( 'description', '' );
	assert.deepEqual( store.patch(), {} );
	assert.equal( store.dirty(), false );
} );

test( 'empty means inherit', () => {
	const store = createStore( { title: 'Old', primary: { category: 3 } } );
	store.set( 'title', '' );
	store.set( 'primary.category', null );
	assert.deepEqual( store.patch(), { title: null, primary: { category: null } } );
	assert.equal( store.values().title, '' );
	assert.deepEqual( store.values().primary, {} );
} );

test( 'undo and source', () => {
	const store = createStore( { title: 'Old' } );
	store.set( 'title', 'Suggested', 'rule' );
	assert.equal( store.patch()._source, 'rule' );
	store.set( 'title', 'Typed' );
	assert.equal( store.patch()._source, undefined );
	store.undo( 'title' );
	assert.equal( store.values().title, 'Suggested' );
	store.undo( 'title' );
	assert.equal( store.values().title, 'Old' );
	assert.equal( store.canUndo( 'title' ), false );
	assert.deepEqual( store.patch(), {} );
} );

test( 'score alone is not dirty', () => {
	const store = createStore( {} );
	store.set( 'score', 70 );
	assert.equal( store.dirty(), false );
	assert.deepEqual( store.patch(), { score: 70 } );
} );

test( 'a finished save keeps what was typed meanwhile', () => {
	const store = createStore( {} );
	store.set( 'title', 'A' );
	store.set( 'og.title', 'B' );
	const sent = structuredClone( store.patch() );
	store.set( 'title', 'A2' );
	store.saved( sent );
	assert.deepEqual( store.patch(), { title: 'A2' } );
	assert.equal( store.values().og.title, 'B' );
	assert.deepEqual( subtractPatch( { robots: { index: true, follow: false } }, { robots: { index: true } } ), { robots: { follow: false } } );
} );

test( 'variables like the server', () => {
	const values = { title: 'Chata', sitename: 'Web', page: '', category: '' };
	assert.equal( logic.replaceVariables( '%title% %page% %sep% %sitename%', values, '-' ).text, 'Chata - Web' );
	assert.equal( logic.replaceVariables( '%category% %sep% %sitename%', values, '|' ).text, 'Web' );
	assert.equal( logic.replaceVariables( '%title% %sep% %category%', values, '-' ).text, 'Chata' );
	assert.equal( logic.replaceVariables( 'Sleva 50% na %title%', values, '-' ).text, 'Sleva 50% na Chata' );
	const unknown = logic.replaceVariables( '%title% %sep% %customfield(price)%', values, '-' );
	assert.deepEqual( unknown.unknown, [ 'customfield' ] );
	assert.equal( unknown.text, 'Chata - %customfield(price)%' );
} );

const snapshot = {
	title: 'Horská chata', content: '<!-- wp:paragraph --><p>První &amp; druhá věta.</p><!-- /wp:paragraph --><img src="https://x.test/a.jpg">',
	excerpt: '', slug: '', url: 'https://x.test/?p=1', urlPattern: 'https://x.test/blog/%postname%/', date: '', featured: 0, extra: '', commentsOpen: false,
	terms: [ { taxonomy: 'category', label: 'Rubrika', restBase: 'categories', hierarchical: true, items: [ { id: 1, name: 'Hory' }, { id: 2, name: 'Tipy' } ] } ],
};

test( 'live values', () => {
	const values = logic.variableValues( { sitename: 'Web' }, snapshot, { keywords: [ 'chata' ], primary: { category: 2 } } );
	assert.equal( values.excerpt, 'První & druhá věta.' );
	assert.equal( values.excerpt_only, '' );
	assert.equal( values.category, 'Tipy' );
	assert.equal( values.categories, 'Hory, Tipy' );
	assert.equal( logic.liveUrl( snapshot, '' ), 'https://x.test/blog/horska-chata/' );
	assert.equal( logic.liveUrl( { ...snapshot, slug: 'moje' }, '' ), 'https://x.test/blog/moje/' );
	assert.equal( logic.primaryTermName( snapshot, {} ), 'Hory' );
	assert.ok( logic.shorten( 'slovo '.repeat( 60 ) ).length <= 156 );
} );

test( 'image order and reason', () => {
	const image = ( url ) => ( { url, width: 1, height: 1 } );
	const none = { own: null, featured: null, term: null, template: null, fallback: null };
	assert.equal( logic.chooseImage( { ...none, own: image( 'o' ), featured: image( 'f' ) }, '' ).source, 'own' );
	assert.equal( logic.chooseImage( { ...none, fallback: image( 'd' ) }, snapshot.content ).source, 'default' );
	assert.equal( logic.chooseImage( none, snapshot.content ).source, 'content' );
	assert.equal( logic.chooseImage( none, '' ).source, 'none' );
} );

test( 'rich result data from the graph', () => {
	const rich = logic.richFromGraph( { '@graph': [
		{ '@type': 'FAQPage', mainEntity: [ { name: 'Q', acceptedAnswer: { text: 'A' } } ] },
		{ '@type': 'Product', offers: { price: '10', priceCurrency: 'CZK', availability: 'https://schema.org/InStock' }, aggregateRating: { ratingValue: '4.5', reviewCount: 3 } },
	] } );
	assert.deepEqual( rich.faq, [ { question: 'Q', answer: 'A' } ] );
	assert.deepEqual( rich.product, { price: '10 CZK', availability: 'in_stock' } );
	assert.equal( rich.rating.value, 4.5 );
	assert.deepEqual( logic.richFromGraph( null ), {} );
} );

test( 'CSV cells cannot be formulas', () => {
	assert.equal( logic.csvCell( '=1+1' ), `"'=1+1"` );
	assert.equal( logic.csvCell( 'a "b"' ), '"a ""b"""' );
	assert.equal( logic.csvCell( -5 ), '"-5"' );
} );

console.log( `OK ${ ran } groups` );
