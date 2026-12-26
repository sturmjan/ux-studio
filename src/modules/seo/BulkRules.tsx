/**
 * Saved rule sets for bulk jobs ("city at the end, no exclamation marks, at most 55 characters").
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __ } from '@wordpress/i18n';
import { Pencil, Trash2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { Loading } from './Common';

export interface RuleSet {
	id: string;
	name: string;
	instructions: string;
	max_title: number;
	max_description: number;
	no_exclamation: boolean;
	title_ends_with: string;
}

const EMPTY: RuleSet = { id: '', name: '', instructions: '', max_title: 0, max_description: 0, no_exclamation: false, title_ends_with: '' };

export const useRules = () => useQuery( {
	queryKey: [ 'seo', 'ai', 'rules' ],
	queryFn: () => api< RuleSet[] | Record< string, RuleSet > >( 'seo/ai/rules' ).then( ( data ) => Object.values( data ) ),
} );

export default function BulkRules(): JSX.Element {
	const { data, isLoading } = useRules();
	const [ edit, setEdit ] = useState< RuleSet >( EMPTY );
	const done = (): void => {
		setEdit( EMPTY );
		void queryClient.invalidateQueries( { queryKey: [ 'seo', 'ai', 'rules' ] } );
	};
	const save = useMutation( {
		mutationFn: ( set: RuleSet ) => api( 'seo/ai/rules', { method: 'POST', body: JSON.stringify( set ) } ),
		onSuccess: done,
	} );
	const remove = useMutation( {
		mutationFn: ( id: string ) => api( `seo/ai/rules/${ id }`, { method: 'DELETE' } ),
		onSuccess: done,
	} );
	const number = ( key: 'max_title' | 'max_description', label: string ): JSX.Element => (
		<div className="uxs-form__row">
			<label>{ label }</label>
			<input type="number" min={ 0 } aria-label={ label } value={ edit[ key ] || '' } onChange={ ( e ) => setEdit( { ...edit, [ key ]: Number( e.target.value ) } ) } />
		</div>
	);
	const error = save.error ?? remove.error;

	if ( isLoading ) {
		return <Loading />;
	}
	return (
		<>
			{ data?.length ? (
				<div className="uxs-table-wrap" style={ { marginBottom: 'var(--uxs-sp-5)' } }><table className="uxs-table">
					<tbody>
						{ data.map( ( set ) => (
							<tr key={ set.id }>
								<td><strong>{ set.name }</strong><br />{ set.instructions }</td>
								<td>
									<div className="uxs-actions">
										<button type="button" className="button button-small" onClick={ () => setEdit( set ) }>
											<Pencil size={ 12 } /> { __( 'Edit', 'ux-studio' ) }
										</button>
										<button
											type="button"
											className="button button-small"
											onClick={ () => {
												if ( window.confirm( __( 'Delete this rule set?', 'ux-studio' ) ) ) {
													remove.mutate( set.id );
												}
											} }
										>
											<Trash2 size={ 12 } /> { __( 'Delete', 'ux-studio' ) }
										</button>
									</div>
								</td>
							</tr>
						) ) }
					</tbody>
				</table></div>
			) : null }

			<div className="uxs-form">
				<h3 className="uxs-form__section">{ edit.id ? __( 'Edit rule set', 'ux-studio' ) : __( 'New rule set', 'ux-studio' ) }</h3>
				<div className="uxs-form__row">
					<label>{ __( 'Name', 'ux-studio' ) }</label>
					<input type="text" aria-label={ __( 'Name', 'ux-studio' ) } value={ edit.name } onChange={ ( e ) => setEdit( { ...edit, name: e.target.value } ) } />
				</div>
				<div className="uxs-form__row">
					<label>{ __( 'Instructions for the AI', 'ux-studio' ) }</label>
					<textarea rows={ 3 } aria-label={ __( 'Instructions for the AI', 'ux-studio' ) } value={ edit.instructions } onChange={ ( e ) => setEdit( { ...edit, instructions: e.target.value } ) } />
				</div>
				{ number( 'max_title', __( 'Longest title in characters', 'ux-studio' ) ) }
				{ number( 'max_description', __( 'Longest description in characters', 'ux-studio' ) ) }
				<div className="uxs-form__row">
					<label>{ __( 'Every title ends with', 'ux-studio' ) }</label>
					<input type="text" aria-label={ __( 'Every title ends with', 'ux-studio' ) } value={ edit.title_ends_with } onChange={ ( e ) => setEdit( { ...edit, title_ends_with: e.target.value } ) } />
				</div>
				<label className="uxs-checklist__item">
					<input type="checkbox" checked={ edit.no_exclamation } onChange={ ( e ) => setEdit( { ...edit, no_exclamation: e.target.checked } ) } />
					{ __( 'No exclamation marks', 'ux-studio' ) }
				</label>
				{ error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null }
				<div className="uxs-actions">
					<button type="button" className="button button-primary" disabled={ ! edit.name.trim() || save.isPending } onClick={ () => save.mutate( edit ) }>
						{ __( 'Save rule set', 'ux-studio' ) }
					</button>
					{ edit.id ? (
						<button type="button" className="button" onClick={ () => setEdit( EMPTY ) }>{ __( 'Cancel', 'ux-studio' ) }</button>
					) : null }
				</div>
			</div>
		</>
	);
}
