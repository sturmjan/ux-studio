/**
 * Links of the content and redirects around the page.
 */
import { useCallback, useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Trash2 } from 'lucide-react';
import { parseHtml } from '../../../packages/seo-analyzer/src/html';
import { api } from '../api';
import type { TabProps } from '../Panel';
import { Select, TextField } from '../ui';
import { useEngine } from '../useEngine';

interface Rule {
	id: number;
	source: string;
	target_url?: string;
	target?: string;
	code: number;
}

interface Rules {
	path: string;
	from: Rule[];
	to: Rule[];
}

function Redirects( { id }: { id: number } ): JSX.Element {
	const [ rules, setRules ] = useState< Rules | null >( null );
	const [ direction, setDirection ] = useState( 'to' );
	const [ url, setUrl ] = useState( '' );
	const [ code, setCode ] = useState( '301' );
	const [ error, setError ] = useState( '' );
	const fail = ( e: unknown ): void => setError( e instanceof Error ? e.message : String( e ) );
	const load = useCallback( () => api< Rules >( `redirects/post/${ id }` ).then( setRules ).catch( fail ), [ id ] );
	useEffect( () => void load(), [ load ] );

	const add = async (): Promise< void > => {
		setError( '' );
		try {
			const result = await api< { errors?: { message: string }[] } >( `redirects/post/${ id }`, { direction, url, code: Number( code ) } );
			setError( result.errors?.map( ( e ) => e.message ).join( ' ' ) ?? '' );
			setUrl( '' );
			await load();
		} catch ( e ) {
			fail( e );
		}
	};
	const remove = ( rule: number ): void => {
		api( `redirects/post/${ id }/${ rule }`, undefined, 'DELETE' ).then( load ).catch( fail );
	};
	const rows = ( title: string, list: Rule[] ): JSX.Element | null => ( list.length ? (
		<>
			<h4>{ title }</h4>
			<ul className="uxs-seo__history">
				{ list.map( ( r ) => (
					<li key={ r.id }>
						<span>{ r.source } → { r.target_url ?? r.target } ({ r.code })</span>
						<button type="button" className="uxs-seo__icon" aria-label={ __( 'Delete', 'ux-studio' ) } onClick={ () => remove( r.id ) }><Trash2 size={ 14 } /></button>
					</li>
				) ) }
			</ul>
		</>
	) : null );

	return (
		<>
			<h3>{ __( 'Redirects', 'ux-studio' ) }</h3>
			{ error ? <p className="uxs-seo__error" role="alert">{ error }</p> : null }
			{ rules ? (
				<>
					{ rows( __( 'Leading to this page', 'ux-studio' ), rules.to ) }
					{ rows( __( 'From this page elsewhere', 'ux-studio' ), rules.from ) }
					{ ! rules.to.length && ! rules.from.length ? <p><small>{ __( 'No redirects for this page yet.', 'ux-studio' ) }</small></p> : null }
				</>
			) : null }
			<Select label={ __( 'New redirect', 'ux-studio' ) } value={ direction } onChange={ setDirection }
				options={ [ [ 'to', __( 'From an old address to this page', 'ux-studio' ) ], [ 'from', __( 'From this page to another address', 'ux-studio' ) ] ] } />
			<TextField label={ __( 'Address', 'ux-studio' ) } value={ url } onChange={ setUrl } />
			<Select label={ __( 'Type', 'ux-studio' ) } value={ code } onChange={ setCode } options={ [ [ '301', '301' ], [ '302', '302' ], [ '307', '307' ] ] } />
			<button type="button" className="button" disabled={ ! url.trim() } onClick={ () => void add() }>{ __( 'Add redirect', 'ux-studio' ) }</button>
		</>
	);
}

export default function Links( { engine }: TabProps ): JSX.Element {
	const { snapshot } = useEngine( engine );
	const { boot } = engine;
	const links = parseHtml( snapshot.content + snapshot.extra ).links.filter( ( l ) => ! /^(#|mailto:|tel:)/i.test( l.href ) );
	const host = new URL( boot.siteUrl ).hostname;
	const external = links.filter( ( l ) => /^https?:\/\//i.test( l.href ) && ! l.href.includes( `//${ host }` ) );

	return (
		<>
			<p>
				{ sprintf( /* translators: 1: number of internal links, 2: number of external links. */ __( 'Links in the content: %1$d internal, %2$d external.', 'ux-studio' ), links.length - external.length, external.length ) }
			</p>
			{ boot.features.redirects ? <Redirects id={ boot.id } /> : <p><small>{ __( 'Turn on the Redirects module to manage the redirects of this page here.', 'ux-studio' ) }</small></p> }
		</>
	);
}
