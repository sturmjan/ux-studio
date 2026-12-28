/**
 * Statistics: connection to Google, settings, collection and the e-mail report.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { Download, Mail, PlugZap, RefreshCw, Unplug, Upload } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import SectionForm from './SectionForm';
import type { Status } from './stats-api';

interface TestResult {
	sites: { url: string; permission: string }[];
	ga4: { ok: boolean; message: string } | null;
}

function refresh(): void {
	void queryClient.invalidateQueries( { queryKey: [ 'seo', 'stats' ] } );
	void queryClient.invalidateQueries( { queryKey: [ 'seo', 'settings', 'stats' ] } );
}

function ErrorText( { error }: { error: unknown } ): JSX.Element | null {
	return error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null;
}

export default function StatsSetup( { status }: { status: Status } ): JSX.Element {
	const [ json, setJson ] = useState( '' );
	const [ key, setKey ] = useState( '' );
	const [ months, setMonths ] = useState( 3 );
	const [ email, setEmail ] = useState( '' );
	const connect = useMutation( {
		mutationFn: () => api( 'seo/stats/credentials', { method: 'POST', body: JSON.stringify( { json } ) } ),
		onSuccess: () => {
			setJson( '' );
			refresh();
		},
	} );
	const disconnect = useMutation( { mutationFn: () => api( 'seo/stats/credentials', { method: 'DELETE' } ), onSuccess: refresh } );
	const test = useMutation( { mutationFn: () => api< TestResult >( 'seo/stats/test', { method: 'POST' } ) } );
	const property = useMutation( {
		mutationFn: ( value: string ) => api( 'seo/settings/stats', { method: 'POST', body: JSON.stringify( { property: value } ) } ),
		onSuccess: refresh,
	} );
	const sync = useMutation( {
		mutationFn: ( count: number ) => api( 'seo/stats/sync', { method: 'POST', body: JSON.stringify( { months: count } ) } ),
		onSuccess: refresh,
	} );
	const psi = useMutation( {
		mutationFn: ( value: string ) => api( 'seo/stats/psi-key', { method: 'POST', body: JSON.stringify( { key: value } ) } ),
		onSuccess: () => {
			setKey( '' );
			refresh();
		},
	} );
	const preview = useQuery( { queryKey: [ 'seo', 'stats', 'preview' ], queryFn: () => api< { html: string } >( 'seo/stats/report/preview' ), enabled: false } );
	const send = useMutation( { mutationFn: () => api( 'seo/stats/report/test', { method: 'POST', body: JSON.stringify( { email } ) } ) } );

	return (
		<>
			<h2 className="uxs-form__section">{ __( 'Google connection', 'ux-studio' ) }</h2>
			<ol className="uxs-form__help">
				<li>{ __( 'In the Google Cloud console create a project for this site and switch on the Search Console API and, for visits, the Google Analytics Data API.', 'ux-studio' ) }</li>
				<li>{ __( 'Create a service account and add a key of type JSON. Use a separate account for every site, so that one hacked site cannot read the data of another.', 'ux-studio' ) }</li>
				<li>{ __( 'Add the e-mail of the account as a user of the property in Search Console and as a Viewer of the Analytics property.', 'ux-studio' ) }</li>
				<li>{ __( 'Upload the JSON file here. It is stored encrypted and never shown again.', 'ux-studio' ) }</li>
			</ol>
			{ status.client_email ? (
				<div className="uxs-actions">
					<span>{ __( 'Service account:', 'ux-studio' ) } <code>{ status.client_email }</code></span>
					<button type="button" className="button" disabled={ test.isPending } onClick={ () => test.mutate() }><PlugZap size={ 14 } /> { __( 'Test connection', 'ux-studio' ) }</button>
					<button type="button" className="button" disabled={ disconnect.isPending } onClick={ () => disconnect.mutate() }><Unplug size={ 14 } /> { __( 'Remove the key', 'ux-studio' ) }</button>
				</div>
			) : (
				<div className="uxs-form">
					<div className="uxs-form__row">
						<label htmlFor="uxs-sa-file">{ __( 'Key file', 'ux-studio' ) }</label>
						<input id="uxs-sa-file" type="file" accept="application/json,.json" onChange={ ( e ) => void e.target.files?.[ 0 ]?.text().then( setJson ) } />
					</div>
					<div className="uxs-form__row">
						<label htmlFor="uxs-sa-json">{ __( 'or paste its content', 'ux-studio' ) }</label>
						<textarea id="uxs-sa-json" rows={ 4 } value={ json } spellCheck={ false } autoComplete="off" onChange={ ( e ) => setJson( e.target.value ) } />
					</div>
					<div className="uxs-actions">
						<button type="button" className="button button-primary" disabled={ ! json || connect.isPending } onClick={ () => connect.mutate() }><Upload size={ 14 } /> { __( 'Store the key', 'ux-studio' ) }</button>
					</div>
				</div>
			) }
			<ErrorText error={ connect.error ?? test.error ?? disconnect.error ?? property.error } />
			{ test.data ? (
				<div className="uxs-notice" role="status">
					<p>{ test.data.sites.length ? __( 'Connected. Choose the Search Console property:', 'ux-studio' ) : __( 'Connected, but the account has no access to any Search Console property yet.', 'ux-studio' ) }</p>
					{ test.data.sites.length ? (
						<select value={ status.property } aria-label={ __( 'Search Console property', 'ux-studio' ) } onChange={ ( e ) => property.mutate( e.target.value ) }>
							<option value="">{ __( 'Choose', 'ux-studio' ) }</option>
							{ test.data.sites.map( ( s ) => <option key={ s.url } value={ s.url }>{ s.url }</option> ) }
						</select>
					) : null }
					{ test.data.ga4 ? <p>{ test.data.ga4.ok ? __( 'Analytics answers.', 'ux-studio' ) : test.data.ga4.message }</p> : null }
				</div>
			) : null }

			{ status.ready ? (
				<>
					<h2 className="uxs-form__section">{ __( 'Collection', 'ux-studio' ) }</h2>
					<p className="uxs-form__help">{ __( 'Data are read once a day in the background. Search Console publishes a day about two days later.', 'ux-studio' ) }</p>
					<div className="uxs-actions">
						<button type="button" className="button" disabled={ sync.isPending } onClick={ () => sync.mutate( 0 ) }><RefreshCw size={ 14 } /> { __( 'Load the latest days', 'ux-studio' ) }</button>
						<select value={ months } aria-label={ __( 'History length', 'ux-studio' ) } onChange={ ( e ) => setMonths( Number( e.target.value ) ) }>
							{ [ 1, 3, 6, 12, 16 ].map( ( m ) => <option key={ m } value={ m }>{ sprintf( /* translators: %d: number of months. */ __( '%d months', 'ux-studio' ), m ) }</option> ) }
						</select>
						<button type="button" className="button" disabled={ sync.isPending } onClick={ () => sync.mutate( months ) }><Download size={ 14 } /> { __( 'Load history', 'ux-studio' ) }</button>
					</div>
					<p className="uxs-form__help">{ sprintf( /* translators: 1: used, 2: daily limit. */ __( 'URL Inspections used today: %1$d of %2$d.', 'ux-studio' ), status.inspections.used, status.inspections.limit ) }</p>
					<ErrorText error={ sync.error } />
				</>
			) : null }

			<h2 className="uxs-form__section">{ __( 'PageSpeed', 'ux-studio' ) }</h2>
			<p className="uxs-form__help">{ __( 'Measurements work without a key, only in small numbers. A PageSpeed Insights API key raises the limit, it is stored encrypted.', 'ux-studio' ) }</p>
			<div className="uxs-actions">
				<input type="password" className="uxs-input" value={ key } autoComplete="new-password" aria-label={ __( 'PageSpeed API key', 'ux-studio' ) } placeholder={ status.psi_key ? __( 'A key is stored', 'ux-studio' ) : __( 'PageSpeed API key', 'ux-studio' ) } onChange={ ( e ) => setKey( e.target.value ) } />
				<button type="button" className="button" disabled={ ! key || psi.isPending } onClick={ () => psi.mutate( key ) }>{ __( 'Save key', 'ux-studio' ) }</button>
				{ status.psi_key ? <button type="button" className="button" onClick={ () => psi.mutate( '' ) }>{ __( 'Remove the key', 'ux-studio' ) }</button> : null }
			</div>
			<ErrorText error={ psi.error } />

			<h2 className="uxs-form__section">{ __( 'Settings', 'ux-studio' ) }</h2>
			<SectionForm section="stats" />

			<h2 className="uxs-form__section">{ __( 'E-mail report', 'ux-studio' ) }</h2>
			<div className="uxs-actions">
				<button type="button" className="button" disabled={ preview.isFetching } onClick={ () => void preview.refetch() }>{ __( 'Preview', 'ux-studio' ) }</button>
				<input type="email" className="uxs-input" value={ email } aria-label={ __( 'Test address', 'ux-studio' ) } placeholder={ __( 'Test address (empty means yours)', 'ux-studio' ) } onChange={ ( e ) => setEmail( e.target.value ) } />
				<button type="button" className="button" disabled={ send.isPending } onClick={ () => send.mutate() }><Mail size={ 14 } /> { __( 'Send test', 'ux-studio' ) }</button>
				{ send.isSuccess ? <span role="status">{ __( 'Sent.', 'ux-studio' ) }</span> : null }
			</div>
			<ErrorText error={ preview.error ?? send.error } />
			{ preview.data ? (
				preview.data.html
					// No scripts, no same origin: the preview is only drawn.
					? <iframe title={ __( 'Report preview', 'ux-studio' ) } sandbox="" srcDoc={ preview.data.html } style={ { width: '100%', height: 600, border: 0 } } />
					: <p className="uxs-form__help">{ __( 'There are no statistics to report yet.', 'ux-studio' ) }</p>
			) : null }
		</>
	);
}
