/**
 * Who may edit which SEO fields, and on which content the panel is shown.
 */
import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { __ } from '@wordpress/i18n';
import { api, queryClient } from '../../app/api';
import { type SectionPayload, isTree, useSection } from './api';
import { Loading, SaveButton } from './Common';

interface Options {
	roles: { slug: string; name: string }[];
	sections: Record< string, string >;
	postTypes: { name: string; label: string }[];
	taxonomies: { name: string; label: string }[];
}

type Roles = Record< string, Record< string, boolean > >;

/** Same as Seo\Editor\Access::DEFAULTS. */
const DEFAULTS: Record< string, boolean > = { general: true, social: true, schema: false, advanced: false, links: false };

const names = ( value: unknown ): string[] => ( Array.isArray( value ) ? value.map( String ) : [] );

export default function EditorAccess(): JSX.Element {
	const options = useQuery( { queryKey: [ 'seo', 'editor', 'options' ], queryFn: () => api< Options >( 'seo/editor/options' ) } );
	const { data, save, saved } = useSection< SectionPayload >( 'editor' );
	const [ roles, setRoles ] = useState< Roles >( {} );
	const [ offTypes, setOffTypes ] = useState< string[] >( [] );
	const [ offTax, setOffTax ] = useState< string[] >( [] );

	useEffect( () => {
		if ( data ) {
			setRoles( ( isTree( data.values.roles ) ? data.values.roles : {} ) as Roles );
			setOffTypes( names( data.values.off_post_types ) );
			setOffTax( names( data.values.off_taxonomies ) );
		}
	}, [ data ] );

	if ( ! data || ! options.data ) {
		return <Loading />;
	}
	const { sections, postTypes, taxonomies } = options.data;
	const allowed = ( role: string, section: string ): boolean => roles[ role ]?.[ section ] ?? DEFAULTS[ section ] ?? false;
	const toggle = ( list: string[], name: string ): string[] => ( list.includes( name ) ? list.filter( ( n ) => n !== name ) : [ ...list, name ] );
	const shown = ( title: string, items: { name: string; label: string }[], off: string[], set: ( list: string[] ) => void ): JSX.Element => (
		<fieldset>
			<legend><strong>{ title }</strong></legend>
			{ items.map( ( item ) => (
				<label key={ item.name } style={ { display: 'block' } }>
					<input type="checkbox" checked={ ! off.includes( item.name ) } onChange={ () => set( toggle( off, item.name ) ) } /> { item.label }
				</label>
			) ) }
		</fieldset>
	);

	return (
		<>
			<h2>{ __( 'Permissions by role', 'ux-studio' ) }</h2>
			<p className="uxs-form__help">{ __( 'Administrators may change everything. Other roles only on content they can edit.', 'ux-studio' ) }</p>
			<div className="uxs-table-wrap">
				<table className="uxs-table">
					<thead>
						<tr>
							<th>{ __( 'Role', 'ux-studio' ) }</th>
							{ Object.entries( sections ).map( ( [ key, label ] ) => <th key={ key }>{ label }</th> ) }
						</tr>
					</thead>
					<tbody>
						{ options.data.roles.map( ( role ) => (
							<tr key={ role.slug }>
								<td>{ role.name }</td>
								{ Object.entries( sections ).map( ( [ key, label ] ) => (
									<td key={ key }>
										<input type="checkbox" aria-label={ `${ role.name }: ${ label }` } checked={ allowed( role.slug, key ) }
											onChange={ ( e ) => setRoles( { ...roles, [ role.slug ]: { ...roles[ role.slug ], [ key ]: e.target.checked } } ) } />
									</td>
								) ) }
							</tr>
						) ) }
					</tbody>
				</table>
			</div>
			<h2>{ __( 'Where the panel is shown', 'ux-studio' ) }</h2>
			{ shown( __( 'Content types', 'ux-studio' ), postTypes, offTypes, setOffTypes ) }
			{ shown( __( 'Taxonomies', 'ux-studio' ), taxonomies, offTax, setOffTax ) }
			<div className="uxs-form__actions">
				<SaveButton pending={ save.isPending } saved={ saved } error={ save.error } onClick={ () => save.mutate(
					{ roles, off_post_types: offTypes, off_taxonomies: offTax },
					{ onSuccess: () => void queryClient.invalidateQueries( { queryKey: [ 'seo', 'editor' ] } ) }
				) } />
			</div>
		</>
	);
}
