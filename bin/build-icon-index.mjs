/**
 * Builds the icon index of the Icons module: names + checksums of every icon in the pinned packages.
 *
 *   node bin/build-icon-index.mjs
 *
 * Runs at development time only. The plugin ships the result and verifies every downloaded file against it.
 */
import { writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const out = join( dirname( fileURLToPath( import.meta.url ) ), '..', 'includes', 'Modules', 'IconLibraries', 'data' );

// set id => package, version, folder of its SVG files, file name suffix.
const SETS = {
	lucide: [ 'lucide-static', '1.96.0', 'icons/', '' ],
	'fa-solid': [ '@fortawesome/fontawesome-free', '7.3.1', 'svgs/solid/', '' ],
	'fa-regular': [ '@fortawesome/fontawesome-free', '7.3.1', 'svgs/regular/', '' ],
	'fa-brands': [ '@fortawesome/fontawesome-free', '7.3.1', 'svgs/brands/', '' ],
	simple: [ 'simple-icons', '16.42.0', 'icons/', '' ],
	tabler: [ '@tabler/icons', '3.62.0', 'icons/outline/', '' ],
	'tabler-filled': [ '@tabler/icons', '3.62.0', 'icons/filled/', '' ],
	bootstrap: [ 'bootstrap-icons', '1.13.2', 'icons/', '' ],
	phosphor: [ '@phosphor-icons/core', '2.1.1', 'assets/regular/', '' ],
	'phosphor-fill': [ '@phosphor-icons/core', '2.1.1', 'assets/fill/', '-fill' ],
	material: [ '@material-symbols/svg-400', '0.51.0', 'outlined/', '' ],
};

// Stylesheets and fonts for the "whole library" mode: library => package, version, files.
const FULL = {
	'font-awesome': [ '@fortawesome/fontawesome-free', '7.3.1', 'css/all.min.css', /^webfonts\/.*\.woff2$/ ],
	lucide: [ 'lucide-static', '1.96.0', 'font/lucide.css', /^font\/lucide\.woff2$/ ],
	tabler: [ '@tabler/icons-webfont', '3.62.0', 'dist/tabler-icons.min.css', /^dist\/fonts\/tabler-icons\.woff2$/ ],
	bootstrap: [ 'bootstrap-icons', '1.13.2', 'font/bootstrap-icons.min.css', /^font\/fonts\/.*\.woff2$/ ],
};

const listings = new Map();
async function files( pkg, version ) {
	const key = `${ pkg }@${ version }`;
	if ( ! listings.has( key ) ) {
		const res = await fetch( `https://data.jsdelivr.com/v1/packages/npm/${ key }?structure=flat` );
		if ( ! res.ok ) {
			throw new Error( `${ key }: HTTP ${ res.status }` );
		}
		listings.set( key, ( await res.json() ).files );
	}
	return listings.get( key );
}

for ( const [ id, [ pkg, version, dir, suffix ] ] of Object.entries( SETS ) ) {
	const icons = {};
	for ( const file of await files( pkg, version ) ) {
		const path = file.name.slice( 1 );
		if ( ! path.startsWith( dir ) || ! path.endsWith( `${ suffix }.svg` ) ) {
			continue;
		}
		const name = path.slice( dir.length, path.length - suffix.length - 4 );
		// Material ships a "-fill" twin of every icon; only the outlined one is offered.
		if ( ! /^[a-z0-9_-]+$/.test( name ) || ( id === 'material' && name.endsWith( '-fill' ) ) ) {
			continue;
		}
		icons[ name ] = file.hash.slice( 0, 22 ); // 128 bits of SHA-256, base64.
	}
	const count = Object.keys( icons ).length;
	if ( ! count ) {
		throw new Error( `${ id }: no icons found` );
	}
	writeFileSync( join( out, `${ id }.json` ), JSON.stringify( { package: pkg, version, dir, suffix, icons } ) );
	console.log( id, count );
}

const full = {};
for ( const [ id, [ pkg, version, css, fonts ] ] of Object.entries( FULL ) ) {
	const list = ( await files( pkg, version ) ).map( ( f ) => ( { path: f.name.slice( 1 ), hash: f.hash, size: f.size } ) );
	const wanted = list.filter( ( f ) => f.path === css || fonts.test( f.path ) );
	if ( ! wanted.some( ( f ) => f.path === css ) || wanted.length < 2 ) {
		throw new Error( `${ id }: stylesheet or font missing` );
	}
	full[ id ] = { package: pkg, version, css, files: wanted };
	console.log( id, 'full', wanted.length, Math.round( wanted.reduce( ( s, f ) => s + f.size, 0 ) / 1024 ), 'kB' );
}
writeFileSync( join( out, 'full.json' ), JSON.stringify( full ) );
