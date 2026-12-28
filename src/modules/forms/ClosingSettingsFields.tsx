/**
 * Settings tab rows for closing a form: opening and closing date, response limit and the message shown instead.
 */
import { __ } from '@wordpress/i18n';
import type { ClosingSettings } from './types';

export default function ClosingSettingsFields( { value, onChange }: { value: ClosingSettings; onChange: ( next: ClosingSettings ) => void } ): JSX.Element {
	const neverOpen = value.opens_on !== '' && value.closes_on !== '' && value.closes_on < value.opens_on;

	return (
		<>
			<div className="uxs-form__row">
				<label htmlFor="uxs-closing-from">{ __( 'Open from', 'ux-studio' ) }</label>
				<input id="uxs-closing-from" type="date" value={ value.opens_on } onChange={ ( e ) => onChange( { ...value, opens_on: e.target.value } ) } />
			</div>
			<div className="uxs-form__row">
				<label htmlFor="uxs-closing-until">{ __( 'Open until', 'ux-studio' ) }</label>
				<input id="uxs-closing-until" type="date" value={ value.closes_on } onChange={ ( e ) => onChange( { ...value, closes_on: e.target.value } ) } />
				<p className="uxs-form__help">{ __( 'Both days are included and follow the time zone of the site. Leave empty for no restriction.', 'ux-studio' ) }</p>
				{ neverOpen && <p className="uxs-form__help" style={ { color: 'var(--uxs-danger)' } }>{ __( 'The end is before the start, so the form will never be open.', 'ux-studio' ) }</p> }
			</div>
			<div className="uxs-form__row">
				<label htmlFor="uxs-closing-limit">{ __( 'Response limit', 'ux-studio' ) }</label>
				<input
					id="uxs-closing-limit"
					type="number"
					min={ 1 }
					value={ value.limit ?? '' }
					placeholder={ __( 'Unlimited', 'ux-studio' ) }
					onChange={ ( e ) => onChange( { ...value, limit: e.target.value === '' ? null : Number( e.target.value ) } ) }
				/>
				<p className="uxs-form__help">{ __( 'The form closes after this many stored responses. Spam and trash do not count, and deleting a response (also by auto-delete) frees its place.', 'ux-studio' ) }</p>
			</div>
			<div className="uxs-form__row">
				<label htmlFor="uxs-closing-message">{ __( 'Message when closed', 'ux-studio' ) }</label>
				<textarea id="uxs-closing-message" rows={ 3 } value={ value.message } placeholder={ __( 'This form is closed.', 'ux-studio' ) } onChange={ ( e ) => onChange( { ...value, message: e.target.value } ) } />
				<p className="uxs-form__help">{ __( 'Shown instead of the form before it opens, after it ends and when the limit is reached.', 'ux-studio' ) }</p>
			</div>
		</>
	);
}
