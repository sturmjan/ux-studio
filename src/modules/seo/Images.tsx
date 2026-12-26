/**
 * Images: texts filled while the page is shown, and filling the media library.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { Sparkles } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { Loading } from './Common';
import PartGate from './PartGate';
import SectionForm from './SectionForm';

interface Missing {
	items: { id: number; thumb: string; file: string; proposal: string }[];
	cursor: number;
	ai: boolean;
}

function MissingAlts(): JSX.Element {
	const [ cursor, setCursor ] = useState( 0 );
	const [ edited, setEdited ] = useState< Record< number, string > >( {} );
	const { data, error } = useQuery( {
		queryKey: [ 'seo', 'images', 'missing', cursor ],
		queryFn: () => api< Missing >( `seo/images/missing?cursor=${ cursor }` ),
	} );
	const fill = useMutation( {
		mutationFn: ( items: { id: number; alt: string }[] ) => api< { saved: number[] } >( 'seo/images/fill', { method: 'POST', body: JSON.stringify( { items } ) } ),
		onSuccess: () => queryClient.invalidateQueries( { queryKey: [ 'seo', 'images' ] } ),
	} );
	const ai = useMutation( {
		mutationFn: ( id: number ) => api< { alt: string } >( `seo/images/ai/${ id }`, { method: 'POST' } ),
		onSuccess: ( result, id ) => setEdited( ( old ) => ( { ...old, [ id ]: result.alt } ) ),
	} );
	if ( ! data ) {
		return error instanceof Error ? <p className="uxs-notice__error">{ error.message }</p> : <Loading />;
	}
	const value = ( item: Missing[ 'items' ][ number ] ): string => edited[ item.id ] ?? item.proposal;
	const ready = data.items.filter( ( i ) => value( i ).trim() );

	return (
		<>
			<h2 className="uxs-form__section">{ __( 'Images without alternative text', 'ux-studio' ) }</h2>
			{ fill.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ fill.error.message }</p> : null }
			{ ai.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ ai.error.message }</p> : null }
			<div className="uxs-table-wrap">
				<table className="uxs-table">
					<tbody>
						{ data.items.map( ( item ) => (
							<tr key={ item.id }>
								<td><img src={ item.thumb } alt="" width={ 48 } height={ 48 } style={ { objectFit: 'cover' } } /></td>
								<td style={ { wordBreak: 'break-all' } }>{ item.file }</td>
								<td><input type="text" aria-label={ sprintf( /* translators: %s: file name. */ __( 'Alternative text of %s', 'ux-studio' ), item.file ) } value={ value( item ) } onChange={ ( e ) => setEdited( { ...edited, [ item.id ]: e.target.value } ) } /></td>
								{ data.ai ? <td><button type="button" className="button" disabled={ ai.isPending } onClick={ () => ai.mutate( item.id ) }><Sparkles size={ 13 } /> { __( 'Suggest with AI', 'ux-studio' ) }</button></td> : null }
							</tr>
						) ) }
						{ data.items.length ? null : <tr><td>{ __( 'Nothing found.', 'ux-studio' ) }</td></tr> }
					</tbody>
				</table>
			</div>
			<div className="uxs-actions">
				<button type="button" className="button button-primary" disabled={ ! ready.length || fill.isPending } onClick={ () => fill.mutate( ready.map( ( i ) => ( { id: i.id, alt: value( i ) } ) ) ) }>
					{ sprintf( /* translators: %d: number of images. */ __( 'Save %d texts to the media library', 'ux-studio' ), ready.length ) }
				</button>
				{ data.cursor ? <button type="button" className="button" onClick={ () => setCursor( data.cursor ) }>{ __( 'Next batch', 'ux-studio' ) }</button> : null }
				{ cursor ? <button type="button" className="button" onClick={ () => setCursor( 0 ) }>{ __( 'Start over', 'ux-studio' ) }</button> : null }
			</div>
		</>
	);
}

function ImagesTab(): JSX.Element {
	return (
		<>
			<SectionForm section="images" intro={ <p className="uxs-form__help">{ __( 'Missing texts are added while the page is shown. An existing alternative text is never replaced.', 'ux-studio' ) }</p> } />
			<MissingAlts />
		</>
	);
}

export default function Images(): JSX.Element {
	return (
		<PartGate part="images">
			<ImagesTab />
		</PartGate>
	);
}
