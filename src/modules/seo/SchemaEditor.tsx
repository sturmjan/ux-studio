/**
 * Editor of a list of structured data entries (the shape of the `schema` key of the per-object SEO data).
 * Used by the Schema tab and by the post editor panel. It brings its own query client, so it needs no provider.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { Plus, Trash2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { fromPairs } from './pure';
import SchemaImport from './SchemaImport';

export interface SchemaEntry {
	id: string;
	type: string;
	data: Record< string, unknown >;
	primary?: boolean;
	source?: 'template' | 'custom';
}

export interface SchemaContext {
	/** Content whose values replace the variables during validation. */
	postId?: number;
	postType?: string;
}

export interface SchemaFieldDef {
	key: string;
	label: string;
	type: string;
	level: 'required' | 'recommended' | 'optional';
	default?: string;
	options?: { value: string; label: string }[];
	fields?: SchemaFieldDef[];
}

export interface SchemaTypeDef {
	id: string;
	label: string;
	group: string;
	page: boolean;
	fields: SchemaFieldDef[];
}

export interface SchemaRegistry {
	types: SchemaTypeDef[];
	post_types: { name: string; label: string; default: string; archive: boolean }[];
	taxonomies: { name: string; label: string }[];
}

interface Issue {
	field: string;
	message: string;
}

interface Validation {
	errors: Issue[];
	warnings: Issue[];
	node: Record< string, unknown > | null;
}

export function useSchemaRegistry() {
	return useQuery( { queryKey: [ 'seo', 'schema', 'types' ], queryFn: () => api< SchemaRegistry >( 'seo/schema/types' ) }, queryClient );
}

const CUSTOM = '__custom';

const text = ( value: unknown ): string => ( 'string' === typeof value || 'number' === typeof value ? String( value ) : '' );

const record = ( value: unknown ): Record< string, unknown > => ( 'object' === typeof value && null !== value && ! Array.isArray( value ) ? ( value as Record< string, unknown > ) : {} );

function levelNote( level: SchemaFieldDef[ 'level' ] ): string {
	if ( 'required' === level ) {
		return __( 'required', 'ux-studio' );
	}
	return 'recommended' === level ? __( 'recommended', 'ux-studio' ) : '';
}

function FieldRow( { field, value, onChange }: { field: SchemaFieldDef; value: unknown; onChange: ( v: unknown ) => void } ): JSX.Element {
	const label = field.label + ( levelNote( field.level ) ? ` (${ levelNote( field.level ) })` : '' );
	if ( 'items' === field.type ) {
		const items = Array.isArray( value ) ? value.map( record ) : [];
		return (
			<fieldset className="uxs-form__row uxs-form__row--stack">
				<legend>{ label }</legend>
				{ items.map( ( item, index ) => (
					<div key={ index } className="uxs-form uxs-form--stacked">
						{ ( field.fields ?? [] ).map( ( sub ) => (
							<FieldRow key={ sub.key } field={ sub } value={ item[ sub.key ] } onChange={ ( v ) => onChange( items.map( ( it, i ) => ( i === index ? { ...it, [ sub.key ]: v } : it ) ) ) } />
						) ) }
						<button type="button" className="button" onClick={ () => onChange( items.filter( ( _, i ) => i !== index ) ) }>
							<Trash2 size={ 14 } /> { __( 'Remove item', 'ux-studio' ) }
						</button>
					</div>
				) ) }
				<button type="button" className="button" onClick={ () => onChange( [ ...items, {} ] ) }>
					<Plus size={ 14 } /> { __( 'Add item', 'ux-studio' ) }
				</button>
			</fieldset>
		);
	}
	const placeholder = field.default ?? '';
	const multiline = [ 'textarea', 'list', 'notes' ].includes( field.type );
	const shown = Array.isArray( value ) ? value.join( '\n' ) : text( value );
	return (
		<div className="uxs-form__row uxs-form__row--stack">
			<label>{ label }</label>
			{ 'select' === field.type ? (
				<select aria-label={ label } value={ shown } onChange={ ( e ) => onChange( e.target.value ) }>
					{ ( field.options ?? [] ).map( ( o ) => (
						<option key={ o.value } value={ o.value }>{ o.label || __( 'Not set', 'ux-studio' ) }</option>
					) ) }
				</select>
			) : multiline ? (
				<textarea rows={ 3 } aria-label={ label } placeholder={ placeholder } value={ shown } onChange={ ( e ) => onChange( e.target.value ) } />
			) : (
				<input type="text" aria-label={ label } placeholder={ placeholder } value={ shown } onChange={ ( e ) => onChange( e.target.value ) } />
			) }
		</div>
	);
}

/** Free properties: name and value pairs. Nested objects written by an import are kept untouched. */
function Properties( { value, onChange }: { value: Record< string, unknown >; onChange: ( v: Record< string, unknown > ) => void } ): JSX.Element {
	// A list of pairs: two equal names (typing "price2" next to "price") must not swallow a value.
	const [ state, setState ] = useState( () => ( { seen: JSON.stringify( value ), rows: Object.entries( value ) } ) );
	if ( state.seen !== JSON.stringify( value ) ) {
		// Changed from outside: undo or an import.
		setState( { seen: JSON.stringify( value ), rows: Object.entries( value ) } );
	}
	const rows = state.rows;
	const duplicate = null === fromPairs( rows );
	const rebuild = ( next: [ string, unknown ][] ): void => {
		const out = fromPairs( next );
		setState( { seen: out ? JSON.stringify( out ) : state.seen, rows: next } );
		if ( out ) {
			onChange( out );
		}
	};
	return (
		<fieldset className="uxs-form__row uxs-form__row--stack">
			<legend>{ __( 'Own properties', 'ux-studio' ) }</legend>
			{ rows.map( ( [ name, current ], index ) => (
				<div key={ index } className="uxs-form__line">
					<input type="text" aria-label={ __( 'Property name', 'ux-studio' ) } value={ name } onChange={ ( e ) => rebuild( rows.map( ( r, i ) => ( i === index ? [ e.target.value, current ] : r ) ) ) } />
					<input
						type="text"
						aria-label={ __( 'Property value', 'ux-studio' ) }
						disabled={ 'object' === typeof current && null !== current }
						value={ 'object' === typeof current && null !== current ? JSON.stringify( current ) : text( current ) }
						onChange={ ( e ) => rebuild( rows.map( ( r, i ) => ( i === index ? [ name, e.target.value ] : r ) ) ) }
					/>
					<button type="button" className="button" aria-label={ __( 'Remove property', 'ux-studio' ) } onClick={ () => rebuild( rows.filter( ( _, i ) => i !== index ) ) }>
						<Trash2 size={ 14 } />
					</button>
				</div>
			) ) }
			{ duplicate ? <p className="uxs-notice__error" role="alert">{ __( 'Two properties have the same name. Rename one of them, until then changes in this list are not kept.', 'ux-studio' ) }</p> : null }
			<button type="button" className="button" disabled={ rows.some( ( [ name ] ) => '' === name ) } onClick={ () => rebuild( [ ...rows, [ '', '' ] ] ) }>
				<Plus size={ 14 } /> { __( 'Add property', 'ux-studio' ) }
			</button>
		</fieldset>
	);
}

export function SchemaEntryForm( { entry, registry, context, onChange }: { entry: SchemaEntry; registry: SchemaRegistry; context?: SchemaContext; onChange: ( entry: SchemaEntry ) => void } ): JSX.Element {
	const definition = registry.types.find( ( t ) => t.id === entry.type );
	const [ custom, setCustom ] = useState( ! definition && '' !== entry.type );
	// A type that changed elsewhere (undo) decides again whether the custom field shows.
	const [ seen, setSeen ] = useState( entry.type );
	if ( seen !== entry.type ) {
		setSeen( entry.type );
		setCustom( ! definition && '' !== entry.type );
	}
	const validate = useMutation(
		{
			mutationFn: () => api< Validation >( 'seo/schema/validate', { method: 'POST', body: JSON.stringify( { type: entry.type, data: entry.data, post_id: context?.postId ?? 0 } ) } ),
		},
		queryClient
	);
	const set = ( key: string, value: unknown ): void => {
		validate.reset();
		onChange( { ...entry, data: { ...entry.data, [ key ]: value } } );
	};

	return (
		<div className="uxs-form uxs-form--stacked">
			<div className="uxs-form__row uxs-form__row--stack">
				<label>{ __( 'Type', 'ux-studio' ) }</label>
				<select
					aria-label={ __( 'Type', 'ux-studio' ) }
					value={ custom ? CUSTOM : entry.type }
					onChange={ ( e ) => {
						setCustom( CUSTOM === e.target.value );
						setSeen( CUSTOM === e.target.value ? '' : e.target.value );
						validate.reset();
						onChange( { ...entry, type: CUSTOM === e.target.value ? '' : e.target.value } );
					} }
				>
					<option value="">{ __( 'Choose a type', 'ux-studio' ) }</option>
					{ registry.types.map( ( t ) => (
						<option key={ t.id } value={ t.id }>{ t.label }</option>
					) ) }
					<option value={ CUSTOM }>{ __( 'Custom type', 'ux-studio' ) }</option>
				</select>
				{ custom ? (
					<input type="text" aria-label={ __( 'Name of the custom type', 'ux-studio' ) } placeholder="Vehicle" value={ entry.type } onChange={ ( e ) => {
						const type = e.target.value.replace( /[^A-Za-z0-9]/g, '' );
						setSeen( type );
						onChange( { ...entry, type } );
					} } />
				) : null }
			</div>
			{ ( definition?.fields ?? [] ).map( ( field ) => (
				<FieldRow key={ field.key } field={ field } value={ entry.data[ field.key ] } onChange={ ( v ) => set( field.key, v ) } />
			) ) }
			{ custom ? (
				<Properties value={ entry.data } onChange={ ( data ) => onChange( { ...entry, data } ) } />
			) : entry.type ? (
				<Properties value={ record( entry.data.extra ) } onChange={ ( extra ) => set( 'extra', extra ) } />
			) : null }
			{ entry.type ? (
				<div className="uxs-form__actions">
					<button type="button" className="button" disabled={ validate.isPending } onClick={ () => validate.mutate() }>
						{ __( 'Check', 'ux-studio' ) }
					</button>
				</div>
			) : null }
			{ validate.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ validate.error.message }</p> : null }
			{ validate.data ? (
				<div role="status">
					{ validate.data.errors.map( ( issue ) => (
						<p key={ `e-${ issue.field }` } className="uxs-notice__error">{ issue.message }</p>
					) ) }
					{ validate.data.warnings.map( ( issue ) => (
						<p key={ `w-${ issue.field }` } className="uxs-form__help">
							{ /* translators: %s: what is missing. */ sprintf( __( 'Warning: %s', 'ux-studio' ), issue.message ) }
						</p>
					) ) }
					{ 0 === validate.data.errors.length ? <p className="uxs-form__help">{ __( 'No errors found.', 'ux-studio' ) }</p> : null }
				</div>
			) : null }
		</div>
	);
}

export default function SchemaEditor( { value, onChange, context }: { value: SchemaEntry[]; onChange: ( value: SchemaEntry[] ) => void; context?: SchemaContext } ): JSX.Element {
	const { data: registry, error } = useSchemaRegistry();
	if ( ! registry ) {
		return <p className="uxs-form__help">{ error instanceof Error ? error.message : __( 'Loading…', 'ux-studio' ) }</p>;
	}
	const fallback = registry.post_types.find( ( t ) => t.name === context?.postType )?.default;
	return (
		<div>
			{ 0 === value.length && fallback ? (
				<p className="uxs-form__help">
					{ /* translators: %s: structured data type. */ sprintf( __( 'Nothing is set here, the default is used: %s.', 'ux-studio' ), registry.types.find( ( t ) => t.id === fallback )?.label ?? fallback ) }
				</p>
			) : null }
			{ value.map( ( entry, index ) => (
				<div key={ entry.id || index }>
					<SchemaEntryForm entry={ entry } registry={ registry } context={ context } onChange={ ( next ) => onChange( value.map( ( e, i ) => ( i === index ? next : e ) ) ) } />
					<div className="uxs-form__actions">
						<label>
							<input type="checkbox" checked={ !! entry.primary } onChange={ ( e ) => onChange( value.map( ( it, i ) => ( { ...it, primary: i === index && e.target.checked } ) ) ) } />{ ' ' }
							{ __( 'Main schema of the page', 'ux-studio' ) }
						</label>
						<button type="button" className="button" onClick={ () => onChange( value.filter( ( _, i ) => i !== index ) ) }>
							<Trash2 size={ 14 } /> { __( 'Remove schema', 'ux-studio' ) }
						</button>
					</div>
				</div>
			) ) }
			<button type="button" className="button" onClick={ () => onChange( [ ...value, { id: `s${ Date.now().toString( 36 ) }`, type: '', data: {}, source: 'custom' } ] ) }>
				<Plus size={ 14 } /> { __( 'Add schema', 'ux-studio' ) }
			</button>
			<SchemaImport onImport={ ( entries ) => onChange( [ ...value, ...entries ] ) } />
		</div>
	);
}
