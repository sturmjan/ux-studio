// Test only (Node): `node tests/forms-stats-js.mjs`
// Loads the very file PublicRenderer inlines into the public runtime and feeds it a stubbed form and window.
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire( import.meta.url );
const stats = require( join( dirname( fileURLToPath( import.meta.url ) ), '..', 'assets', 'js', 'forms-stats.js' ) );

let failures = 0;
function check( name, actual, expected ) {
	const ok = JSON.stringify( actual ) === JSON.stringify( expected );
	if ( ! ok ) { failures++; }
	console.log( ( ok ? 'PASS ' : 'FAIL ' ) + name + ( ok ? '' : ' => got ' + JSON.stringify( actual ) + ', expected ' + JSON.stringify( expected ) ) );
}

function setup( extra = {}, cfg = { statsUrl: '/hit', formId: 7 } ) {
	const listeners = {};
	const sent = [];
	let step = 0;
	let mutate = null;
	let intersect = null;
	const win = {
		origin: 'https://example.cz',
		location: { href: 'https://example.cz/contact' },
		navigator: {},
		fetch: ( url, options ) => { const b = JSON.parse( options.body ); sent.push( b.e + ( b.s ? b.s : '' ) ); return Promise.resolve(); },
		IntersectionObserver: class { constructor( cb ) { intersect = cb; } observe() {} disconnect() {} },
		MutationObserver: class { constructor( cb ) { mutate = cb; } observe() {} },
		...extra,
	};
	const form = {
		addEventListener: ( type, fn ) => { ( listeners[ type ] = listeners[ type ] || [] ).push( fn ); },
		getAttribute: () => String( step ),
	};
	stats( form, cfg, win );
	return {
		sent,
		fire: ( type, event = { isTrusted: true, target: {} } ) => ( listeners[ type ] || [] ).forEach( ( fn ) => fn( event ) ),
		step: ( n ) => { step = n; if ( mutate ) { mutate(); } },
		show: () => intersect && intersect( [ { isIntersecting: true } ] ),
	};
}

let t = setup();
check( 'nothing is sent before the form is seen', t.sent, [] );
t.show();
t.show();
check( 'one view per page load', t.sent, [ 'view' ] );
t.fire( 'input' );
t.fire( 'input' );
t.fire( 'change' );
check( 'one start', t.sent, [ 'view', 'start' ] );
t.step( 1 );
t.step( 0 );
t.step( 1 );
t.step( 2 );
check( 'each step once, going back counts nothing', t.sent, [ 'view', 'start', 'step1', 'step2' ] );
t.fire( 'uxstudio:form-submitted' );
t.step( 0 );
t.fire( 'input' );
check( 'filling it in again after a submission is a new start', t.sent, [ 'view', 'start', 'step1', 'step2', 'start' ] );

t = setup();
t.step( 1 );
check( 'Next without typing still counts view and start first', t.sent, [ 'view', 'start', 'step1' ] );

t = setup();
t.fire( 'input', { isTrusted: false, target: {} } );
t.fire( 'change', { isTrusted: true, target: { name: '_uxs_hp' } } );
check( 'scripted values and the honeypot are not a start', t.sent, [] );

for ( const [ name, extra, cfg ] of [
	[ 'sandboxed preview', { origin: 'null' } ],
	[ 'srcdoc preview', { location: { href: 'about:srcdoc' } } ],
	[ 'automated browser', { navigator: { webdriver: true } } ],
	[ 'rendering without a beacon address', {}, { statsUrl: '', formId: 7 } ],
] ) {
	t = setup( extra, cfg );
	t.show();
	t.fire( 'input' );
	t.step( 1 );
	check( name + ': nothing is sent', t.sent, [] );
}

console.log( failures ? failures + ' FAILED' : 'ALL PASSED' );
process.exit( failures ? 1 : 0 );
