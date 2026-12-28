/**
 * Statistics from Google: overview, pages, queries, competing pages, tracked keywords and setup.
 */
import { useEffect, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { Download } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { TabsNav } from '../../app/SubNav';
import { formatDate } from '../../app/date';
import { Loading } from './Common';
import LineChart from './LineChart';
import PartGate from './PartGate';
import StatsDetail, { type Selected } from './StatsDetail';
import StatsSetup from './StatsSetup';
import { download, type Compare, type Item, type Overview, type Status, type Totals } from './stats-api';

type Tab = 'overview' | 'pages' | 'queries' | 'competing' | 'tracked' | 'setup';

interface Paged {
	items: Item[];
	total: number;
	page: number;
	per_page: number;
}

function ErrorText( { error }: { error: unknown } ): JSX.Element | null {
	return error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null;
}

/** Shown instead of empty lists while the first collection has not been summarised yet. */
function Preparing( { status }: { status: Status } ): JSX.Element {
	return (
		<div className="uxs-notice" role="status">
			<p>{ __( 'The lists of pages and queries are being prepared. They appear when the collection finishes, this page checks by itself.', 'ux-studio' ) }</p>
			<p>{ status.pending ? sprintf( /* translators: %d: number of steps. */ __( 'Collecting data, %d steps waiting.', 'ux-studio' ), status.pending ) : __( 'The data are loaded, the lists are being calculated.', 'ux-studio' ) }</p>
			{ status.backfill ? <p>{ sprintf( /* translators: 1: date reached, 2: date to reach. */ __( 'History is loaded down to %1$s, the goal is %2$s.', 'ux-studio' ), formatDate( status.backfill.next ), formatDate( status.backfill.until ) ) }</p> : null }
		</div>
	);
}

const noData = (): string => __( 'no data for the period before', 'ux-studio' );

function change( now: number, before: number, known: boolean ): string {
	if ( ! known ) {
		return '-';
	}
	const delta = Math.round( ( now - before ) * 100 ) / 100;
	return `${ delta > 0 ? '+' : '' }${ delta }`;
}

function Cards( { current, previous, compare }: { current: Totals; previous: Totals; compare: Compare } ): JSX.Element {
	const cards: [ keyof Totals, string ][] = [
		[ 'clicks', __( 'Clicks', 'ux-studio' ) ],
		[ 'impressions', __( 'Impressions', 'ux-studio' ) ],
		[ 'ctr', __( 'Click-through rate (%)', 'ux-studio' ) ],
		[ 'position', __( 'Average position', 'ux-studio' ) ],
		[ 'sessions', __( 'Organic visits', 'ux-studio' ) ],
	];
	return (
		<div className="uxs-cards">
			{ cards.map( ( [ key, label ] ) => (
				<div className="uxs-card" key={ key }>
					<div className="uxs-card__num">{ current[ key ] }</div>
					<div className="uxs-card__label">{ label }</div>
					<div className="uxs-form__help">{ ( 'sessions' === key ? compare.sessions : compare.search ) ? change( current[ key ], previous[ key ], true ) : `- (${ noData() })` }</div>
				</div>
			) ) }
		</div>
	);
}

function ItemTable( { items, kind, compare, onPick }: { items: Item[]; kind: 'page' | 'query'; compare: Compare; onPick: ( s: Selected ) => void } ): JSX.Element {
	return (
		<>
		{ compare.search || ! items.length ? null : <p className="uxs-form__help">{ `- = ${ noData() }` }</p> }
		<div className="uxs-table-wrap">
			<table className="uxs-table">
				<thead>
					<tr>
						<th>{ 'page' === kind ? __( 'Page', 'ux-studio' ) : __( 'Query', 'ux-studio' ) }</th>
						<th>{ __( 'Clicks', 'ux-studio' ) }</th>
						<th>{ __( 'Change', 'ux-studio' ) }</th>
						<th>{ __( 'Impressions', 'ux-studio' ) }</th>
						<th>{ __( 'Position', 'ux-studio' ) }</th>
						<th>{ __( 'Position before', 'ux-studio' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ items.map( ( row ) => (
						<tr key={ row.hash }>
							<td style={ { wordBreak: 'break-all' } }>
								<button type="button" className="button-link" onClick={ () => onPick( { kind, hash: row.hash } ) }>{ row.value }</button>
								{ 'query' === kind && row.pages > 1 ? <span className="uxs-badge is-warning">{ sprintf( /* translators: %d: number of pages. */ __( '%d pages', 'ux-studio' ), row.pages ) }</span> : null }
							</td>
							<td>{ row.clicks }</td>
							<td>{ change( row.clicks, row.prev_clicks, compare.search ) }</td>
							<td>{ row.impressions }</td>
							<td>{ row.position || '-' }</td>
							<td>{ row.prev_position || '-' }</td>
						</tr>
					) ) }
					{ items.length ? null : <tr><td colSpan={ 6 }>{ __( 'Nothing found.', 'ux-studio' ) }</td></tr> }
				</tbody>
			</table>
		</div>
		</>
	);
}

function List( { kind, period, cannibal, compare, onPick }: { kind: 'page' | 'query'; period: number; cannibal?: boolean; compare: Compare; onPick: ( s: Selected ) => void } ): JSX.Element {
	const [ sort, setSort ] = useState( 'clicks' );
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const params = new URLSearchParams( { kind, period: String( period ), sort, search, page: String( page ), ...( cannibal ? { cannibal: '1' } : {} ) } );
	const { data, error } = useQuery( { queryKey: [ 'seo', 'stats', 'items', params.toString() ], queryFn: () => api< Paged >( `seo/stats/items?${ params }` ) } );
	const csv = useMutation( {
		mutationFn: () => api< { filename: string; csv: string } >( `seo/stats/export?${ params }` ),
		onSuccess: ( file ) => download( file.filename, file.csv ),
	} );
	const sorts: [ string, string ][] = [
		[ 'clicks', __( 'Most clicks', 'ux-studio' ) ],
		[ 'impressions', __( 'Most impressions', 'ux-studio' ) ],
		[ 'position', __( 'Best position', 'ux-studio' ) ],
		[ 'gain', __( 'Winning', 'ux-studio' ) ],
		[ 'loss', __( 'Losing', 'ux-studio' ) ],
	];
	const pages = data ? Math.max( 1, Math.ceil( data.total / data.per_page ) ) : 1;

	return (
		<>
			{ cannibal ? <p className="uxs-form__help">{ __( 'Queries for which Google shows more than one of your pages. Sometimes that is fine, often one page should be strengthened and the others merged or linked to it.', 'ux-studio' ) }</p> : null }
			<div className="uxs-actions">
				<select value={ sort } aria-label={ __( 'Order', 'ux-studio' ) } onChange={ ( e ) => { setSort( e.target.value ); setPage( 1 ); } }>
					{ sorts.map( ( [ id, label ] ) => <option key={ id } value={ id }>{ label }</option> ) }
				</select>
				<input type="search" className="uxs-input" value={ search } aria-label={ __( 'Search', 'ux-studio' ) } placeholder={ __( 'Search', 'ux-studio' ) } onChange={ ( e ) => { setSearch( e.target.value ); setPage( 1 ); } } />
				<button type="button" className="button" disabled={ csv.isPending } onClick={ () => csv.mutate() }><Download size={ 14 } /> { __( 'Export CSV', 'ux-studio' ) }</button>
			</div>
			<ErrorText error={ error ?? csv.error } />
			{ ! data ? <Loading /> : (
				<>
					<ItemTable items={ data.items } kind={ kind } compare={ compare } onPick={ onPick } />
					<div className="uxs-actions uxs-pager">
						<button type="button" className="button" disabled={ data.page <= 1 } onClick={ () => setPage( data.page - 1 ) }>{ __( 'Previous', 'ux-studio' ) }</button>
						<span>{ sprintf( /* translators: 1: page, 2: pages, 3: rows. */ __( 'Page %1$d of %2$d (%3$d rows)', 'ux-studio' ), data.page, pages, data.total ) }</span>
						<button type="button" className="button" disabled={ data.page >= pages } onClick={ () => setPage( data.page + 1 ) }>{ __( 'Next', 'ux-studio' ) }</button>
					</div>
				</>
			) }
		</>
	);
}

function OverviewTab( { period, status, onPick }: { period: number; status: Status; onPick: ( s: Selected ) => void } ): JSX.Element {
	const { data, error } = useQuery( { queryKey: [ 'seo', 'stats', 'overview', period ], queryFn: () => api< Overview >( `seo/stats/overview?period=${ period }` ) } );
	if ( error ) {
		return <ErrorText error={ error } />;
	}
	if ( ! data ) {
		return <Loading />;
	}
	if ( data.empty ) {
		return <p className="uxs-form__help">{ __( 'No data yet. Connect Google in Setup and load the latest days, the collection runs in the background.', 'ux-studio' ) }</p>;
	}
	const current = data.series.filter( ( d ) => d.current );
	const compare = status.compare[ period ] ?? { search: true, sessions: true };
	return (
		<>
			<p className="uxs-form__help">{ sprintf( /* translators: 1: first day, 2: last day. */ __( '%1$s to %2$s, compared with the period before', 'ux-studio' ), formatDate( data.from ), formatDate( data.to ) ) }</p>
			<Cards current={ data.current } previous={ data.previous } compare={ compare } />
			<LineChart title={ __( 'Clicks per day', 'ux-studio' ) } points={ current.map( ( d ) => ( { label: d.day, value: d.clicks } ) ) } />
			<LineChart title={ __( 'Impressions per day', 'ux-studio' ) } points={ current.map( ( d ) => ( { label: d.day, value: d.impressions } ) ) } />
			{ status.preparing ? <Preparing status={ status } /> : (
			<>
			<h2 className="uxs-form__section">{ __( 'Winning pages', 'ux-studio' ) }</h2>
			<ItemTable items={ data.winners } kind="page" compare={ compare } onPick={ onPick } />
			<h2 className="uxs-form__section">{ __( 'Losing pages', 'ux-studio' ) }</h2>
			<ItemTable items={ data.losers } kind="page" compare={ compare } onPick={ onPick } />
			<h2 className="uxs-form__section">{ __( 'Queries by position', 'ux-studio' ) }</h2>
			<div className="uxs-table-wrap">
				<table className="uxs-table">
					<thead><tr><th>{ __( 'Position', 'ux-studio' ) }</th><th>{ __( 'Queries', 'ux-studio' ) }</th><th>{ __( 'Change', 'ux-studio' ) }</th></tr></thead>
					<tbody>
						{ data.buckets.map( ( b ) => <tr key={ b.label }><td>{ b.label }</td><td>{ b.current }</td><td>{ change( b.current, b.previous, compare.search ) }</td></tr> ) }
					</tbody>
				</table>
			</div>
			</>
			) }
			{ ( [ [ __( 'Devices', 'ux-studio' ), data.devices ], [ __( 'Countries', 'ux-studio' ), data.countries ] ] as const ).map( ( [ label, rows ] ) => (
				<div key={ label }>
					<h2 className="uxs-form__section">{ label }</h2>
					<div className="uxs-table-wrap">
						<table className="uxs-table">
							<thead><tr><th>{ label }</th><th>{ __( 'Clicks', 'ux-studio' ) }</th><th>{ __( 'Impressions', 'ux-studio' ) }</th></tr></thead>
							<tbody>{ rows.map( ( r ) => <tr key={ r.value }><td>{ r.value.toUpperCase() }</td><td>{ r.clicks }</td><td>{ r.impressions }</td></tr> ) }</tbody>
						</table>
					</div>
				</div>
			) ) }
		</>
	);
}

function TrackedTab( { period, compare, onPick }: { period: number; compare: Compare; onPick: ( s: Selected ) => void } ): JSX.Element {
	const { data, error } = useQuery( { queryKey: [ 'seo', 'stats', 'tracked', period ], queryFn: () => api< ( Item & { history: { day: string; position: number }[] } )[] >( `seo/stats/tracked?period=${ period }` ) } );
	if ( error ) {
		return <ErrorText error={ error } />;
	}
	if ( ! data ) {
		return <Loading />;
	}
	return data.length ? (
		<>
			<ItemTable items={ data } kind="query" compare={ compare } onPick={ onPick } />
			{ data.filter( ( k ) => k.history.length > 1 ).map( ( k ) => (
				<LineChart key={ k.hash } title={ sprintf( /* translators: %s: keyword. */ __( 'Position of "%s"', 'ux-studio' ), k.value ) } invert points={ k.history.map( ( d ) => ( { label: d.day, value: d.position } ) ) } />
			) ) }
		</>
	) : <p className="uxs-form__help">{ __( 'Add the keywords to follow in Setup.', 'ux-studio' ) }</p>;
}

function StatisticsTabs(): JSX.Element {
	const status = useQuery( {
		queryKey: [ 'seo', 'stats', 'status' ],
		queryFn: () => api< Status >( 'seo/stats/status' ),
		refetchInterval: ( query ) => ( query.state.data?.pending || query.state.data?.preparing ? 15000 : false ),
	} );
	const preparing = !! status.data?.preparing;
	// The lists were read while they were still empty.
	useEffect( () => {
		if ( ! preparing ) {
			void queryClient.invalidateQueries( { queryKey: [ 'seo', 'stats' ], predicate: ( query ) => 'status' !== query.queryKey[ 2 ] } );
		}
	}, [ preparing ] );
	const [ tab, setTab ] = useState< Tab >( 'overview' );
	const [ period, setPeriod ] = useState( 28 );
	const [ selected, setSelected ] = useState< Selected | null >( null );
	const tabs: [ Tab, string ][] = [
		[ 'overview', __( 'Overview', 'ux-studio' ) ],
		[ 'pages', __( 'Pages', 'ux-studio' ) ],
		[ 'queries', __( 'Queries', 'ux-studio' ) ],
		[ 'competing', __( 'Competing pages', 'ux-studio' ) ],
		[ 'tracked', __( 'Tracked keywords', 'ux-studio' ) ],
		[ 'setup', __( 'Setup', 'ux-studio' ) ],
	];
	if ( ! status.data ) {
		return status.error ? <ErrorText error={ status.error } /> : <Loading />;
	}
	const s = status.data;
	const compare = s.compare[ period ] ?? { search: true, sessions: true };

	return (
		<>
			{ ! s.seo_enabled ? <p className="uxs-notice__error">{ __( 'SEO output is off, so nothing is collected in the background. Switch it on in the Overview tab.', 'ux-studio' ) }</p> : null }
			{ s.error ? <p className="uxs-notice__error" role="alert">{ sprintf( /* translators: 1: date, 2: error. */ __( 'Last error (%1$s): %2$s', 'ux-studio' ), formatDate( s.error.time ), s.error.message ) }</p> : null }
			<p className="uxs-form__help" role="status">
				{ s.pending ? sprintf( /* translators: %d: number of steps. */ __( 'Collecting data, %d steps waiting.', 'ux-studio' ), s.pending ) : s.last_day ? sprintf( /* translators: %s: date. */ __( 'Data up to %s.', 'ux-studio' ), formatDate( s.last_day ) ) : '' }
			</p>
			<TabsNav level={ 2 }>
				{ tabs.map( ( [ id, label ] ) => (
					<button key={ id } className={ tab === id ? 'is-active' : '' } onClick={ () => { setTab( id ); setSelected( null ); } }>{ label }</button>
				) ) }
			</TabsNav>
			{ 'setup' === tab ? <StatsSetup status={ s } /> : (
				<>
					<div className="uxs-actions">
						<select value={ period } aria-label={ __( 'Period', 'ux-studio' ) } onChange={ ( e ) => setPeriod( Number( e.target.value ) ) }>
							{ [ 7, 28, 90 ].map( ( d ) => <option key={ d } value={ d }>{ sprintf( /* translators: %d: number of days. */ __( 'Last %d days', 'ux-studio' ), d ) }</option> ) }
						</select>
					</div>
					{ selected ? <StatsDetail selected={ selected } period={ period } onSelect={ setSelected } /> : (
						<>
							{ s.preparing && 'overview' !== tab ? <Preparing status={ s } /> : null }
							{ 'overview' === tab && <OverviewTab period={ period } status={ s } onPick={ setSelected } /> }
							{ ! s.preparing && 'pages' === tab && <List key="pages" kind="page" period={ period } compare={ compare } onPick={ setSelected } /> }
							{ ! s.preparing && 'queries' === tab && <List key="queries" kind="query" period={ period } compare={ compare } onPick={ setSelected } /> }
							{ ! s.preparing && 'competing' === tab && <List key="competing" kind="query" period={ period } compare={ compare } cannibal onPick={ setSelected } /> }
							{ ! s.preparing && 'tracked' === tab && <TrackedTab period={ period } compare={ compare } onPick={ setSelected } /> }
						</>
					) }
				</>
			) }
		</>
	);
}

export default function Statistics(): JSX.Element {
	return (
		<PartGate part="stats">
			<StatisticsTabs />
		</PartGate>
	);
}
