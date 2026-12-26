/**
 * Links: report, broken links, bulk change, keyword map and settings.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { Check, ExternalLink, Pencil, Plus, RefreshCw, Trash2, Undo2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { TabsNav } from '../../app/SubNav';
import { formatDate } from '../../app/date';
import { Loading } from './Common';
import PartGate from './PartGate';
import SectionForm from './SectionForm';

type Tab = 'report' | 'broken' | 'change' | 'keywords' | 'settings';
type View = 'links' | 'orphans' | 'anchors' | 'redirected';

interface Source {
	source_id?: number | string | null;
	title?: string;
	edit_url?: string;
	url_view?: string;
}

interface ReportRow extends Source {
	url?: string;
	anchor?: string;
	kind?: string;
	redirected?: string;
	uses?: string;
	targets?: string;
	links_out?: string;
}

interface Paged< T > {
	items: T[];
	total: number;
	page: number;
	per_page: number;
}

interface Report extends Paged< ReportRow > {
	scan: { running?: boolean; processed?: number; finished?: number };
	enabled: boolean;
	handed_over: boolean;
}

interface BrokenRow extends Source {
	url_hash: string;
	url: string;
	state: string;
	code: string;
	error: string;
	checked_at: string | null;
	sources: string;
}

interface Broken extends Paged< BrokenRow > {
	counts: Record< string, number >;
	check_enabled: boolean;
	can_redirect: boolean;
}

interface Spec {
	action: 'url' | 'anchor' | 'unlink' | 'keywords';
	find: string;
	replace: string;
	match: 'exact' | 'prefix';
	anchor_from: string;
	anchor_to: string;
}

interface Preview {
	items: ( Source & { source_id: number; count: number; skipped: number; blocked: string; before: string; after: string } )[];
	cursor: number;
}

interface ChangeResult {
	changed?: number;
	reverted?: number;
	skipped: { id: number; reason: string }[];
}

interface HistoryRow {
	batch: string;
	summary: string;
	created_at: string;
	posts: string;
	reverted: string;
}

interface KeywordRow {
	phrase: string;
	url: string;
	forms: string;
}

const EMPTY_SPEC: Spec = { action: 'url', find: '', replace: '', match: 'exact', anchor_from: '', anchor_to: '' };

function ErrorText( { error }: { error: unknown } ): JSX.Element | null {
	return error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null;
}

function Post( { row }: { row: Source } ): JSX.Element | null {
	if ( ! row.source_id ) {
		return null;
	}
	return (
		<>
			<a href={ row.edit_url || undefined }>{ row.title || `#${ row.source_id }` }</a>{ ' ' }
			{ row.url_view ? (
				<a href={ row.url_view } target="_blank" rel="noreferrer" aria-label={ __( 'View', 'ux-studio' ) }>
					<ExternalLink size={ 13 } />
				</a>
			) : null }
		</>
	);
}

function Pager( { data, onPage }: { data: Paged< unknown >; onPage: ( page: number ) => void } ): JSX.Element {
	const pages = Math.max( 1, Math.ceil( data.total / data.per_page ) );
	return (
		<div className="uxs-actions uxs-pager">
			<button type="button" className="button" disabled={ data.page <= 1 } onClick={ () => onPage( data.page - 1 ) }>{ __( 'Previous', 'ux-studio' ) }</button>
			<span>{ sprintf( /* translators: 1: page, 2: pages, 3: rows. */ __( 'Page %1$d of %2$d (%3$d rows)', 'ux-studio' ), data.page, pages, data.total ) }</span>
			<button type="button" className="button" disabled={ data.page >= pages } onClick={ () => onPage( data.page + 1 ) }>{ __( 'Next', 'ux-studio' ) }</button>
		</div>
	);
}

function ReportTab(): JSX.Element {
	const [ view, setView ] = useState< View >( 'links' );
	const [ kind, setKind ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const { data, error } = useQuery( {
		queryKey: [ 'seo', 'links', 'report', view, kind, search, page ],
		queryFn: () => api< Report >( `seo/links/report?${ new URLSearchParams( { view, kind, search, page: String( page ) } ) }` ),
		refetchInterval: ( query ) => ( query.state.data?.scan.running ? 5000 : false ),
	} );
	const scan = useMutation( {
		mutationFn: () => api( 'seo/links/scan', { method: 'POST' } ),
		onSuccess: () => queryClient.invalidateQueries( { queryKey: [ 'seo', 'links' ] } ),
	} );
	const views: [ View, string ][] = [
		[ 'links', __( 'All links', 'ux-studio' ) ],
		[ 'orphans', __( 'Orphaned content', 'ux-studio' ) ],
		[ 'anchors', __( 'Anchor texts', 'ux-studio' ) ],
		[ 'redirected', __( 'Redirected targets', 'ux-studio' ) ],
	];

	return (
		<>
			{ data?.handed_over ? <p className="uxs-form__help">{ __( 'The Link Manager module is on, so it handles the attributes of links in content. The settings here still apply to comments.', 'ux-studio' ) }</p> : null }
			<div className="uxs-actions">
				<select value={ view } onChange={ ( e ) => { setView( e.target.value as View ); setPage( 1 ); } } aria-label={ __( 'Report', 'ux-studio' ) }>
					{ views.map( ( [ id, label ] ) => <option key={ id } value={ id }>{ label }</option> ) }
				</select>
				{ 'orphans' !== view ? (
					<select value={ kind } onChange={ ( e ) => { setKind( e.target.value ); setPage( 1 ); } } aria-label={ __( 'Link type', 'ux-studio' ) }>
						<option value="">{ __( 'Internal and external', 'ux-studio' ) }</option>
						<option value="internal">{ __( 'Internal', 'ux-studio' ) }</option>
						<option value="external">{ __( 'External', 'ux-studio' ) }</option>
					</select>
				) : null }
				<input type="search" className="uxs-input" value={ search } placeholder={ __( 'Search', 'ux-studio' ) } aria-label={ __( 'Search', 'ux-studio' ) } onChange={ ( e ) => { setSearch( e.target.value ); setPage( 1 ); } } />
				<button type="button" className="button" disabled={ scan.isPending || data?.scan.running } onClick={ () => scan.mutate() }>
					<RefreshCw size={ 14 } /> { __( 'Scan all content', 'ux-studio' ) }
				</button>
				<span className="uxs-form__help" role="status">
					{ data?.scan.running
						? sprintf( /* translators: %d: number of posts. */ __( 'Scanning, %d done', 'ux-studio' ), data.scan.processed ?? 0 )
						: data?.scan.finished
							? sprintf( /* translators: %s: date. */ __( 'Last full scan: %s', 'ux-studio' ), formatDate( new Date( data.scan.finished * 1000 ).toISOString() ) )
							: __( 'Not scanned yet, the report holds only content saved since this part was switched on.', 'ux-studio' ) }
				</span>
			</div>
			<ErrorText error={ error ?? scan.error } />
			{ ! data ? <Loading /> : (
				<>
					<div className="uxs-table-wrap">
						<table className="uxs-table">
							<thead>
								<tr>
									{ 'anchors' === view ? (
										<>
											<th>{ __( 'Anchor text', 'ux-studio' ) }</th>
											<th>{ __( 'Uses', 'ux-studio' ) }</th>
											<th>{ __( 'Different targets', 'ux-studio' ) }</th>
										</>
									) : (
										<>
											<th>{ __( 'Content', 'ux-studio' ) }</th>
											{ 'orphans' === view ? <th>{ __( 'Outgoing links', 'ux-studio' ) }</th> : (
												<>
													<th>{ __( 'Address', 'ux-studio' ) }</th>
													<th>{ __( 'Anchor text', 'ux-studio' ) }</th>
												</>
											) }
										</>
									) }
								</tr>
							</thead>
							<tbody>
								{ data.items.map( ( row, i ) => (
									<tr key={ i }>
										{ 'anchors' === view ? (
											<>
												<td>{ row.anchor || __( '(empty)', 'ux-studio' ) }</td>
												<td>{ row.uses }</td>
												<td>{ row.targets }</td>
											</>
										) : (
											<>
												<td><Post row={ row } /></td>
												{ 'orphans' === view ? <td>{ row.links_out }</td> : (
													<>
														<td style={ { wordBreak: 'break-all' } }>
															{ row.url }{ ' ' }
															{ '1' === String( row.redirected ) ? <span className="uxs-badge is-warning">{ __( 'Redirected', 'ux-studio' ) }</span> : null }
														</td>
														<td>{ row.anchor }</td>
													</>
												) }
											</>
										) }
									</tr>
								) ) }
								{ data.items.length ? null : <tr><td colSpan={ 3 }>{ __( 'Nothing found.', 'ux-studio' ) }</td></tr> }
							</tbody>
						</table>
					</div>
					<Pager data={ data } onPage={ setPage } />
				</>
			) }
		</>
	);
}

function BrokenTab( { onFix }: { onFix: ( spec: Spec ) => void } ): JSX.Element {
	const [ state, setState ] = useState( 'broken' );
	const [ page, setPage ] = useState( 1 );
	const [ target, setTarget ] = useState< Record< string, string > >( {} );
	const { data, error } = useQuery( {
		queryKey: [ 'seo', 'links', 'broken', state, page ],
		queryFn: () => api< Broken >( `seo/links/broken?state=${ state }&page=${ page }` ),
	} );
	const refresh = () => queryClient.invalidateQueries( { queryKey: [ 'seo', 'links', 'broken' ] } );
	const act = useMutation( {
		mutationFn: ( body: { url_hash: string; action: string } ) => api( 'seo/links/broken/action', { method: 'POST', body: JSON.stringify( body ) } ),
		onSuccess: refresh,
	} );
	const redirect = useMutation( {
		mutationFn: ( body: { from: string; to: string } ) => api( 'seo/links/broken/redirect', { method: 'POST', body: JSON.stringify( body ) } ),
		onSuccess: refresh,
	} );
	const states: [ string, string ][] = [
		[ 'broken', __( 'Broken', 'ux-studio' ) ],
		[ 'suspect', __( 'Waiting for a second check', 'ux-studio' ) ],
		[ 'restricted', __( 'Refuses automated checks', 'ux-studio' ) ],
		[ 'ok', __( 'Working', 'ux-studio' ) ],
		[ 'pending', __( 'Not checked yet', 'ux-studio' ) ],
		[ 'skipped', __( 'Not checked for safety or by your list', 'ux-studio' ) ],
		[ 'ignored', __( 'Ignored', 'ux-studio' ) ],
	];
	const host = window.location.host;

	return (
		<>
			{ data && ! data.check_enabled ? <p className="uxs-form__help">{ __( 'Checking is off. Switch it on in Settings, it needs SEO output and at least one content scan.', 'ux-studio' ) }</p> : null }
			<div className="uxs-actions">
				<select value={ state } onChange={ ( e ) => { setState( e.target.value ); setPage( 1 ); } } aria-label={ __( 'State', 'ux-studio' ) }>
					{ states.map( ( [ id, label ] ) => <option key={ id } value={ id }>{ `${ label } (${ data?.counts[ id ] ?? 0 })` }</option> ) }
				</select>
			</div>
			<ErrorText error={ error ?? act.error ?? redirect.error } />
			{ ! data ? <Loading /> : (
				<>
					<div className="uxs-table-wrap">
						<table className="uxs-table">
							<thead>
								<tr>
									<th>{ __( 'Address', 'ux-studio' ) }</th>
									<th>{ __( 'Result', 'ux-studio' ) }</th>
									<th>{ __( 'Content', 'ux-studio' ) }</th>
									<th>{ __( 'Actions', 'ux-studio' ) }</th>
								</tr>
							</thead>
							<tbody>
								{ data.items.map( ( row ) => (
									<tr key={ row.url_hash }>
										<td style={ { wordBreak: 'break-all' } }>{ row.url }</td>
										<td>{ Number( row.code ) ? row.code : row.error }</td>
										<td>
											<Post row={ row } />
											{ Number( row.sources ) > 1 ? ` +${ Number( row.sources ) - 1 }` : '' }
										</td>
										<td>
											<div className="uxs-actions">
												<button type="button" className="button" onClick={ () => onFix( { ...EMPTY_SPEC, action: 'url', find: row.url } ) }><Pencil size={ 13 } /> { __( 'Edit address', 'ux-studio' ) }</button>
												<button type="button" className="button" onClick={ () => onFix( { ...EMPTY_SPEC, action: 'unlink', find: row.url } ) }><Trash2 size={ 13 } /> { __( 'Unlink', 'ux-studio' ) }</button>
												<button type="button" className="button" onClick={ () => act.mutate( { url_hash: row.url_hash, action: 'recheck' } ) }><RefreshCw size={ 13 } /> { __( 'Check again', 'ux-studio' ) }</button>
												<button type="button" className="button" onClick={ () => act.mutate( { url_hash: row.url_hash, action: 'ignored' === state ? 'unignore' : 'ignore' } ) }>{ 'ignored' === state ? __( 'Stop ignoring', 'ux-studio' ) : __( 'Ignore', 'ux-studio' ) }</button>
											</div>
											{ data.can_redirect && row.url.includes( `//${ host }/` ) ? (
												<div className="uxs-actions">
													<input type="url" className="uxs-input" placeholder={ __( 'Redirect to address', 'ux-studio' ) } aria-label={ __( 'Redirect to address', 'ux-studio' ) } value={ target[ row.url_hash ] ?? '' } onChange={ ( e ) => setTarget( { ...target, [ row.url_hash ]: e.target.value } ) } />
													<button type="button" className="button" disabled={ ! target[ row.url_hash ] || redirect.isPending } onClick={ () => redirect.mutate( { from: row.url, to: target[ row.url_hash ] ?? '' } ) }>{ __( 'Create redirect', 'ux-studio' ) }</button>
												</div>
											) : null }
										</td>
									</tr>
								) ) }
								{ data.items.length ? null : <tr><td colSpan={ 4 }>{ __( 'Nothing found.', 'ux-studio' ) }</td></tr> }
							</tbody>
						</table>
					</div>
					<Pager data={ data } onPage={ setPage } />
				</>
			) }
		</>
	);
}

function ChangeTab( { initial }: { initial: Spec } ): JSX.Element {
	const [ spec, setSpec ] = useState< Spec >( initial );
	const [ preview, setPreview ] = useState< Preview | null >( null );
	const [ picked, setPicked ] = useState< number[] >( [] );
	const [ result, setResult ] = useState< ChangeResult | null >( null );
	const history = useQuery( { queryKey: [ 'seo', 'links', 'history' ], queryFn: () => api< HistoryRow[] >( 'seo/links/changes/history' ) } );
	const set = ( patch: Partial< Spec > ): void => {
		setSpec( { ...spec, ...patch } );
		setPreview( null );
		setResult( null );
	};
	const look = useMutation( {
		mutationFn: ( cursor: number ) => api< Preview >( 'seo/links/changes/preview', { method: 'POST', body: JSON.stringify( { ...spec, cursor } ) } ),
		onSuccess: ( data ) => {
			setPreview( data );
			setPicked( data.items.filter( ( i ) => ! i.blocked && i.count ).map( ( i ) => i.source_id ) );
		},
	} );
	const done = ( data: ChangeResult ): void => {
		setResult( data );
		setPreview( null );
		void queryClient.invalidateQueries( { queryKey: [ 'seo', 'links' ] } );
	};
	const apply = useMutation( {
		mutationFn: () => api< ChangeResult >( 'seo/links/changes/apply', { method: 'POST', body: JSON.stringify( { ...spec, ids: picked } ) } ),
		onSuccess: done,
	} );
	const revert = useMutation( {
		mutationFn: ( batch: string ) => api< ChangeResult >( 'seo/links/changes/revert', { method: 'POST', body: JSON.stringify( { batch } ) } ),
		onSuccess: done,
	} );
	const input = ( key: 'find' | 'replace' | 'anchor_from' | 'anchor_to', label: string ): JSX.Element => (
		<div className="uxs-form__row">
			<label htmlFor={ `uxs-link-${ key }` }>{ label }</label>
			<input id={ `uxs-link-${ key }` } type="text" value={ spec[ key ] } onChange={ ( e ) => set( { [ key ]: e.target.value } ) } />
		</div>
	);

	return (
		<>
			<div className="uxs-form">
				<div className="uxs-form__row">
					<label htmlFor="uxs-link-action">{ __( 'What to change', 'ux-studio' ) }</label>
					<select id="uxs-link-action" value={ spec.action } onChange={ ( e ) => set( { action: e.target.value as Spec[ 'action' ] } ) }>
						<option value="url">{ __( 'Address of links', 'ux-studio' ) }</option>
						<option value="anchor">{ __( 'Anchor text', 'ux-studio' ) }</option>
						<option value="unlink">{ __( 'Remove links, keep the text', 'ux-studio' ) }</option>
						<option value="keywords">{ __( 'Write links of the keyword map into content', 'ux-studio' ) }</option>
					</select>
				</div>
				{ 'keywords' !== spec.action ? input( 'find', __( 'Address the links lead to', 'ux-studio' ) ) : null }
				{ 'url' === spec.action ? input( 'replace', __( 'New address', 'ux-studio' ) ) : null }
				{ 'url' === spec.action || 'unlink' === spec.action ? (
					<div className="uxs-form__row">
						<label htmlFor="uxs-link-match">{ __( 'Match', 'ux-studio' ) }</label>
						<select id="uxs-link-match" value={ spec.match } onChange={ ( e ) => set( { match: e.target.value as Spec[ 'match' ] } ) }>
							<option value="exact">{ __( 'Exactly this address', 'ux-studio' ) }</option>
							<option value="prefix">{ __( 'Every address starting with it', 'ux-studio' ) }</option>
						</select>
					</div>
				) : null }
				{ 'anchor' === spec.action ? input( 'anchor_from', __( 'Current anchor text (empty means any)', 'ux-studio' ) ) : null }
				{ 'anchor' === spec.action ? input( 'anchor_to', __( 'New anchor text', 'ux-studio' ) ) : null }
			</div>
			<p className="uxs-form__help">{ __( 'Posts are taken from the link report, so scan the content first. Every change keeps a revision and can be reverted here.', 'ux-studio' ) }</p>
			<button type="button" className="button button-primary" disabled={ look.isPending } onClick={ () => look.mutate( 0 ) }>{ __( 'Preview', 'ux-studio' ) }</button>
			<ErrorText error={ look.error ?? apply.error ?? revert.error } />
			{ result ? (
				<div className="uxs-notice" role="status">
					<p><Check size={ 14 } /> { sprintf( /* translators: %d: number of posts. */ __( '%d posts updated.', 'ux-studio' ), result.changed ?? result.reverted ?? 0 ) }</p>
					{ result.skipped.map( ( s ) => <p key={ s.id }>{ `#${ s.id }: ${ s.reason }` }</p> ) }
				</div>
			) : null }
			{ preview ? (
				<>
					<div className="uxs-table-wrap">
						<table className="uxs-table">
							<thead>
								<tr><th /><th>{ __( 'Content', 'ux-studio' ) }</th><th>{ __( 'Before and after', 'ux-studio' ) }</th></tr>
							</thead>
							<tbody>
								{ preview.items.map( ( item ) => (
									<tr key={ item.source_id }>
										<td>
											<input type="checkbox" aria-label={ item.title } disabled={ !! item.blocked || ! item.count } checked={ picked.includes( item.source_id ) } onChange={ ( e ) => setPicked( e.target.checked ? [ ...picked, item.source_id ] : picked.filter( ( id ) => id !== item.source_id ) ) } />
										</td>
										<td>
											<Post row={ item } />
											<div className="uxs-form__help">
												{ sprintf( /* translators: 1: changed links, 2: skipped links. */ __( '%1$d to change, %2$d left as they are', 'ux-studio' ), item.count, item.skipped ) }
											</div>
											{ item.blocked ? <span className="uxs-badge is-warning">{ item.blocked }</span> : null }
										</td>
										<td style={ { wordBreak: 'break-all' } }>
											<code>{ item.before }</code>
											<br />
											<code>{ item.after }</code>
										</td>
									</tr>
								) ) }
								{ preview.items.length ? null : <tr><td colSpan={ 3 }>{ __( 'Nothing found.', 'ux-studio' ) }</td></tr> }
							</tbody>
						</table>
					</div>
					<div className="uxs-actions">
						<button type="button" className="button button-primary" disabled={ ! picked.length || apply.isPending } onClick={ () => apply.mutate() }>{ __( 'Apply to selected', 'ux-studio' ) }</button>
						{ preview.cursor ? <button type="button" className="button" disabled={ look.isPending } onClick={ () => look.mutate( preview.cursor ) }>{ __( 'Next batch', 'ux-studio' ) }</button> : null }
					</div>
				</>
			) : null }
			{ history.data?.length ? (
				<>
					<h2 className="uxs-form__section">{ __( 'History', 'ux-studio' ) }</h2>
					<div className="uxs-table-wrap">
						<table className="uxs-table">
							<tbody>
								{ history.data.map( ( row ) => (
									<tr key={ row.batch }>
										<td>{ formatDate( row.created_at.replace( ' ', 'T' ) + 'Z' ) }</td>
										<td style={ { wordBreak: 'break-all' } }>{ row.summary }</td>
										<td>{ row.posts }</td>
										<td>
											{ Number( row.reverted ) >= Number( row.posts )
												? <span className="uxs-badge">{ __( 'Reverted', 'ux-studio' ) }</span>
												: <button type="button" className="button" disabled={ revert.isPending } onClick={ () => revert.mutate( row.batch ) }><Undo2 size={ 13 } /> { __( 'Revert', 'ux-studio' ) }</button> }
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				</>
			) : null }
		</>
	);
}

function KeywordsTab(): JSX.Element {
	const [ draft, setDraft ] = useState< KeywordRow[] | null >( null );
	const query = useQuery( {
		queryKey: [ 'seo', 'links', 'keywords' ],
		queryFn: () => api< { phrase: string; url: string; forms: string[] }[] >( 'seo/links/keywords' ),
	} );
	const save = useMutation( {
		mutationFn: ( rows: KeywordRow[] ) => api< { phrase: string; url: string; forms: string[] }[] >( 'seo/links/keywords', { method: 'POST', body: JSON.stringify( { rows } ) } ),
		onSuccess: ( data ) => {
			queryClient.setQueryData( [ 'seo', 'links', 'keywords' ], data );
			setDraft( null );
		},
	} );
	if ( ! query.data ) {
		return <Loading />;
	}
	const rows = draft ?? query.data.map( ( r ) => ( { phrase: r.phrase, url: r.url, forms: r.forms.join( ', ' ) } ) );
	const change = ( index: number, patch: Partial< KeywordRow > ): void => setDraft( rows.map( ( r, i ) => ( i === index ? { ...r, ...patch } : r ) ) );
	const cell = ( index: number, key: keyof KeywordRow, label: string ): JSX.Element => (
		<td><input type="text" aria-label={ label } value={ rows[ index ]?.[ key ] ?? '' } onChange={ ( e ) => change( index, { [ key ]: e.target.value } ) } /></td>
	);

	return (
		<>
			<p className="uxs-form__help">{ __( 'Each phrase gets a link to its address. Switch on linking while the page is shown in Settings, or write the links into content in Bulk change.', 'ux-studio' ) }</p>
			<div className="uxs-table-wrap">
				<table className="uxs-table">
					<thead>
						<tr><th>{ __( 'Phrase', 'ux-studio' ) }</th><th>{ __( 'Address', 'ux-studio' ) }</th><th>{ __( 'Other forms (comma separated)', 'ux-studio' ) }</th><th /></tr>
					</thead>
					<tbody>
						{ rows.map( ( _, i ) => (
							<tr key={ i }>
								{ cell( i, 'phrase', __( 'Phrase', 'ux-studio' ) ) }
								{ cell( i, 'url', __( 'Address', 'ux-studio' ) ) }
								{ cell( i, 'forms', __( 'Other forms (comma separated)', 'ux-studio' ) ) }
								<td><button type="button" className="button" aria-label={ __( 'Remove', 'ux-studio' ) } onClick={ () => setDraft( rows.filter( ( __unused, j ) => j !== i ) ) }><Trash2 size={ 13 } /></button></td>
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
			<ErrorText error={ save.error } />
			<div className="uxs-actions">
				<button type="button" className="button" onClick={ () => setDraft( [ ...rows, { phrase: '', url: '', forms: '' } ] ) }><Plus size={ 14 } /> { __( 'Add phrase', 'ux-studio' ) }</button>
				<button type="button" className="button button-primary" disabled={ ! draft || save.isPending } onClick={ () => save.mutate( rows ) }>{ __( 'Save changes', 'ux-studio' ) }</button>
			</div>
		</>
	);
}

function LinksTabs(): JSX.Element {
	const [ tab, setTab ] = useState< Tab >( 'report' );
	const [ fix, setFix ] = useState< Spec >( EMPTY_SPEC );
	const tabs: [ Tab, string ][] = [
		[ 'report', __( 'Report', 'ux-studio' ) ],
		[ 'broken', __( 'Broken links', 'ux-studio' ) ],
		[ 'change', __( 'Bulk change', 'ux-studio' ) ],
		[ 'keywords', __( 'Keyword map', 'ux-studio' ) ],
		[ 'settings', __( 'Settings', 'ux-studio' ) ],
	];
	return (
		<>
			<TabsNav level={ 2 }>
				{ tabs.map( ( [ id, label ] ) => (
					<button key={ id } className={ tab === id ? 'is-active' : '' } onClick={ () => setTab( id ) }>{ label }</button>
				) ) }
			</TabsNav>
			{ 'report' === tab && <ReportTab /> }
			{ 'broken' === tab && <BrokenTab onFix={ ( spec ) => { setFix( spec ); setTab( 'change' ); } } /> }
			{ 'change' === tab && <ChangeTab initial={ fix } /> }
			{ 'keywords' === tab && <KeywordsTab /> }
			{ 'settings' === tab && <SectionForm section="links" intro={ <p className="uxs-form__help">{ __( 'Attributes are added while the page is shown, stored content stays as it is.', 'ux-studio' ) }</p> } /> }
		</>
	);
}

export default function Links(): JSX.Element {
	return (
		<PartGate part="links">
			<LinksTabs />
		</PartGate>
	);
}
