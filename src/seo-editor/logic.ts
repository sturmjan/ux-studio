/**
 * What the panel computes from the edited object: variables, excerpt, address, image, rich result data.
 * No DOM, no WordPress, so it runs in the tests as it is.
 */
import { decodeEntities } from '../../packages/seo-analyzer/src/html';
import type { ImageData, Snapshot, Values } from './types';

const TOKEN = /(%%?)([a-zA-Z][a-zA-Z0-9_]*)(?:\(((?:(?!\)%).)*)\))?\1/g;
const SEPARATORS = '-|–—·•»«~*/:';
const escape = ( value: string ): string => value.replace( /[.*+?^${}()|[\]\\\-/]/g, '\\$&' );

export interface Replaced {
	text: string;
	/** Variables only the server knows the value of; their tokens stay in the text. */
	unknown: string[];
}

/** Same rules as Seo\Variables::replace(): empty values never leave doubled separators. */
export function replaceVariables( template: string, values: Record< string, string >, separator: string ): Replaced {
	const unknown: string[] = [];
	const held: string[] = [];
	const hold = ( value: string ): string => `\u0002${ held.push( value ) - 1 }\u0003`;
	let empty = false;
	let out = template.replace( /[\u0002\u0003]/g, '' ).replace( TOKEN, ( token: string, _mark: string, name: string, args?: string ) => {
		const key = name.toLowerCase();
		if ( 'sep' === key ) {
			return separator;
		}
		if ( args || ! ( key in values ) ) {
			unknown.push( key );
			return hold( token );
		}
		const value = ( values[ key ] ?? '' ).replace( /[\s\u0000-\u001F]+/g, ' ' ).trim();
		if ( '' === value ) {
			empty = true;
			return '';
		}
		return hold( value );
	} );
	if ( empty ) {
		const set = escape( SEPARATORS + separator ).replace( /\\([|])/g, '\\$1' );
		out = out.replace( /\s+/g, ' ' )
			.replace( new RegExp( `(?<= |^)([${ set }])(?: [${ set }])+(?= |$)`, 'g' ), '$1' )
			.trim()
			.replace( new RegExp( `^ ?[${ set }](?= |$)|(?<= |^)[${ set }] ?$`, 'g' ), '' )
			.replace( /\(\)|\[\]/g, '' );
	}
	out = out.replace( /\s+/g, ' ' ).trim().replace( /\u0002(\d+)\u0003/g, ( _all, index: string ) => held[ Number( index ) ] ?? '' );
	return { text: out, unknown };
}

export const capitalizeWords = ( text: string ): string => text.replace( /(^|\s)(\p{Ll})/gu, ( _all, before: string, letter: string ) => before + letter.toUpperCase() );

/** Visible text of HTML or block markup. */
export function plainText( html: string ): string {
	return decodeEntities(
		html.replace( /<!--[\s\S]*?-->/g, ' ' )
			.replace( /<(script|style)\b[^>]*>[\s\S]*?<\/\1>/gi, ' ' )
			.replace( /\[\/?[a-zA-Z][^\]]*\]/g, '' )
			.replace( /<\/(p|h[1-6]|li|div)>/gi, ' ' )
			.replace( /<[^>]*>/g, '' )
	).replace( /\s+/g, ' ' ).trim();
}

export function shorten( text: string, max = 155 ): string {
	const clean = text.replace( /\s+/g, ' ' ).trim();
	if ( clean.length <= max ) {
		return clean;
	}
	const cut = clean.slice( 0, max );
	const space = cut.lastIndexOf( ' ' );
	return ( space > max / 2 ? cut.slice( 0, space ) : cut ).replace( /[ ,;:.-]+$/, '' ) + '…';
}

export function slugify( title: string ): string {
	return title.normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' ).toLowerCase().replace( /[^a-z0-9]+/g, '-' ).replace( /^-+|-+$/g, '' );
}

/** Address with the slug as it is being typed. */
export function liveUrl( snapshot: Snapshot, fallback: string ): string {
	if ( snapshot.urlPattern && /%(postname|pagename)%/.test( snapshot.urlPattern ) ) {
		const slug = snapshot.slug || slugify( snapshot.title );
		return snapshot.urlPattern.replace( /%(postname|pagename)%/, slug );
	}
	return snapshot.url || fallback;
}

/** Values of the variables that follow the typing; the rest comes from the server. */
export function variableValues(
	known: Record< string, string >,
	snapshot: Snapshot,
	values: Pick< Values, 'keywords' | 'primary' >,
	object: { type: 'post' | 'term' | 'user'; subtype: string } = { type: 'post', subtype: '' }
): Record< string, string > {
	const excerpt = shorten( plainText( snapshot.excerpt ) );
	const out: Record< string, string > = {
		...known,
		title: plainText( snapshot.title ),
		excerpt: excerpt || shorten( plainText( snapshot.content ) ),
		excerpt_only: excerpt,
		focuskw: values.keywords[ 0 ] ?? '',
		keywords: values.keywords.join( ', ' ),
	};
	// On a term or a profile the snapshot holds the name and the description being typed.
	if ( 'term' === object.type ) {
		out.term = out.title ?? '';
		out.term_description = shorten( plainText( snapshot.content ) );
		if ( 'category' === object.subtype ) {
			out.category = out.term;
		} else if ( 'post_tag' === object.subtype ) {
			out.tag = out.term;
		}
	} else if ( 'user' === object.type ) {
		out.name = out.title ?? '';
		out.user_description = shorten( plainText( snapshot.content ) );
	}
	for ( const [ taxonomy, single, list ] of [ [ 'category', 'category', 'categories' ], [ 'post_tag', 'tag', 'tags' ] ] as const ) {
		const group = snapshot.terms.find( ( t ) => t.taxonomy === taxonomy );
		// Names of freshly ticked terms may not be loaded yet; then the server value stays.
		if ( group && group.items.every( ( item ) => item.name ) ) {
			const primary = group.items.find( ( item ) => item.id === values.primary[ taxonomy ] ) ?? group.items[ 0 ];
			out[ single ] = primary?.name ?? '';
			out[ list ] = group.items.map( ( item ) => item.name ).join( ', ' );
		}
	}
	return out;
}

/** The part of a patch a person made: the score and the origin of a text follow from other changes. */
export function seoChanges( patch: Record< string, unknown > ): Record< string, unknown > {
	const { score: _score, _source: _origin, ...rest } = patch;
	return rest;
}

/** The content adds its own table of contents. */
export const hasToc = ( content: string ): boolean => /wp:uxstudio\/toc|table-of-contents|\[toc\b/i.test( content );

export interface Templates {
	title: string;
	/** Built-in title template, used when the set one comes out empty. */
	defaultTitle: string;
	description: string;
	ogTitle: string;
	ogDescription: string;
}

export interface Texts {
	title: string;
	description: string;
	ogTitle: string;
	ogDescription: string;
	xTitle: string;
	xDescription: string;
}

/** Every template the texts below may need. */
export function textTemplates( values: Pick< Values, 'title' | 'description' | 'og' | 'x' >, templates: Templates ): string[] {
	return [
		values.title, templates.title, templates.defaultTitle, values.description || templates.description,
		values.og.title || templates.ogTitle, values.og.description || templates.ogDescription,
		values.x.use_og ? '' : values.x.title, values.x.use_og ? '' : values.x.description,
	].filter( Boolean );
}

/**
 * The fallbacks of Seo\Resolver: title(), description(), og() and x(). Only the SEO title is capitalized.
 * `excerpt` is empty for objects that are not a post.
 */
export function sharingTexts(
	values: Pick< Values, 'title' | 'description' | 'og' | 'x' >,
	templates: Templates,
	resolve: ( template: string, isTitle?: boolean ) => string,
	excerpt: string
): Texts {
	const run = ( template: string, isTitle = false ): string => ( template ? resolve( template, isTitle ) : '' );
	const title = run( values.title, true ) || run( templates.title, true ) || run( templates.defaultTitle, true );
	const description = run( values.description || templates.description );
	const ogTitle = run( values.og.title || templates.ogTitle ) || title;
	const ogDescription = run( values.og.description || templates.ogDescription ) || description || excerpt;
	const own = ( text: string, inherited: string ): string => ( ! values.x.use_og && text ? resolve( text ) : inherited );
	return { title, description, ogTitle, ogDescription, xTitle: own( values.x.title, ogTitle ), xDescription: own( values.x.description, ogDescription ) };
}

export function primaryTermName( snapshot: Snapshot, primary: Record< string, number > ): string {
	const group = snapshot.terms.find( ( t ) => 'category' === t.taxonomy || 'product_cat' === t.taxonomy ) ?? snapshot.terms.find( ( t ) => t.hierarchical );
	if ( ! group ) {
		return '';
	}
	return ( group.items.find( ( item ) => item.id === primary[ group.taxonomy ] ) ?? group.items[ 0 ] )?.name ?? '';
}

export function firstImage( content: string ): ImageData | null {
	const match = /<img\b[^>]*?\ssrc=["']([^"']+)["']/i.exec( content );
	return match?.[ 1 ] && /^https?:\/\//i.test( match[ 1 ] ) ? { url: match[ 1 ], width: 0, height: 0 } : null;
}

export type ImageSource = 'own' | 'featured' | 'term' | 'template' | 'default' | 'content' | 'none';

export interface ImageCandidates {
	/** Chosen for the page: attachment already looked up, or a bare address. */
	own: ImageData | null;
	featured: ImageData | null;
	term: ImageData | null;
	template: ImageData | null;
	fallback: ImageData | null;
}

/** The order of Seo\Social\Image::resolve(), with the source for the explanation. */
export function chooseImage( candidates: ImageCandidates, content: string ): { image: ImageData | null; source: ImageSource } {
	const order: [ ImageSource, ImageData | null ][] = [
		[ 'own', candidates.own ], [ 'featured', candidates.featured ], [ 'term', candidates.term ],
		[ 'template', candidates.template ], [ 'default', candidates.fallback ], [ 'content', firstImage( content ) ],
	];
	const found = order.find( ( [ , image ] ) => image?.url );
	return found ? { source: found[ 0 ], image: found[ 1 ] } : { source: 'none', image: null };
}

export interface Rich {
	rating?: { value: number; count?: number; best?: number };
	product?: { price?: string; availability?: 'in_stock' | 'out_of_stock' | 'preorder' };
	faq?: { question: string; answer?: string }[];
	recipe?: { time?: string; calories?: string };
	event?: { name: string; date?: string; place?: string }[];
}

type Node = Record< string, unknown >;
const node = ( value: unknown ): Node => ( 'object' === typeof value && null !== value && ! Array.isArray( value ) ? value as Node : {} );
const list = ( value: unknown ): Node[] => ( Array.isArray( value ) ? value.map( node ) : value ? [ node( value ) ] : [] );
const str = ( value: unknown ): string => ( 'string' === typeof value || 'number' === typeof value ? String( value ) : '' );

/** What a search result could show extra, read from the JSON-LD graph. */
export function richFromGraph( graph: unknown ): Rich {
	const rich: Rich = {};
	for ( const item of list( node( graph )[ '@graph' ] ?? graph ) ) {
		const types = [ item[ '@type' ] ].flat().map( str );
		const rating = node( item.aggregateRating );
		if ( rating.ratingValue ) {
			rich.rating = { value: Number( rating.ratingValue ), count: Number( rating.reviewCount ?? rating.ratingCount ) || undefined, best: Number( rating.bestRating ) || undefined };
		}
		if ( types.includes( 'FAQPage' ) ) {
			rich.faq = list( item.mainEntity ).map( ( q ) => ( { question: str( q.name ), answer: str( node( q.acceptedAnswer ).text ) } ) ).filter( ( q ) => q.question );
		}
		if ( types.includes( 'Product' ) ) {
			const offer = list( item.offers )[ 0 ] ?? {};
			const availability = str( offer.availability ).replace( /^.*\//, '' );
			rich.product = {
				price: [ str( offer.price ?? offer.lowPrice ), str( offer.priceCurrency ) ].join( ' ' ).trim() || undefined,
				availability: 'InStock' === availability ? 'in_stock' : 'OutOfStock' === availability ? 'out_of_stock' : 'PreOrder' === availability ? 'preorder' : undefined,
			};
		}
		if ( types.includes( 'Recipe' ) ) {
			rich.recipe = { time: str( item.totalTime ).replace( /^PT/, '' ).toLowerCase() || undefined, calories: str( node( item.nutrition ).calories ) || undefined };
		}
		if ( types.some( ( t ) => t.endsWith( 'Event' ) ) && item.name ) {
			( rich.event ??= [] ).push( { name: str( item.name ), date: str( item.startDate ) || undefined, place: str( node( item.location ).name ) || undefined } );
		}
	}
	return rich;
}

/** CSV cell that a spreadsheet will not read as a formula. */
export function csvCell( value: string | number ): string {
	let text = String( value );
	if ( 'string' === typeof value && /^[=+\-@\t\r]/.test( text ) ) {
		text = `'${ text }`;
	}
	return `"${ text.replace( /"/g, '""' ) }"`;
}

/** The preview route of one saved object; null while the object has no id yet. */
export function schemaPreviewPath( type: string, id: number ): string | null {
	return id > 0 ? `seo/schema/preview/${ type }/${ id }` : null;
}

export type WidthState = 'empty' | 'short' | 'good' | 'long';

/** Short is not a fault, only room to use; too long is cut off in the results. */
export function widthState( width: number, max: number ): WidthState {
	if ( width <= 0 ) {
		return 'empty';
	}
	return width > max ? 'long' : width >= max * 0.7 ? 'good' : 'short';
}

const FACT_FLAGS = [ 'price', 'number', 'date', 'percent', 'rating' ];

/** Values of an AI variant that the source does not contain. */
export function unverifiedValues( flags: unknown ): string[] {
	if ( ! Array.isArray( flags ) ) {
		return [];
	}
	return flags
		.filter( ( f ): f is { type: string; value: string } => !! f && FACT_FLAGS.includes( ( f as { type?: string } ).type ?? '' ) && !! ( f as { value?: string } ).value )
		.map( ( f ) => f.value );
}

/** The fields that offer suggestions. */
export type SuggestField = 'title' | 'description' | 'og.title' | 'og.description' | 'x.title' | 'x.description';

export const suggestKind = ( field: SuggestField ): 'title' | 'description' => ( field.endsWith( 'title' ) ? 'title' : 'description' );

/** What to ask the AI for: sharing fields have their own prompt, which answers with title and description pairs. */
export function aiKind( field: SuggestField ): 'titles' | 'descriptions' | 'og' {
	return field.includes( '.' ) ? 'og' : 'title' === field ? 'titles' : 'descriptions';
}

/** The texts of an AI answer that belong to the field, each once, with the unverified values it contains. */
export function aiTexts( items: unknown, field: SuggestField ): { text: string; missing: string[] }[] {
	const pair = 'og' === aiKind( field );
	const out = new Map< string, { text: string; missing: string[] } >();
	for ( const item of list( items ) ) {
		const text = str( item[ pair ? suggestKind( field ) : 'text' ] );
		if ( text && ! out.has( text ) ) {
			// A pair is checked as a whole: keep what is in this half.
			out.set( text, { text, missing: unverifiedValues( item.flags ).filter( ( value ) => ! pair || text.includes( value ) ) } );
		}
	}
	return [ ...out.values() ];
}
