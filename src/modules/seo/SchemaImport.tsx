/**
 * Import of structured data from an address or from pasted HTML / JSON-LD into the schema list.
 */
import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { Download } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import type { SchemaEntry } from './SchemaEditor';

interface Imported {
	items: { type: string; data: Record< string, unknown >; skipped: string[]; warnings: string[] }[];
	ignored: string[];
}

type Source = 'url' | 'code';

export default function SchemaImport( { onImport }: { onImport: ( entries: SchemaEntry[] ) => void } ): JSX.Element {
	const [ source, setSource ] = useState< Source >( 'url' );
	const [ value, setValue ] = useState( '' );
	const run = useMutation(
		{
			mutationFn: () => api< Imported >( 'seo/schema/import', { method: 'POST', body: JSON.stringify( { source, value } ) } ),
			onSuccess: ( result ) => {
				const stamp = Date.now().toString( 36 );
				onImport( result.items.map( ( item, index ) => ( { id: `i${ stamp }${ index }`, type: item.type, data: item.data, source: 'custom' } ) ) );
				setValue( '' );
			},
		},
		queryClient
	);
	const label = 'url' === source ? __( 'Address of the page', 'ux-studio' ) : __( 'HTML or JSON-LD', 'ux-studio' );
	const skipped = [ ...new Set( ( run.data?.items ?? [] ).flatMap( ( item ) => item.skipped ) ) ];

	return (
		<details>
			<summary>{ __( 'Import structured data', 'ux-studio' ) }</summary>
			<div className="uxs-form uxs-form--stacked">
				<div className="uxs-form__row uxs-form__row--stack">
					<label>{ __( 'Source', 'ux-studio' ) }</label>
					<select
						aria-label={ __( 'Source', 'ux-studio' ) }
						value={ source }
						onChange={ ( e ) => {
							setSource( 'code' === e.target.value ? 'code' : 'url' );
							setValue( '' );
							run.reset();
						} }
					>
						<option value="url">{ __( 'Address of the page', 'ux-studio' ) }</option>
						<option value="code">{ __( 'Pasted code', 'ux-studio' ) }</option>
					</select>
				</div>
				<div className="uxs-form__row uxs-form__row--stack">
					<label>{ label }</label>
					{ 'url' === source ? (
						<input type="url" aria-label={ label } placeholder="https://" value={ value } onChange={ ( e ) => setValue( e.target.value ) } />
					) : (
						<textarea rows={ 5 } aria-label={ label } value={ value } onChange={ ( e ) => setValue( e.target.value ) } />
					) }
				</div>
				<div className="uxs-form__actions">
					<button type="button" className="button" disabled={ run.isPending || '' === value.trim() } onClick={ () => run.mutate() }>
						<Download size={ 14 } /> { __( 'Import', 'ux-studio' ) }
					</button>
				</div>
				{ run.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ run.error.message }</p> : null }
				{ run.data ? (
					<div role="status">
						{ /* translators: %d: number of schemas. */ }
						<p className="uxs-form__help">{ sprintf( __( 'Schemas added: %d. Check them and save.', 'ux-studio' ), run.data.items.length ) }</p>
						{ skipped.length ? (
							/* translators: %s: list of property names. */
							<p className="uxs-form__help">{ sprintf( __( 'Left out: %s', 'ux-studio' ), skipped.join( ', ' ) ) }</p>
						) : null }
					</div>
				) : null }
			</div>
		</details>
	);
}
