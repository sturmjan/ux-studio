/**
 * Sharing image and network status of one page, for the editor panel.
 * `shareRef` is post:12, term:3, user:4, home:0 or archive:<type>. Needs window.uxStudioBoot (restUrl, nonce).
 */
import { useState } from 'react';
import { QueryClientProvider, useMutation, useQuery } from '@tanstack/react-query';
import { ExternalLink, ImagePlus, RefreshCw, Sparkles } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';
import { api, queryClient } from '../../app/api';
import { Loading } from './Common';
import { webImage, type ShareImageInfo, type ShareStatus } from './share';
import './share.scss';

const STATUS: Record< string, () => string > = {
	never: () => __( 'Not sent yet', 'ux-studio' ),
	queued: () => __( 'Waiting', 'ux-studio' ),
	ok: () => __( 'Sent', 'ux-studio' ),
	sent: () => __( 'Sent', 'ux-studio' ),
	retry: () => __( 'Will try again', 'ux-studio' ),
	failed: () => __( 'Failed', 'ux-studio' ),
	error: () => __( 'Failed', 'ux-studio' ),
	manual: () => __( 'Manual only', 'ux-studio' ),
	handled: () => __( 'Handled elsewhere', 'ux-studio' ),
	off: () => __( 'Off', 'ux-studio' ),
	baseline: () => __( 'No change since it was first seen', 'ux-studio' ),
};

const statusText = ( value: string ): string => STATUS[ value ]?.() ?? value;

/** The picture the network says it took; it lives on somebody else's server and may be gone. */
function NetworkImage( { url, network }: { url: string; network: string } ): JSX.Element {
	const [ failed, setFailed ] = useState( false );
	return failed ? (
		<span className="uxs-form__help">{ __( 'The image the network returned could not be loaded.', 'ux-studio' ) }</span>
	) : (
		<img
			className="uxs-share__network-image"
			alt={ sprintf( /* translators: %s: name of a network. */ __( 'Image returned by %s', 'ux-studio' ), network ) }
			referrerPolicy="no-referrer"
			loading="lazy"
			onError={ () => setFailed( true ) }
			src={ url }
		/>
	);
}

function Panel( { shareRef }: { shareRef: string } ): JSX.Element {
	const [ prompt, setPrompt ] = useState( '' );
	const query = ( path: string ): string => `seo/social/${ path }?ref=${ encodeURIComponent( shareRef ) }`;
	const image = useQuery( { queryKey: [ 'seo', 'share-image', shareRef ], queryFn: () => api< ShareImageInfo >( `${ query( 'image' ) }&check=1` ) } );
	const status = useQuery( { queryKey: [ 'seo', 'share-status', shareRef ], queryFn: () => api< ShareStatus >( query( 'status' ) ) } );
	const action = useMutation( {
		mutationFn: ( input: { path: string; body?: Record< string, string > } ) =>
			api< unknown >( `seo/social/${ input.path }`, { method: 'POST', body: JSON.stringify( { ref: shareRef, ...input.body } ) } ),
		onSuccess: () => {
			void queryClient.invalidateQueries( { queryKey: [ 'seo', 'share-image', shareRef ] } );
			void queryClient.invalidateQueries( { queryKey: [ 'seo', 'share-status', shareRef ] } );
		},
	} );

	if ( image.isLoading || status.isLoading ) {
		return <Loading />;
	}
	const info = image.data;
	const error = image.error ?? status.error ?? action.error;

	return (
		<div className="uxs-share">
			{ error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null }
			{ info ? (
				<section>
					{ info.image ? <img className="uxs-share__image" src={ info.image.url } alt="" /> : null }
					<p>{ info.reason }</p>
					{ info.image && info.image.width ? (
						<p className="uxs-form__help">
							{ sprintf( '%1$d × %2$d', info.image.width, info.image.height ) }
							{ info.bytes ? ` · ${ Math.round( info.bytes / 1024 ) } kB` : '' }
						</p>
					) : null }
					{ info.checks.map( ( c ) => (
						<p key={ c.code } className={ `uxs-share__check is-${ c.level }` }>{ c.text }</p>
					) ) }
					{ info.reachable && ! info.reachable.ok ? (
						<p className="uxs-share__check is-error">
							{ sprintf( __( 'The image cannot be fetched without signing in (HTTP %d).', 'ux-studio' ), info.reachable.http ) }
						</p>
					) : null }
					<div className="uxs-share__actions">
						<button type="button" className="button" disabled={ action.isPending } onClick={ () => action.mutate( { path: 'generate' } ) }>
							<ImagePlus size={ 14 } /> { __( 'Make the image again', 'ux-studio' ) }
						</button>
						<button type="button" className="button button-primary" disabled={ action.isPending } onClick={ () => action.mutate( { path: 'refresh' } ) }>
							<RefreshCw size={ 14 } /> { __( 'Refresh now', 'ux-studio' ) }
						</button>
					</div>
					{ /^(post|term|user):/.test( shareRef ) ? (
						<div className="uxs-share__ai">
							<input
								type="text"
								value={ prompt }
								onChange={ ( e ) => setPrompt( e.target.value ) }
								aria-label={ __( 'Describe the image', 'ux-studio' ) }
								placeholder={ __( 'Describe the image (empty: the page title)', 'ux-studio' ) }
							/>
							<button type="button" className="button" disabled={ action.isPending } onClick={ () => action.mutate( { path: 'ai', body: { prompt } } ) }>
								<Sparkles size={ 14 } /> { __( 'Create with AI (your own key, paid)', 'ux-studio' ) }
							</button>
						</div>
					) : null }
				</section>
			) : null }
			{ status.data ? (
				<section>
					<ul className="uxs-share__networks">
						{ status.data.networks.map( ( n ) => (
							<li key={ n.id }>
								<strong>{ n.label }</strong>
								<span className="uxs-share__state">{ statusText( 'manual' === n.mode ? 'manual' : 'handled' === n.mode ? 'handled' : n.status ) }</span>
								{ n.link ? (
									<a href={ n.link } target="_blank" rel="noopener noreferrer" aria-label={ sprintf( __( 'Open the tool of %s', 'ux-studio' ), n.label ) }>
										<ExternalLink size={ 14 } />
									</a>
								) : null }
								{ n.title ? <span className="uxs-form__help">{ n.title }</span> : null }
								{ webImage( n.image ) ? <NetworkImage key={ n.image } url={ webImage( n.image ) } network={ n.label } /> : null }
								{ n.error ? <span className="uxs-share__check is-error">{ n.error }</span> : null }
								{ n.note ? <span className="uxs-form__help">{ n.note }</span> : null }
							</li>
						) ) }
					</ul>
					<p className="uxs-form__help">
						{ __( 'Posts that were already shared usually keep the old preview. A refresh changes what is shared from now on.', 'ux-studio' ) }
					</p>
				</section>
			) : null }
		</div>
	);
}

export default function SharePanel( { shareRef }: { shareRef: string } ): JSX.Element {
	return (
		<QueryClientProvider client={ queryClient }>
			<Panel key={ shareRef } shareRef={ shareRef } />
		</QueryClientProvider>
	);
}
