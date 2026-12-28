/**
 * Work of large migration sources: chunked verification and undo with progress, and the before / after
 * comparison of pages. The server does a slice per call; these loops repeat the call.
 */
import { useState } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { api } from '../api';
import { ErrorLine } from './parts';
import type { Check, CompareCapture, CompareField, ComparePage, CompareView, HistoryRun, WorkState } from './types';

const post = < T, >( path: string, body: Record< string, unknown > ): Promise< T > => api< T >( path, { method: 'POST', body: JSON.stringify( body ) } );

interface VerifyResponse {
	verify: Record< string, Check[] >;
	done?: boolean;
	progress?: Record< string, WorkState >;
}

/** Verify the sources, call after call. Null when `alive` turned false meanwhile. */
export async function driveVerify(
	sources: string[],
	onProgress: ( state: WorkState | null ) => void,
	alive: () => boolean
): Promise< Record< string, Check[] > | null > {
	let res = await post< VerifyResponse >( 'migration/verify', { sources } );
	while ( false === res.done ) {
		if ( ! alive() ) {
			return null;
		}
		const states = Object.values( res.progress ?? {} );
		const processed = states.reduce( ( sum, s ) => sum + s.processed, 0 );
		const total = states.reduce( ( sum, s ) => sum + s.total, 0 );
		onProgress( { done: false, processed, total, progress: Math.floor( ( 100 * processed ) / Math.max( 1, total ) ) } );
		res = await post< VerifyResponse >( 'migration/verify', { sources, continue: true } );
	}
	onProgress( null );
	return alive() ? res.verify : null;
}

/** Undo a run; large runs take many calls. */
export async function driveRollback( runId: string, onProgress: ( state: WorkState | null ) => void ): Promise< { runs: HistoryRun[] } > {
	for ( ;; ) {
		const res = await post< { result: Partial< WorkState >; runs: HistoryRun[] } >( 'migration/rollback', { run_id: runId } );
		if ( false !== res.result.done ) {
			onProgress( null );
			return res;
		}
		onProgress( { done: false, processed: res.result.processed ?? 0, total: res.result.total ?? 0, progress: res.result.progress ?? 0 } );
	}
}

/** One labelled progress bar. */
export function WorkProgress( { label, state }: { label: string; state: WorkState | null } ): JSX.Element | null {
	if ( ! state ) {
		return null;
	}
	return (
		<div className="uxs-wiz-work">
			<span>
				{ label }{ ' ' }
				<span className="uxs-wiz-muted">
					{ sprintf(
						/* translators: 1: objects handled so far, 2: objects in total. */
						__( '%1$d / %2$d', 'ux-studio' ),
						state.processed,
						state.total
					) }
				</span>
			</span>
			<span className="uxs-wiz-bar" role="progressbar" aria-valuemin={ 0 } aria-valuemax={ 100 } aria-valuenow={ state.progress } aria-label={ label }>
				<span style={ { width: `${ state.progress }%` } } />
			</span>
		</div>
	);
}

function fieldLabel( field: CompareField ): string {
	const labels: Record< CompareField, string > = {
		title: __( 'Title', 'ux-studio' ),
		description: __( 'Description', 'ux-studio' ),
		canonical: __( 'Canonical address', 'ux-studio' ),
		robots: __( 'Robots', 'ux-studio' ),
		og: __( 'Social sharing tags', 'ux-studio' ),
		schema: __( 'Structured data types', 'ux-studio' ),
	};
	return labels[ field ];
}

function fieldValue( page: ComparePage, field: CompareField ): string {
	if ( 'og' === field ) {
		return Object.entries( page.og ?? {} )
			.map( ( [ key, value ] ) => `${ key }: ${ value }` )
			.join( '\n' );
	}
	if ( 'schema' === field ) {
		return ( page.schema ?? [] ).join( ', ' );
	}
	return page[ field ] ?? '';
}

/** Before / after table of a run. Renders nothing when no source of the run can compare pages. */
export function ComparePanel( { runId, switched = false }: { runId: string; switched?: boolean } ): JSX.Element | null {
	const client = useQueryClient();
	const key = [ 'migration', 'compare', runId ];
	const { data } = useQuery( { queryKey: key, queryFn: () => api< CompareView >( `migration/compare?run_id=${ encodeURIComponent( runId ) }` ) } );
	const [ work, setWork ] = useState< WorkState | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	if ( ! data?.supported ) {
		return null;
	}

	const capture = async ( phase: 'before' | 'after' ): Promise< void > => {
		setBusy( true );
		setError( null );
		try {
			let res = await post< CompareCapture >( 'migration/compare', { run_id: runId, phase, restart: true } );
			client.setQueryData( key, res );
			while ( ! res.done ) {
				setWork( { done: false, processed: res.processed, total: res.total, progress: Math.floor( ( 100 * res.processed ) / Math.max( 1, res.total ) ) } );
				res = await post< CompareCapture >( 'migration/compare', { run_id: runId, phase } );
				client.setQueryData( key, res );
			}
		} catch ( e ) {
			setError( e instanceof Error ? e.message : String( e ) );
		} finally {
			setWork( null );
			setBusy( false );
		}
	};

	const compared = data.rows.filter( ( row ) => row.before && row.after );
	const changed = compared.filter( ( row ) => row.diff.length > 0 );

	return (
		<div className="uxs-wiz-compare">
			<h3>{ __( 'Compare pages', 'ux-studio' ) }</h3>
			<p className="uxs-wiz-muted">{ __( 'Record what the pages say with the old plugin, then with UX1 Studio, and check the differences.', 'ux-studio' ) }</p>
			<div className="uxs-wiz-actions">
				<button type="button" className="button" disabled={ busy || switched } onClick={ () => void capture( 'before' ) }>
					{ __( 'Record the old pages', 'ux-studio' ) }
				</button>
				<button type="button" className="button" disabled={ busy } onClick={ () => void capture( 'after' ) }>
					{ __( 'Record the new pages', 'ux-studio' ) }
				</button>
			</div>
			<WorkProgress label={ __( 'Reading the pages…', 'ux-studio' ) } state={ work } />
			<ErrorLine text={ error } />
			{ data.rows.some( ( row ) => row.error ) && <ErrorLine text={ data.rows.find( ( row ) => row.error )?.error ?? null } /> }
			{ compared.length > 0 && (
				<p className="uxs-wiz-muted" role="status">
					{ sprintf(
						/* translators: 1: pages with a difference, 2: pages compared. */
						__( '%1$d of %2$d pages differ.', 'ux-studio' ),
						changed.length,
						compared.length
					) }
				</p>
			) }
			{ changed.length > 0 && (
				<div className="uxs-wiz-tablewrap">
					<table className="uxs-wiz-changes">
						<thead>
							<tr>
								<th>{ __( 'Page', 'ux-studio' ) }</th>
								<th>{ __( 'Field', 'ux-studio' ) }</th>
								<th>{ __( 'Before', 'ux-studio' ) }</th>
								<th>{ __( 'After', 'ux-studio' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ changed.flatMap( ( row ) =>
								row.diff.map( ( field ) => (
									<tr key={ `${ row.url }-${ field }` }>
										<td>
											<a href={ row.url } target="_blank" rel="noreferrer">
												{ row.label || row.url }
											</a>
										</td>
										<td>{ fieldLabel( field ) }</td>
										<td className="uxs-wiz-compare__value">{ row.before ? fieldValue( row.before, field ) || '-' : '-' }</td>
										<td className="uxs-wiz-compare__value">{ row.after ? fieldValue( row.after, field ) || '-' : '-' }</td>
									</tr>
								) )
							) }
						</tbody>
					</table>
				</div>
			) }
		</div>
	);
}
