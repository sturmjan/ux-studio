/**
 * AI suggestions in bulk: new jobs, the history of jobs with their review, and saved rule sets.
 */
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { __ } from '@wordpress/i18n';
import { api } from '../../app/api';
import { TabsNav } from '../../app/SubNav';
import { formatDate } from '../../app/date';
import { type Job, statusLabel } from './ai';
import BulkJob from './BulkJob';
import BulkNew from './BulkNew';
import BulkRules from './BulkRules';
import { Loading } from './Common';

type View = 'new' | 'jobs' | 'rules';

function kindLabel( kind: string ): string {
	if ( 'generate' === kind ) {
		return __( 'Bulk job', 'ux-studio' );
	}
	return 'proposal' === kind ? __( 'Change from the chat', 'ux-studio' ) : __( 'Action from the chat', 'ux-studio' );
}

function Jobs( { onOpen }: { onOpen: ( id: number ) => void } ): JSX.Element {
	const { data, isLoading, error } = useQuery( {
		queryKey: [ 'seo', 'ai', 'jobs' ],
		queryFn: () => api< Job[] >( 'seo/ai/jobs' ),
		staleTime: 0,
	} );
	if ( isLoading ) {
		return <Loading />;
	}
	if ( error instanceof Error ) {
		return <p className="uxs-notice__error" role="alert">{ error.message }</p>;
	}
	return (
		<div className="uxs-table-wrap"><table className="uxs-table">
			<thead>
				<tr>
					<th>{ __( 'Job', 'ux-studio' ) }</th>
					<th>{ __( 'Date', 'ux-studio' ) }</th>
					<th>{ __( 'Status', 'ux-studio' ) }</th>
					<th>{ __( 'Items', 'ux-studio' ) }</th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				{ ( data ?? [] ).filter( ( job ) => 'action' !== job.kind ).map( ( job ) => (
					<tr key={ job.id }>
						<td>#{ job.id } { kindLabel( job.kind ) }</td>
						<td>{ formatDate( job.created_at ) }</td>
						<td><span className="uxs-badge">{ statusLabel( job.status ) }</span></td>
						<td>{ job.total }</td>
						<td>
							<button type="button" className="button button-small" onClick={ () => onOpen( job.id ) }>{ __( 'Open', 'ux-studio' ) }</button>
						</td>
					</tr>
				) ) }
				{ ! data?.length ? (
					<tr>
						<td colSpan={ 5 }>{ __( 'No jobs yet.', 'ux-studio' ) }</td>
					</tr>
				) : null }
			</tbody>
		</table></div>
	);
}

export default function BulkTab(): JSX.Element {
	const [ view, setView ] = useState< View >( 'new' );
	const [ open, setOpen ] = useState< number | null >( null );
	const openJob = ( id: number ): void => {
		setView( 'jobs' );
		setOpen( id );
	};
	const tab = ( id: View, label: string ): JSX.Element => (
		<button
			type="button"
			className={ view === id ? 'is-active' : '' }
			onClick={ () => {
				setView( id );
				setOpen( null );
			} }
		>
			{ label }
		</button>
	);

	return (
		<>
			<TabsNav level={ 2 } inlineClass="uxs-subtabs">
				{ tab( 'new', __( 'New job', 'ux-studio' ) ) }
				{ tab( 'jobs', __( 'Jobs and history', 'ux-studio' ) ) }
				{ tab( 'rules', __( 'Rule sets', 'ux-studio' ) ) }
			</TabsNav>
			{ 'new' === view && <BulkNew onCreated={ openJob } /> }
			{ 'jobs' === view && ( open ? <BulkJob key={ open } id={ open } onBack={ () => setOpen( null ) } /> : <Jobs onOpen={ setOpen } /> ) }
			{ 'rules' === view && <BulkRules /> }
		</>
	);
}
