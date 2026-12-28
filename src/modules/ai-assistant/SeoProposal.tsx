/**
 * Approval card of a change the assistant proposed. The change is stored on the server; only a click here
 * calls the route that saves it.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __ } from '@wordpress/i18n';
import { Check, X } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { type Item, statusLabel } from '../seo/ai';
import { EMPTY_REVIEW, ItemsTable, type Review, isTicked } from '../seo/ItemsTable';

interface Proposal {
	proposal_id: number;
	kind: 'proposal' | 'action';
	status: string;
	summary: string;
	message: string;
	items: Item[];
}

export function SeoProposal( { id }: { id: number } ): JSX.Element | null {
	const key = [ 'seo', 'ai', 'proposal', id ];
	const [ review, setReview ] = useState< Review >( EMPTY_REVIEW );
	const query = useQuery( {
		queryKey: key,
		queryFn: () => api< Proposal >( `seo/ai/proposals/${ id }` ),
		refetchInterval: ( q ) => ( 'applying' === q.state.data?.status ? 3000 : false ),
	} );
	const decide = useMutation( {
		mutationFn: ( { verb, body }: { verb: 'approve' | 'reject'; body: object } ) => api< Proposal >( `seo/ai/proposals/${ id }/${ verb }`, { method: 'POST', body: JSON.stringify( body ) } ),
		onSuccess: ( data ) => queryClient.setQueryData( key, data ),
		onError: () => void queryClient.invalidateQueries( { queryKey: key } ),
	} );

	const data = query.data;
	if ( ! data ) {
		return query.error instanceof Error ? <p className="uxs-notice__error">{ query.error.message }</p> : null;
	}
	const open = 'review' === data.status;
	const rows = data.items.filter( ( item ) => isTicked( item, review ) ).map( ( item ) => item.id );
	const error = decide.error instanceof Error ? decide.error.message : data.message;

	return (
		<div className="uxs-card" style={ { alignSelf: 'stretch', whiteSpace: 'normal', color: 'var(--uxs-text)', marginTop: 8 } }>
			<p style={ { marginTop: 0 } }>
				<strong>{ data.summary || __( 'Proposed changes', 'ux-studio' ) }</strong>{ ' ' }
				<span className="uxs-badge">{ statusLabel( data.status ) }</span>
			</p>
			{ 'proposal' === data.kind ? <ItemsTable items={ data.items } review={ review } onReview={ setReview } disabled={ decide.isPending } /> : null }
			{ error ? <p className="uxs-notice__error" role="alert">{ error }</p> : null }
			{ open ? (
				<div className="uxs-actions" style={ { marginTop: 'var(--uxs-sp-3)' } }>
					<button
						type="button"
						className="button button-primary"
						disabled={ decide.isPending || ( 'proposal' === data.kind && ! rows.length ) }
						onClick={ () => decide.mutate( { verb: 'approve', body: 'proposal' === data.kind ? { items: rows, edits: review.edits } : {} } ) }
					>
						<Check size={ 14 } /> { __( 'Approve', 'ux-studio' ) }
					</button>
					<button type="button" className="button" disabled={ decide.isPending } onClick={ () => decide.mutate( { verb: 'reject', body: {} } ) }>
						<X size={ 14 } /> { __( 'Reject', 'ux-studio' ) }
					</button>
				</div>
			) : null }
		</div>
	);
}
