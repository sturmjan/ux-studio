/**
 * Joins the stored fields, the content being edited and what is computed from them. React only reads it.
 */
import { api, wpRest } from './api';
import { capitalizeWords, chooseImage, liveUrl, replaceVariables, variableValues, type ImageSource } from './logic';
import { createStore, type Store } from './store';
import type { Boot, ImageData, Patch, Snapshot, Values } from './types';
import type { AnalysisResult } from '../../packages/seo-analyzer/src/types';

export interface Host {
	read: () => Snapshot;
	/** Call `changed` whenever the content may have changed; `saved` when the changes were stored. */
	watch: ( changed: () => void, saved: ( sent: Patch ) => void ) => void;
	/** Hand the changes over to whatever saves the object. */
	commit: ( patch: Patch ) => void;
	/** Is there anything unsaved apart from the SEO fields? */
	isDirty: () => boolean;
}

export interface State {
	values: Values;
	snapshot: Snapshot;
	/** Resolved texts, as they would be printed. */
	title: string;
	description: string;
	ogTitle: string;
	ogDescription: string;
	xTitle: string;
	xDescription: string;
	url: string;
	image: ImageData | null;
	imageSource: ImageSource;
	ownImage: ImageData | null;
	analysis: AnalysisResult | null;
	error: string;
}

const DEBOUNCE = 400;

export class Engine {
	readonly store: Store;
	private snapshot: Snapshot;
	private state: State;
	private listeners = new Set< () => void >();
	private timer = 0;
	private analysis: AnalysisResult | null = null;
	private media = new Map< number, ImageData | null >();
	/** Server results for templates with variables the browser cannot compute, by template. */
	private server = new Map< string, string >();
	private usedElsewhere = new Map< string, boolean >();
	private error = '';

	constructor( readonly boot: Boot, readonly host: Host ) {
		this.store = createStore( boot.meta );
		this.snapshot = host.read();
		this.state = this.compute();
		this.store.subscribe( () => {
			this.host.commit( this.store.patch() );
			this.update();
		} );
		host.watch(
			() => {
				const next = host.read();
				if ( JSON.stringify( next ) !== JSON.stringify( this.snapshot ) ) {
					this.snapshot = next;
					this.update();
				}
			},
			( sent ) => this.store.saved( sent )
		);
		this.schedule();
	}

	subscribe = ( listener: () => void ): ( () => void ) => {
		this.listeners.add( listener );
		return () => {
			this.listeners.delete( listener );
		};
	};

	get = (): State => this.state;

	private emit(): void {
		this.state = this.compute();
		this.listeners.forEach( ( listener ) => listener() );
	}

	private update(): void {
		this.emit();
		this.schedule();
	}

	private schedule(): void {
		window.clearTimeout( this.timer );
		this.timer = window.setTimeout( () => void this.slow(), DEBOUNCE );
	}

	/** The template each shown text comes from. */
	private templates( values: Values ): Record< 'title' | 'description' | 'ogTitle' | 'ogDescription' | 'xTitle' | 'xDescription', string > {
		const t = this.boot.templates;
		const title = values.title || t.title;
		const description = values.description || t.description;
		const ogTitle = values.og.title || t.ogTitle || title;
		const ogDescription = values.og.description || t.ogDescription || description;
		return {
			title,
			description,
			ogTitle,
			ogDescription,
			xTitle: ( ! values.x.use_og && values.x.title ) || ogTitle,
			xDescription: ( ! values.x.use_og && values.x.description ) || ogDescription,
		};
	}

	private variables( values: Values ): Record< string, string > {
		return variableValues( this.boot.values, this.snapshot, values );
	}

	/** A text as it would be printed: computed here, or the server's answer when a variable needs it. */
	resolve( template: string, isTitle = false ): string {
		const local = replaceVariables( template, this.variables( this.store.values() ), this.boot.separator );
		if ( local.unknown.length ) {
			return this.server.get( local.text ) ?? replaceVariables( local.text, Object.fromEntries( local.unknown.map( ( n ) => [ n, '' ] ) ), this.boot.separator ).text;
		}
		return isTitle && this.boot.capitalize ? capitalizeWords( local.text ) : local.text;
	}

	imageFor( id: number, url = '' ): ImageData | null {
		if ( id > 0 ) {
			if ( ! this.media.has( id ) ) {
				this.media.set( id, null );
				void this.lookup( id );
			}
			return this.media.get( id ) ?? null;
		}
		return url ? { url, width: 0, height: 0 } : null;
	}

	private async lookup( id: number ): Promise< void > {
		try {
			const item = await wpRest< { source_url: string; alt_text?: string; media_details?: { width?: number; height?: number; filesize?: number } } >( `media/${ id }` );
			this.media.set( id, {
				url: item.source_url,
				width: item.media_details?.width ?? 0,
				height: item.media_details?.height ?? 0,
				bytes: item.media_details?.filesize,
				alt: item.alt_text,
			} );
			this.update();
		} catch {
			// The preview then shows the next image in line.
		}
	}

	private compute(): State {
		const values = this.store.values();
		const snapshot = this.snapshot;
		const t = this.templates( values );
		const own = this.imageFor( values.og.image_id, values.og.image_url );
		const chosen = chooseImage(
			{ own, featured: this.imageFor( snapshot.featured ), term: this.boot.images.term, template: this.boot.images.template, fallback: this.boot.images.fallback },
			snapshot.content
		);
		return {
			values,
			snapshot,
			title: this.resolve( t.title, true ),
			description: this.resolve( t.description ),
			ogTitle: this.resolve( t.ogTitle, true ),
			ogDescription: this.resolve( t.ogDescription ),
			xTitle: this.resolve( t.xTitle, true ),
			xDescription: this.resolve( t.xDescription ),
			url: values.canonical || liveUrl( snapshot, this.boot.siteUrl ),
			image: chosen.image,
			imageSource: chosen.source,
			ownImage: own,
			analysis: this.analysis,
			error: this.error,
		};
	}

	/** Server resolution and analysis, after the typing pauses. */
	private async slow(): Promise< void > {
		const values = this.store.values();
		try {
			await this.resolveOnServer( values );
			await this.keywordUse( values.keywords[ 0 ] ?? '' );
			this.error = '';
		} catch ( e ) {
			this.error = e instanceof Error ? e.message : String( e );
		}
		this.emit();
		await this.analyze();
	}

	private async resolveOnServer( values: Values ): Promise< void > {
		const variables = this.variables( values );
		const pending = [ ...new Set( Object.values( this.templates( values ) ).map( ( template ) => replaceVariables( template, variables, this.boot.separator ) )
			.filter( ( r ) => r.unknown.length && ! this.server.has( r.text ) ).map( ( r ) => r.text ) ) ];
		for ( const template of pending ) {
			const result = await api< { description: string } >( 'seo/resolve', { type: this.boot.type, id: this.boot.id, patch: { description: template } } );
			this.server.set( template, result.description );
		}
	}

	private async keywordUse( keyword: string ): Promise< void > {
		if ( keyword && ! this.usedElsewhere.has( keyword ) ) {
			const result = await api< { used: boolean } >( `seo/editor/keyword?type=${ this.boot.type }&id=${ this.boot.id }&keyword=${ encodeURIComponent( keyword ) }` );
			this.usedElsewhere.set( keyword, result.used );
		}
	}

	private async analyze(): Promise< void > {
		const { analyze } = await import( '../../packages/seo-analyzer/src/analyze' );
		const state = this.state;
		const { snapshot, values } = state;
		const type = 'term' === this.boot.type ? 'term' : 'user' === this.boot.type ? 'user'
			: 'page' === this.boot.subtype || 'product' === this.boot.subtype ? this.boot.subtype : 'post';
		this.analysis = analyze( {
			type,
			locale: this.boot.locale,
			title: state.title,
			description: state.description,
			url: state.url,
			content: snapshot.content + snapshot.extra,
			keywords: values.keywords,
			siteUrl: this.boot.siteUrl,
			images: snapshot.featured && this.media.get( snapshot.featured ) ? [ { src: this.media.get( snapshot.featured )?.url, alt: this.media.get( snapshot.featured )?.alt } ] : [],
			keywordUsedElsewhere: this.usedElsewhere.get( values.keywords[ 0 ] ?? '' ),
			hasToc: /wp:uxstudio\/toc|table-of-contents|\[toc\b/i.test( snapshot.content ),
			product: 'product' === type ? { hasSchema: values.schema.some( ( s ) => 'Product' === s.type ) || undefined, reviewsEnabled: snapshot.commentsOpen } : undefined,
		} );
		this.emit();
		// The score is saved along with other changes; opening a page must not make it "unsaved".
		if ( this.analysis.score !== values.score && ( this.store.dirty() || this.host.isDirty() ) ) {
			this.store.set( 'score', this.analysis.score );
		}
	}
}
