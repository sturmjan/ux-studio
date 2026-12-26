import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Copy, Download, RotateCcw, Trash2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { formatDate } from '../../app/date';

interface ActionResult {
	action: string;
	done: number;
	errors: { id: number; message: string }[];
}

interface TrashRow {
	id: number;
	source: string;
	match_type: string;
	target: string;
	code: number;
	group: string;
	deleted_at: string;
}

interface Offer {
	post_id: number;
	path: string;
	title: string;
}

type BulkAction = 'enable' | 'disable' | 'trash' | 'set_group' | 'reset_hits' | 'restore' | 'delete';

export function downloadText( name: string, text: string, type: string ): void {
	const link = document.createElement( 'a' );
	link.href = URL.createObjectURL( new Blob( [ text ], { type: `${ type };charset=utf-8` } ) );
	link.download = name;
	link.click();
	URL.revokeObjectURL( link.href );
}

function invalidate(): void {
	void queryClient.invalidateQueries( { queryKey: [ 'redirects' ] } );
}

function ActionErrors( { result }: { result: ActionResult | undefined } ): JSX.Element | null {
	if ( ! result?.errors.length ) {
		return null;
	}
	return (
		<ul>
			{ result.errors.map( ( e ) => (
				<li key={ e.id }>
					<span className="uxs-badge is-warning">#{ e.id }</span> { e.message }
				</li>
			) ) }
		</ul>
	);
}

/** Actions over the rules ticked in the table. */
export function BulkBar( { ids, onDone }: { ids: number[]; onDone: () => void } ): JSX.Element {
	const [ action, setAction ] = useState< BulkAction >( 'enable' );
	const [ group, setGroup ] = useState( '' );
	const run = useMutation( {
		mutationFn: () => api< ActionResult >( 'redirects/rules/bulk', { method: 'POST', body: JSON.stringify( { action, ids, group } ) } ),
		onSuccess: () => {
			onDone();
			invalidate();
		},
	} );

	return (
		<div className="uxs-rd-bulk">
			<span aria-live="polite">
				{ /* translators: %d: number of selected redirects */ }
				{ sprintf( __( '%d selected', 'ux-studio' ), ids.length ) }
			</span>
			<select aria-label={ __( 'Bulk action', 'ux-studio' ) } value={ action } onChange={ ( e ) => setAction( e.target.value as BulkAction ) }>
				<option value="enable">{ __( 'Switch on', 'ux-studio' ) }</option>
				<option value="disable">{ __( 'Switch off', 'ux-studio' ) }</option>
				<option value="set_group">{ __( 'Set group', 'ux-studio' ) }</option>
				<option value="reset_hits">{ __( 'Reset hit counter', 'ux-studio' ) }</option>
				<option value="trash">{ __( 'Move to trash', 'ux-studio' ) }</option>
			</select>
			{ action === 'set_group' && (
				<input type="text" list="uxs-rd-groups" aria-label={ __( 'Group', 'ux-studio' ) } placeholder={ __( 'Group', 'ux-studio' ) } maxLength={ 100 } value={ group } onChange={ ( e ) => setGroup( e.target.value ) } />
			) }
			<button type="button" className="button" disabled={ ids.length === 0 || run.isPending } onClick={ () => run.mutate() }>
				{ __( 'Apply', 'ux-studio' ) }
			</button>
			{ run.isError && <span className="uxs-badge is-danger">{ ( run.error as Error ).message }</span> }
			<ActionErrors result={ run.data } />
		</div>
	);
}

export function TrashTab(): JSX.Element {
	const trash = useQuery( {
		queryKey: [ 'redirects', 'trash' ],
		queryFn: () => api< TrashRow[] >( 'redirects/rules/trash?limit=200' ),
	} );
	const run = useMutation( {
		mutationFn: ( input: { action: 'restore' | 'delete'; ids: number[] } ) =>
			api< ActionResult >( 'redirects/rules/bulk', { method: 'POST', body: JSON.stringify( { ...input, trashed: true } ) } ),
		onSuccess: invalidate,
	} );

	return (
		<>
			<p className="uxs-rd-note">{ __( 'Deleted redirects are kept here for 30 days.', 'ux-studio' ) }</p>
			{ run.isError && <p className="uxs-badge is-danger">{ ( run.error as Error ).message }</p> }
			<ActionErrors result={ run.data } />
			{ trash.data && trash.data.length === 0 && <p>{ __( 'The trash is empty.', 'ux-studio' ) }</p> }
			{ trash.data && trash.data.length > 0 && (
				<div className="uxs-table-wrap">
					<table className="uxs-table">
						<thead>
							<tr>
								<th>{ __( 'Old URL', 'ux-studio' ) }</th>
								<th>{ __( 'New URL', 'ux-studio' ) }</th>
								<th>{ __( 'Code', 'ux-studio' ) }</th>
								<th>{ __( 'Deleted', 'ux-studio' ) }</th>
								<th />
							</tr>
						</thead>
						<tbody>
							{ trash.data.map( ( row ) => (
								<tr key={ row.id }>
									<td>
										<code>{ row.source }</code>
									</td>
									<td>{ row.target || '-' }</td>
									<td>{ row.code }</td>
									<td>{ formatDate( row.deleted_at ) }</td>
									<td style={ { whiteSpace: 'nowrap' } }>
										<button type="button" className="button button-small" disabled={ run.isPending } onClick={ () => run.mutate( { action: 'restore', ids: [ row.id ] } ) }>
											<RotateCcw size={ 14 } /> { __( 'Restore', 'ux-studio' ) }
										</button>{ ' ' }
										<button
											type="button"
											className="button button-small"
											aria-label={ __( 'Delete permanently', 'ux-studio' ) }
											title={ __( 'Delete permanently', 'ux-studio' ) }
											disabled={ run.isPending }
											onClick={ () => {
												// eslint-disable-next-line no-alert
												if ( window.confirm( __( 'Delete this redirect permanently?', 'ux-studio' ) ) ) {
													run.mutate( { action: 'delete', ids: [ row.id ] } );
												}
											} }
										>
											<Trash2 size={ 14 } />
										</button>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) }
		</>
	);
}

/** Published posts that were removed and have no redirect yet. */
export function OffersPanel( { onRedirect }: { onRedirect: ( path: string ) => void } ): JSX.Element | null {
	const offers = useQuery( {
		queryKey: [ 'redirects', 'offers' ],
		queryFn: () => api< Offer[] >( 'redirects/offers' ),
	} );
	const resolve = useMutation( {
		mutationFn: ( input: { post_id: number; do: 'gone' | 'dismiss' } ) => api( 'redirects/offers', { method: 'POST', body: JSON.stringify( input ) } ),
		onSuccess: invalidate,
	} );
	if ( ! offers.data?.length ) {
		return null;
	}
	return (
		<div className="uxs-card uxs-rd-offers">
			<strong>{ __( 'Removed content without a redirect', 'ux-studio' ) }</strong>
			<ul>
				{ offers.data.map( ( offer ) => (
					<li key={ offer.post_id }>
						<span>
							{ offer.title } <code>{ offer.path }</code>
						</span>
						<button type="button" className="button button-small" onClick={ () => onRedirect( offer.path ) }>
							{ __( 'Redirect…', 'ux-studio' ) }
						</button>
						<button type="button" className="button button-small" disabled={ resolve.isPending } onClick={ () => resolve.mutate( { post_id: offer.post_id, do: 'gone' } ) }>
							{ __( 'Mark as removed (410)', 'ux-studio' ) }
						</button>
						<button type="button" className="button button-small" disabled={ resolve.isPending } onClick={ () => resolve.mutate( { post_id: offer.post_id, do: 'dismiss' } ) }>
							{ __( 'Dismiss', 'ux-studio' ) }
						</button>
					</li>
				) ) }
			</ul>
		</div>
	);
}

/** Rules as Apache or nginx configuration, to copy or download. */
export function ConfigExport(): JSX.Element {
	const [ output, setOutput ] = useState< { format: 'htaccess' | 'nginx'; text: string } | null >( null );
	const [ copied, setCopied ] = useState( false );
	const load = useMutation( {
		mutationFn: async ( format: 'htaccess' | 'nginx' ) => ( { format, ...( await api< { text: string } >( `redirects/export?format=${ format }` ) ) } ),
		onSuccess: ( data ) => {
			setCopied( false );
			setOutput( data );
		},
	} );

	return (
		<>
			<h3>{ __( 'Server configuration', 'ux-studio' ) }</h3>
			<p className="uxs-rd-note">{ __( 'Active redirects without conditions as rules for your web server. Copy or download them; nothing is written to the server.', 'ux-studio' ) }</p>
			<div className="uxs-rd-bulk">
				<button type="button" className="button" disabled={ load.isPending } onClick={ () => load.mutate( 'htaccess' ) }>
					.htaccess
				</button>
				<button type="button" className="button" disabled={ load.isPending } onClick={ () => load.mutate( 'nginx' ) }>
					nginx
				</button>
				{ output && (
					<>
						<button
							type="button"
							className="button"
							onClick={ () => {
								void navigator.clipboard?.writeText( output.text ).then( () => setCopied( true ) );
							} }
						>
							<Copy size={ 14 } /> { copied ? __( 'Copied', 'ux-studio' ) : __( 'Copy', 'ux-studio' ) }
						</button>
						<button type="button" className="button" onClick={ () => downloadText( output.format === 'nginx' ? 'redirects.nginx.conf' : 'redirects.htaccess', output.text, 'text/plain' ) }>
							<Download size={ 14 } /> { __( 'Download', 'ux-studio' ) }
						</button>
					</>
				) }
			</div>
			{ load.isError && <p className="uxs-badge is-danger">{ ( load.error as Error ).message }</p> }
			{ output && <textarea className="uxs-rd-config" readOnly rows={ 12 } aria-label={ __( 'Server configuration', 'ux-studio' ) } value={ output.text } /> }
		</>
	);
}
