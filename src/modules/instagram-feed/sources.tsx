import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useMutation, useQuery, type UseQueryResult } from '@tanstack/react-query';
import { LoaderCircle, Plug, Plus, Trash2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';

export interface Source {
	key: string;
	network: string;
	label: string;
	url: string;
	avatar: string;
	media: number;
	synced_at: string;
	error: string;
}

/** Product names are not translated. */
export const NETWORKS: Record< string, string > = {
	instagram: 'Instagram',
	facebook: 'Facebook',
	youtube: 'YouTube',
	pinterest: 'Pinterest',
	tiktok: 'TikTok',
	linkedin: 'LinkedIn',
};

const BY_URL: Record< string, string > = {
	youtube: 'https://www.youtube.com/@channel',
	pinterest: 'https://www.pinterest.com/name/board/',
};

export function useSources(): UseQueryResult< Source[] > {
	return useQuery( {
		queryKey: [ 'instagram-feed', 'sources' ],
		queryFn: () => api< Source[] >( 'instagram-feed/sources' ),
	} );
}

const refresh = (): void => {
	void queryClient.invalidateQueries( { queryKey: [ 'instagram-feed' ] } );
};

/** A YouTube or Pinterest address is all it takes; the other networks are signed in. */
export function AddSource(): JSX.Element {
	const [ network, setNetwork ] = useState( 'youtube' );
	const [ address, setAddress ] = useState( '' );
	const add = useMutation( {
		mutationFn: () => api( 'instagram-feed/sources', { method: 'POST', body: JSON.stringify( { network, address } ) } ),
		onSuccess: () => {
			setAddress( '' );
			refresh();
		},
	} );

	return (
		<div className="uxs-social-add">
			<select value={ network } aria-label={ __( 'Network', 'ux-studio' ) } onChange={ ( e ) => setNetwork( e.target.value ) }>
				{ Object.keys( BY_URL ).map( ( key ) => (
					<option key={ key } value={ key }>{ NETWORKS[ key ] }</option>
				) ) }
			</select>
			<input
				type="text"
				value={ address }
				placeholder={ BY_URL[ network ] }
				aria-label={ __( 'Address of the channel, profile or board', 'ux-studio' ) }
				onChange={ ( e ) => setAddress( e.target.value ) }
				onKeyDown={ ( e ) => {
					if ( e.key === 'Enter' && address.trim() ) {
						e.preventDefault();
						add.mutate();
					}
				} }
			/>
			<button type="button" className="button" disabled={ add.isPending || ! address.trim() } onClick={ () => add.mutate() }>
				{ add.isPending ? <LoaderCircle size={ 14 } /> : <Plus size={ 14 } /> } { __( 'Add', 'ux-studio' ) }
			</button>
			{ add.isError ? <p className="uxs-form__help">{ ( add.error as Error ).message }</p> : null }
		</div>
	);
}

/** Every network besides Instagram on the Sources tab. */
export function OtherSources( { caActive }: { caActive: boolean } ): JSX.Element {
	const { data = [] } = useSources();
	const remove = useMutation( {
		mutationFn: ( key: string ) => api( `instagram-feed/sources/${ key }/delete`, { method: 'POST', body: '{}' } ),
		onSuccess: refresh,
	} );
	const connect = useMutation( {
		mutationFn: ( network: string ) => api< { auth_url: string } >( 'instagram-feed/sources/connect', { method: 'POST', body: JSON.stringify( { network } ) } ),
		onSuccess: ( result ) => {
			window.location.href = result.auth_url;
		},
	} );
	const others = data.filter( ( source ) => source.network !== 'instagram' );

	return (
		<div className="uxs-form">
			<h2>{ __( 'YouTube and Pinterest', 'ux-studio' ) }</h2>
			<p className="uxs-form__help">{ __( 'Paste the address of a public channel, playlist, profile or board. No sign-in is needed.', 'ux-studio' ) }</p>
			<AddSource />

			<h2>{ __( 'Facebook, TikTok and LinkedIn', 'ux-studio' ) }</h2>
			<p className="uxs-form__help">{ __( 'Sign in through UX1 Network app. Facebook shows pages you manage, LinkedIn company pages you administer. LinkedIn asks you to sign in again about every two months.', 'ux-studio' ) }</p>
			<div className="uxs-actions">
				{ [ 'facebook', 'tiktok', 'linkedin' ].map( ( network ) => (
					<button type="button" key={ network } className="button" disabled={ ! caActive || connect.isPending } onClick={ () => connect.mutate( network ) }>
						<Plug size={ 14 } /> { NETWORKS[ network ] }
					</button>
				) ) }
			</div>
			{ ! caActive ? <p className="uxs-form__help"><a href="#/wizard?mode=new&step=ca">{ __( 'Connect the site', 'ux-studio' ) }</a></p> : null }
			{ connect.isError ? <p className="uxs-form__help">{ ( connect.error as Error ).message }</p> : null }

			{ others.length ? (
				<div className="uxs-scroll-x"><table className="widefat striped">
					<thead>
						<tr>
							<th>{ __( 'Network', 'ux-studio' ) }</th>
							<th>{ __( 'Name', 'ux-studio' ) }</th>
							<th>{ __( 'Posts', 'ux-studio' ) }</th>
							<th />
						</tr>
					</thead>
					<tbody>
						{ others.map( ( source ) => (
							<tr key={ source.key }>
								<td>{ NETWORKS[ source.network ] }</td>
								<td>
									<a href={ source.url } target="_blank" rel="noopener noreferrer">{ source.label || source.url }</a>
									{ source.error ? <p className="uxs-form__help">{ source.error }</p> : null }
								</td>
								<td>{ source.media }</td>
								<td style={ { textAlign: 'right' } }>
									<button type="button" className="button-link" disabled={ remove.isPending } onClick={ () => remove.mutate( source.key ) } aria-label={ __( 'Delete', 'ux-studio' ) }>
										<Trash2 size={ 14 } />
									</button>
								</td>
							</tr>
						) ) }
					</tbody>
				</table></div>
			) : null }
		</div>
	);
}
