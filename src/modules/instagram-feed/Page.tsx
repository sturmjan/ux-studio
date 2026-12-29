import { useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useMutation, useQuery } from '@tanstack/react-query';
import { ArrowLeft, LoaderCircle, RefreshCw, Plug, Unplug, Trash2, Plus, Eye, EyeOff } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { navigate } from '../../app/route';
import { TopicSettings, withKeys } from '../../app/TopicSettings';
import { TabsNav } from '../../app/SubNav';
import { formatDate } from '../../app/date';
import { pushToast } from '../../app/notify';
import { NETWORKS, OtherSources, useSources } from './sources';
import { DEFAULT_CONFIG, FeedBuilder, THEMES, type FeedConfig } from './FeedBuilder';

type Tab = 'connection' | 'media' | 'feeds';

interface Status {
	connected: boolean;
	username: string;
	account_type: string;
	connected_at: string;
	token_expires_at: string;
	has_app_id: boolean;
	has_app_secret: boolean;
	media_count: number;
	redirect_uri: string;
	mode: 'own' | 'central' | 'paused' | 'none';
	ca_active: boolean;
}

interface MediaItem {
	id: number;
	instagram_id: string;
	media_type: string;
	media_url: string;
	thumbnail_url: string;
	permalink: string;
	caption: string;
	hashtags: string[];
	attachment_id: number;
	is_hidden: boolean;
	source_key: string;
	media_timestamp: string;
	synced_at: string;
}

interface Feed {
	id: number;
	created_at: string;
	name: string;
	config: FeedConfig;
}

interface SyncResult {
	fetched: number;
	new: number;
	updated: number;
	failed: number;
}

interface AuthUrl {
	auth_url: string;
}

function Spinner(): JSX.Element {
	return (
		<div className="uxs-loading">
			<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
		</div>
	);
}

function OwnAppNote(): JSX.Element | null {
	const { data } = useQuery( {
		queryKey: [ 'instagram-feed', 'status' ],
		queryFn: () => api< Status >( 'instagram-feed/status' ),
	} );

	if ( ! data ) {
		return null;
	}

	return (
		<p className="uxs-form__help">
			{ __( 'Fill in only if you do not want to use the UX1 app. In your Meta app add this address as a valid OAuth redirect URI:', 'ux-studio' ) }{ ' ' }
			<code>{ data.redirect_uri }</code>
		</p>
	);
}

function ConnectionTab(): JSX.Element {
	const { data, isLoading } = useQuery( {
		queryKey: [ 'instagram-feed', 'status' ],
		queryFn: () => api< Status >( 'instagram-feed/status' ),
	} );

	const connect = useMutation( {
		mutationFn: () => api< AuthUrl >( 'instagram-feed/connect', { method: 'POST', body: '{}' } ),
		onSuccess: ( result ) => {
			window.location.href = result.auth_url;
		},
	} );

	const disconnect = useMutation( {
		mutationFn: () => api( 'instagram-feed/disconnect', { method: 'POST', body: '{}' } ),
		onSuccess: () => {
			void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed' ] } );
		},
	} );

	const sync = useMutation( {
		mutationFn: () => api< SyncResult >( 'instagram-feed/sync', { method: 'POST', body: '{}' } ),
		onSuccess: () => {
			void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed' ] } );
		},
	} );

	// Back from Instagram: load the photos right away.
	const autoSynced = useRef( false );
	const params = new URLSearchParams( window.location.search );
	const firstSync = params.has( 'ig_connected' ) && !! data?.connected && data.media_count === 0;
	useEffect( () => {
		if ( firstSync && ! autoSynced.current ) {
			autoSynced.current = true;
			sync.mutate();
		}
	}, [ firstSync, sync ] );

	if ( isLoading || ! data ) {
		return <Spinner />;
	}

	const error = params.get( 'ig_error' );

	return (
		<div className="uxs-form">
			{ error ? (
				<p className="uxs-form__help">
					{ error === 'access_denied'
						? __( 'The sign-in was cancelled.', 'ux-studio' )
						: __( 'Connecting the account failed. Try it again.', 'ux-studio' ) }{ ' ' }
					<code>{ error }</code>
				</p>
			) : null }
			{ data.mode === 'none' && ! data.connected ? (
				<div className="uxs-callout" style={ { marginBottom: 'var(--uxs-sp-4)' } }>
					<div>
						<p>{ __( 'Connect this site to UX1 Network app, then sign in with your Instagram account. No Meta app is needed.', 'ux-studio' ) }</p>
						<p><a href="#/wizard?mode=new&step=ca">{ __( 'Connect the site', 'ux-studio' ) }</a></p>
					</div>
				</div>
			) : null }

			{ data.mode === 'paused' && ! data.connected ? (
				<p className="uxs-form__help">
					{ __( 'The connection to UX1 Network app is paused, because this site is a copy or was moved to another address.', 'ux-studio' ) }
				</p>
			) : null }

			{ data.connected ? (
				<>
					<p>
						<span className="uxs-badge is-success">{ __( 'Connected', 'ux-studio' ) }</span>{ ' ' }
						{ data.username ? <strong>@{ data.username }</strong> : null }{ ' ' }
						{ data.account_type ? <span className="uxs-form__help">{ data.account_type }</span> : null }
					</p>
					{ data.token_expires_at ? (
						<p className="uxs-form__help">
							{ __( 'Token expires:', 'ux-studio' ) } { formatDate( data.token_expires_at ) } { __( '(auto-refreshed by cron)', 'ux-studio' ) }
						</p>
					) : null }
					<p className="uxs-form__help">
						{ __( 'Cached media items:', 'ux-studio' ) } { data.media_count }
					</p>
					<div className="uxs-actions">
						<button type="button" className="button button-primary" disabled={ sync.isPending } onClick={ () => sync.mutate() }>
							{ sync.isPending ? <LoaderCircle size={ 14 } /> : <RefreshCw size={ 14 } /> } { __( 'Sync now', 'ux-studio' ) }
						</button>
						<button type="button" className="button" disabled={ disconnect.isPending } onClick={ () => disconnect.mutate() }>
							<Unplug size={ 14 } /> { __( 'Disconnect', 'ux-studio' ) }
						</button>
					</div>
					{ sync.isError ? <p className="uxs-form__help">{ ( sync.error as Error ).message }</p> : null }
					{ sync.data ? (
						<p>
							<span className="uxs-badge is-success">
								{ __( 'Synced', 'ux-studio' ) }: { sync.data.new } { __( 'new', 'ux-studio' ) },{ ' ' }
								{ sync.data.updated } { __( 'updated', 'ux-studio' ) }, { sync.data.failed } { __( 'failed', 'ux-studio' ) }
							</span>
						</p>
					) : null }
				</>
			) : (
				<>
					<p>{ __( 'No Instagram account is connected yet.', 'ux-studio' ) }</p>
					<button
						type="button"
						className="button button-primary"
						disabled={ connect.isPending || data.mode === 'none' || data.mode === 'paused' }
						onClick={ () => connect.mutate() }
					>
						{ connect.isPending ? <LoaderCircle size={ 14 } /> : <Plug size={ 14 } /> } { __( 'Connect Instagram', 'ux-studio' ) }
					</button>
					{ connect.isError ? <p className="uxs-form__help">{ ( connect.error as Error ).message }</p> : null }
				</>
			) }
		</div>
	);
}

function MediaTab(): JSX.Element {
	const sync = useMutation( {
		mutationFn: () => api< SyncResult >( 'instagram-feed/sync', { method: 'POST', body: '{}' } ),
		onSuccess: () => {
			void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed' ] } );
		},
	} );
	const sources = useSources();
	const { data, isLoading } = useQuery( {
		queryKey: [ 'instagram-feed', 'media' ],
		queryFn: () => api< MediaItem[] >( 'instagram-feed/media' ),
	} );

	const toggle = useMutation( {
		mutationFn: ( id: number ) => api< MediaItem >( `instagram-feed/media/${ id }/toggle-hidden`, { method: 'POST', body: '{}' } ),
		onSuccess: () => {
			void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed', 'media' ] } );
		},
	} );

	if ( isLoading ) {
		return <Spinner />;
	}
	if ( ! data || data.length === 0 ) {
		return <p>{ __( 'No media cached yet. Connect a source and run a sync.', 'ux-studio' ) }</p>;
	}

	return (
		<>
		<div className="uxs-actions" style={ { marginBottom: 'var(--uxs-sp-4)' } }>
			<button type="button" className="button" disabled={ sync.isPending } onClick={ () => sync.mutate() }>
				{ sync.isPending ? <LoaderCircle size={ 14 } /> : <RefreshCw size={ 14 } /> } { __( 'Sync all sources', 'ux-studio' ) }
			</button>
		</div>
		{ sync.isError ? <p className="uxs-form__help">{ ( sync.error as Error ).message }</p> : null }
		<div className="uxs-grid">
			{ data.map( ( item ) => (
				<div key={ item.id } className="uxs-tile" style={ { opacity: item.is_hidden ? 0.45 : 1 } }>
					<a href={ item.permalink } target="_blank" rel="noopener noreferrer">
						<img
							src={ item.thumbnail_url || item.media_url || undefined }
							alt={ item.caption }
							style={ { width: '100%', height: '160px', objectFit: 'cover', borderRadius: 'var(--uxs-radius-s)' } }
						/>
					</a>
					<p className="uxs-form__help">{ sources.data?.find( ( s ) => s.key === item.source_key )?.label ?? NETWORKS[ item.source_key.split( '-' )[ 0 ] ?? '' ] }</p>
					<button
						type="button"
						className="button-link"
						onClick={ () => toggle.mutate( item.id ) }
						aria-label={ item.is_hidden ? __( 'Show', 'ux-studio' ) : __( 'Hide', 'ux-studio' ) }
					>
						{ item.is_hidden ? <EyeOff size={ 14 } /> : <Eye size={ 14 } /> }{ ' ' }
						{ item.is_hidden ? __( 'Hidden', 'ux-studio' ) : __( 'Visible', 'ux-studio' ) }
					</button>
				</div>
			) ) }
		</div>
		</>
	);
}

function FeedsTab(): JSX.Element {
	const [ editing, setEditing ] = useState< Feed | 'new' | null >( null );
	// A new feed becomes an existing one after its first save; the editor stays open.
	const [ editorKey, setEditorKey ] = useState( 0 );
	const open = ( feed: Feed | 'new' ): void => {
		create.reset();
		update.reset();
		setEditorKey( ( k ) => k + 1 );
		setEditing( feed );
	};

	const { data, isLoading } = useQuery( {
		queryKey: [ 'instagram-feed', 'feeds' ],
		queryFn: () => api< Feed[] >( 'instagram-feed/feeds' ),
	} );

	const refresh = (): void => {
		void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed', 'feeds' ] } );
	};

	const saved = (): void => {
		pushToast( 'success', __( 'Feed saved.', 'ux-studio' ) );
		refresh();
	};

	const create = useMutation( {
		mutationFn: ( vars: { name: string; config: FeedConfig } ) =>
			api< Feed >( 'instagram-feed/feeds', { method: 'POST', body: JSON.stringify( vars ) } ),
		onSuccess: ( feed ) => {
			setEditing( feed );
			saved();
		},
	} );

	const update = useMutation( {
		mutationFn: ( vars: { id: number; name: string; config: FeedConfig } ) =>
			api< Feed >( `instagram-feed/feeds/${ vars.id }`, { method: 'POST', body: JSON.stringify( { name: vars.name, config: vars.config } ) } ),
		onSuccess: () => saved(),
	} );

	const remove = useMutation( {
		mutationFn: ( id: number ) => api( `instagram-feed/feeds/${ id }/delete`, { method: 'POST', body: '{}' } ),
		onSuccess: refresh,
	} );

	if ( isLoading || ! data ) {
		return <Spinner />;
	}

	if ( editing ) {
		const feed = editing === 'new' ? null : editing;
		return (
			<FeedBuilder
				key={ editorKey }
				feedId={ feed?.id ?? null }
				initialName={ feed?.name ?? '' }
				initialConfig={ feed?.config ?? DEFAULT_CONFIG }
				pending={ create.isPending || update.isPending }
				error={ ( create.error ?? update.error ) as Error | null }
				onCancel={ () => setEditing( null ) }
				onSubmit={ ( name, config ) => ( feed ? update.mutate( { id: feed.id, name, config } ) : create.mutate( { name, config } ) ) }
			/>
		);
	}

	return (
		<>
			<div style={ { marginBottom: 'var(--uxs-sp-4)' } }>
				<button type="button" className="button button-primary" onClick={ () => open( 'new' ) }>
					<Plus size={ 14 } /> { __( 'New feed', 'ux-studio' ) }
				</button>
			</div>
			{ data.length === 0 ? (
				<p>{ __( 'No feeds yet. Create one, then embed it with its shortcode.', 'ux-studio' ) }</p>
			) : (
				<div className="uxs-scroll-x"><table className="widefat striped">
					<thead>
						<tr>
							<th>{ __( 'Name', 'ux-studio' ) }</th>
							<th>{ __( 'Theme', 'ux-studio' ) }</th>
							<th>{ __( 'Shortcode', 'ux-studio' ) }</th>
							<th />
						</tr>
					</thead>
					<tbody>
						{ data.map( ( feed ) => (
							<tr key={ feed.id }>
								<td>{ feed.name || `#${ feed.id }` }</td>
								<td>{ THEMES[ feed.config.theme ] ?? feed.config.theme }</td>
								<td><code>[uxstudio_social id="{ feed.id }"]</code></td>
								<td style={ { textAlign: 'right' } }>
									<button type="button" className="button-link" onClick={ () => open( feed ) }>
										{ __( 'Edit', 'ux-studio' ) }
									</button>{ ' ' }
									<button type="button" className="button-link" onClick={ () => remove.mutate( feed.id ) } aria-label={ __( 'Delete', 'ux-studio' ) }>
										<Trash2 size={ 14 } />
									</button>
								</td>
							</tr>
						) ) }
					</tbody>
				</table></div>
			) }
		</>
	);
}

export default function Page(): JSX.Element {
	// Back from a sign-in, or with nothing connected yet, the connection is what matters; otherwise the feeds.
	const [ chosen, setTab ] = useState< Tab | null >( null );
	const status = useQuery( {
		queryKey: [ 'instagram-feed', 'status' ],
		queryFn: () => api< Status >( 'instagram-feed/status' ),
	} );
	const signedIn = /[?&](ig_connected|ig_error|social_connected)=/.test( window.location.search );
	const tab: Tab = chosen ?? ( status.data?.connected && ! signedIn ? 'feeds' : 'connection' );

	return (
		<>
			<header className="uxs-pagehead">
				<h1>
					<button
						type="button"
						onClick={ () => navigate( '' ) }
						aria-label={ __( 'Back to modules', 'ux-studio' ) }
						style={ { background: 'none', border: 'none', cursor: 'pointer', verticalAlign: 'middle' } }
					>
						<ArrowLeft size={ 18 } />
					</button>{ ' ' }
					{ __( 'Social Feed', 'ux-studio' ) }
				</h1>
			</header>
			<TabsNav>
				<button className={ tab === 'connection' ? 'is-active' : '' } onClick={ () => setTab( 'connection' ) }>
					{ __( 'Sources', 'ux-studio' ) }
				</button>
				<button className={ tab === 'media' ? 'is-active' : '' } onClick={ () => setTab( 'media' ) }>
					{ __( 'Media', 'ux-studio' ) }
				</button>
				<button className={ tab === 'feeds' ? 'is-active' : '' } onClick={ () => setTab( 'feeds' ) }>
					{ __( 'Feeds', 'ux-studio' ) }
				</button>
			</TabsNav>
			{ tab === 'connection' && (
				<>
					<h2>Instagram</h2>
					<ConnectionTab />
					<TopicSettings
						moduleId="instagram-feed"
						include={ withKeys( 'app_id', 'app_secret' ) }
						collapsible={ __( 'Own Instagram app (advanced)', 'ux-studio' ) }
						onSaved={ () => void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed', 'status' ] } ) }
					>
						<OwnAppNote />
					</TopicSettings>
					<OtherSources caActive={ !! status.data?.ca_active } />
					<TopicSettings moduleId="instagram-feed" include={ withKeys( 'youtube_api_key' ) } collapsible={ __( 'YouTube API key (optional)', 'ux-studio' ) } />
				</>
			) }
			{ tab === 'media' && (
				<>
					<TopicSettings moduleId="instagram-feed" include={ withKeys( 'sync_' ) } collapsible={ __( 'Synchronisation settings', 'ux-studio' ) } />
					<MediaTab />
				</>
			) }
			{ tab === 'feeds' && (
				<>
					<p className="uxs-form__help">
						{ __( 'Default shortcode: [uxstudio_social]. Target a specific feed with [uxstudio_social id="1"].', 'ux-studio' ) }
					</p>
					<FeedsTab />
				</>
			) }
		</>
	);
}
