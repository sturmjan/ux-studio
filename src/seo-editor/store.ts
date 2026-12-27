/**
 * State of the SEO fields: what is stored, what the user changed, undo. No DOM, no React.
 */
import type { Patch, Values } from './types';

export function emptyValues(): Values {
	return {
		title: '',
		description: '',
		canonical: '',
		breadcrumb: '',
		keywords: [],
		score: 0,
		robots: {
			index: null, follow: null, noarchive: false, noimageindex: false, nosnippet: false,
			max_snippet: null, max_video_preview: null, max_image_preview: null,
		},
		og: { title: '', description: '', image_id: 0, image_url: '', focal: null, template: '' },
		x: { title: '', description: '', image_id: 0, image_url: '', card: '', use_og: true },
		primary: {},
		pillar: false,
		lock_modified: false,
		schema: [],
		news: {},
	};
}

const isMap = ( value: unknown ): value is Patch => 'object' === typeof value && null !== value && ! Array.isArray( value );
const same = ( a: unknown, b: unknown ): boolean => JSON.stringify( a ) === JSON.stringify( b );

/** Apply a patch over values: maps merge, lists and scalars replace, null returns the default. */
export function merge< T >( base: T, patch: Patch, defaults: unknown ): T {
	const out: Patch = { ...( base as unknown as Patch ) };
	const fallback = isMap( defaults ) ? defaults : {};
	for ( const [ key, value ] of Object.entries( patch ) ) {
		if ( null === value ) {
			if ( key in fallback ) {
				out[ key ] = fallback[ key ];
			} else {
				delete out[ key ];
			}
		} else if ( isMap( value ) ) {
			out[ key ] = merge( ( out[ key ] ?? {} ) as Patch, value, fallback[ key ] );
		} else {
			out[ key ] = value;
		}
	}
	return out as unknown as T;
}

export function getPath( source: unknown, path: string ): unknown {
	return path.split( '.' ).reduce< unknown >( ( node, key ) => ( isMap( node ) ? node[ key ] : undefined ), source );
}

function setPath( patch: Patch, path: string, value: unknown ): Patch {
	const [ head = '', ...rest ] = path.split( '.' );
	const child = patch[ head ];
	return { ...patch, [ head ]: rest.length ? setPath( isMap( child ) ? child : {}, rest.join( '.' ), value ) : value };
}

/** Drop from `pending` what a finished save has stored; values changed since stay. */
export function subtractPatch( pending: Patch, sent: Patch ): Patch {
	const out: Patch = {};
	for ( const [ key, value ] of Object.entries( pending ) ) {
		const done = sent[ key ];
		if ( isMap( value ) && isMap( done ) ) {
			const rest = subtractPatch( value, done );
			if ( Object.keys( rest ).length ) {
				out[ key ] = rest;
			}
		} else if ( ! ( key in sent ) || ! same( value, done ) ) {
			out[ key ] = value;
		}
	}
	return out;
}

export interface Store {
	values: () => Values;
	/** Only what differs from the stored state; this is all that is ever sent. */
	patch: () => Patch;
	dirty: () => boolean;
	set: ( path: string, value: unknown, source?: 'manual' | 'ai' | 'rule' ) => void;
	canUndo: ( path: string ) => boolean;
	undo: ( path: string ) => void;
	saved: ( sent: Patch ) => void;
	subscribe: ( listener: () => void ) => () => void;
	version: () => number;
}

export function createStore( stored: Partial< Values > ): Store {
	const defaults = emptyValues();
	let base = merge( defaults, ( stored ?? {} ) as Patch, defaults );
	let pending: Patch = {};
	let current = base;
	let version = 0;
	const undo = new Map< string, unknown[] >();
	const listeners = new Set< () => void >();

	const emit = (): void => {
		current = merge( base, pending, defaults );
		version++;
		listeners.forEach( ( listener ) => listener() );
	};

	const write = ( path: string, value: unknown, source?: string ): void => {
		// An empty text or list means "inherit".
		const next = '' === value || undefined === value ? null : value;
		const before = getPath( base, path );
		const inherits = null === next && ( undefined === before || same( before, getPath( defaults, path ) ) );
		pending = setPath( pending, path, next );
		if ( inherits || same( next, before ) ) {
			pending = subtractPatch( pending, setPath( {}, path, next ) );
		}
		if ( 'title' === path || 'description' === path ) {
			if ( source && 'manual' !== source && ( 'title' in pending || 'description' in pending ) ) {
				pending._source = source;
			} else {
				delete pending._source;
			}
		}
	};

	return {
		values: () => current,
		patch: () => pending,
		dirty: () => Object.keys( pending ).some( ( key ) => 'score' !== key && '_source' !== key ),
		set( path, value, source ) {
			const before = getPath( current, path );
			if ( same( before, value ) ) {
				return;
			}
			if ( 'score' !== path ) {
				const stack = undo.get( path ) ?? [];
				stack.push( before );
				undo.set( path, stack.slice( -20 ) );
			}
			write( path, value, source );
			emit();
		},
		canUndo: ( path ) => Boolean( undo.get( path )?.length ),
		undo( path ) {
			const stack = undo.get( path );
			if ( stack?.length ) {
				write( path, stack.pop() ?? null );
				emit();
			}
		},
		saved( sent ) {
			base = merge( base, sent, defaults );
			pending = subtractPatch( pending, sent );
			emit();
		},
		subscribe( listener ) {
			listeners.add( listener );
			return () => {
				listeners.delete( listener );
			};
		},
		version: () => version,
	};
}
