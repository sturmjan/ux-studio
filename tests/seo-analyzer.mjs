// Test only (Node 22.15+): `node tests/seo-analyzer.mjs`
// SEO analyzer and suggestions (packages/seo-analyzer) against the shared JSON fixtures.
import './helpers/seo-ts.mjs';
import { readFileSync, readdirSync } from 'node:fs';

const root = new URL( '../packages/seo-analyzer/', import.meta.url );
const { analyze, suggestTitles, suggestDescriptions, scoreSuggestion, messages, parseHtml, stems, textWidth, TESTS } = await import( new URL( 'src/index.ts', root ).href );

let failures = 0;
let passes = 0;
function check( name, ok, detail = '' ) {
	if ( ok ) { passes++; return; }
	failures++;
	console.log( 'FAIL ' + name + ( detail ? ' => ' + detail : '' ) );
}

const placeholders = ( text ) => ( text.match( /\{\w+\}/g ) ?? [] ).sort().join();
const used = new Set();

// Fixtures.
const files = readdirSync( new URL( 'fixtures/', root ) ).filter( ( f ) => f.endsWith( '.json' ) );
check( 'at least 25 fixtures', files.length >= 25, String( files.length ) );
check( 'at least half of them Czech', files.filter( ( f ) => /-cs-/.test( f ) ).length * 2 >= files.length );
for ( const file of files ) {
	const fixture = JSON.parse( readFileSync( new URL( 'fixtures/' + file, root ), 'utf8' ) );
	const result = analyze( fixture.input, fixture.options );
	const byId = Object.fromEntries( result.tests.map( ( t ) => [ t.id, t ] ) );
	for ( const [ id, status ] of Object.entries( fixture.expect ) ) {
		check( file + ' ' + id, byId[ id ]?.status === status, 'got ' + ( byId[ id ]?.status ?? 'not run' ) + ', expected ' + status );
	}
	if ( fixture.minScore !== undefined ) { check( file + ' min score', result.score >= fixture.minScore, String( result.score ) ); }
	if ( fixture.maxScore !== undefined ) { check( file + ' max score', result.score <= fixture.maxScore, String( result.score ) ); }
	check( file + ' score range', Number.isInteger( result.score ) && result.score >= 0 && result.score <= 100 );
	for ( const t of result.tests ) {
		used.add( t.message );
		const text = messages[ t.message ];
		check( file + ' message ' + t.message, Boolean( text ) );
		for ( const name of ( text ?? '' ).match( /(?<=\{)\w+(?=\})/g ) ?? [] ) {
			check( file + ' param ' + t.message + ' ' + name, t.params[ name ] !== undefined );
		}
		check( file + ' points ' + t.id, t.points <= t.max && ( t.status !== 'na' || t.max === 0 ) );
	}
}

// Object types.
const ids = ( type ) => analyze( { type, title: '', description: '', url: '', content: '', keywords: [] } ).tests.map( ( t ) => t.id );
check( 'product has product tests', ids( 'product' ).includes( 'product_schema' ) && ! ids( 'post' ).includes( 'product_schema' ) );
check( 'page has no sentiment', ! ids( 'page' ).includes( 'title_sentiment' ) && ids( 'post' ).includes( 'title_sentiment' ) );
check( 'user has no link tests', ! ids( 'user' ).includes( 'internal_links' ) );
check( 'post runs all but product tests', ids( 'post' ).length === Object.keys( TESTS ).length - 2 );
check( 'disabled test is left out', ! analyze( { type: 'post', title: '', description: '', url: '', content: '', keywords: [] }, { disabled: [ 'toc' ] } ).tests.some( ( t ) => t.id === 'toc' ) );

// Stemmer pairs that must and must not meet.
const meet = ( a, b, lang = 'cs' ) => stems( a, lang ).some( ( s ) => stems( b, lang ).includes( s ) );
for ( const [ a, b ] of [ [ 'chalupa', 'chalupami' ], [ 'pobyt', 'pobytů' ], [ 'ubytování', 'ubytováním' ], [ 'dům', 'domu' ], [ 'kniha', 'knize' ], [ 'firma', 'firem' ], [ 'program', 'programu' ], [ 'levný', 'levného' ], [ 'hotel', 'hotelech' ], [ 'pes', 'pes' ] ] ) {
	check( 'stems meet ' + a + ' ' + b, meet( a, b ) );
}
for ( const [ a, b ] of [ [ 'chata', 'chalupa' ], [ 'pobyt', 'pohyb' ], [ 'práce', 'prach' ], [ 'hory', 'hotel' ], [ 'les', 'lev' ], [ 'sauna', 'sleva' ] ] ) {
	check( 'stems differ ' + a + ' ' + b, ! meet( a, b ) );
}

// Parser.
const parsed = parseHtml( '<h2>A &amp; B</h2><p>x <a href="/a?b=1&amp;c=2" rel="NOFOLLOW">link</a></p><ul><li>item</li></ul>' );
check( 'subheading decoded', parsed.subheadings[ 0 ] === 'A & B' );
check( 'link attributes', parsed.links[ 0 ].href === '/a?b=1&c=2' && parsed.links[ 0 ].rel === 'nofollow' );
check( 'list item is not a paragraph', parsed.paragraphs.length === 1 );
check( 'huge numeric entity does not throw', parseHtml( '<p>&#99999999;</p>' ).paragraphs.length <= 1 );

// Speed: 200 kB, also hostile input.
const big = ( unit ) => unit.repeat( Math.ceil( 200000 / unit.length ) );
const input = ( content ) => ( { type: 'post', locale: 'cs', title: 'Horské chalupy', description: 'Popis', url: '/a/', keywords: [ 'horské chalupy', 'sauna' ], content } );
analyze( input( big( '<p>zahřátí</p>' ) ) );
for ( const [ name, content ] of [
	[ 'article', big( '<h2>Horské chalupy</h2><p>Okolní krajina nabízí <a href="/x">mnoho</a> možností k procházkám a odpočinku.</p><img src="a.jpg" alt="chalupa">' ) ],
	[ 'many <', big( '<' ) ], [ 'unclosed tags', big( '<a ' ) ], [ 'unclosed quotes', big( '<a x="' ) ], [ 'unclosed comments', big( '<!--' ) ],
	[ 'unclosed scripts', big( '<script>' ) ], [ 'brackets', big( '[a ' ) ], [ 'ampersands', big( '&#' ) ], [ 'deep divs', big( '<div>x' ) ],
	[ 'dashes', big( '- ' ) ], [ 'one word', big( 'a' ) ], [ 'spaces', big( ' \n' ) ],
] ) {
	// Best of several runs: the test machine may be busy.
	let best = Infinity;
	for ( let i = 0; i < 25 && ( i < 3 || best >= 100 ); i++ ) {
		const start = performance.now();
		analyze( input( content ) );
		best = Math.min( best, performance.now() - start );
	}
	console.log( 'time ' + name + ': ' + best.toFixed( 1 ) + ' ms' );
	// Goal is 100 ms; the limit is loose because a busy machine is several times slower, quadratic code takes seconds.
	check( '200 kB in linear time: ' + name, best < 500, best.toFixed( 1 ) + ' ms' );
}

// Suggestions.
const source = {
	type: 'post', locale: 'cs', keyword: 'horské chalupy', title: 'Kam vyrazit na dovolenou s celou rodinou a psem letos v zimě i v létě bez starostí',
	siteName: 'Pobyty', content: '<p>Horské chalupy nabízejí klid a soukromí. Vybrat si můžete z několika lokalit.</p><p>Rezervace je jednoduchá a rychlá pro každého.</p>',
};
const titles = suggestTitles( source );
const descriptions = suggestDescriptions( source );
check( 'title variants', titles.length >= 4, String( titles.length ) );
check( 'description variants', descriptions.length >= 2, String( descriptions.length ) );
const allowed = JSON.stringify( source );
for ( const s of [ ...titles, ...descriptions ] ) {
	used.add( s.reason );
	check( 'reason text ' + s.reason, Boolean( messages[ s.reason ] ) );
	check( 'no invented number: ' + s.text, ( s.text.match( /\d+/g ) ?? [] ).every( ( n ) => allowed.includes( n ) ) );
	check( 'no dash punctuation: ' + s.text, ! /[–—]/.test( s.text ) );
	check( 'score and width', s.score >= 0 && s.score <= 100 && s.width > 0 );
}
check( 'descriptions fit', descriptions.every( ( d ) => d.width <= 920 ) );
check( 'shortened title fits', titles.some( ( t ) => t.reason === 'suggest.reason.shortened' && t.width <= 580 ) );
check( 'sorted by score', titles.every( ( t, i ) => i === 0 || titles[ i - 1 ].score >= t.score ) );
check( 'no year unless passed', ! titles.some( ( t ) => t.reason === 'suggest.reason.year' ) );
const extra = suggestTitles( { ...source, title: 'Dovolená', year: 2031, location: 'Šumava', itemCount: 3 } );
check( 'year only when passed', extra.some( ( t ) => t.text.includes( '(2031)' ) ) );
check( 'location', extra.some( ( t ) => t.text.includes( 'Šumava' ) ) );
check( 'Czech plural', extra.some( ( t ) => t.text.endsWith( ': 3 tipy' ) ) );
check( 'no content, no description', suggestDescriptions( { title: 'X', keyword: 'y' } ).length === 0 );
check( 'empty input', suggestTitles( { title: '' } ).length === 0 );
check( 'title width', textWidth( 'iiii', 20 ) < textWidth( 'WWWW', 20 ) );
for ( const [ kind, list ] of [ [ 'title', titles ], [ 'description', descriptions ] ] ) {
	check( 'the same score for any text: ' + kind, list.every( ( s ) => scoreSuggestion( kind, s.text, source ) === s.score ) );
}
check( 'keyword raises the score', scoreSuggestion( 'title', source.keyword + ' na Šumavě', source ) > scoreSuggestion( 'title', 'Něco jiného na Šumavě', source ) );

// Czech dictionary.
const dictionary = JSON.parse( readFileSync( new URL( '../docs/i18n/cs-pkg-seo-analyzer.json', import.meta.url ), 'utf8' ) );
const english = Object.values( messages );
try {
	const { defaultLabels } = await import( '../packages/seo-preview/src/labels.ts' );
	english.push( ...Object.values( defaultLabels ) );
} catch ( e ) {
	check( 'preview labels load', false, e.message );
}
for ( const text of english ) {
	check( 'translated: ' + text, typeof dictionary[ text ] === 'string' && dictionary[ text ].length > 0 );
	check( 'placeholders: ' + text, placeholders( text ) === placeholders( dictionary[ text ] ?? '' ) );
}
check( 'no stale translations', Object.keys( dictionary ).every( ( k ) => english.includes( k ) ), Object.keys( dictionary ).filter( ( k ) => ! english.includes( k ) ).join( ' | ' ) );

console.log( passes + ' passed, ' + failures + ' failed, ' + files.length + ' fixtures' );
if ( failures ) { process.exit( 1 ); }
console.log( 'OK' );
