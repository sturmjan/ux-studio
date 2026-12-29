/**
 * Title and description templates per kind of page, with a variable picker, and the general indexing rules.
 */
import { useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { __ } from '@wordpress/i18n';
import { api } from '../../app/api';
import { type SectionPayload, type Tree, isTree, useSection } from './api';
import { Loading, SaveButton } from './Common';
import TitlePreview from './TitlePreview';

interface ContentType {
	kind: string;
	name: string;
	label: string;
	defaults: Tree;
}

interface Titles extends SectionPayload {
	types: ContentType[];
}

interface Variable {
	name: string;
	label: string;
	group: string;
	args: string;
}

const GENERAL = 'general';
const GENERAL_KEYS = [ 'separator', 'capitalize', 'robots_default', 'noindex_empty_terms', 'noindex_search', 'noindex_paged', 'noindex_subpages', 'noindex_protected', 'show_author' ];

const idOf = ( type: ContentType ): string => ( type.name ? `${ type.kind }.${ type.name }` : type.kind );

function entryOf( values: Tree, type: ContentType ): Tree {
	const node = values[ type.kind ];
	const saved = type.name ? ( isTree( node ) ? node[ type.name ] : undefined ) : node;
	return { ...type.defaults, ...( isTree( saved ) ? saved : {} ) };
}

function VariablePicker( { variables, onPick }: { variables: Variable[]; onPick: ( token: string ) => void } ): JSX.Element {
	const groups = [ ...new Set( variables.map( ( v ) => v.group ) ) ];
	return (
		<select
			value=""
			aria-label={ __( 'Insert a variable', 'ux-studio' ) }
			onChange={ ( e ) => {
				if ( e.target.value ) {
					onPick( e.target.value );
				}
			} }
		>
			<option value="">{ __( 'Insert a variable', 'ux-studio' ) }</option>
			{ groups.map( ( group ) => (
				<optgroup key={ group } label={ group }>
					{ variables
						.filter( ( v ) => v.group === group )
						.map( ( v ) => (
							<option key={ v.name } value={ v.args ? `%${ v.name }(${ v.args })%` : `%${ v.name }%` }>
								{ v.label } (%{ v.name }%)
							</option>
						) ) }
				</optgroup>
			) ) }
		</select>
	);
}

function TemplateRow( { label, value, rows, variables, onChange }: { label: string; value: string; rows?: number; variables: Variable[]; onChange: ( v: string ) => void } ): JSX.Element {
	const input = useRef< HTMLInputElement & HTMLTextAreaElement >( null );
	const insert = ( token: string ): void => {
		const el = input.current;
		const start = el?.selectionStart ?? value.length;
		const end = el?.selectionEnd ?? value.length;
		onChange( value.slice( 0, start ) + token + value.slice( end ) );
		el?.focus();
	};
	return (
		<div className="uxs-form__row uxs-form__row--stack">
			<label>{ label }</label>
			{ rows ? (
				<textarea ref={ input } rows={ rows } aria-label={ label } value={ value } onChange={ ( e ) => onChange( e.target.value ) } />
			) : (
				<input ref={ input } type="text" aria-label={ label } value={ value } onChange={ ( e ) => onChange( e.target.value ) } />
			) }
			<VariablePicker variables={ variables } onPick={ insert } />
		</div>
	);
}

function RobotsRows( { value, onChange }: { value: Tree; onChange: ( v: Tree ) => void } ): JSX.Element {
	const set = ( key: string, next: unknown ): void => {
		const robots: Tree = { ...value, [ key ]: next };
		if ( undefined === next ) {
			delete robots[ key ];
		}
		onChange( robots );
	};
	const choice = ( key: string, label: string, yes: string, no: string ): JSX.Element => (
		<div className="uxs-form__row">
			<label>{ label }</label>
			<select aria-label={ label } value={ undefined === value[ key ] ? '' : value[ key ] ? '1' : '0' } onChange={ ( e ) => set( key, '' === e.target.value ? undefined : '1' === e.target.value ) }>
				<option value="">{ __( 'Default', 'ux-studio' ) }</option>
				<option value="1">{ yes }</option>
				<option value="0">{ no }</option>
			</select>
		</div>
	);
	const flag = ( key: string, label: string ): JSX.Element => (
		<label className="uxs-checklist__item">
			<input type="checkbox" checked={ !! value[ key ] } onChange={ ( e ) => set( key, e.target.checked ? true : undefined ) } />
			{ label }
		</label>
	);
	const number = ( key: string, label: string ): JSX.Element => (
		<div className="uxs-form__row">
			<label>{ label }</label>
			<input type="number" min={ -1 } aria-label={ label } value={ undefined === value[ key ] ? '' : String( value[ key ] ) } onChange={ ( e ) => set( key, '' === e.target.value ? undefined : Number( e.target.value ) ) } />
		</div>
	);
	return (
		<>
			{ choice( 'index', __( 'Show in search results', 'ux-studio' ), __( 'Yes', 'ux-studio' ), __( 'No (noindex)', 'ux-studio' ) ) }
			{ choice( 'follow', __( 'Follow links', 'ux-studio' ), __( 'Yes', 'ux-studio' ), __( 'No (nofollow)', 'ux-studio' ) ) }
			<div className="uxs-form__row">
				<label>{ __( 'Restrictions', 'ux-studio' ) }</label>
				<div className="uxs-checklist">
					{ flag( 'noarchive', __( 'No cached copy', 'ux-studio' ) ) }
					{ flag( 'nosnippet', __( 'No text preview', 'ux-studio' ) ) }
					{ flag( 'noimageindex', __( 'Do not index images', 'ux-studio' ) ) }
				</div>
			</div>
			{ number( 'max_snippet', __( 'Longest text preview (-1 = no limit)', 'ux-studio' ) ) }
			{ number( 'max_video_preview', __( 'Longest video preview in seconds (-1 = no limit)', 'ux-studio' ) ) }
			<div className="uxs-form__row">
				<label>{ __( 'Image preview size', 'ux-studio' ) }</label>
				<select aria-label={ __( 'Image preview size', 'ux-studio' ) } value={ String( value.max_image_preview ?? '' ) } onChange={ ( e ) => set( 'max_image_preview', e.target.value || undefined ) }>
					<option value="">{ __( 'Default', 'ux-studio' ) }</option>
					<option value="large">{ __( 'Large', 'ux-studio' ) }</option>
					<option value="standard">{ __( 'Standard', 'ux-studio' ) }</option>
					<option value="none">{ __( 'None', 'ux-studio' ) }</option>
				</select>
			</div>
		</>
	);
}

export default function TitlesTab(): JSX.Element {
	const { data, isLoading, save, saved } = useSection< Titles >( 'titles' );
	const { data: variables = [] } = useQuery( {
		queryKey: [ 'seo', 'variables' ],
		queryFn: () => api< Variable[] >( 'seo/variables' ),
	} );
	const [ selected, setSelected ] = useState( GENERAL );
	const [ draft, setDraft ] = useState< Tree >( {} );

	const type = data?.types.find( ( t ) => idOf( t ) === selected );
	useEffect( () => {
		if ( data ) {
			setDraft( type ? entryOf( data.values, type ) : Object.fromEntries( GENERAL_KEYS.map( ( k ) => [ k, data.values[ k ] ] ) ) );
		}
		// The draft follows the loaded data and the chosen kind of page only.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ data, selected ] );

	if ( isLoading || ! data ) {
		return <Loading />;
	}
	const set = ( key: string, value: unknown ): void => setDraft( ( d ) => ( { ...d, [ key ]: value } ) );
	const text = ( key: string ): string => String( draft[ key ] ?? '' );
	const submit = (): void => {
		if ( ! type ) {
			save.mutate( { ...draft, robots_default: isTree( draft.robots_default ) ? draft.robots_default : null } );
			return;
		}
		const robots = isTree( draft.robots ) && Object.keys( draft.robots ).length ? draft.robots : null;
		const entry: Tree = { title: draft.title, description: draft.description, og_title: draft.og_title ?? '', og_description: draft.og_description ?? '', robots };
		save.mutate( type.name ? { [ type.kind ]: { [ type.name ]: entry } } : { [ type.kind ]: entry } );
	};
	const toggle = ( key: string ): JSX.Element | null => {
		const field = data.schema.find( ( f ) => f.key === key );
		if ( ! field ) {
			return null;
		}
		return (
			<div key={ key } className="uxs-form__row">
				<label>{ field.label }</label>
				<button type="button" className={ `uxs-switch${ draft[ key ] ? ' is-on' : '' }` } aria-pressed={ !! draft[ key ] } aria-label={ field.label } onClick={ () => set( key, ! draft[ key ] ) } />
			</div>
		);
	};

	return (
		<div className="uxs-topic-settings uxs-groups">
			<div className="uxs-form">
				<div className="uxs-form__row">
					<label htmlFor="uxs-seo-type">{ __( 'Kind of page', 'ux-studio' ) }</label>
					<select id="uxs-seo-type" value={ selected } onChange={ ( e ) => setSelected( e.target.value ) }>
						<option value={ GENERAL }>{ __( 'General rules', 'ux-studio' ) }</option>
						{ data.types.map( ( t ) => (
							<option key={ idOf( t ) } value={ idOf( t ) }>{ t.label }</option>
						) ) }
					</select>
				</div>
			</div>
			<div className="uxs-form">
				{ type ? (
					<>
						<TemplateRow label={ __( 'Title', 'ux-studio' ) } value={ text( 'title' ) } variables={ variables } onChange={ ( v ) => set( 'title', v ) } />
						<TemplateRow label={ __( 'Description', 'ux-studio' ) } rows={ 3 } value={ text( 'description' ) } variables={ variables } onChange={ ( v ) => set( 'description', v ) } />
						<TemplateRow label={ __( 'Social title', 'ux-studio' ) } value={ text( 'og_title' ) } variables={ variables } onChange={ ( v ) => set( 'og_title', v ) } />
						<TemplateRow label={ __( 'Social description', 'ux-studio' ) } rows={ 2 } value={ text( 'og_description' ) } variables={ variables } onChange={ ( v ) => set( 'og_description', v ) } />
						<RobotsRows value={ isTree( draft.robots ) ? draft.robots : {} } onChange={ ( v ) => set( 'robots', v ) } />
					</>
				) : (
					<>
						<div className="uxs-form__row">
							<label htmlFor="uxs-seo-separator">{ __( 'Title separator', 'ux-studio' ) }</label>
							<input id="uxs-seo-separator" type="text" maxLength={ 5 } value={ text( 'separator' ) } onChange={ ( e ) => set( 'separator', e.target.value ) } />
						</div>
						{ [ 'capitalize', 'noindex_empty_terms', 'noindex_search', 'noindex_paged', 'noindex_subpages', 'noindex_protected', 'show_author' ].map( toggle ) }
						<RobotsRows value={ isTree( draft.robots_default ) ? draft.robots_default : {} } onChange={ ( v ) => set( 'robots_default', v ) } />
					</>
				) }
			</div>
			<div>
				<SaveButton pending={ save.isPending } saved={ saved } error={ save.error } onClick={ submit } />
			</div>
			{ type ? (
				<TitlePreview
					key={ selected }
					kind={ type.kind }
					name={ type.name }
					templates={ { title: text( 'title' ), description: text( 'description' ), og_title: text( 'og_title' ), og_description: text( 'og_description' ) } }
				/>
			) : null }
		</div>
	);
}
