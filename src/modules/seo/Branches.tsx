/**
 * Branches: the locations of the Opening Hours module with the data search engines need.
 */
import { useEffect, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __ } from '@wordpress/i18n';
import { api, queryClient } from '../../app/api';
import { type Field, SettingsFields, type Value } from '../../app/SettingsForm';
import { Loading, SaveButton } from './Common';
import { PartGate } from './parts';
import { PagePicker } from './Pickers';
import SectionForm from './SectionForm';

interface Branch {
	id: number;
	name: string;
	address: string;
	extra: Record< string, string | number >;
}

interface Payload {
	available: boolean;
	branches: Branch[];
	types: Record< string, string >;
}

function fields( types: Record< string, string > ): Field[] {
	return [
		{ key: 'street', type: 'text', label: __( 'Street', 'ux-studio' ) },
		{ key: 'city', type: 'text', label: __( 'City', 'ux-studio' ) },
		{ key: 'zip', type: 'text', label: __( 'Postal code', 'ux-studio' ) },
		{ key: 'region', type: 'text', label: __( 'Region', 'ux-studio' ) },
		{ key: 'country', type: 'text', label: __( 'Country', 'ux-studio' ) },
		{ key: 'email', type: 'text', label: __( 'Email', 'ux-studio' ) },
		{ key: 'type', type: 'select', label: __( 'Business type', 'ux-studio' ), options: types },
		{ key: 'price_range', type: 'text', label: __( 'Price range', 'ux-studio' ) },
		{ key: 'image_id', type: 'media', label: __( 'Image', 'ux-studio' ) },
	];
}

function Editor( { branch, types }: { branch: Branch; types: Record< string, string > } ): JSX.Element {
	const [ draft, setDraft ] = useState< Record< string, Value > >( {} );
	const [ saved, setSaved ] = useState( false );
	const save = useMutation( {
		mutationFn: () => api< Branch[ 'extra' ] >( `seo/local/branches/${ branch.id }`, { method: 'POST', body: JSON.stringify( draft ) } ),
		onSuccess: () => {
			setSaved( true );
			void queryClient.invalidateQueries( { queryKey: [ 'seo', 'local', 'branches' ] } );
		},
	} );
	useEffect( () => setDraft( branch.extra as Record< string, Value > ), [ branch ] );

	return (
		<details className="uxs-topic-settings">
			<summary>
				<strong>{ branch.name }</strong> { branch.address } <code>ID { branch.id }</code>
			</summary>
			<SettingsFields schema={ fields( types ) } draft={ draft } setDraft={ setDraft } />
			<div className="uxs-form">
				<div className="uxs-form__row">
					<label htmlFor={ `uxs-branch-page-${ branch.id }` }>{ __( 'Page of this branch', 'ux-studio' ) }</label>
					<PagePicker id={ `uxs-branch-page-${ branch.id }` } label={ __( 'Page of this branch', 'ux-studio' ) } value={ draft.page_id ?? 0 } onChange={ ( page_id ) => setDraft( ( d ) => ( { ...d, page_id } ) ) } />
					<p className="uxs-form__help">{ __( 'Optional. Gives the branch its own public address; put the branch blocks on that page.', 'ux-studio' ) }</p>
				</div>
			</div>
			<SaveButton pending={ save.isPending } saved={ saved } error={ save.error } onClick={ () => save.mutate() } />
		</details>
	);
}

function Content(): JSX.Element {
	const { data, isLoading, error } = useQuery( { queryKey: [ 'seo', 'local', 'branches' ], queryFn: () => api< Payload >( 'seo/local/branches' ) } );

	if ( isLoading ) {
		return <Loading />;
	}
	if ( ! data ) {
		return <p className="uxs-notice__error">{ error instanceof Error ? error.message : '' }</p>;
	}
	return (
		<>
			<p className="uxs-form__help">{ __( 'Name, address line, phone, coordinates and opening hours are managed in the Opening Hours module. Here you add what search engines need.', 'ux-studio' ) }</p>
			{ ! data.available ? <p className="uxs-notice">{ __( 'Switch on the Opening Hours module to add branches.', 'ux-studio' ) }</p> : null }
			{ data.branches.map( ( branch ) => (
				<Editor key={ branch.id } branch={ branch } types={ data.types } />
			) ) }
			<h2 className="uxs-form__section">{ __( 'Maps and search', 'ux-studio' ) }</h2>
			<SectionForm section="local" />
			<p className="uxs-form__help">
				{ __( 'Use the branch blocks or these shortcodes:', 'ux-studio' ) } <code>[uxstudio_branch_address id=&quot;1&quot;]</code> <code>[uxstudio_branch_map id=&quot;1&quot;]</code> <code>[uxstudio_branch_hours id=&quot;1&quot;]</code> <code>[uxstudio_branch_finder]</code>
			</p>
		</>
	);
}

export default function Branches(): JSX.Element {
	return (
		<PartGate parts={ [ 'local' ] } label={ __( 'Local SEO', 'ux-studio' ) }>
			<Content />
		</PartGate>
	);
}
