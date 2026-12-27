/**
 * A settings section drawn with the shared form: groups become dotted keys, list fields one line per item.
 */
import { useEffect, useState, type ReactNode } from 'react';
import { type Field, SettingsFields, type Value } from '../../app/SettingsForm';
import { type SchemaField, type Tree, isTree, useSection } from './api';
import { Loading, SaveButton } from './Common';

const FIELD_TYPES: Record< string, Field[ 'type' ] > = {
	toggle: 'toggle',
	select: 'select',
	media: 'media',
	color: 'color',
	number: 'number',
	textarea: 'textarea',
	meta_tags: 'textarea',
	list: 'textarea',
};

interface Flat {
	field: Field;
	path: string[];
	list: boolean;
}

function flatten( schema: SchemaField[], path: string[] = [], prefix = '' ): Flat[] {
	return schema.flatMap( ( f ): Flat[] => {
		const own = [ ...path, f.key ];
		if ( 'group' === f.type ) {
			return flatten( f.fields ?? [], own, `${ f.label }: ` );
		}
		return [
			{
				field: { key: own.join( '.' ), type: FIELD_TYPES[ f.type ] ?? 'text', label: prefix + f.label, options: f.options },
				path: own,
				list: 'list' === f.type,
			},
		];
	} );
}

function read( tree: Tree, path: string[] ): unknown {
	return path.reduce< unknown >( ( node, key ) => ( isTree( node ) ? node[ key ] : undefined ), tree );
}

function write( tree: Tree, path: string[], value: unknown ): void {
	let node = tree;
	path.slice( 0, -1 ).forEach( ( key ) => {
		const next = node[ key ];
		node = isTree( next ) ? next : ( node[ key ] = {} as Tree );
	} );
	node[ path[ path.length - 1 ] as string ] = value;
}

interface Props {
	section: string;
	intro?: ReactNode;
	/** Called with the unsaved values as a tree (live previews). */
	onDraft?: ( values: Tree ) => void;
	/** Own controls by field key (selects with names); they get the stored value as it is, lists included. */
	pickers?: Record< string, ( id: string, label: string, value: Value, onChange: ( value: Value ) => void ) => ReactNode >;
}

export default function SectionForm( { section, intro, onDraft, pickers = {} }: Props ): JSX.Element {
	const { data, isLoading, error, save, saved } = useSection( section );
	const [ draft, setDraft ] = useState< Record< string, Value > >( {} );

	useEffect( () => {
		if ( data ) {
			setDraft(
				Object.fromEntries(
					flatten( data.schema ).map( ( { field, path, list } ) => {
						const value = read( data.values, path );
						return [ field.key, ( list && ! ( field.key in pickers ) && Array.isArray( value ) ? value.join( '\n' ) : value ?? '' ) as Value ];
					} )
				)
			);
		}
		// The pickers are new objects on every render; only new data resets the form.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ data ] );

	useEffect( () => {
		if ( data && onDraft && Object.keys( draft ).length ) {
			const tree: Tree = {};
			flatten( data.schema ).forEach( ( { field, path } ) => write( tree, path, draft[ field.key ] ) );
			onDraft( tree );
		}
		// The callback is new on every render of the parent; only the values matter.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ data, draft ] );

	if ( isLoading ) {
		return <Loading />;
	}
	if ( ! data ) {
		return <p className="uxs-notice__error">{ error instanceof Error ? error.message : '' }</p>;
	}
	const flat = flatten( data.schema );
	const submit = (): void => {
		const patch: Tree = {};
		flat.forEach( ( { field, path } ) => write( patch, path, draft[ field.key ] ) );
		save.mutate( patch );
	};

	return (
		<div className="uxs-topic-settings">
			{ intro }
			<SettingsFields
				schema={ flat.map( ( f ) => f.field ) }
				draft={ draft }
				setDraft={ setDraft }
				controls={ Object.fromEntries( flat.filter( ( { field } ) => field.key in pickers ).map( ( { field } ) => [
					field.key,
					pickers[ field.key ]?.( `uxs-${ field.key }`, field.label, draft[ field.key ] ?? null, ( v ) => setDraft( ( d ) => ( { ...d, [ field.key ]: v } ) ) ),
				] ) ) }
			/>
			<SaveButton pending={ save.isPending } saved={ saved } error={ save.error } onClick={ submit } />
		</div>
	);
}
