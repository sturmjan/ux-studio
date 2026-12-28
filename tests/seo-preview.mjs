// Test only (Node 22.15+): `node tests/seo-preview.mjs`
// Truncation, crop, warnings and server rendering of the preview components (packages/seo-preview).
import { withTsx } from './helpers/seo-ts.mjs';
import { readFileSync } from 'node:fs';

await withTsx();
const { createElement } = await import( 'react' );
const { renderToStaticMarkup } = await import( 'react-dom/server' );
const p = await import( new URL( '../packages/seo-preview/src/index.ts', import.meta.url ).href );

let failures = 0;
let passes = 0;
function check( name, ok, detail = '' ) {
	if ( ok ) { passes++; return; }
	failures++;
	console.log( 'FAIL ' + name + ( detail ? ' => ' + detail : '' ) );
}
const near = ( a, b ) => Math.abs( a - b ) < 0.001;

// Measure and truncation with a fixed width table: every character is 10 px.
const ten = ( text ) => [ ...text ].length * 10;
const font = { size: 14 };
check( 'short text untouched', p.truncate( 'Ahoj světe', 200, font, ten ) === 'Ahoj světe' );
const cut = p.truncate( 'jedna dva tři čtyři pět šest sedm', 160, font, ten );
check( 'cut at a word', cut === 'jedna dva ...', cut );
check( 'cut fits', ten( cut ) <= 160 );
check( 'one long word is cut inside', p.truncate( 'a'.repeat( 50 ), 100, font, ten ) === 'aaaaaa ...' );
const lines = p.wrapLines( 'jedna dva tři čtyři pět šest sedm osm devět', 120, 2, font, ten );
check( 'two lines', lines.length === 2 && lines.every( ( l ) => ten( l ) <= 120 ), JSON.stringify( lines ) );
check( 'last line has ellipsis', lines[ 1 ].endsWith( '...' ) );
check( 'short text one line', p.wrapLines( 'jedna dva', 200, 3, font, ten ).length === 1 );
check( 'empty text', p.wrapLines( '', 200, 2, font, ten ).length === 0 );
check( 'word wider than the line', p.wrapLines( 'abcdefghijklmnop qr', 80, 2, font, ten ).every( ( l ) => ten( l ) <= 80 ) );
check( 'surrogate pairs stay whole', ! /[\ud800-\udbff](?![\udc00-\udfff])/.test( p.truncate( '😀'.repeat( 30 ), 100, font, ten ) ) );
check( 'table measure', p.tableMeasure( 'iii', font ) < p.tableMeasure( 'WWW', font ) );
check( 'canvas measure falls back without a document', p.canvasMeasure() === p.tableMeasure );

// Crop.
const wide = p.computeCrop( 2000, 1000, 1 );
check( 'centre crop', near( wide.x, 500 ) && near( wide.width, 1000 ) && near( wide.height, 1000 ) );
check( 'focal at the left edge', p.computeCrop( 2000, 1000, 1, [ 0, 0.5 ] ).x === 0 );
check( 'focal at the right edge', p.computeCrop( 2000, 1000, 1, [ 1, 0.5 ] ).x === 1000 );
const tall = p.computeCrop( 1000, 2000, 1.91, [ 0.5, 0.9 ] );
check( 'tall image', near( tall.width, 1000 ) && near( tall.height, 1000 / 1.91 ) && near( tall.y + tall.height, 2000 ) );
check( 'focal out of range is clamped', p.computeCrop( 100, 100, 2, [ 9, -3 ] ).y === 0 );
check( 'no size', p.computeCrop( 0, 0, 1 ).width === 0 );

// Image warnings.
const codes = ( image, net = 'facebook' ) => p.imageWarnings( image, p.SPECS[ net ] ).map( ( w ) => w.code ).join();
check( 'missing', codes( undefined ) === 'missing' );
check( 'good image', codes( { url: '/a.jpg', width: 1200, height: 630, bytes: 100000 } ) === '' );
check( 'small and wrong ratio', codes( { url: '/a.jpg', width: 400, height: 400 } ) === 'small,ratio' );
check( 'heavy', codes( { url: '/a.jpg', width: 1200, height: 630, bytes: 900000 } ) === 'heavy' );
check( 'too large', codes( { url: '/a.jpg', width: 1200, height: 630, bytes: 9e6 } ) === 'too_large' );
check( 'unknown size', codes( { url: '/a.jpg' } ) === 'unknown_size' );
check( 'search results have no image rules', codes( undefined, 'seznam' ) === '' );

// Addresses and highlighting.
check( 'javascript url refused', p.safeImageUrl( 'javascript:alert(1)' ) === '' && p.safeImageUrl( ' JavaScript:x' ) === '' );
check( 'control characters refused', p.safeImageUrl( 'java\nscript:alert(1)' ) === '' );
check( 'svg data url refused', p.safeImageUrl( 'data:image/svg+xml,<svg>' ) === '' );
check( 'normal urls', p.safeImageUrl( 'https://a.cz/x.jpg' ) !== '' && p.safeImageUrl( '/x.jpg' ) === '/x.jpg' && p.safeImageUrl( 'data:image/png;base64,AA' ) !== '' );
check( 'hostname', p.hostname( 'https://user@Example.com:8080/a?b' ) === 'example.com' );
check( 'crumbs', p.crumbs( 'https://a.cz/l%C3%A1zn%C4%9B/x/?q=1' ).join( '|' ) === 'lázně|x' );
const bold = p.highlight( 'Horské chalupy a chalupách v horách', [ 'horská chalupa' ] ).filter( ( s ) => s.bold ).map( ( s ) => s.text );
check( 'keyword forms are bold', bold.join( ' ' ).includes( 'chalupy' ) && bold.join( ' ' ).includes( 'chalupách' ), bold.join( '|' ) );

// Rendering.
const data = {
	title: 'Horské chalupy <script>alert(1)</script> & spol.', description: 'Popis o horských chalupách. '.repeat( 20 ),
	url: 'https://www.example.cz/pobyty/horske-chalupy/', siteName: 'Pobyty', faviconUrl: 'javascript:alert(2)', date: '26. 12. 2026',
	keywords: [ 'horské chalupy' ], image: { url: 'https://www.example.cz/a.jpg', width: 800, height: 800, focal: [ 0.2, 0.8 ] },
	rich: {
		rating: { value: 4.5, count: 12 }, product: { price: '1 200 Kč', availability: 'in_stock' }, faq: [ { question: 'Smí pes?' } ],
		recipe: { time: '30 min' }, event: [ { name: 'Den otevřených dveří', date: '1. 6.', place: 'Brno' } ],
	},
	x: { title: 'Jen pro X', card: 'summary' },
};
const html = ( Component, props = {} ) => renderToStaticMarkup( createElement( Component, { data, measure: p.tableMeasure, ...props } ) );
const all = {
	google: html( p.GooglePreview ), mobile: html( p.GooglePreview, { device: 'mobile' } ), seznam: html( p.SeznamPreview ), bing: html( p.BingPreview ),
	facebook: html( p.FacebookPreview ), messenger: html( p.MessengerPreview ), linkedin: html( p.LinkedInPreview ), x: html( p.XPreview ),
	xlarge: html( p.XPreview, { card: 'summary_large_image' } ), whatsapp: html( p.WhatsAppPreview ), slack: html( p.SlackPreview ),
	discord: html( p.DiscordPreview ), tabs: html( p.SeoPreviews, { theme: 'dark' } ),
};
for ( const [ name, out ] of Object.entries( all ) ) {
	check( name + ' escapes markup', ! out.includes( '<script' ) );
	check( name + ' has no javascript: url', ! out.includes( 'javascript:' ) );
	check( name + ' is labelled', out.includes( 'aria-label=' ) );
	check( name + ' classes are prefixed', [ ...out.matchAll( /class="([^"]*)"/g ) ].every( ( m ) => m[ 1 ].split( ' ' ).filter( Boolean ).every( ( c ) => c.startsWith( 'uxsp-' ) ) ) );
}
check( 'google rich results', [ 'Rating 4.5 of 5', 'In stock', '1 200 Kč', 'Smí pes?', 'Den otevřených dveří', '30 min' ].every( ( t ) => all.google.includes( t ) ) );
check( 'other engines have no rich results', ! all.bing.includes( 'uxsp-rich' ) );
check( 'breadcrumb path', all.google.includes( 'example.cz › pobyty › horske-chalupy' ) );
check( 'bold keyword', /<b>[^<]*chalup/.test( all.google ) );
check( 'description truncated', all.google.includes( '...' ) );
check( 'x uses own title and small card', all.x.includes( 'Jen pro X' ) && all.x.includes( 'uxsp-net-x-small' ) );
check( 'facebook keeps the general title', all.facebook.includes( 'Horské' ) && ! all.facebook.includes( 'Jen pro X' ) );
check( 'image alt', all.facebook.includes( 'alt="Preview image"' ) );
check( 'tabs', all.tabs.includes( 'role="tablist"' ) && all.tabs.includes( 'aria-selected="true"' ) && all.tabs.includes( 'uxsp-dark' ) );
check( 'theme buttons', all.tabs.includes( 'aria-pressed="true"' ) );
const picked = html( p.SeoPreviews, { picker: 'select' } );
check( 'the narrow picker is one select with groups and no tab chips', picked.includes( '<optgroup label="Messengers"' ) && ! picked.includes( 'role="tablist"' ) );
check( 'labels can be replaced', html( p.FacebookPreview, { labels: { facebook: 'Fejsbuk', preview_of: 'Náhled: {network}' } } ).includes( 'Náhled: Fejsbuk' ) );
check( 'placeholder without image', renderToStaticMarkup( createElement( p.FacebookPreview, { data: { title: '', description: '', url: '' } } ) ).includes( 'No image' ) );
const warnings = renderToStaticMarkup( createElement( p.ImageWarnings, { image: data.image, network: 'facebook' } ) );
check( 'warning is text, not only colour', warnings.includes( 'Warning:' ) && warnings.includes( '800 × 800' ) );

// CSS is scoped.
const css = readFileSync( new URL( '../packages/seo-preview/src/styles.css', import.meta.url ), 'utf8' ).replace( /\/\*[\s\S]*?\*\//g, '' );
const selectors = [ ...css.matchAll( /([^{}]+)\{/g ) ].flatMap( ( m ) => m[ 1 ].trim().split( /,(?![^(]*\))/ ) );
check( 'every selector is scoped', selectors.every( ( s ) => s.trim().startsWith( '.uxsp-' ) ), selectors.filter( ( s ) => ! s.trim().startsWith( '.uxsp-' ) ).join( ';' ) );

console.log( passes + ' passed, ' + failures + ' failed' );
if ( failures ) { process.exit( 1 ); }
console.log( 'OK' );
