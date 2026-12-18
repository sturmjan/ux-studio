#!/usr/bin/env node
// Jednotný spouštěč testů UX1 Studia před vydáním.
//
//   node bin/test-all.mjs --level=fast      statické kontroly + testy bez WordPressu (bez DB, bez prohlížeče)
//   node bin/test-all.mjs --level=release   fast + testy přes wp eval-file (potřebují lokální web) + e2e
//   node bin/test-all.mjs --only=consent    jen testy, jejichž název obsahuje řetězec
//   node bin/test-all.mjs --list            jen vypíše, co by se spustilo
//
// Proměnné prostředí:
//   PHP         cesta k php (výchozí: php z PATH, jinak D:\xampp\php\php.exe)
//   UXS_WP_PATH kořen lokálního WordPressu pro testy přes wp eval-file (výchozí: ../../.. od pluginu)
//   WP_CLI      cesta k wp-cli.phar (výchozí: <UXS_WP_PATH>/wp-cli.phar)
//
// Výstup: souhrn do konzole + JSON report v tests/.reports/ (tests/ se do zipu nebalí, adresář je v .gitignore).
// Exit kód je nenulový, pokud jakýkoli krok selhal. Vydání se dělá jen při zeleném výsledku.
//
// Test se řadí do skupin podle hlavičky souboru:
//   standalone  tests/*.php bez "eval-file" v hlavičce  -> php tests/x.php
//   wp          tests/*.php s "eval-file" v hlavičce    -> php wp-cli.phar eval-file (jen level release)
//   node        tests/*.mjs                              -> node tests/x.mjs
//   e2e         tests/e2e/*.mjs                          -> jen level release, potřebují prohlížeč a web
// Výjimky (skip) a známé nálezy (known) jsou v bin/test-manifest.json.

import { execFile, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const args = Object.fromEntries( process.argv.slice( 2 ).map( ( a ) => {
	const [ k, v = true ] = a.replace( /^--/, '' ).split( '=' );
	return [ k, v ];
} ) );
const level = args.level || 'fast';
if ( ! [ 'fast', 'release' ].includes( level ) ) {
	console.error( 'Neznámá úroveň: ' + level + ' (fast|release)' );
	process.exit( 2 );
}

const php = process.env.PHP || ( spawnSync( 'php', [ '-v' ] ).status === 0 ? 'php' : 'D:\\xampp\\php\\php.exe' );
const wpPath = resolve( process.env.UXS_WP_PATH || join( root, '..', '..', '..' ) );
const wpCli = process.env.WP_CLI || join( wpPath, 'wp-cli.phar' );
const manifestFile = join( root, 'bin', 'test-manifest.json' );
const manifest = existsSync( manifestFile ) ? JSON.parse( readFileSync( manifestFile, 'utf8' ) ) : {};
const skip = manifest.skip || {}; // { "tests/x.php": "důvod" }
const known = manifest.known || {}; // { "tests/x.php": "důvod" } známý nález: hlásí se jako KNOWN, ale nebrání vydání
const timeouts = manifest.timeouts || {}; // { "tests/x.php": sekundy }

/** Hlavička souboru (prvních 40 řádků), podle ní se test zařadí. */
function header( file ) {
	return readFileSync( join( root, file ), 'utf8' ).split( '\n' ).slice( 0, 40 ).join( '\n' );
}

const steps = [];
const add = ( step ) => steps.push( { timeout: 120, ...step } );

// 1. Statické kontroly ---------------------------------------------------------------------------------------------
function phpFiles( dir ) {
	const out = [];
	for ( const e of readdirSync( join( root, dir ), { withFileTypes: true } ) ) {
		const rel = dir + '/' + e.name;
		if ( e.isDirectory() ) {
			if ( [ 'vendor', 'node_modules', 'build' ].includes( e.name ) ) { continue; }
			out.push( ...phpFiles( rel ) );
		} else if ( e.name.endsWith( '.php' ) ) {
			out.push( rel );
		}
	}
	return out;
}
add( {
	name: 'static: php -l (includes + ux-studio.php + tests)',
	group: 'static',
	run: async () => {
		const files = [ 'ux-studio.php', ...phpFiles( 'includes' ), ...phpFiles( 'tests' ) ];
		const bad = [];
		const queue = [ ...files ];
		// Windows spouští procesy pomalu, proto 8 paralelně.
		const worker = async () => {
			while ( queue.length ) {
				const f = queue.shift();
				await new Promise( ( done ) => execFile( php, [ '-l', join( root, f ) ], ( err, out, errOut ) => {
					if ( err ) { bad.push( f + ': ' + ( out + errOut ).trim().split( '\n' )[ 0 ] ); }
					done();
				} ) );
			}
		};
		await Promise.all( Array.from( { length: 8 }, worker ) );
		return { status: bad.length ? 1 : 0, output: bad.length ? bad.join( '\n' ) : files.length + ' souborů čistých' };
	},
} );
add( {
	name: 'static: zakázané řetězce (stejná kontrola jako release.yml)',
	group: 'static',
	run: () => {
		const bad = [];
		const scan = ( dir, exts, re, filter = () => true ) => {
			for ( const e of readdirSync( join( root, dir ), { withFileTypes: true } ) ) {
				const rel = dir + '/' + e.name;
				if ( e.isDirectory() ) { scan( rel, exts, re, filter ); continue; }
				if ( ! exts.some( ( x ) => e.name.endsWith( x ) ) ) { continue; }
				readFileSync( join( root, rel ), 'utf8' ).split( '\n' ).forEach( ( line, i ) => {
					if ( re.test( line ) && filter( line ) ) { bad.push( rel + ':' + ( i + 1 ) + ': ' + line.trim().slice( 0, 100 ) ); }
				} );
			}
		};
		scan( 'includes', [ '.php' ], /Wpextended\\|WP_EXTENDED_TEXT_DOMAIN/ );
		scan( 'src', [ '.ts', '.tsx', '.scss' ], /dashicons/, ( l ) => ! l.includes( 'placeholder=' ) );
		return { status: bad.length ? 1 : 0, output: bad.length ? bad.join( '\n' ) : 'bez nálezů' };
	},
} );
add( {
	name: 'static: vendorované ux1-ai-core nedotčené (bin/sync-core.php --check)',
	group: 'static',
	cmd: php,
	args: [ 'bin/sync-core.php', '--check' ],
} );
add( {
	name: 'static: TypeScript (tsc --noEmit)',
	group: 'static',
	cmd: 'npx',
	args: [ 'tsc', '--noEmit', '-p', 'tsconfig.json' ],
	timeout: 300,
	shell: true,
} );
add( {
	name: 'static: npm run build',
	group: 'static',
	cmd: 'npm',
	args: [ 'run', 'build' ],
	timeout: 600,
	shell: true,
} );

// 2. Testy bez WordPressu ------------------------------------------------------------------------------------------
const wpTests = [];
for ( const e of readdirSync( join( root, 'tests' ), { withFileTypes: true } ) ) {
	if ( ! e.isFile() ) { continue; }
	const rel = 'tests/' + e.name;
	if ( e.name.endsWith( '.php' ) ) {
		if ( /eval-file/.test( header( rel ) ) ) { wpTests.push( rel ); continue; }
		add( { name: rel, group: 'standalone', cmd: php, args: [ rel ] } );
	} else if ( e.name.endsWith( '.mjs' ) ) {
		add( { name: rel, group: 'node', cmd: process.execPath, args: [ rel ] } );
	}
}

// 3. Testy přes WordPress a prohlížeč (jen release) ----------------------------------------------------------------
if ( level === 'release' ) {
	for ( const rel of wpTests ) {
		const wpArgs = [ wpCli, '--path=' + wpPath, '--skip-plugins=ux-studio,wp-mail-smtp', 'eval-file', rel ];
		add( { name: rel, group: 'wp', cmd: php, args: wpArgs, stdin: 'ignore', timeout: 300 } );
	}
	const e2eDir = join( root, 'tests', 'e2e' );
	if ( existsSync( e2eDir ) ) {
		for ( const f of readdirSync( e2eDir ).filter( ( x ) => x.endsWith( '.mjs' ) ) ) {
			add( { name: 'tests/e2e/' + f, group: 'e2e', cmd: process.execPath, args: [ 'tests/e2e/' + f ], timeout: 300 } );
		}
	}
}

// Spuštění ---------------------------------------------------------------------------------------------------------
let selected = steps;
if ( args.only ) { selected = steps.filter( ( s ) => s.name.includes( args.only ) ); }
if ( args.list ) {
	selected.forEach( ( s ) => console.log( s.group.padEnd(10) + ' ' + s.name ) );
	console.log( '\n' + selected.length + ' kroků (úroveň ' + level + ', ' + wpTests.length + ' testů vyžaduje WordPress)' );
	process.exit( 0 );
}

const results = [];
const started = Date.now();
for ( const [ i, s ] of selected.entries() ) {
	const t0 = Date.now();
	let status; let output; let result;
	if ( skip[ s.name ] ) {
		result = 'SKIP'; output = skip[ s.name ];
	} else {
		if ( s.run ) {
			( { status, output } = await s.run() );
		} else {
			const r = spawnSync( s.cmd, s.args, {
				cwd: root, encoding: 'utf8', shell: s.shell || false, maxBuffer: 64 * 1024 * 1024,
				timeout: ( timeouts[ s.name ] || s.timeout ) * 1000,
				stdio: [ s.stdin || 'ignore', 'pipe', 'pipe' ],
			} );
			status = r.error ? 124 : r.status;
			output = ( r.stdout || '' ) + ( r.stderr || '' ) + ( r.error ? '\n' + r.error.message : '' );
		}
		// Některé skripty vrací 0 i s řádky FAIL, proto kontrolujeme i výstup.
		const failedLine = /^\s*(FAIL|✗|NOK)\b/m.test( output || '' ) || /PHP (Fatal|Parse) error|Uncaught /.test( output || '' );
		const bad = status !== 0 || failedLine;
		result = bad ? ( known[ s.name ] ? 'KNOWN' : 'FAIL' ) : 'OK';
	}
	const sec = ( ( Date.now() - t0 ) / 1000 ).toFixed( 1 );
	results.push( { name: s.name, group: s.group, result, seconds: Number( sec ), output: result === 'OK' ? '' : String( output ).trim().slice( -4000 ) } );
	console.log( '[' + String( i + 1 ).padStart( 3 ) + '/' + selected.length + '] ' + result.padEnd( 5 ) + ' ' + s.name + '  (' + sec + ' s)' );
	if ( result === 'FAIL' ) { console.log( String( output ).trim().split( '\n' ).slice( -8 ).map( ( l ) => '        ' + l ).join( '\n' ) ); }
}

const count = ( r ) => results.filter( ( x ) => x.result === r ).length;
const total = ( ( Date.now() - started ) / 1000 ).toFixed( 0 );
console.log( '\n=== ' + level + ': ' + count( 'OK' ) + ' OK, ' + count( 'FAIL' ) + ' FAIL, ' + count( 'KNOWN' ) + ' známých nálezů, ' + count( 'SKIP' ) + ' přeskočeno, ' + total + ' s ===' );

const dir = join( root, 'tests', '.reports' );
mkdirSync( dir, { recursive: true } );
const file = join( dir, 'test-all-' + new Date().toISOString().replace( /[:.]/g, '-' ).slice( 0, 19 ) + '.json' );
writeFileSync( file, JSON.stringify( { level, finished: new Date().toISOString(), results }, null, 2 ) );
console.log( 'Report: ' + file );
process.exit( count( 'FAIL' ) ? 1 : 0 );
