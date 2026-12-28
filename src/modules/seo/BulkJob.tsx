/**
 * One bulk job: progress and control, the review table, approval and putting old values back.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { ArrowLeft, Pause, Play, RotateCcw, Undo2, X } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { type Item, type Job, statusLabel } from './ai';
import { Loading } from './Common';
import { EMPTY_REVIEW, ItemsTable, type Review, isTicked } from './ItemsTable';
import { cleanSelection, forgetDecided } from './pure';

const PAGE = 50;
const BUSY = [ 'scanning', 'running', 'applying' ];
const FILTERS = [ 'proposed', 'applied', 'failed', 'conflict', 'skipped', 'rejected', 'reverted' ];

interface Decision {
	items?: number[];
	edits?: Record< number, string >;
}

/** Ids of every proposal without a warning and not unticked, over all pages. */
async function cleanIds( job: number, ticked: Review[ 'ticked' ] ): Promise< number[] > {
	const ids: number[] = [];
	for ( let after = 0; ; ) {
		const batch = await api< Item[] >( `seo/ai/jobs/${ job }/items?status=proposed&after=${ after }&limit=500` );
		ids.push( ...cleanSelection( batch, ticked ) );
		const last = batch[ batch.length - 1 ];
		if ( batch.length < 500 || ! last ) {
			return ids;
		}
		after = last.id;
	}
}

/** Putting back is done in portions by the server; repeat while it makes progress. */
async function revert( job: number, items?: number[] ): Promise< { reverted: number; conflicts: number } > {
	const total = { reverted: 0, conflicts: 0 };
	for ( let round = 0; round < 50; round++ ) {
		const out = await api< { reverted: number; conflicts: number; remaining: number } >( `seo/ai/jobs/${ job }/revert`, {
			method: 'POST',
			body: JSON.stringify( items ? { items } : {} ),
		} );
		total.reverted += out.reverted;
		total.conflicts = out.conflicts;
		if ( ! out.remaining || ! out.reverted ) {
			break;
		}
	}
	return total;
}

export default function BulkJob( { id, onBack }: { id: number; onBack: () => void } ): JSX.Element {
	const [ status, setStatus ] = useState( 'proposed' );
	// First id of every visited page (keyset paging).
	const [ cursors, setCursors ] = useState< number[] >( [ 0 ] );
	const [ review, setReview ] = useState< Review >( EMPTY_REVIEW );
	const after = cursors[ cursors.length - 1 ] ?? 0;

	const job = useQuery( {
		queryKey: [ 'seo', 'ai', 'job', id ],
		queryFn: () => api< Job >( `seo/ai/jobs/${ id }` ),
		refetchInterval: ( query ) => ( BUSY.includes( query.state.data?.status ?? '' ) ? 3000 : false ),
	} );
	const busy = BUSY.includes( job.data?.status ?? '' );
	const items = useQuery( {
		// The counts are part of the key: rows are read again whenever the job moves on.
		queryKey: [ 'seo', 'ai', 'items', id, status, after, JSON.stringify( job.data?.counts ?? {} ) ],
		queryFn: () => api< Item[] >( `seo/ai/jobs/${ id }/items?status=${ status }&after=${ after }&limit=${ PAGE }` ),
		placeholderData: ( previous ) => previous,
	} );

	const refresh = (): void => {
		void queryClient.invalidateQueries( { queryKey: [ 'seo', 'ai' ] } );
	};
	const control = useMutation( {
		mutationFn: ( verb: string ) => api( `seo/ai/jobs/${ id }/${ verb }`, { method: 'POST' } ),
		onSettled: refresh,
	} );
	const decide = useMutation( {
		mutationFn: ( { verb, body }: { verb: 'approve' | 'reject'; body: Decision } ) => api( `seo/ai/jobs/${ id }/${ verb }`, { method: 'POST', body: JSON.stringify( body ) } ),
		onSuccess: ( _data, { body } ) => {
			setReview( ( current ) => forgetDecided( current, body.items ?? [] ) );
			setCursors( [ 0 ] );
		},
		onSettled: refresh,
	} );
	const approveClean = useMutation( {
		mutationFn: async () => {
			const ids = await cleanIds( id, review.ticked );
			// Rows edited here keep the edit.
			await api( `seo/ai/jobs/${ id }/approve`, { method: 'POST', body: JSON.stringify( { items: ids, edits: review.edits } ) } );
			return ids;
		},
		onSuccess: ( ids ) => setReview( ( current ) => forgetDecided( current, ids ) ),
		onSettled: refresh,
	} );
	const undo = useMutation( { mutationFn: ( ids?: number[] ) => revert( id, ids ), onSettled: refresh } );

	if ( job.error instanceof Error ) {
		return <p className="uxs-notice__error" role="alert">{ job.error.message }</p>;
	}
	if ( ! job.data ) {
		return <Loading />;
	}

	const data = job.data;
	const rows = items.data ?? [];
	const ticked = rows.filter( ( item ) => isTicked( item, review ) ).map( ( item ) => item.id );
	const pending = decide.isPending || approveClean.isPending || undo.isPending;
	const count = ( key: string ): number => data.counts[ key ] ?? 0;
	const error = control.error ?? decide.error ?? approveClean.error ?? undo.error;
	const last = rows[ rows.length - 1 ];
	const button = ( verb: string, label: string, icon: JSX.Element ): JSX.Element => (
		<button type="button" className="button" disabled={ control.isPending } onClick={ () => control.mutate( verb ) }>
			{ icon } { label }
		</button>
	);

	return (
		<>
			<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-4)' } }>
				<button type="button" className="button" onClick={ onBack }><ArrowLeft size={ 14 } /> { __( 'Back', 'ux-studio' ) }</button>
				<strong>#{ data.id }</strong>
				<span className="uxs-badge">{ statusLabel( data.status ) }</span>
				{ 'scanning' === data.status || 'running' === data.status ? button( 'pause', __( 'Pause', 'ux-studio' ), <Pause size={ 14 } /> ) : null }
				{ 'paused' === data.status ? button( 'resume', __( 'Resume', 'ux-studio' ), <Play size={ 14 } /> ) : null }
				{ [ 'scanning', 'running', 'paused' ].includes( data.status ) ? button( 'cancel', __( 'Cancel', 'ux-studio' ), <X size={ 14 } /> ) : null }
				{ count( 'failed' ) ? button( 'retry', __( 'Retry failed', 'ux-studio' ), <RotateCcw size={ 14 } /> ) : null }
				{ count( 'applied' ) ? (
					<button
						type="button"
						className="button"
						disabled={ pending }
						onClick={ () => {
							if ( window.confirm( __( 'Put back the old values of the whole job?', 'ux-studio' ) ) ) {
								undo.mutate( undefined );
							}
						} }
					>
						<Undo2 size={ 14 } /> { __( 'Put everything back', 'ux-studio' ) }
					</button>
				) : null }
			</div>

			{ busy ? <progress max={ Math.max( 1, data.total ) } value={ data.total - count( 'pending' ) - count( 'approved' ) } style={ { width: '100%' } } /> : null }
			<p className="uxs-form__help" role="status">
				{ sprintf(
					/* translators: 1: items, 2: waiting, 3: proposed, 4: saved, 5: failed, 6: cost in USD. */
					__( 'Items: %1$d, waiting: %2$d, to review: %3$d, saved: %4$d, failed: %5$d, spent about %6$s USD.', 'ux-studio' ),
					data.total,
					count( 'pending' ),
					count( 'proposed' ),
					count( 'applied' ),
					count( 'failed' ),
					data.cost_usd.toFixed( 2 )
				) }
			</p>
			{ data.message ? <p className="uxs-notice is-warning">{ data.message }</p> : null }
			{ error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null }
			{ undo.data ? (
				<p role="status">
					{ sprintf(
						/* translators: 1: values put back, 2: values kept because they changed meanwhile. */
						__( 'Put back: %1$d, kept because they changed meanwhile: %2$d.', 'ux-studio' ),
						undo.data.reverted,
						undo.data.conflicts
					) }
				</p>
			) : null }

			<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-3)' } }>
				<select
					aria-label={ __( 'Status', 'ux-studio' ) }
					value={ status }
					onChange={ ( e ) => {
						setStatus( e.target.value );
						setCursors( [ 0 ] );
					} }
				>
					{ FILTERS.map( ( s ) => <option key={ s } value={ s }>{ statusLabel( s ) } ({ count( s ) })</option> ) }
				</select>
				{ 'proposed' === status && 'generate' === data.kind ? (
					<>
						<button type="button" className="button button-primary" disabled={ pending || ! ticked.length } onClick={ () => decide.mutate( { verb: 'approve', body: { items: ticked, edits: review.edits } } ) }>
							{ __( 'Approve ticked', 'ux-studio' ) } ({ ticked.length })
						</button>
						<button type="button" className="button" disabled={ pending || ! ticked.length } onClick={ () => decide.mutate( { verb: 'reject', body: { items: ticked } } ) }>
							{ __( 'Reject ticked', 'ux-studio' ) }
						</button>
						<button
							type="button"
							className="button"
							disabled={ pending || ! count( 'proposed' ) }
							onClick={ () => {
								if ( window.confirm( __( 'Save all proposals that have no warning, on all pages of this list?', 'ux-studio' ) ) ) {
									approveClean.mutate();
								}
							} }
						>
							{ __( 'Approve all without warnings', 'ux-studio' ) }
						</button>
					</>
				) : null }
			</div>

			{ items.isLoading ? <Loading /> : (
				<ItemsTable
					items={ rows }
					review={ review }
					onReview={ setReview }
					onRevert={ 'generate' === data.kind || 'proposal' === data.kind ? ( item ) => undo.mutate( [ item ] ) : undefined }
					disabled={ pending }
				/>
			) }

			<div className="uxs-actions" style={ { marginTop: 'var(--uxs-sp-4)' } }>
				<button type="button" className="button" disabled={ cursors.length < 2 } onClick={ () => setCursors( cursors.slice( 0, -1 ) ) }>
					{ __( 'Previous', 'ux-studio' ) }
				</button>
				<button type="button" className="button" disabled={ rows.length < PAGE || ! last } onClick={ () => last && setCursors( [ ...cursors, last.id ] ) }>
					{ __( 'Next', 'ux-studio' ) }
				</button>
			</div>
		</>
	);
}
