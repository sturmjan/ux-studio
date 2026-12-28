/**
 * Selects with names for settings that store IDs, so that nobody has to look one up.
 */
import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { __ } from '@wordpress/i18n';
import { api } from '../../app/api';
import { type Field, FieldInput, type Value } from '../../app/SettingsForm';
import MultiSelectField from '../../components/MultiSelectField';

type Kind = 'pages' | 'menus' | 'terms' | 'post_types';

interface Choice {
	id: string;
	label: string;
}

/** `keep`: chosen IDs that must stay among the options even when the list is cut. */
function useChoices( kind: Kind, keep = '' ): Choice[] {
	const { data } = useQuery( {
		queryKey: [ 'seo', 'choices', kind, keep ],
		queryFn: () => api< Choice[] >( `seo/choices/${ kind }?keep=${ encodeURIComponent( keep ) }` ),
		placeholderData: ( previous ) => previous,
	} );
	return data ?? [];
}

interface SingleProps {
	id: string;
	label: string;
	value: Value;
	onChange: ( value: Value ) => void;
}

/** One ID out of many names; a filter box appears when the list is long. */
function SearchSelect( { id, label, value, onChange, choices }: SingleProps & { choices: Choice[] } ): JSX.Element {
	const [ search, setSearch ] = useState( '' );
	const current = String( Number( value ) || 0 );
	const needle = search.trim().toLocaleLowerCase();
	const shown = choices.filter( ( c ) => c.id === current || c.label.toLocaleLowerCase().includes( needle ) );
	return (
		<span className="uxs-actions">
			{ choices.length > 15 ? (
				<input type="search" className="uxs-input" value={ search } aria-label={ `${ label }: ${ __( 'Search', 'ux-studio' ) }` } placeholder={ __( 'Search', 'ux-studio' ) } onChange={ ( e ) => setSearch( e.target.value ) } />
			) : null }
			<select id={ id } aria-label={ label } value={ current } onChange={ ( e ) => onChange( Number( e.target.value ) ) }>
				<option value="0">{ __( 'None', 'ux-studio' ) }</option>
				{ '0' !== current && ! choices.some( ( c ) => c.id === current ) ? <option value={ current }>{ `ID ${ current }` }</option> : null }
				{ shown.map( ( c ) => <option key={ c.id } value={ c.id }>{ c.label }</option> ) }
			</select>
		</span>
	);
}

export function PagePicker( props: SingleProps ): JSX.Element {
	const choices = useChoices( 'pages', Number( props.value ) ? String( Number( props.value ) ) : '' );
	return <SearchSelect { ...props } choices={ choices } />;
}

export function MenuPicker( props: SingleProps ): JSX.Element {
	return <SearchSelect { ...props } choices={ useChoices( 'menus' ) } />;
}

/** Categories and tags; the setting stores their IDs as "4, 5". */
export function TermsPicker( { id, label, value, onChange }: SingleProps ): JSX.Element {
	const selected = String( value ?? '' ).split( /[^0-9]+/ ).filter( Boolean );
	const choices = useChoices( 'terms', selected.join( ',' ) );
	return (
		<MultiSelectField id={ id } placeholder={ label } searchable={ choices.length > 10 } options={ choices.map( ( c ) => ( { value: c.id, label: c.label } ) ) } value={ selected } onChange={ ( next ) => onChange( next.join( ', ' ) ) } />
	);
}

/** Content types, drawn like the same choice of the Sitemaps tab. */
export function TypesPicker( { id, label, value, onChange }: SingleProps ): JSX.Element {
	const choices = useChoices( 'post_types' );
	const field: Field = { key: id, type: 'multiselect', label, options: Object.fromEntries( choices.map( ( c ) => [ c.id, c.label ] ) ) };
	return <FieldInput field={ field } value={ Array.isArray( value ) ? value : [] } onChange={ onChange } />;
}
