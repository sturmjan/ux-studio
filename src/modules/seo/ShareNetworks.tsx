/**
 * Tab "Share images & networks": the "social" settings with a live template preview, Facebook keys and the queue.
 */
import { useEffect, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, _n, sprintf } from '@wordpress/i18n';
import { api, queryClient } from '../../app/api';
import SectionForm from './SectionForm';
import { isTree, type Tree } from './api';
import type { ShareOverview } from './share';
import './share.scss';

interface Preview {
	image: string;
	bytes: number;
}

function TemplatePreview( { template }: { template: Tree } ): JSX.Element {
	const [ pageId, setPageId ] = useState( '' );
	const [ request, setRequest ] = useState( '' );
	const body = JSON.stringify( { ref: pageId ? `post:${ pageId }` : 'home:0', template } );

	// Wait for a pause in typing before drawing again.
	useEffect( () => {
		const timer = window.setTimeout( () => setRequest( body ), 600 );
		return () => window.clearTimeout( timer );
	}, [ body ] );

	const preview = useQuery( {
		queryKey: [ 'seo', 'share-preview', request ],
		queryFn: () => api< Preview >( 'seo/social/preview', { method: 'POST', body: request } ),
		enabled: '' !== request,
		placeholderData: ( previous ) => previous,
		retry: false,
	} );

	return (
		<section className="uxs-share">
			<h3>{ __( 'Template preview', 'ux-studio' ) }</h3>
			<label>
				{ __( 'Preview on page ID (empty: homepage)', 'ux-studio' ) }{ ' ' }
				<input type="number" min={ 1 } value={ pageId } onChange={ ( e ) => setPageId( e.target.value ) } />
			</label>
			{ preview.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ preview.error.message }</p> : null }
			{ preview.data ? <img className="uxs-share__image" src={ preview.data.image } alt={ __( 'Template preview', 'ux-studio' ) } /> : null }
		</section>
	);
}

function FacebookGuide(): JSX.Element {
	const link = ( href: string, label: string ): JSX.Element => <a href={ href } target="_blank" rel="noopener noreferrer">{ label }</a>;
	return (
		<details className="uxs-share__guide">
			<summary>{ __( 'How to get the App ID and App secret', 'ux-studio' ) }</summary>
			<ol>
				<li>
					{ __( 'Sign in with your Facebook account. The first time, Meta asks you to register as a developer.', 'ux-studio' ) }{ ' ' }
					{ link( 'https://developers.facebook.com/apps/', 'developers.facebook.com/apps' ) }
				</li>
				<li>
					{ __( 'Start a new app and fill in its name and your contact e-mail.', 'ux-studio' ) }{ ' ' }
					{ link( 'https://developers.facebook.com/apps/creation/', 'developers.facebook.com/apps/creation' ) }
				</li>
				<li>{ __( 'When asked for a use case, pick "Other" if none fits. A business portfolio can be connected later.', 'ux-studio' ) }</li>
				<li>{ __( 'Finish the guide and open the app dashboard.', 'ux-studio' ) }</li>
				<li>{ __( 'In the app settings, open the Basic page. Copy the App ID and reveal and copy the App secret.', 'ux-studio' ) }</li>
				<li>{ __( 'Paste both below and use "Save and check the keys". Keep the secret to yourself.', 'ux-studio' ) }</li>
			</ol>
		</details>
	);
}

function Networks(): JSX.Element | null {
	const [ appId, setAppId ] = useState( '' );
	const [ secret, setSecret ] = useState( '' );
	const overview = useQuery( { queryKey: [ 'seo', 'share-overview' ], queryFn: () => api< ShareOverview >( 'seo/social/overview' ) } );
	const refetch = (): void => void queryClient.invalidateQueries( { queryKey: [ 'seo' ] } );
	const keys = useMutation( {
		mutationFn: () =>
			api< { ok: boolean; message: string } >( 'seo/social/keys', { method: 'POST', body: JSON.stringify( { app_id: appId, app_secret: secret } ) } ),
		onSuccess: () => {
			setSecret( '' );
			refetch();
		},
	} );
	const action = useMutation( {
		mutationFn: ( input: { path: 'switch' | 'bulk'; missing?: boolean } ) =>
			api< unknown >( `seo/social/${ input.path }`, { method: 'POST', body: JSON.stringify( { missing: input.missing ?? false } ) } ),
		onSuccess: refetch,
	} );
	const data = overview.data;
	if ( ! data ) {
		return overview.error instanceof Error ? <p className="uxs-notice__error">{ overview.error.message }</p> : null;
	}
	const error = keys.error ?? action.error;

	return (
		<section className="uxs-share">
			{ ! data.fonts.found || ! data.fonts.supported ? (
				<p className="uxs-share__check is-warning">
					{ __( 'No usable font was found, so images cannot be drawn from the template. Upload a TTF or OTF file with the characters of your language and choose it above.', 'ux-studio' ) }
				</p>
			) : null }

			<h3>{ __( 'Facebook app', 'ux-studio' ) }</h3>
			<p className="uxs-form__help">
				{ data.has_keys
					? __( 'Your keys are stored. Facebook is asked to fetch changed pages again.', 'ux-studio' )
					: __( 'With the keys of your own Facebook app, changed pages are refreshed by themselves. Without them, use the Sharing Debugger by hand.', 'ux-studio' ) }
			</p>
			<FacebookGuide />
			<div className="uxs-share__actions">
				<input type="text" value={ appId } onChange={ ( e ) => setAppId( e.target.value ) } aria-label={ __( 'App ID', 'ux-studio' ) } placeholder={ __( 'App ID', 'ux-studio' ) } />
				<input type="password" autoComplete="new-password" value={ secret } onChange={ ( e ) => setSecret( e.target.value ) } aria-label={ __( 'App secret', 'ux-studio' ) } placeholder={ __( 'App secret', 'ux-studio' ) } />
				<button type="button" className="button" disabled={ keys.isPending } onClick={ () => keys.mutate() }>
					{ __( 'Save and check the keys', 'ux-studio' ) }
				</button>
			</div>
			{ keys.data ? <p className={ keys.data.ok ? 'uxs-form__help' : 'uxs-notice__error' }>{ keys.data.message }</p> : null }

			{ data.legacy.social && 'ca' === data.legacy.source ? (
				<>
					<p className="uxs-form__help">
						{ __( 'Indexing & Sharing refreshes posts through UX1 Network app. You can switch it to your own keys, then previews are refreshed only after your page cache is emptied.', 'ux-studio' ) }
					</p>
					<button type="button" className="button" disabled={ ! data.has_keys || action.isPending } onClick={ () => action.mutate( { path: 'switch' } ) }>
						{ __( 'Switch to my own keys', 'ux-studio' ) }
					</button>
				</>
			) : null }

			<h3>{ __( 'Queue', 'ux-studio' ) }</h3>
			<p>
				{ sprintf(
					/* translators: %d: number of pages. */
					_n( '%d page is waiting to be sent.', '%d pages are waiting to be sent.', data.queue, 'ux-studio' ),
					data.queue
				) }
			</p>
			<div className="uxs-share__actions">
				<button type="button" className="button" disabled={ action.isPending } onClick={ () => action.mutate( { path: 'bulk', missing: true } ) }>
					{ __( 'Make images for pages without one', 'ux-studio' ) }
				</button>
				<button type="button" className="button" disabled={ action.isPending } onClick={ () => action.mutate( { path: 'bulk' } ) }>
					{ __( 'Check all pages for changes', 'ux-studio' ) }
				</button>
			</div>
			{ error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null }
			<p className="uxs-form__help">
				{ __( 'LinkedIn, Instagram, WhatsApp, X and others offer no way to force a refresh. Posts that were already shared usually keep the old preview.', 'ux-studio' ) }
			</p>
		</section>
	);
}

export default function ShareNetworks(): JSX.Element {
	const [ template, setTemplate ] = useState< Tree >( {} );
	return (
		<>
			<SectionForm
				section="social"
				intro={ <p className="uxs-form__help">{ __( 'How your pages look when somebody shares them on social networks and in chats.', 'ux-studio' ) }</p> }
				onDraft={ ( values ) => setTemplate( isTree( values.template ) ? values.template : {} ) }
			/>
			<TemplatePreview template={ template } />
			<Networks />
		</>
	);
}
