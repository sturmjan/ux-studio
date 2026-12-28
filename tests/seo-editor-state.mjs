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

test( 'term and profile variables follow the typing', () => {
	const known = { term: 'Old', term_description: 'Old', category: 'Old', tag: '', name: 'Old', user_description: 'Old' };
	const typed = { ...snapshot, title: 'Nová', content: '<p>Popis <b>rubriky</b></p>', terms: [] };
	const values = { keywords: [], primary: {} };
	const term = logic.variableValues( known, typed, values, { type: 'term', subtype: 'category' } );
	assert.deepEqual( [ term.term, term.term_description, term.category, term.tag ], [ 'Nová', 'Popis rubriky', 'Nová', '' ] );
	const user = logic.variableValues( known, typed, values, { type: 'user', subtype: '' } );
	assert.deepEqual( [ user.name, user.user_description, user.term ], [ 'Nová', 'Popis rubriky', 'Old' ] );
	// On a post these are the author and nothing, both known to the server only.
	assert.equal( logic.variableValues( known, typed, values ).name, 'Old' );
} );

test( 'preview falls back like Seo\\Resolver', () => {
	const empty = { title: '', description: '', og: { title: '', description: '' }, x: { title: '', description: '', use_og: true } };
	const templates = { title: '%none%', defaultTitle: 'default title', description: '', ogTitle: '%none%', ogDescription: '%none%' };
	const resolve = ( template, isTitle ) => ( '%none%' === template ? '' : isTitle ? logic.capitalizeWords( template ) : template );
	const texts = logic.sharingTexts( empty, templates, resolve, 'the excerpt' );
	assert.deepEqual( texts, { title: 'Default Title', description: '', ogTitle: 'Default Title', ogDescription: 'the excerpt', xTitle: 'Default Title', xDescription: 'the excerpt' } );
	const own = logic.sharingTexts(
		{ title: '%none%', description: 'own text', og: { title: 'social title', description: '' }, x: { title: 'for x', description: '', use_og: false } },
		{ ...templates, title: 'template title', ogDescription: '' }, resolve, 'the excerpt'
	);
	assert.deepEqual( [ own.title, own.ogTitle, own.ogDescription, own.xTitle, own.xDescription ], [ 'Template Title', 'social title', 'own text', 'for x', 'own text' ] );
	assert.ok( logic.textTemplates( empty, templates ).includes( 'default title' ) );
} );

const pure = await import( '../src/modules/seo/pure.ts' );

test( 'bulk drafts: batches, only sent and unchanged rows are dropped', () => {
	assert.deepEqual( pure.chunks( Array.from( { length: 250 }, ( _, i ) => i ), 100 ).map( ( c ) => c.length ), [ 100, 100, 50 ] );
	const sent = { 'post:1': { title: 'a' }, 'post:2': { title: 'b', description: 'c' } };
	const now = { 'post:1': { title: 'a' }, 'post:2': { title: 'b', description: 'typed meanwhile' }, 'term:1': { title: 'new' } };
	assert.deepEqual( pure.removeSent( now, sent ), { 'post:2': { description: 'typed meanwhile' }, 'term:1': { title: 'new' } } );
} );

test( 'bulk review: unticked rows stay out, other pages keep their choices', () => {
	const items = [ { id: 1, flags: [] }, { id: 2, flags: [] }, { id: 3, flags: [ {} ] } ];
	assert.deepEqual( pure.cleanSelection( items, { 2: false, 3: true } ), [ 1 ] );
	assert.deepEqual( pure.forgetDecided( { ticked: { 1: true, 60: false }, edits: { 1: 'x', 60: 'y' } }, [ 1 ] ), { ticked: { 60: false }, edits: { 60: 'y' } } );
} );

test( 'own schema properties never lose a value to an equal name', () => {
	assert.equal( pure.fromPairs( [ [ 'price', '1' ], [ 'price', '2' ] ] ), null );
	assert.deepEqual( pure.fromPairs( [ [ 'price', '1' ], [ 'price2', '2' ] ] ), { price: '1', price2: '2' } );
} );

// The hosts, against a stand-in for the editor and for Elementor.
const listeners = {};
const calls = [];
globalThis.window = {
	setTimeout: () => 0,
	clearTimeout: () => {},
	setInterval: ( run ) => {
		listeners.tick = run;
		return 1;
	},
	clearInterval: () => {},
	addEventListener: ( name, run ) => {
		listeners[ name ] = run;
	},
};
const { blockHost, elementorHost } = await import( '../src/seo-editor/hosts.ts' );

test( 'block editor: no undo step, saved means what the editor really sent', () => {
	let edits = {};
	let saving = false;
	let notify = () => {};
	window.wp = { data: {
		select: () => ( {
			isSavingPost: () => saving,
			isAutosavingPost: () => false,
			didPostSaveRequestSucceed: () => true,
			getEditedPostAttribute: ( name ) => edits[ name ],
		} ),
		dispatch: () => ( { editPost: ( next, options ) => {
			edits = { ...edits, ...next };
			calls.push( options );
		} } ),
		subscribe: ( run ) => {
			notify = run;
		},
	} };
	const host = blockHost( { object: { terms: [] } } );
	const stored = [];
	host.watch( () => {}, ( sent ) => stored.push( sent ) );
	host.commit( { title: 'New' } );
	assert.deepEqual( calls, [ { undoIgnore: true } ] );
	// The editor lost the edit: nothing may be marked as saved.
	edits = {};
	saving = true;
	notify();
	saving = false;
	notify();
	assert.deepEqual( stored, [ {} ] );
} );

test( 'Elementor: a SEO change enables saving and warns on leaving, an autosave does not publish it', () => {
	const flags = [];
	const on = {};
	window.$e = { internal: ( command, args ) => flags.push( [ command, args.status ] ) };
	window.elementor = { saver: { on: ( name, run ) => {
		on[ name ] = run;
	} } };
	const requests = [];
	window.uxStudioSeoEditor = { restUrl: 'x', nonce: 'n' };
	globalThis.fetch = ( url ) => {
		requests.push( url );
		return Promise.resolve( { ok: true, json: () => Promise.resolve( { data: {} } ) } );
	};
	const host = elementorHost( { id: 5, object: {} }, () => {} );
	host.watch( () => {}, () => {} );
	listeners.tick();
	const leaving = () => {
		let warned = false;
		listeners.beforeunload( { preventDefault: () => {
			warned = true;
		} } );
		return warned;
	};
	host.commit( { score: 50 } );
	assert.equal( flags.length, 0 );
	assert.equal( leaving(), false );
	host.commit( { title: 'A', score: 50 } );
	host.commit( { title: 'A', score: 60 } );
	assert.deepEqual( flags, [ [ 'document/save/set-is-modified', true ] ] );
	assert.equal( leaving(), true );
	on[ 'before:save' ]( { status: 'autosave' } );
	on[ 'after:save' ]();
	assert.equal( requests.length, 0 );
	on[ 'before:save' ]( { status: 'publish' } );
	on[ 'after:save' ]();
	assert.equal( requests.length, 1 );
} );

{
	// A failed save is reported, keeps the changes and turns the button of the builder back on.
	const flags = [];
	const reports = [];
	const stored = [];
	let ok = false;
	window.$e = { internal: ( command, args ) => flags.push( args.status ) };
	globalThis.fetch = () => Promise.resolve( { ok, status: 500, json: () => Promise.resolve( ok ? { data: {} } : { message: 'Down' } ) } );
	const host = elementorHost( { id: 5, object: {} }, ( status ) => reports.push( status ) );
	host.watch( () => {}, ( sent ) => stored.push( sent ) );
	host.commit( { title: 'A' } );
	await host.save();
	ok = true;
	await host.save();
	const until = reports.length;
	const running = host.save();
	host.commit( { title: 'AB' } );
	await running;
	const typing = reports.slice( until );
	host.commit( {} );
	const undone = reports.at( -1 );
	test( 'Elementor: a failed save is not silent', () => {
		assert.deepEqual( reports.slice( 0, until ), [ 'edited', 'saving', { error: 'Down' }, 'saving', 'saved' ] );
		assert.deepEqual( typing, [ 'saving', 'edited', 'edited' ] );
		assert.equal( undone, 'edited' );
		assert.deepEqual( flags, [ true, true, true ] );
		assert.deepEqual( stored, [ { title: 'A' }, { title: 'A' } ] );
	} );
}

test( 'AI answers per field', () => {
	assert.deepEqual( [ 'title', 'description', 'og.title', 'x.description' ].map( logic.aiKind ), [ 'titles', 'descriptions', 'og', 'og' ] );
	assert.deepEqual( logic.aiTexts( [ { text: 'A', flags: [ { type: 'price', value: '9 Kč' } ] }, { text: 'A' } ], 'title' ), [ { text: 'A', missing: [ '9 Kč' ] } ] );
	const pairs = [ { title: 'T 9 Kč', description: 'D', flags: [ { type: 'price', value: '9 Kč' } ] } ];
	assert.deepEqual( logic.aiTexts( pairs, 'og.title' ), [ { text: 'T 9 Kč', missing: [ '9 Kč' ] } ] );
	assert.deepEqual( logic.aiTexts( pairs, 'x.description' ), [ { text: 'D', missing: [] } ] );
	assert.deepEqual( logic.aiTexts( undefined, 'title' ), [] );
} );

const { webImage } = await import( '../src/modules/seo/share.ts' );
test( 'network images: http addresses only', () => {
	assert.equal( webImage( 'https://scontent.example/a.jpg?x=1' ), 'https://scontent.example/a.jpg?x=1' );
	assert.equal( webImage( 'HTTP://a.test/b.png' ), 'HTTP://a.test/b.png' );
	for ( const bad of [ '', undefined, 'javascript:alert(1)', 'data:image/png;base64,AAAA', '//a.test/b.png', '/local.png', 'https://a.test/ b' ] ) {
		assert.equal( webImage( bad ), '' );
	}
} );

console.log( `OK ${ ran } groups` );
