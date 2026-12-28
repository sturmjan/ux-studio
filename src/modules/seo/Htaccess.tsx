/**
 * Editor of the .htaccess file: history and restore.
 */
import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { api } from '../../app/api';
import { Loading } from './Common';

interface Status {
	available: boolean;
	reason: string;
	writable?: boolean;
	content?: string;
	hash?: string;
	history?: { id: string; time: number; user: string; size: number }[];
}

const KEY = [ 'seo', 'htaccess' ];

export default function Htaccess(): JSX.Element {
	const client = useQueryClient();
	const { data, isLoading, error } = useQuery( { queryKey: KEY, queryFn: () => api< Status >( 'seo/htaccess' ), refetchOnWindowFocus: false } );
	const [ content, setContent ] = useState( '' );
	const change = useMutation( {
		mutationFn: ( { path, body }: { path: string; body: Record< string, string > } ) => api< Status >( path, { method: 'POST', body: JSON.stringify( body ) } ),
		onSuccess: ( status ) => client.setQueryData( KEY, status ),
		onError: () => void client.invalidateQueries( { queryKey: KEY } ),
	} );

	useEffect( () => {
		setContent( data?.content ?? '' );
	}, [ data?.hash, data?.content ] );

	if ( isLoading ) {
		return <Loading />;
	}
	if ( ! data ) {
		return <p className="uxs-notice__error">{ error instanceof Error ? error.message : '' }</p>;
	}
	if ( ! data.available ) {
		return <p className="uxs-form__help">{ data.reason }</p>;
	}
	const hash = data.hash ?? '';

	return (
		<div className="uxs-form uxs-form--stacked">
			<div className="uxs-notice">
				<p>{ __( 'A wrong rule can take the whole site down. The site is checked after saving and the previous file comes back when it answers with an error. Keep FTP access at hand anyway.', 'ux-studio' ) }</p>
			</div>
			<textarea rows={ 16 } spellCheck={ false } aria-label=".htaccess" value={ content } onChange={ ( e ) => setContent( e.target.value ) } disabled={ ! data.writable } />
			{ data.writable ? null : <p className="uxs-notice__error">{ __( 'The file cannot be written.', 'ux-studio' ) }</p> }
			<div className="uxs-form__actions">
				<button
					type="button"
					className="button button-primary"
					disabled={ ! data.writable || change.isPending || content === data.content }
					onClick={ () => {
						if ( window.confirm( __( 'Save the new .htaccess file?', 'ux-studio' ) ) ) {
							change.mutate( { path: 'seo/htaccess', body: { content, hash } } );
						}
					} }
				>
					{ change.isPending ? __( 'Saving…', 'ux-studio' ) : __( 'Save the file', 'ux-studio' ) }
				</button>
			</div>
			{ change.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ change.error.message }</p> : null }
			{ change.isSuccess ? <p className="uxs-form__help" role="status">{ __( 'Saved.', 'ux-studio' ) }</p> : null }
			{ data.history?.length ? (
				<>
					<h3>{ __( 'Previous versions', 'ux-studio' ) }</h3>
					<ul>
						{ data.history.map( ( version ) => (
							<li key={ version.id }>
								{ new Date( version.time * 1000 ).toLocaleString() } { version.user } ({ sprintf( /* translators: %d: size in bytes. */ __( '%d bytes', 'ux-studio' ), version.size ) }){ ' ' }
								<button
									type="button"
									className="button"
									disabled={ ! data.writable || change.isPending }
									onClick={ () => {
										if ( window.confirm( __( 'Put this version back?', 'ux-studio' ) ) ) {
											change.mutate( { path: 'seo/htaccess/restore', body: { version: version.id, hash } } );
										}
									} }
								>
									{ __( 'Restore', 'ux-studio' ) }
								</button>
							</li>
						) ) }
					</ul>
				</>
			) : null }
		</div>
	);
}
