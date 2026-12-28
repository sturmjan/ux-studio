/**
 * Where the content being edited comes from, per screen.
 */
import { api } from './api';
import type { Host } from './engine';
import { seoChanges } from './logic';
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
		saver?: {
			on: ( event: string, callback: ( args?: { status?: string } ) => void ) => void;
			setFlagEditorChange?: ( status: boolean ) => void;
		};
	};
	$e?: { internal?: ( command: string, args: { status: boolean } ) => void };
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
					// What the editor is about to send, which is not necessarily what the panel last handed over.
					sent = ( select.getEditedPostAttribute( 'uxstudio_seo' ) as Patch | undefined ) ?? {};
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
			const json = JSON.stringify( patch );
			if ( json !== committed && ( '{}' !== json || '' !== committed ) ) {
				committed = json;
				// No undo step: the panel has its own undo, and a score written after Ctrl+Z would destroy redo.
				( data.dispatch( 'core/editor' ) as { editPost: ( edits: Patch, options: { undoIgnore: boolean } ) => void } )
					.editPost( { uxstudio_seo: patch }, { undoIgnore: true } );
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

export type SaveStatus = 'saving' | 'saved' | 'edited' | { error: string };

/** Elementor: the panel saves on its own button and together with every save of the builder; both report how it went. */
export function elementorHost( boot: Boot, report: ( status: SaveStatus ) => void ): Host & { save: () => Promise< void > } {
	const elementor = (): ElementorWindow[ 'elementor' ] => ( window as unknown as ElementorWindow ).elementor;
	let pending: Patch = {};
	let onSaved: ( sent: Patch ) => void = () => {};
	let dirty = false;
	let autosaving = false;
	let flagged = '{}';

	/** Turns on the save button of the builder, which also arms its own warning on leaving. */
	const markModified = (): void => {
		const page = window as unknown as ElementorWindow;
		if ( page.$e?.internal ) {
			page.$e.internal( 'document/save/set-is-modified', { status: true } );
		} else {
			page.elementor?.saver?.setFlagEditorChange?.( true );
		}
	};
	window.addEventListener( 'beforeunload', ( event ) => {
		if ( '{}' !== JSON.stringify( seoChanges( pending ) ) ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	const save = async (): Promise< void > => {
		if ( ! Object.keys( pending ).length ) {
			report( 'saved' );
			return;
		}
		const sent = pending;
		report( 'saving' );
		try {
			await api( `seo/meta/post/${ boot.id }`, sent );
		} catch ( e: unknown ) {
			// The builder has saved its part and turned its button off, the fields are still waiting.
			markModified();
			report( { error: e instanceof Error ? e.message : String( e ) } );
			return;
		}
		onSaved( sent );
		// Something may have been typed while the request was on its way.
		report( pending === sent || '{}' === JSON.stringify( seoChanges( pending ) ) ? 'saved' : 'edited' );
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
						// An autosave must not publish the SEO fields.
						if ( ! autosaving ) {
							void save();
						}
					} );
					saver.on( 'before:save', ( args ) => {
						dirty = true;
						autosaving = 'autosave' === args?.status;
					} );
				}
			}, 1000 );
		},
		commit( patch ) {
			pending = patch;
			const changes = JSON.stringify( seoChanges( patch ) );
			if ( changes !== flagged ) {
				flagged = changes;
				report( 'edited' );
				if ( '{}' !== changes ) {
					markModified();
				}
			}
		},
		isDirty: () => dirty || JSON.stringify( read() ) !== initial,
		save,
	};
}
