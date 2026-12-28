/**
 * Statistics of one page (indexing, PageSpeed, queries) or of one query (competing pages).
 */
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { ArrowLeft, ExternalLink, Gauge, SearchCheck } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { formatDate } from '../../app/date';
import { Loading } from './Common';
import LineChart from './LineChart';
import type { Item, PageDetail, QueryDetail } from './stats-api';

export interface Selected {
	kind: 'page' | 'query';
	hash: string;
}

function Rows( { items, label, onPick }: { items: Item[]; label: string; onPick: ( hash: string ) => void } ): JSX.Element {
	return (
		<div className="uxs-table-wrap">
			<table className="uxs-table">
				<thead>
					<tr><th>{ label }</th><th>{ __( 'Clicks', 'ux-studio' ) }</th><th>{ __( 'Impressions', 'ux-studio' ) }</th><th>{ __( 'Position', 'ux-studio' ) }</th></tr>
				</thead>
				<tbody>
					{ items.map( ( row ) => (
						<tr key={ row.hash }>
							<td style={ { wordBreak: 'break-all' } }><button type="button" className="button-link" onClick={ () => onPick( row.hash ) }>{ row.value }</button></td>
							<td>{ row.clicks }</td>
							<td>{ row.impressions }</td>
							<td>{ row.position }</td>
						</tr>
					) ) }
					{ items.length ? null : <tr><td colSpan={ 4 }>{ __( 'Nothing found.', 'ux-studio' ) }</td></tr> }
				</tbody>
			</table>
		</div>
	);
}

export default function StatsDetail( { selected, period, onSelect }: { selected: Selected; period: number; onSelect: ( s: Selected | null ) => void } ): JSX.Element {
	const { kind, hash } = selected;
	const queryKey = [ 'seo', 'stats', kind, hash, period ];
	const { data, error } = useQuery( { queryKey, queryFn: () => api< PageDetail & QueryDetail >( `seo/stats/${ kind }/${ hash }?period=${ period }` ) } );
	const done = () => queryClient.invalidateQueries( { queryKey } );
	const inspect = useMutation( { mutationFn: () => api( `seo/stats/page/${ hash }/inspect`, { method: 'POST' } ), onSuccess: done } );
	const measure = useMutation( {
		// One device per request: a measurement can take a minute.
		mutationFn: async () => {
			for ( const strategy of [ 'mobile', 'desktop' ] ) {
				await api( `seo/stats/page/${ hash }/pagespeed`, { method: 'POST', body: JSON.stringify( { strategy } ) } );
			}
		},
		onSettled: done,
	} );
	const failed = error ?? inspect.error ?? measure.error;

	return (
		<>
			<button type="button" className="button" onClick={ () => onSelect( null ) }><ArrowLeft size={ 14 } /> { __( 'Back', 'ux-studio' ) }</button>
			{ failed instanceof Error ? <p className="uxs-notice__error" role="alert">{ failed.message }</p> : null }
			{ ! data ? <Loading /> : (
				<>
					<h2 className="uxs-form__section" style={ { wordBreak: 'break-all' } }>{ 'page' === kind ? data.title || data.url : data.query }</h2>
					{ 'page' === kind ? (
						<p>
							<a href={ data.url } target="_blank" rel="noreferrer">{ data.url } <ExternalLink size={ 13 } /></a>
							{ data.edit_url ? <> · <a href={ data.edit_url }>{ __( 'Edit', 'ux-studio' ) }</a></> : null }
						</p>
					) : null }
					<LineChart title={ __( 'Clicks per day', 'ux-studio' ) } points={ data.history.map( ( d ) => ( { label: d.day, value: d.clicks } ) ) } />
					<LineChart title={ __( 'Average position', 'ux-studio' ) } invert points={ data.history.map( ( d ) => ( { label: d.day, value: d.position } ) ) } />
					{ 'page' === kind ? (
						<>
							<p>{ sprintf( /* translators: %d: number of visits. */ __( 'Organic search visits (Analytics): %d', 'ux-studio' ), data.sessions ) }</p>
							<h3 className="uxs-form__section">{ __( 'Queries of this page', 'ux-studio' ) }</h3>
							<Rows items={ data.queries } label={ __( 'Query', 'ux-studio' ) } onPick={ ( h ) => onSelect( { kind: 'query', hash: h } ) } />

							<h3 className="uxs-form__section">{ __( 'Indexing by Google', 'ux-studio' ) }</h3>
							{ data.inspection ? (
								<ul className="uxs-form__help">
									<li>{ `${ data.inspection.verdict }: ${ data.inspection.coverage }` }</li>
									<li>{ sprintf( /* translators: %s: date. */ __( 'Last crawl: %s', 'ux-studio' ), formatDate( data.inspection.crawled_at, { utc: true } ) || '-' ) }</li>
									<li>{ sprintf( /* translators: %s: address. */ __( 'Canonical chosen by Google: %s', 'ux-studio' ), data.inspection.google_canonical || '-' ) }</li>
									<li>{ `robots.txt: ${ data.inspection.robots } · ${ data.inspection.indexing } · ${ data.inspection.fetch_state }` }</li>
									<li>{ sprintf( /* translators: %s: date. */ __( 'Checked: %s', 'ux-studio' ), formatDate( data.inspection.checked_at, { utc: true } ) ) }</li>
								</ul>
							) : <p className="uxs-form__help">{ __( 'Not checked yet.', 'ux-studio' ) }</p> }
							<button type="button" className="button" disabled={ inspect.isPending } onClick={ () => inspect.mutate() }><SearchCheck size={ 14 } /> { __( 'Inspect now', 'ux-studio' ) }</button>

							<h3 className="uxs-form__section">{ __( 'PageSpeed', 'ux-studio' ) }</h3>
							<button type="button" className="button" disabled={ measure.isPending } onClick={ () => measure.mutate() }><Gauge size={ 14 } /> { measure.isPending ? __( 'Measuring…', 'ux-studio' ) : __( 'Measure now', 'ux-studio' ) }</button>
							{ data.pagespeed.length ? (
								<div className="uxs-table-wrap">
									<table className="uxs-table">
										<thead>
											<tr><th>{ __( 'Date', 'ux-studio' ) }</th><th>{ __( 'Device', 'ux-studio' ) }</th><th>{ __( 'Score', 'ux-studio' ) }</th><th>LCP (ms)</th><th>CLS</th><th>TBT (ms)</th></tr>
										</thead>
										<tbody>
											{ data.pagespeed.map( ( m ) => (
												<tr key={ `${ m.strategy }-${ m.checked_at }` }>
													<td>{ formatDate( m.checked_at, { utc: true } ) }</td>
													<td>{ 'mobile' === m.strategy ? __( 'Mobile', 'ux-studio' ) : __( 'Desktop', 'ux-studio' ) }</td>
													<td>{ m.score }</td>
													<td>{ m.lcp }</td>
													<td>{ m.cls }</td>
													<td>{ m.tbt }</td>
												</tr>
											) ) }
										</tbody>
									</table>
								</div>
							) : null }
						</>
					) : (
						<>
							<h3 className="uxs-form__section">{ __( 'Pages shown for this query', 'ux-studio' ) }</h3>
							<Rows items={ data.pages } label={ __( 'Page', 'ux-studio' ) } onPick={ ( h ) => onSelect( { kind: 'page', hash: h } ) } />
						</>
					) }
				</>
			) }
		</>
	);
}
