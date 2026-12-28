// Test only (Node 22.18+): `node tests/forms-history.mjs`
// Undo/redo of the form editor (src/modules/forms/history.ts), imported as the editor uses it.
import { HISTORY_LIMIT, coalesceKey, createHistory, pushState, redoState, sameValue, shortcutFor, undoState } from '../src/modules/forms/history.ts';

let failures = 0;
function check( name, ok ) {
	if ( ! ok ) { failures++; }
	console.log( ( ok ? 'PASS ' : 'FAIL ' ) + name );
}

let h = createHistory( 'a' );
check( 'a new history has nothing to undo or redo', undoState( h ) === h && redoState( h ) === h );
h = pushState( h, 'ab', 'f:label', 1000 );
h = pushState( h, 'abc', 'f:label', 1500 );
h = pushState( h, 'abcd', 'f:label', 2400 );
check( 'typing within the window is one step', h.past.length === 1 && h.present === 'abcd' );
h = pushState( h, 'abcde', 'f:label', 3500 );
check( 'a pause starts a new step', h.past.length === 2 );
h = pushState( h, 'abcdeX', 'g:label', 3600 );
check( 'another property starts a new step', h.past.length === 3 );
h = pushState( h, 'y', null, 3650 );
h = pushState( h, 'z', null, 3660 );
check( 'changes without a key never merge', h.past.length === 5 );
check( 'the same value is not a step', pushState( h, 'z', null, 4000 ) === h );
h = undoState( undoState( h ) );
check( 'undo walks back', h.present === 'abcdeX' && h.future.join() === 'y,z' );
h = redoState( h );
check( 'redo walks forward', h.present === 'y' && h.future.join() === 'z' );
h = pushState( h, 'new', null, 5000 );
check( 'a change after undo drops the redo branch', h.future.length === 0 );
let t = pushState( createHistory( '' ), 'a', 'k', 10 );
t = pushState( redoState( undoState( t ) ), 'ab', 'k', 20 );
check( 'typing right after undo/redo does not merge into the restored step', t.past.length === 2 );

let big = createHistory( 0 );
for ( let i = 1; i <= HISTORY_LIMIT + 20; i++ ) { big = pushState( big, i, null, i ); }
check( 'the history is capped', big.past.length === HISTORY_LIMIT && big.past[ 0 ] === 20 );

const field = { label: 'a', required: false, options: [ { label: 'x' } ] };
check( 'text merges per field and property', coalesceKey( 'f', field, { label: 'ab' } ) === 'f:label' );
check( 'a number merges', coalesceKey( 'f', field, { min: 3 } ) === 'f:min' );
check( 'a switch never merges', coalesceKey( 'f', field, { required: true } ) === null );
check( 'typing an option label merges', coalesceKey( 'f', field, { options: [ { label: 'xy' } ] } ) === 'f:options' );
check( 'adding an option is its own step', coalesceKey( 'f', field, { options: [ { label: 'x' }, { label: '' } ] } ) === null );
check( 'a patch of two properties is its own step', coalesceKey( 'f', field, { label: 'b', placeholder: 'c' } ) === null );

check( 'sameValue ignores key order and undefined keys', sameValue( { a: 1, b: [ 2 ], c: undefined }, { b: [ 2 ], a: 1 } ) );
check( 'sameValue sees a nested difference', ! sameValue( [ { a: 1 } ], [ { a: 2 } ] ) );
check( 'sameValue tells an array from an object', ! sameValue( [], {} ) );

const key = ( k, mods = {} ) => shortcutFor( { key: k, ctrlKey: true, metaKey: false, shiftKey: false, altKey: false, ...mods } );
check( 'Ctrl+Z is undo', key( 'z' ) === 'undo' );
check( 'Cmd+Z is undo', key( 'z', { ctrlKey: false, metaKey: true } ) === 'undo' );
check( 'Ctrl+Shift+Z is redo', key( 'Z', { shiftKey: true } ) === 'redo' );
check( 'Ctrl+Y is redo', key( 'y' ) === 'redo' );
check( 'plain z is nothing', key( 'z', { ctrlKey: false } ) === null );
check( 'AltGr (Ctrl+Alt) is nothing', key( 'z', { altKey: true } ) === null );
check( 'Ctrl+S is nothing', key( 's' ) === null );

if ( failures ) { console.log( failures + ' failure(s)' ); process.exit( 1 ); }
console.log( 'All form history checks passed' );
