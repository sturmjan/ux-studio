/**
 * Site analyzer: the whole site in the background, one public address on demand, score history.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { CircleAlert, CircleCheck, CircleX, Info, Play, SearchCheck } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { formatDate } from '../../app/date';
import { Loading } from './Common';
import LineChart from './LineChart';
import PartGate from './PartGate';

interface Check {
	id: string;
	status: 'pass' | 'warn' | 'fail' | 'info';
	count: number;
	value: string;
	items: { label: string; url?: string }[];
	title: string;
	help: string;
	tab: string;
}

interface Result {
	id: string;
	url: string;
	score: string;
	failed: string;
	warnings: string;
	passed: string;
	created_at: string;
	results: Check[];
}

type Row = Omit< Result, 'results' >;

interface Payload {
	status: { running: boolean; processed: number };
	latest: Result | null;
	history: Row[];
	pages: Row[];
}

const KEY = [ 'seo', 'analysis' ];

function StatusIcon( { status }: { status: Check[ 'status' ] } ): JSX.Element {
	const map = {
		pass: [ CircleCheck, __( 'Passed', 'ux-studio' ), '#15803d' ],
		warn: [ CircleAlert, __( 'Warning', 'ux-studio' ), '#b45309' ],
		fail: [ CircleX, __( 'Failed', 'ux-studio' ), '#b91c1c' ],
		info: [ Info, __( 'Information', 'ux-studio' ), 'currentColor' ],
	} as const;
	const [ Icon, label, color ] = map[ status ];
	return <Icon size={ 16 } color={ color } aria-label={ label } />;
}

/** Switch to another tab of the SEO page (listened to by its page component). */
function openTab( tab: string ): void {
	window.dispatchEvent( new CustomEvent( 'uxs-seo-tab', { detail: tab } ) );
}

function Report( { result }: { result: Result } ): JSX.Element {
	return (
		<>
			<div className="uxs-cards">
				{ ( [ [ result.score, __( 'Score of 100', 'ux-studio' ) ], [ result.failed, __( 'Failed', 'ux-studio' ) ], [ result.warnings, __( 'Warnings', 'ux-studio' ) ], [ result.passed, __( 'Passed', 'ux-studio' ) ] ] as const ).map( ( [ num, label ] ) => (
					<div className="uxs-card" key={ label }>
						<div className="uxs-card__num">{ num }</div>
						<div className="uxs-card__label">{ label }</div>
					</div>
				) ) }
			</div>
			<p className="uxs-form__help" style={ { wordBreak: 'break-all' } }>{ `${ result.url } · ${ formatDate( result.created_at, { utc: true } ) }` }</p>
			{ result.results.map( ( c ) => (
				<details key={ c.id } open={ 'fail' === c.status }>
					<summary>
						<StatusIcon status={ c.status } /> { c.title }
						{ c.count && 'pass' !== c.status ? ` (${ c.count })` : '' }
					</summary>
					<p className="uxs-form__help">{ c.help }</p>
					{ c.value ? <p style={ { wordBreak: 'break-all' } }><code>{ c.value }</code></p> : null }
					{ c.items.length ? (
						<ul>
							{ c.items.map( ( item, i ) => (
								<li key={ i } style={ { wordBreak: 'break-all' } }>{ item.url ? <a href={ item.url }>{ item.label }</a> : item.label }</li>
							) ) }
						</ul>
					) : null }
					{ c.tab && 'pass' !== c.status ? <p><button type="button" className="button-link" onClick={ () => openTab( c.tab ) }>{ __( 'Go to the fix', 'ux-studio' ) }</button></p> : null }
				</details>
			) ) }
		</>
	);
}

function AnalysisTabs(): JSX.Element {
	const [ url, setUrl ] = useState( '' );
	const [ shown, setShown ] = useState< number | null >( null );
	const { data, error } = useQuery( {
		queryKey: KEY,
		queryFn: () => api< Payload >( 'seo/analysis' ),
		refetchInterval: ( query ) => ( query.state.data?.status.running ? 5000 : false ),
	} );
	const one = useQuery( { queryKey: [ ...KEY, shown ], queryFn: () => api< Result >( `seo/analysis/${ shown }` ), enabled: null !== shown } );
	const refresh = () => queryClient.invalidateQueries( { queryKey: KEY } );
	const start = useMutation( { mutationFn: () => api( 'seo/analysis/start', { method: 'POST' } ), onSuccess: refresh } );
	const check = useMutation( {
		mutationFn: () => api< Result >( 'seo/analysis/page', { method: 'POST', body: JSON.stringify( { url } ) } ),
		onSuccess: ( result ) => {
			setShown( Number( result.id ) );
			void refresh();
		},
	} );
	const failed = error ?? start.error ?? check.error ?? one.error;
	if ( ! data ) {
		return failed instanceof Error ? <p className="uxs-notice__error" role="alert">{ failed.message }</p> : <Loading />;
	}
	const result = null !== shown ? one.data : data.latest;

	return (
		<>
			<div className="uxs-actions">
				<button type="button" className="button button-primary" disabled={ start.isPending || data.status.running } onClick={ () => { setShown( null ); start.mutate(); } }>
					<Play size={ 14 } /> { __( 'Analyze this site', 'ux-studio' ) }
				</button>
				{ data.status.running ? <span role="status">{ sprintf( /* translators: %d: number of posts. */ __( 'Running, %d posts read', 'ux-studio' ), data.status.processed ) }</span> : null }
			</div>
			<form className="uxs-actions" onSubmit={ ( e ) => { e.preventDefault(); if ( url ) { check.mutate(); } } }>
				<input type="text" className="uxs-input" style={ { flex: '1 1 320px', maxWidth: 520 } } value={ url } aria-label={ __( 'Address to check', 'ux-studio' ) } placeholder={ __( 'Address of any public page, also of a competitor', 'ux-studio' ) } onChange={ ( e ) => setUrl( e.target.value ) } />
				<button type="submit" className="button" disabled={ ! url || check.isPending }><SearchCheck size={ 14 } /> { check.isPending ? __( 'Checking…', 'ux-studio' ) : __( 'Check the page', 'ux-studio' ) }</button>
			</form>
			{ failed instanceof Error ? <p className="uxs-notice__error" role="alert">{ failed.message }</p> : null }
			{ result ? <Report result={ result } /> : <p className="uxs-form__help">{ __( 'Nothing analyzed yet.', 'ux-studio' ) }</p> }

			{ data.history.length > 1 ? <LineChart title={ __( 'Score of the site', 'ux-studio' ) } points={ [ ...data.history ].reverse().map( ( h ) => ( { label: h.created_at, value: Number( h.score ) } ) ) } /> : null }
			{ ( [ [ __( 'Site analyses', 'ux-studio' ), data.history ], [ __( 'Checked pages', 'ux-studio' ), data.pages ] ] as const ).map( ( [ label, rows ] ) => (
				rows.length ? (
					<div key={ label }>
						<h2 className="uxs-form__section">{ label }</h2>
						<div className="uxs-table-wrap">
							<table className="uxs-table">
								<thead><tr><th>{ __( 'Date', 'ux-studio' ) }</th><th>{ __( 'Address', 'ux-studio' ) }</th><th>{ __( 'Score', 'ux-studio' ) }</th></tr></thead>
								<tbody>
									{ rows.map( ( row ) => (
										<tr key={ row.id }>
											<td><button type="button" className="button-link" onClick={ () => setShown( Number( row.id ) ) }>{ formatDate( row.created_at, { utc: true } ) }</button></td>
											<td style={ { wordBreak: 'break-all' } }>{ row.url }</td>
											<td>{ row.score }</td>
										</tr>
									) ) }
								</tbody>
							</table>
						</div>
					</div>
				) : null
			) ) }
		</>
	);
}

export default function Analysis(): JSX.Element {
	return (
		<PartGate part="stats">
			<AnalysisTabs />
		</PartGate>
	);
}
