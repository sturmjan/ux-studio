/**
 * Inspector rows of the star rating, NPS and slider fields.
 */
import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import type { FormField } from './types';

export default function ScaleFieldSettings( { field, onChange }: { field: FormField; onChange: ( patch: Partial< FormField > ) => void } ): JSX.Element {
	// The raw text is kept while typing: a number input reports "" for "0.", which must not turn into 0.
	const [ step, setStep ] = useState( String( field.step ?? 1 ) );
	useEffect( () => {
		setStep( ( text ) => ( Number( text ) === ( field.step ?? 1 ) ? text : String( field.step ?? 1 ) ) );
	}, [ field.key, field.step ] );

	if ( field.type === 'rating' ) {
		return (
			<div className="uxs-form__row">
				<label>{ __( 'Number of stars', 'ux-studio' ) }</label>
				<input type="number" min={ 3 } max={ 10 } value={ field.max ?? 5 } onChange={ ( e ) => onChange( { max: Number( e.target.value ) } ) } />
			</div>
		);
	}

	if ( field.type === 'nps' ) {
		return (
			<>
				<div className="uxs-form__row">
					<label>{ __( 'Caption under 0', 'ux-studio' ) }</label>
					<input type="text" value={ field.min_label ?? '' } placeholder={ __( 'Not at all likely', 'ux-studio' ) } onChange={ ( e ) => onChange( { min_label: e.target.value } ) } />
				</div>
				<div className="uxs-form__row">
					<label>{ __( 'Caption under 10', 'ux-studio' ) }</label>
					<input type="text" value={ field.max_label ?? '' } placeholder={ __( 'Extremely likely', 'ux-studio' ) } onChange={ ( e ) => onChange( { max_label: e.target.value } ) } />
				</div>
			</>
		);
	}

	return (
		<>
			<div className="uxs-form__row">
				<label>{ __( 'Min', 'ux-studio' ) }</label>
				<input type="number" value={ field.min ?? '' } onChange={ ( e ) => onChange( { min: e.target.value === '' ? null : Number( e.target.value ) } ) } />
			</div>
			<div className="uxs-form__row">
				<label>{ __( 'Max', 'ux-studio' ) }</label>
				<input type="number" value={ field.max ?? '' } onChange={ ( e ) => onChange( { max: e.target.value === '' ? null : Number( e.target.value ) } ) } />
			</div>
			<div className="uxs-form__row">
				<label>{ __( 'Step size', 'ux-studio' ) }</label>
				<input
					type="number"
					min={ 0 }
					step="any"
					value={ step }
					onChange={ ( e ) => {
						setStep( e.target.value );
						if ( Number( e.target.value ) > 0 ) {
							onChange( { step: Number( e.target.value ) } );
						}
					} }
					onBlur={ () => setStep( String( field.step ?? 1 ) ) }
				/>
				<p className="uxs-form__help">{ __( 'The slider always sends a number. It starts at the default value, or in the middle when none is set.', 'ux-studio' ) }</p>
			</div>
		</>
	);
}
