/**
 * Where the content being edited comes from, per screen.
 */
import { api } from './api';
import type { Host } from './engine';
import type { Boot, Patch, Snapshot, TermGroup } from './types';

interface Selectors {
	getEditedPostAttribute: ( name: string ) => unknown;
	getEditedPostContent: () => string;
	getPermalinkParts?: () => { prefix: string; postName: string; suffix: string } | null;
	isEditedPostDirty: () => boolean;
	isSavingPost: () => boolean;
	isAutosavingPost: () => boolean;
	didPostSaveRequestSucceed: () => boolean;
}

interface WpData {
	select: ( store: string ) => unknown;
	dispatch: ( store: string ) => unknown;
	subscribe: ( listener: () => void ) => () => void;
}

interface ElementorWindow {
	elementor?: {
		settings?: { page?: { model?: { get: ( key: string ) => unknown } } };
		$preview?: { contents: () => { find: ( selector: string ) => { html: () => string | undefined } } };
		saver?: { on: ( event: string, callback: () => void ) => void };
	};
}

declare global {
	interface Window {
		wp?: { data?: WpData; [ key: string ]: unknown };
		tinymce?: { get: ( id: string ) => { isHidden: () => boolean; getContent: () => string } | null };
	}
}

const byId = ( id: string ): HTMLInputElement | null => document.getElementById( id ) as HTMLInputElement | null;
const value = ( id: string ): string | undefined => byId( id )?.value;

/** ACF text fields on the page; null when there are none, then the stored values are used. */
function acfText(): string | null {
	const fields = document.querySelectorAll< HTMLInputElement | HTMLTextAreaElement >(
		'.acf-field[data-type="text"] input[type="text"], .acf-field[data-type="textarea"] textarea, .acf-field[data-type="wysiwyg"] textarea'
	);
	if ( ! fields.length ) {
		return null;
	}
	return Array.from( fields ).filter( ( f ) => ! f.closest( '.acf-clone' ) && f.value ).map( ( f ) => `\n<p>${ f.value }</p>` ).join( '' );
}

export function blockHost( boot: Boot ): Host {
	const data = window.wp?.data as WpData;
	const editor = (): Selectors => data.select( 'core/editor' ) as Selectors;
	let committed = '';
	let sent: Patch | null = null;
	let last: Patch = {};

	const terms = (): TermGroup[] => boot.object.terms.map( ( group ) => {
		const ids = ( editor().getEditedPostAttribute( group.restBase ) as number[] | undefined ) ?? group.items.map( ( i ) => i.id );
		const known = new Map( group.items.map( ( i ) => [ i.id, i.name ] ) );
		if ( ids.some( ( id ) => ! known.has( id ) ) ) {
			const records = ( data.select( 'core' ) as { getEntityRecords: ( k: string, n: string, q: unknown ) => { id: number; name: string }[] | null } )
				.getEntityRecords( 'taxonomy', group.taxonomy, { include: ids, per_page: 100 } );
			records?.forEach( ( r ) => known.set( r.id, r.name ) );
		}
		return { ...group, items: ids.map( ( id ) => ( { id, name: known.get( id ) ?? '' } ) ) };
	} );

	return {
		read(): Snapshot {
			const select = editor();
			const attribute = ( name: string ): string => String( select.getEditedPostAttribute( name ) ?? '' );
			const parts = select.getPermalinkParts?.();
			return {
				...boot.object,
				title: attribute( 'title' ),
				content: select.getEditedPostContent(),
				excerpt: attribute( 'excerpt' ),
				slug: attribute( 'slug' ) || ( parts?.postName ?? '' ),
				urlPattern: parts ? `${ parts.prefix }%postname%${ parts.suffix }` : boot.object.urlPattern,
				featured: Number( select.getEditedPostAttribute( 'featured_media' ) ?? 0 ),
				commentsOpen: 'open' === attribute( 'comment_status' ),
				terms: terms(),
				extra: acfText() ?? boot.object.extra,
			};
		},
		watch( changed, saved ) {
			let timer = 0;
			data.subscribe( () => {
				const select = editor();
				const saving = select.isSavingPost() && ! select.isAutosavingPost();
				if ( saving && ! sent ) {
					sent = last;
				} else if ( ! select.isSavingPost() && sent ) {
					const stored = sent;
					sent = null;
					if ( select.didPostSaveRequestSucceed() ) {
						committed = '';
						saved( stored );
					}
				}
				window.clearTimeout( timer );
				timer = window.setTimeout( changed, 300 );
			} );
		},
		commit( patch ) {
			last = patch;
			const json = JSON.stringify( patch );
			if ( json !== committed && ( '{}' !== json || '' !== committed ) ) {
				committed = json;
				( data.dispatch( 'core/editor' ) as { editPost: ( edits: Patch ) => void } ).editPost( { uxstudio_seo: patch } );
			}
		},
		isDirty: () => editor().isEditedPostDirty(),
	};
}

/** Classic editor, term edit and profile: plain form fields, read a little more than once a second. */
export function formHost( boot: Boot ): Host {
	const read = (): Snapshot => {
		const object = boot.object;
		if ( 'term' === boot.screen ) {
			return { ...object, title: value( 'name' ) ?? object.title, slug: value( 'slug' ) ?? object.slug, content: value( 'description' ) ?? object.content };
		}
		if ( 'user' === boot.screen ) {
			const select = byId( 'display_name' );
			return { ...object, title: select?.value ?? object.title, content: value( 'description' ) ?? object.content };
		}
		const tiny = window.tinymce?.get( 'content' );
		const slug = document.getElementById( 'editable-post-name-full' )?.textContent;
		return {
			...object,
			title: value( 'title' ) ?? object.title,
			content: tiny && ! tiny.isHidden() ? tiny.getContent() : value( 'content' ) ?? object.content,
			excerpt: value( 'excerpt' ) ?? object.excerpt,
			slug: value( 'post_name' ) || slug || object.slug,
			featured: Math.max( 0, Number( value( '_thumbnail_id' ) ?? object.featured ) ),
			commentsOpen: byId( 'comment_status' )?.checked ?? object.commentsOpen,
			terms: object.terms.map( ( group ) => {
				const boxes = document.getElementById( `${ group.taxonomy }checklist` );
				if ( boxes ) {
					const items = Array.from( boxes.querySelectorAll< HTMLInputElement >( 'input[type="checkbox"]:checked' ) )
						.map( ( box ) => ( { id: Number( box.value ), name: box.parentElement?.textContent?.trim() ?? '' } ) );
					return { ...group, items };
				}
				return group;
			} ),
			extra: acfText() ?? object.extra,
		};
	};
	const initial = JSON.stringify( read() );
	return {
		read,
		watch( changed ) {
			window.setInterval( changed, 800 );
		},
		commit( patch ) {
			const input = byId( 'uxstudio-seo-patch' );
			if ( input ) {
				input.value = Object.keys( patch ).length ? JSON.stringify( patch ) : '';
			}
		},
		isDirty: () => JSON.stringify( read() ) !== initial,
	};
}

/** Elementor: the panel saves on its own button and together with every save of the builder. */
export function elementorHost( boot: Boot ): Host & { save: () => Promise< void > } {
	const elementor = (): ElementorWindow[ 'elementor' ] => ( window as unknown as ElementorWindow ).elementor;
	let pending: Patch = {};
	let onSaved: ( sent: Patch ) => void = () => {};
	let dirty = false;

	const save = async (): Promise< void > => {
		if ( ! Object.keys( pending ).length ) {
			return;
		}
		const sent = pending;
		await api( `seo/meta/post/${ boot.id }`, sent );
		onSaved( sent );
	};

	const read = (): Snapshot => {
		const builder = elementor();
		const setting = ( key: string ): unknown => builder?.settings?.page?.model?.get( key );
		const html = builder?.$preview?.contents().find( `.elementor-${ boot.id }` ).html();
		const image = setting( 'post_featured_image' ) as { id?: number } | undefined;
		return {
			...boot.object,
			title: String( setting( 'post_title' ) ?? boot.object.title ),
			excerpt: String( setting( 'post_excerpt' ) ?? boot.object.excerpt ),
			content: html ?? boot.object.content,
			featured: Number( image?.id ?? boot.object.featured ),
		};
	};
	const initial = JSON.stringify( read() );

	return {
		read,
		watch( changed, saved ) {
			onSaved = saved;
			window.setInterval( changed, 1500 );
			const listen = window.setInterval( () => {
				const saver = elementor()?.saver;
				if ( saver ) {
					window.clearInterval( listen );
					saver.on( 'after:save', () => {
						dirty = false;
						void save();
					} );
					saver.on( 'before:save', () => {
						dirty = true;
					} );
				}
			}, 1000 );
		},
		commit( patch ) {
			pending = patch;
		},
		isDirty: () => dirty || JSON.stringify( read() ) !== initial,
		save,
	};
}
