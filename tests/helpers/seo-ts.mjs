// Lets plain node load the TypeScript sources of packages/*: resolves extensionless imports and, for .tsx,
// compiles with @babel/core (part of @wordpress/scripts). Node 22.15+.
import { registerHooks } from 'node:module';
import { existsSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

registerHooks( {
	resolve( specifier, context, next ) {
		if ( specifier.startsWith( '.' ) && ! /\.(m?js|tsx?|json)$/.test( specifier ) && context.parentURL ) {
			for ( const extension of [ '.ts', '.tsx' ] ) {
				const url = new URL( specifier + extension, context.parentURL );
				if ( existsSync( fileURLToPath( url ) ) ) {
					return { url: url.href, shortCircuit: true };
				}
			}
		}
		return next( specifier, context );
	},
	load( url, context, next ) {
		if ( ! url.endsWith( '.tsx' ) ) {
			return next( url, context );
		}
		const file = fileURLToPath( url );
		const source = babel.transformSync( readFileSync( file, 'utf8' ), {
			babelrc: false, configFile: false, filename: file,
			presets: [ [ '@babel/preset-react', { runtime: 'automatic' } ], '@babel/preset-typescript' ],
		} ).code;
		return { format: 'module', source, shortCircuit: true };
	},
} );

let babel;
/** Call before importing anything that contains JSX. */
export async function withTsx() {
	babel = ( await import( '@babel/core' ) ).default;
}
