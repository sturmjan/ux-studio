/**
 * Pieces of the tabs that belong to a switchable part: the switch of the part and a form over its settings section.
 */
import { useEffect, useState, type ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import { type Field, SettingsFields, type Value } from '../../app/SettingsForm';
import { type SectionPayload, isTree, useSection } from './api';
import { Loading, SaveButton } from './Common';

/** Shows its content while one of the parts is on, else the switch that turns the first one on. */
export function PartGate( { parts, label, children }: { parts: string[]; label: string; children: ReactNode } ): JSX.Element {
	const { data, isLoading, save } = useSection( 'general' );
	if ( isLoading || ! data ) {
		return <Loading />;
	}
	const states = isTree( data.values.parts ) ? data.values.parts : {};
	if ( parts.some( ( id ) => !! states[ id ] ) ) {
		return <>{ children }</>;
	}
	const id = parts[ 0 ] as string;
	return (
		<div className="uxs-form">
			{ save.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ save.error.message }</p> : null }
			<div className="uxs-form__row">
				<label>{ label }</label>
				<button type="button" className="uxs-switch" aria-pressed={ false } aria-label={ label } disabled={ save.isPending } onClick={ () => save.mutate( { parts: { [ id ]: true } } ) } />
				<p className="uxs-form__help">{ __( 'This part is switched off.', 'ux-studio' ) }</p>
			</div>
		</div>
	);
}

export type Draft = Record< string, Value >;

export function draftOf( fields: Field[], data: SectionPayload ): Draft {
	return Object.fromEntries( fields.map( ( field ) => [ field.key, ( data.values[ field.key ] ?? field.default ?? '' ) as Value ] ) );
}

/** A flat settings section with the shared form. */
export function PartFields( { section, fields }: { section: string; fields: Field[] } ): JSX.Element {
	const { data, isLoading, error, save, saved } = useSection( section );
	const [ draft, setDraft ] = useState< Draft >( {} );

	useEffect( () => {
		if ( data ) {
			setDraft( draftOf( fields, data ) );
		}
		// The fields are rebuilt on every render; only new data resets the form.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ data ] );

	if ( isLoading ) {
		return <Loading />;
	}
	if ( ! data ) {
		return <p className="uxs-notice__error">{ error instanceof Error ? error.message : '' }</p>;
	}
	return (
		<div className="uxs-topic-settings">
			<SettingsFields schema={ fields } draft={ draft } setDraft={ setDraft } />
			<SaveButton pending={ save.isPending } saved={ saved } error={ save.error } onClick={ () => save.mutate( draft ) } />
		</div>
	);
}
