/**
 * Titles and descriptions of many pages at once: inline edit, filters, CSV export and recalculation of scores.
 */
import { useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { Download, Eye, RefreshCw, Sparkles } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { navigate } from '../../app/route';
import { analyze } from '../../../packages/seo-analyzer/src/analyze';
import { textWidth, DESCRIPTION_FONT_SIZE, DESCRIPTION_MAX_WIDTH, TITLE_FONT_SIZE, TITLE_MAX_WIDTH } from '../../../packages/seo-analyzer/src/measure';
import type { ObjectType } from '../../../packages/seo-analyzer/src/types';
import { GooglePreview } from '../../../packages/seo-preview/src/search';
import '../../../packages/seo-preview/src/styles.css';
import { previewLabels } from '../../seo-editor/i18n';
import { csvCell, widthState } from '../../seo-editor/logic';
import { widthNotes } from '../../seo-editor/ui';
import { Loading } from './Common';
import { updateDrafts, useDrafts } from './drafts';
import { chunks, removeSent, type Draft, type Drafts } from './pure';
import { hasToc } from '../../seo-editor/logic';

interface Row {
	type: 'post' | 'term';
	id: number;
	name: string;
	status: string;
	url: string;
	editUrl: string;
	title: string;
	description: string;
	resolvedTitle: string;
	resolvedDescription: string;
	keyword: string;
	score: number;
	noindex: boolean;
}

interface Listing {
	rows: Row[];
	next: number;
}

interface Options {
	postTypes: { name: string; label: string }[];
	taxonomies: { name: string; label: string }[];
	postTypesOn: string[];
	taxonomiesOn: string[];
}

interface Scored {
	id: number;
	type: ObjectType;
	title: string;
	description: string;
	url: string;
	keywords: string[];
	content: string;
	score: number;
	locale: string;
	siteUrl: string;
	images: { src: string; alt: string }[];
	keywordUsedElsewhere?: boolean;
	product?: { hasSchema?: boolean; reviewsEnabled?: boolean };
}

// The content route takes 50 and saving 100; each batch spends one write of the per-user rate limit.
const BATCH = 50;
const SAVE_BATCH = 100;

function Width( { text, size, max }: { text: string; size: number; max: number } ): JSX.Element {
	const width = textWidth( text, size );
	const state = widthState( width, max );
	return (
		<span className="uxs-form__help" style={ { display: 'block', color: 'long' === state ? 'var(--uxs-danger-text)' : 'good' === state ? 'var(--uxs-success-text)' : undefined } }>
			{ sprintf( '%1$d / %2$d px', width, max ) } · { widthNotes()[ state ] }
		</span>
	);
}

export default function BulkEditor(): JSX.Element {
	const options = useQuery( { queryKey: [ 'seo', 'editor', 'options' ], queryFn: () => api< Options >( 'seo/editor/options' ) } );
	const [ object, setObject ] = useState( 'post:post' );
	const [ filter, setFilter ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ cursors, setCursors ] = useState< number[] >( [ 0 ] );
	const drafts = useDrafts();
	const [ preview, setPreview ] = useState( 0 );
	const [ progress, setProgress ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const stop = useRef( false );
	const [ ticked, setTicked ] = useState< number[] >( [] );

	const [ kind = 'post', subtype = 'post' ] = object.split( ':' );
	const after = cursors[ cursors.length - 1 ] ?? 0;
	const path = ( cursor: number, limit: number ): string =>
		`seo/editor/bulk?kind=${ kind }&subtype=${ subtype }&filter=${ filter }&search=${ encodeURIComponent( search ) }&after=${ cursor }&limit=${ limit }`;
	const key = [ 'seo', 'editor', 'bulk', object, filter, search, after ];
	const listing = useQuery( { queryKey: key, queryFn: () => api< Listing >( path( after, 25 ) ) } );

	const reset = (): void => {
		setCursors( [ 0 ] );
		setPreview( 0 );
		setTicked( [] );
	};
	const run = async ( work: () => Promise< void > ): Promise< void > => {
		setBusy( true );
		setError( '' );
		stop.current = false;
		try {
			await work();
		} catch ( e ) {
			setError( e instanceof Error ? e.message : String( e ) );
		}
		setBusy( false );
	};

	const save = (): Promise< void > => run( async () => {
		const done: Drafts = {};
		let refused = 0;
		try {
			for ( const batch of chunks( Object.entries( drafts ), SAVE_BATCH ) ) {
				const items = batch.map( ( [ key, draft ] ) => {
					const [ type, id ] = key.split( ':' );
					return { type, id: Number( id ), ...draft };
				} );
				const saved = await api< { type: string; id: number }[] >( 'seo/editor/bulk', { method: 'POST', body: JSON.stringify( { items } ) } );
				const written = new Set( saved.map( ( row ) => `${ row.type }:${ row.id }` ) );
				batch.forEach( ( [ key, draft ] ) => {
					if ( written.has( key ) ) {
						done[ key ] = draft;
					} else {
						refused++;
					}
				} );
			}
		} finally {
			// The fresh rows come first, so a field never falls back to the old text.
			await queryClient.invalidateQueries( { queryKey: [ 'seo', 'editor', 'bulk' ] } );
			updateDrafts( ( current ) => removeSent( current, done ) );
		}
		if ( refused ) {
			throw new Error( sprintf( /* translators: %d: rows. */ __( 'Rows that could not be saved: %d. They stay here.', 'ux-studio' ), refused ) );
		}
	} );

	/** Every row of the current filter, in pages. */
	const walk = async ( limit: number, each: ( rows: Row[] ) => Promise< void > ): Promise< void > => {
		let cursor = 0;
		do {
			const page = await api< Listing >( path( cursor, limit ) );
			await each( page.rows );
			cursor = page.next;
		} while ( cursor && ! stop.current );
	};

	const exportCsv = (): Promise< void > => run( async () => {
		const lines = [ [ 'id', 'type', 'name', 'url', 'seo_title', 'seo_description', 'keyword', 'score', 'noindex' ].map( csvCell ).join( ',' ) ];
		await walk( 200, async ( rows ) => {
			rows.forEach( ( r ) => lines.push( [ r.id, subtype, r.name, r.url, r.resolvedTitle, r.resolvedDescription, r.keyword, r.score, r.noindex ? 1 : 0 ].map( csvCell ).join( ',' ) ) );
			setProgress( sprintf( /* translators: %d: rows. */ __( 'Rows: %d', 'ux-studio' ), lines.length - 1 ) );
		} );
		const link = document.createElement( 'a' );
		link.href = URL.createObjectURL( new Blob( [ '\uFEFF' + lines.join( '\r\n' ) ], { type: 'text/csv;charset=utf-8' } ) );
		link.download = `seo-${ subtype }.csv`;
		link.click();
		URL.revokeObjectURL( link.href );
		setProgress( '' );
	} );

	const recalculate = (): Promise< void > => run( async () => {
		let done = 0;
		await walk( BATCH, async ( rows ) => {
			if ( ! rows.length ) {
				return;
			}
			const content = await api< Scored[] >( `seo/editor/content?kind=${ kind }&ids=${ rows.map( ( r ) => r.id ).join( ',' ) }` );
			const items = content.map( ( c ) => ( {
				id: c.id,
				type: kind,
				old: c.score,
				score: analyze( {
					type: c.type, locale: c.locale, title: c.title, description: c.description, url: c.url, content: c.content, keywords: c.keywords, siteUrl: c.siteUrl,
					images: c.images, keywordUsedElsewhere: c.keywordUsedElsewhere, hasToc: hasToc( c.content ), product: c.product,
				} ).score,
			} ) ).filter( ( c ) => c.score !== c.old && c.score > 0 );
			if ( items.length ) {
				await api( 'seo/editor/bulk', { method: 'POST', body: JSON.stringify( { items: items.map( ( { id, type, score } ) => ( { id, type, score } ) ) } ) } );
			}
			done += content.length;
			setProgress( sprintf( /* translators: %d: pages. */ __( 'Scored: %d', 'ux-studio' ), done ) );
		} );
		await queryClient.invalidateQueries( { queryKey: [ 'seo', 'editor', 'bulk' ] } );
	} );

	if ( options.isLoading || ! options.data ) {
		return <Loading />;
	}
	const types = [
		...options.data.postTypes.filter( ( t ) => options.data.postTypesOn.includes( t.name ) ).map( ( t ) => ( { value: `post:${ t.name }`, label: t.label } ) ),
		...options.data.taxonomies.filter( ( t ) => options.data.taxonomiesOn.includes( t.name ) ).map( ( t ) => ( { value: `term:${ t.name }`, label: t.label } ) ),
	];
	const changes = Object.keys( drafts ).length;
	const failure = error || ( listing.error instanceof Error ? listing.error.message : '' );

	return (
		<>
			<div className="uxs-groups">
				<div className="uxs-actions">
					<select className="uxs-input" aria-label={ __( 'Content type', 'ux-studio' ) } value={ object } onChange={ ( e ) => {
						setObject( e.target.value );
						reset();
					} }>
						{ types.map( ( t ) => <option key={ t.value } value={ t.value }>{ t.label }</option> ) }
					</select>
					<select className="uxs-input" aria-label={ __( 'Filter', 'ux-studio' ) } value={ filter } onChange={ ( e ) => {
						setFilter( e.target.value );
						reset();
					} }>
						<option value="">{ __( 'Everything', 'ux-studio' ) }</option>
						<option value="missing_title">{ __( 'Title from the template', 'ux-studio' ) }</option>
						<option value="missing_description">{ __( 'Description from the template', 'ux-studio' ) }</option>
						<option value="duplicate_title">{ __( 'Duplicate title', 'ux-studio' ) }</option>
						<option value="duplicate_description">{ __( 'Duplicate description', 'ux-studio' ) }</option>
						<option value="too_long">{ __( 'Too long', 'ux-studio' ) }</option>
						<option value="noindex">{ __( 'Hidden from search engines', 'ux-studio' ) }</option>
					</select>
					<input className="uxs-input" type="search" aria-label={ __( 'Search', 'ux-studio' ) } placeholder={ __( 'Search', 'ux-studio' ) } value={ search } onChange={ ( e ) => {
						setSearch( e.target.value );
						reset();
					} } />
				</div>
				<div className="uxs-actions">
					<button type="button" className="button button-primary" disabled={ busy || ! changes } onClick={ () => void save() }>
						{ sprintf( /* translators: %d: changed rows. */ __( 'Save changes (%d)', 'ux-studio' ), changes ) }
					</button>
					<button type="button" className="button" disabled={ busy } onClick={ () => void exportCsv() }><Download size={ 14 } /> { __( 'Export CSV', 'ux-studio' ) }</button>
					<button type="button" className="button" disabled={ busy } onClick={ () => void recalculate() }><RefreshCw size={ 14 } /> { __( 'Recalculate scores', 'ux-studio' ) }</button>
					{ busy ? <button type="button" className="button" onClick={ () => {
						stop.current = true;
					} }>{ __( 'Stop', 'ux-studio' ) }</button> : null }
					{ ticked.length ? (
						<button type="button" className="button" disabled={ busy || changes > 0 } onClick={ () => navigate( 'module', { id: 'ai-markdown', tab: 'bulk', type: kind, ids: ticked.join( ',' ), n: Date.now() } ) }>
							<Sparkles size={ 14 } /> { sprintf( /* translators: %d: ticked rows. */ __( 'AI suggestions for ticked rows (%d)', 'ux-studio' ), ticked.length ) }
						</button>
					) : null }
					<span role="status">{ progress }</span>
				</div>
			</div>
			{ failure ? <p className="uxs-notice__error" role="alert">{ failure }</p> : null }
			{ changes ? (
				<p className="uxs-notice is-warning" role="status">
					{ sprintf( /* translators: %d: rows. */ __( 'Rows with unsaved changes: %d. They stay here while you search, filter and turn pages.', 'ux-studio' ), changes ) }
				</p>
			) : null }
			<p className="uxs-form__help">{ __( 'Filters and scores work from the index of published content. An empty field uses the template.', 'ux-studio' ) }</p>
			{ listing.isLoading || ! listing.data ? <Loading /> : (
				<div className="uxs-table-wrap">
					<table className="uxs-table">
						<thead>
							<tr>
								<th>{ __( 'Page', 'ux-studio' ) }</th>
								<th>{ __( 'SEO title', 'ux-studio' ) }</th>
								<th>{ __( 'SEO description', 'ux-studio' ) }</th>
								<th>{ __( 'Score', 'ux-studio' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ listing.data.rows.map( ( row ) => {
								const draftKey = `${ row.type }:${ row.id }`;
								const draft = drafts[ draftKey ] ?? {};
								const title = draft.title ?? row.title;
								const description = draft.description ?? row.description;
								const shownTitle = title && ! title.includes( '%' ) ? title : row.resolvedTitle;
								const shownDescription = description && ! description.includes( '%' ) ? description : row.resolvedDescription;
								const edit = ( patch: Draft ): void => updateDrafts( ( current ) => ( { ...current, [ draftKey ]: { ...current[ draftKey ], ...patch } } ) );
								return (
									<tr key={ row.id }>
										<td>
											<input type="checkbox" aria-label={ sprintf( /* translators: %s: page. */ __( 'Tick %s', 'ux-studio' ), row.name ) } checked={ ticked.includes( row.id ) } onChange={ ( e ) => setTicked( e.target.checked ? [ ...ticked, row.id ] : ticked.filter( ( id ) => id !== row.id ) ) } />{ ' ' }
											<a href={ row.editUrl }>{ row.name || `#${ row.id }` }</a>
											{ row.noindex ? <span className="uxs-form__help"> noindex</span> : null }
											<br />
											<button type="button" className="button button-small" aria-expanded={ preview === row.id } onClick={ () => setPreview( preview === row.id ? 0 : row.id ) }>
												<Eye size={ 14 } /> { __( 'Preview', 'ux-studio' ) }
											</button>
											{ preview === row.id ? <GooglePreview device="mobile" labels={ previewLabels() } data={ { title: shownTitle, description: shownDescription, url: row.url } } /> : null }
										</td>
										<td>
											<input className="uxs-input" type="text" aria-label={ sprintf( /* translators: %s: page. */ __( 'SEO title of %s', 'ux-studio' ), row.name ) } value={ title } placeholder={ row.resolvedTitle } onChange={ ( e ) => edit( { title: e.target.value } ) } />
											<Width text={ shownTitle } size={ TITLE_FONT_SIZE } max={ TITLE_MAX_WIDTH } />
										</td>
										<td>
											<textarea className="uxs-input" rows={ 2 } aria-label={ sprintf( /* translators: %s: page. */ __( 'SEO description of %s', 'ux-studio' ), row.name ) } value={ description } placeholder={ row.resolvedDescription } onChange={ ( e ) => edit( { description: e.target.value } ) } />
											<Width text={ shownDescription } size={ DESCRIPTION_FONT_SIZE } max={ DESCRIPTION_MAX_WIDTH } />
										</td>
										<td>{ row.score || '-' }</td>
									</tr>
								);
							} ) }
							{ ! listing.data.rows.length ? <tr><td colSpan={ 4 }>{ __( 'Nothing found.', 'ux-studio' ) }</td></tr> : null }
						</tbody>
					</table>
				</div>
			) }
			<div className="uxs-actions">
				<button type="button" className="button" disabled={ cursors.length < 2 } onClick={ () => {
					setTicked( [] );
					setCursors( cursors.slice( 0, -1 ) );
				} }>{ __( 'Previous', 'ux-studio' ) }</button>
				<button type="button" className="button" disabled={ ! listing.data?.next } onClick={ () => {
					if ( listing.data?.next ) {
						setTicked( [] );
						setCursors( [ ...cursors, listing.data.next ] );
					}
				} }>{ __( 'Next', 'ux-studio' ) }</button>
			</div>
		</>
	);
}
