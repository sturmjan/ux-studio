/**
 * Structured data: general options, the default type per content type and templates with display conditions.
 */
import { useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __ } from '@wordpress/i18n';
import { Plus, Trash2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { type SectionPayload, isTree, useSection } from './api';
import { Loading, SaveButton } from './Common';
import { MenuPicker, PagePicker } from './Pickers';
import SectionForm from './SectionForm';
import { SchemaEntryForm, type SchemaRegistry, useSchemaRegistry } from './SchemaEditor';

type RuleType = 'all' | 'singular' | 'post_type' | 'post' | 'taxonomy' | 'term' | 'archive' | 'home';

interface Rule {
	type: RuleType;
	value: string;
	taxonomy?: string;
}

interface Template {
	id: string;
	name: string;
	type: string;
	data: Record< string, unknown >;
	enabled: boolean;
	include: Rule[];
	exclude: Rule[];
}

const ruleLabels = (): Record< RuleType, string > => ( {
	all: __( 'The whole site', 'ux-studio' ),
	singular: __( 'Any single content', 'ux-studio' ),
	post_type: __( 'Content type', 'ux-studio' ),
	post: __( 'One content (ID)', 'ux-studio' ),
	taxonomy: __( 'Taxonomy', 'ux-studio' ),
	term: __( 'Category or tag (ID)', 'ux-studio' ),
	archive: __( 'Archive', 'ux-studio' ),
	home: __( 'Homepage', 'ux-studio' ),
} );

function RuleValue( { rule, registry, onChange }: { rule: Rule; registry: SchemaRegistry; onChange: ( rule: Rule ) => void } ): JSX.Element | null {
	const select = ( label: string, options: { value: string; label: string }[], value: string, change: ( v: string ) => void ): JSX.Element => (
		<select aria-label={ label } value={ value } onChange={ ( e ) => change( e.target.value ) }>
			{ options.map( ( o ) => (
				<option key={ o.value } value={ o.value }>{ o.label }</option>
			) ) }
		</select>
	);
	const postTypes = registry.post_types.map( ( t ) => ( { value: t.name, label: t.label } ) );
	const taxonomies = registry.taxonomies.map( ( t ) => ( { value: t.name, label: t.label } ) );
	const number = (
		<input type="number" min={ 1 } aria-label={ __( 'ID', 'ux-studio' ) } value={ rule.value } onChange={ ( e ) => onChange( { ...rule, value: e.target.value } ) } />
	);
	switch ( rule.type ) {
		case 'post_type':
			return select( __( 'Content type', 'ux-studio' ), [ { value: '', label: __( 'Choose', 'ux-studio' ) }, ...postTypes ], rule.value, ( v ) => onChange( { ...rule, value: v } ) );
		case 'taxonomy':
			return select( __( 'Taxonomy', 'ux-studio' ), [ { value: '', label: __( 'Choose', 'ux-studio' ) }, ...taxonomies ], rule.value, ( v ) => onChange( { ...rule, value: v } ) );
		case 'archive':
			return select(
				__( 'Archive', 'ux-studio' ),
				[ { value: '', label: __( 'Any archive', 'ux-studio' ) }, ...registry.post_types.filter( ( t ) => t.archive ).map( ( t ) => ( { value: t.name, label: t.label } ) ) ],
				rule.value,
				( v ) => onChange( { ...rule, value: v } )
			);
		case 'post':
			return number;
		case 'term':
			return (
				<>
					{ select( __( 'Taxonomy', 'ux-studio' ), taxonomies, rule.taxonomy ?? 'category', ( v ) => onChange( { ...rule, taxonomy: v } ) ) }
					{ number }
				</>
			);
		default:
			return null;
	}
}

function Rules( { legend, rules, registry, onChange }: { legend: string; rules: Rule[]; registry: SchemaRegistry; onChange: ( rules: Rule[] ) => void } ): JSX.Element {
	const labels = ruleLabels();
	return (
		<fieldset className="uxs-form__row uxs-form__row--stack">
			<legend>{ legend }</legend>
			{ rules.map( ( rule, index ) => (
				<div key={ index } className="uxs-form__line">
					<select aria-label={ __( 'Condition', 'ux-studio' ) } value={ rule.type } onChange={ ( e ) => onChange( rules.map( ( r, i ) => ( i === index ? { type: e.target.value as RuleType, value: '' } : r ) ) ) }>
						{ ( Object.keys( labels ) as RuleType[] ).map( ( type ) => (
							<option key={ type } value={ type }>{ labels[ type ] }</option>
						) ) }
					</select>
					<RuleValue rule={ rule } registry={ registry } onChange={ ( next ) => onChange( rules.map( ( r, i ) => ( i === index ? next : r ) ) ) } />
					<button type="button" className="button" aria-label={ __( 'Remove condition', 'ux-studio' ) } onClick={ () => onChange( rules.filter( ( _, i ) => i !== index ) ) }>
						<Trash2 size={ 14 } />
					</button>
				</div>
			) ) }
			<button type="button" className="button" onClick={ () => onChange( [ ...rules, { type: 'all', value: '' } ] ) }>
				<Plus size={ 14 } /> { __( 'Add condition', 'ux-studio' ) }
			</button>
		</fieldset>
	);
}

function TemplateForm( { initial, registry, onClose }: { initial: Template; registry: SchemaRegistry; onClose: () => void } ): JSX.Element {
	const [ draft, setDraft ] = useState< Template >( initial );
	const done = (): void => {
		void queryClient.invalidateQueries( { queryKey: [ 'seo', 'schema', 'templates' ] } );
		onClose();
	};
	const save = useMutation( {
		mutationFn: () => api< Template >( 'seo/schema/templates', { method: 'POST', body: JSON.stringify( draft ) } ),
		onSuccess: done,
	} );
	return (
		<div className="uxs-form uxs-form--stacked">
			<div className="uxs-form__row uxs-form__row--stack">
				<label>{ __( 'Name', 'ux-studio' ) }</label>
				<input type="text" aria-label={ __( 'Name', 'ux-studio' ) } value={ draft.name } onChange={ ( e ) => setDraft( { ...draft, name: e.target.value } ) } />
			</div>
			<div className="uxs-form__row">
				<label>{ __( 'Active', 'ux-studio' ) }</label>
				<button type="button" className={ `uxs-switch${ draft.enabled ? ' is-on' : '' }` } aria-pressed={ draft.enabled } aria-label={ __( 'Active', 'ux-studio' ) } onClick={ () => setDraft( { ...draft, enabled: ! draft.enabled } ) } />
			</div>
			<SchemaEntryForm entry={ draft } registry={ registry } onChange={ ( entry ) => setDraft( { ...draft, type: entry.type, data: entry.data } ) } />
			<Rules legend={ __( 'Show on', 'ux-studio' ) } rules={ draft.include } registry={ registry } onChange={ ( include ) => setDraft( { ...draft, include } ) } />
			<Rules legend={ __( 'Except', 'ux-studio' ) } rules={ draft.exclude } registry={ registry } onChange={ ( exclude ) => setDraft( { ...draft, exclude } ) } />
			{ save.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ save.error.message }</p> : null }
			<div className="uxs-form__actions">
				<button type="button" className="button button-primary" disabled={ save.isPending || ! draft.type } onClick={ () => save.mutate() }>
					{ __( 'Save template', 'ux-studio' ) }
				</button>
				<button type="button" className="button" onClick={ onClose }>{ __( 'Cancel', 'ux-studio' ) }</button>
			</div>
		</div>
	);
}

function Templates( { registry }: { registry: SchemaRegistry } ): JSX.Element {
	const { data: templates = [] } = useQuery( { queryKey: [ 'seo', 'schema', 'templates' ], queryFn: () => api< Template[] >( 'seo/schema/templates' ) } );
	const [ edited, setEdited ] = useState< Template | null >( null );
	const remove = useMutation( {
		mutationFn: ( id: string ) => api( `seo/schema/templates/${ id }`, { method: 'DELETE' } ),
		onSuccess: () => queryClient.invalidateQueries( { queryKey: [ 'seo', 'schema', 'templates' ] } ),
	} );
	if ( edited ) {
		return <TemplateForm key={ edited.id } initial={ edited } registry={ registry } onClose={ () => setEdited( null ) } />;
	}
	return (
		<div className="uxs-form">
			{ templates.map( ( t ) => (
				<div key={ t.id } className="uxs-form__row">
					<label>
						{ t.name || t.type }
						{ t.enabled ? '' : ` (${ __( 'off', 'ux-studio' ) })` }
					</label>
					<div>
						<button type="button" className="button" onClick={ () => setEdited( t ) }>{ __( 'Edit', 'ux-studio' ) }</button>{ ' ' }
						<button type="button" className="button" disabled={ remove.isPending } onClick={ () => remove.mutate( t.id ) }>{ __( 'Delete', 'ux-studio' ) }</button>
					</div>
				</div>
			) ) }
			<button type="button" className="button" onClick={ () => setEdited( { id: '', name: '', type: '', data: {}, enabled: true, include: [ { type: 'post_type', value: 'post' } ], exclude: [] } ) }>
				<Plus size={ 14 } /> { __( 'Add template', 'ux-studio' ) }
			</button>
		</div>
	);
}

/** Default type per content type, stored in the title templates (`titles.pt.<type>.schema`). */
function Defaults( { registry }: { registry: SchemaRegistry } ): JSX.Element {
	const { data, isLoading, save, saved } = useSection< SectionPayload >( 'titles' );
	const [ changed, setChanged ] = useState< Record< string, string > >( {} );
	if ( isLoading || ! data ) {
		return <Loading />;
	}
	const stored = ( name: string ): string => {
		const pt = data.values.pt;
		const entry = isTree( pt ) ? pt[ name ] : undefined;
		return isTree( entry ) && 'string' === typeof entry.schema ? entry.schema : '';
	};
	return (
		<>
			<div className="uxs-form">
				{ registry.post_types.map( ( type ) => (
					<div key={ type.name } className="uxs-form__row">
						<label>{ type.label }</label>
						<select aria-label={ type.label } value={ changed[ type.name ] ?? stored( type.name ) } onChange={ ( e ) => setChanged( { ...changed, [ type.name ]: e.target.value } ) }>
							<option value="">{ type.default ? `${ __( 'Default', 'ux-studio' ) }: ${ type.default }` : __( 'None', 'ux-studio' ) }</option>
							{ type.default ? <option value="none">{ __( 'None', 'ux-studio' ) }</option> : null }
							{ registry.types.filter( ( t ) => ! t.page ).map( ( t ) => (
								<option key={ t.id } value={ t.id }>{ t.label }</option>
							) ) }
						</select>
					</div>
				) ) }
			</div>
			<SaveButton
				pending={ save.isPending }
				saved={ saved }
				error={ save.error }
				onClick={ () => save.mutate( { pt: Object.fromEntries( Object.entries( changed ).map( ( [ name, schema ] ) => [ name, { schema } ] ) ) } ) }
			/>
		</>
	);
}

export default function SchemaTab(): JSX.Element {
	const { data: registry, error } = useSchemaRegistry();
	if ( ! registry ) {
		return error instanceof Error ? <p className="uxs-notice__error">{ error.message }</p> : <Loading />;
	}
	return (
		<div className="uxs-topic-settings">
			<h2>{ __( 'Default type per content type', 'ux-studio' ) }</h2>
			<Defaults registry={ registry } />
			<h2>{ __( 'Templates', 'ux-studio' ) }</h2>
			<p className="uxs-form__help">{ __( 'A template adds structured data to every page that meets its conditions.', 'ux-studio' ) }</p>
			<Templates registry={ registry } />
			<h2>{ __( 'General', 'ux-studio' ) }</h2>
			<SectionForm
				section="schema"
				pickers={ {
					about_page: ( id, label, value, onChange ) => <PagePicker id={ id } label={ label } value={ value } onChange={ onChange } />,
					contact_page: ( id, label, value, onChange ) => <PagePicker id={ id } label={ label } value={ value } onChange={ onChange } />,
					navigation_menu: ( id, label, value, onChange ) => <MenuPicker id={ id } label={ label } value={ value } onChange={ onChange } />,
				} }
			/>
		</div>
	);
}
