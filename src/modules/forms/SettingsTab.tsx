/**
 * Settings tab: title/description/status, anti-spam and the danger zone
 * (delete the form and every submission it has collected).
 */
import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useMutation } from '@tanstack/react-query';
import { Check, Save, Trash2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { navigate } from '../../app/route';
import ClosingSettingsFields from './ClosingSettingsFields';
import { defaultSettings, type ClosingSettings, type FormDefinition, type FormStatus } from './types';
import { allowLeave } from './useFieldHistory';

export default function SettingsTab( { form }: { form: FormDefinition } ): JSX.Element {
	const [ title, setTitle ] = useState( form.title );
	const [ description, setDescription ] = useState( form.description );
	const [ status, setStatus ] = useState< FormStatus >( form.status );
	const [ captchaEnabled, setCaptchaEnabled ] = useState( form.settings.captcha_enabled );
	const [ retentionDays, setRetentionDays ] = useState< string >( form.settings.retention_days ? String( form.settings.retention_days ) : '' );
	const [ closing, setClosing ] = useState< ClosingSettings >( form.settings.closing ?? defaultSettings().closing );
	const [ dirty, setDirty ] = useState( false );

	const save = useMutation( {
		mutationFn: () =>
			api< FormDefinition >( `forms/${ form.id }`, {
				method: 'POST',
				body: JSON.stringify( {
					title,
					description,
					status,
					settings: {
						...form.settings,
						captcha_enabled: captchaEnabled,
						retention_days: retentionDays.trim() === '' ? null : Number( retentionDays ),
						closing,
					},
				} ),
			} ),
		onSuccess: () => {
			setDirty( false );
			void queryClient.invalidateQueries( { queryKey: [ 'forms', 'form', form.id ] } );
			void queryClient.invalidateQueries( { queryKey: [ 'forms', 'list' ] } );
		},
	} );

	const deleteAll = useMutation( {
		mutationFn: () => api( `forms/${ form.id }/delete-with-submissions`, { method: 'POST' } ),
		onSuccess: () => {
			void queryClient.invalidateQueries( { queryKey: [ 'forms', 'list' ] } );
			allowLeave();
			navigate( 'module', { id: 'forms' } );
		},
	} );

	return (
		<div className="uxs-form">
			<div className="uxs-form__row">
				<label>{ __( 'Title', 'ux-studio' ) }</label>
				<input
					type="text"
					value={ title }
					onChange={ ( e ) => {
						setTitle( e.target.value );
						setDirty( true );
					} }
				/>
			</div>
			<div className="uxs-form__row">
				<label>{ __( 'Description (admin-only)', 'ux-studio' ) }</label>
				<textarea
					rows={ 3 }
					value={ description }
					onChange={ ( e ) => {
						setDescription( e.target.value );
						setDirty( true );
					} }
				/>
				<p className="uxs-form__help">{ __( 'A note for you and your team. It is never shown to visitors.', 'ux-studio' ) }</p>
			</div>
			<div className="uxs-form__row">
				<label>{ __( 'Status', 'ux-studio' ) }</label>
				<select
					value={ status }
					onChange={ ( e ) => {
						setStatus( e.target.value as FormStatus );
						setDirty( true );
					} }
				>
					<option value="draft">{ __( 'Draft (not visible on the site)', 'ux-studio' ) }</option>
					<option value="active">{ __( 'Active', 'ux-studio' ) }</option>
					<option value="archived">{ __( 'Archived (not visible on the site)', 'ux-studio' ) }</option>
				</select>
			</div>
			<ClosingSettingsFields
				value={ closing }
				onChange={ ( next ) => {
					setClosing( next );
					setDirty( true );
				} }
			/>
			<div className="uxs-form__row">
				<label>
					<input
						type="checkbox"
						checked={ captchaEnabled }
						onChange={ ( e ) => {
							setCaptchaEnabled( e.target.checked );
							setDirty( true );
						} }
					/>{ ' ' }
					{ __( 'Show CAPTCHA field when placed in this form', 'ux-studio' ) }
				</label>
				<p className="uxs-form__help">
					{ __( 'A honeypot field is always active regardless of this setting. The CAPTCHA field works on its own: it uses keys from UX1 Network app or your own keys, and the key-less Shield when there are none.', 'ux-studio' ) }
				</p>
			</div>
			<div className="uxs-form__row">
				<label>{ __( 'Auto-delete responses after (days)', 'ux-studio' ) }</label>
				<input
					type="number"
					min={ 1 }
					max={ 3650 }
					value={ retentionDays }
					placeholder={ __( 'Never (keep forever)', 'ux-studio' ) }
					onChange={ ( e ) => {
						setRetentionDays( e.target.value );
						setDirty( true );
					} }
				/>
				<p className="uxs-form__help">
					{ __(
						'Leave empty to keep every response forever (the default). When set, a daily cleanup permanently deletes responses to this form (and their attached files) older than this many days.',
						'ux-studio'
					) }
				</p>
			</div>

			<button type="button" className="button button-primary" disabled={ ! dirty || save.isPending } onClick={ () => save.mutate() }>
				{ save.isSuccess && ! dirty ? <Check size={ 14 } /> : <Save size={ 14 } /> }{ ' ' }
				{ dirty ? __( 'Save changes', 'ux-studio' ) : __( 'Saved', 'ux-studio' ) }
			</button>

			<div className="uxs-card" style={ { marginTop: 'var(--uxs-sp-6)', borderColor: 'var(--uxs-danger)' } }>
				<strong style={ { color: 'var(--uxs-danger)' } }>{ __( 'Danger zone', 'ux-studio' ) }</strong>
				<p className="uxs-form__help">
					{ __( 'Permanently delete this form AND every submission (and attached files) it has ever collected. This cannot be undone.', 'ux-studio' ) }
				</p>
				<button
					type="button"
					className="button"
					style={ { color: 'var(--uxs-danger)', borderColor: 'var(--uxs-danger)' } }
					disabled={ deleteAll.isPending }
					onClick={ () => {
						if ( window.confirm( __( 'Delete this form and ALL of its submissions? This cannot be undone.', 'ux-studio' ) ) ) {
							deleteAll.mutate();
						}
					} }
				>
					<Trash2 size={ 14 } /> { __( 'Delete form and all submissions', 'ux-studio' ) }
				</button>
			</div>
		</div>
	);
}
