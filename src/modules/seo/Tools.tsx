/**
 * Tools: export and import of settings and SEO data, maintenance.
 */
import { useState, type ChangeEvent } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { Download, Upload } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import ConvertBlocks from './ConvertBlocks';
import PartGate from './PartGate';

interface Status {
	enabled: boolean;
	indexed: number;
	queued: number;
}

interface SettingsImport {
	applied: string[];
	skipped: string[];
}

interface CsvImport {
	total: number;
	next: number;
	changed: number;
	skipped: { line: number; id: number; reason: string }[];
}

type ObjectType = 'post' | 'term' | 'user';

function download( name: string, text: string, type: string ): void {
	const link = document.createElement( 'a' );
	link.href = URL.createObjectURL( new Blob( [ text ], { type: `${ type };charset=utf-8` } ) );
	link.download = name;
	link.click();
	URL.revokeObjectURL( link.href );
}

function ErrorText( { error }: { error: unknown } ): JSX.Element | null {
	return error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null;
}

function FileButton( { label, accept, onText }: { label: string; accept: string; onText: ( text: string ) => void } ): JSX.Element {
	const read = ( e: ChangeEvent< HTMLInputElement > ): void => {
		const file = e.target.files?.[ 0 ];
		if ( file ) {
			void file.text().then( onText );
		}
		e.target.value = '';
	};
	return (
		<label className="button">
			<Upload size={ 14 } /> { label }
			<input type="file" accept={ accept } className="screen-reader-text" onChange={ read } />
		</label>
	);
}

function SettingsTransfer(): JSX.Element {
	const [ file, setFile ] = useState( '' );
	const exporting = useMutation( {
		mutationFn: () => api< Record< string, unknown > >( 'seo/tools/export' ),
		onSuccess: ( data ) => download( 'uxstudio-seo-settings.json', JSON.stringify( data, null, 2 ), 'application/json' ),
	} );
	const run = useMutation( {
		mutationFn: ( { json, dry }: { json: string; dry: boolean } ) => api< SettingsImport >( 'seo/tools/import', { method: 'POST', body: JSON.stringify( { json, dry_run: dry } ) } ),
		onSuccess: ( _, { dry } ) => {
			if ( ! dry ) {
				setFile( '' );
				void queryClient.invalidateQueries( { queryKey: [ 'seo' ] } );
			}
		},
	} );
	return (
		<>
			<h2 className="uxs-form__section">{ __( 'Settings', 'ux-studio' ) }</h2>
			<p className="uxs-form__help">{ __( 'All SEO settings and the keyword map in one file. Passwords and keys are never included.', 'ux-studio' ) }</p>
			<div className="uxs-actions">
				<button type="button" className="button" disabled={ exporting.isPending } onClick={ () => exporting.mutate() }><Download size={ 14 } /> { __( 'Export', 'ux-studio' ) }</button>
				<FileButton label={ __( 'Choose a file to import', 'ux-studio' ) } accept=".json,application/json" onText={ ( json ) => { setFile( json ); run.mutate( { json, dry: true } ); } } />
				{ file && run.data ? <button type="button" className="button button-primary" disabled={ run.isPending } onClick={ () => run.mutate( { json: file, dry: false } ) }>{ __( 'Replace the settings', 'ux-studio' ) }</button> : null }
			</div>
			<ErrorText error={ exporting.error ?? run.error } />
			{ run.data ? (
				<p className="uxs-form__help" role="status">
					{ sprintf( /* translators: 1: applied sections, 2: skipped sections. */ __( 'Sections to apply: %1$s. Skipped: %2$s.', 'ux-studio' ), run.data.applied.join( ', ' ) || '0', run.data.skipped.join( ', ' ) || '0' ) }
				</p>
			) : null }
		</>
	);
}

function CsvTransfer(): JSX.Element {
	const [ type, setType ] = useState< ObjectType >( 'post' );
	const [ csv, setCsv ] = useState( '' );
	const exporting = useMutation( {
		mutationFn: async () => {
			let cursor = 0;
			let out = '';
			do {
				const batch = await api< { csv: string; cursor: number } >( `seo/tools/csv/export?type=${ type }&cursor=${ cursor }` );
				out += batch.csv;
				cursor = batch.cursor;
			} while ( cursor );
			return out;
		},
		// The byte order mark lets spreadsheets read diacritics.
		onSuccess: ( text ) => download( `seo-${ type }.csv`, '\uFEFF' + text, 'text/csv' ),
	} );
	const run = useMutation( {
		mutationFn: async ( { text, dry }: { text: string; dry: boolean } ) => {
			const sum: CsvImport & { dry: boolean } = { total: 0, next: 0, changed: 0, skipped: [], dry };
			do {
				const part = await api< CsvImport >( 'seo/tools/csv/import', { method: 'POST', body: JSON.stringify( { type, csv: text, dry_run: dry, offset: sum.next } ) } );
				sum.total = part.total;
				sum.next = part.next;
				sum.changed += part.changed;
				sum.skipped.push( ...part.skipped );
			} while ( sum.next );
			return sum;
		},
	} );
	return (
		<>
			<h2 className="uxs-form__section">{ __( 'SEO data as CSV', 'ux-studio' ) }</h2>
			<p className="uxs-form__help">{ __( 'An empty cell keeps the current value, !clear removes it. An import is first only checked.', 'ux-studio' ) }</p>
			<div className="uxs-actions">
				<select value={ type } onChange={ ( e ) => { setType( e.target.value as ObjectType ); setCsv( '' ); run.reset(); } } aria-label={ __( 'Type', 'ux-studio' ) }>
					<option value="post">{ __( 'Posts and pages', 'ux-studio' ) }</option>
					<option value="term">{ __( 'Categories and tags', 'ux-studio' ) }</option>
					<option value="user">{ __( 'Authors', 'ux-studio' ) }</option>
				</select>
				<button type="button" className="button" disabled={ exporting.isPending } onClick={ () => exporting.mutate() }><Download size={ 14 } /> { __( 'Export', 'ux-studio' ) }</button>
				<FileButton label={ __( 'Choose a file to import', 'ux-studio' ) } accept=".csv,text/csv" onText={ ( text ) => { setCsv( text ); run.mutate( { text, dry: true } ); } } />
				{ csv && run.data?.dry && run.data.changed ? <button type="button" className="button button-primary" disabled={ run.isPending } onClick={ () => run.mutate( { text: csv, dry: false } ) }>{ __( 'Import', 'ux-studio' ) }</button> : null }
			</div>
			<ErrorText error={ exporting.error ?? run.error } />
			{ run.data ? (
				<div role="status">
					<p className="uxs-form__help">
						{ run.data.dry
							? sprintf( /* translators: 1: rows to change, 2: rows in file. */ __( '%1$d of %2$d rows would change.', 'ux-studio' ), run.data.changed, run.data.total )
							: sprintf( /* translators: 1: changed rows, 2: rows in file. */ __( '%1$d of %2$d rows changed.', 'ux-studio' ), run.data.changed, run.data.total ) }
					</p>
					{ run.data.skipped.slice( 0, 20 ).map( ( s ) => (
						<p key={ s.line } className="uxs-form__help">{ sprintf( /* translators: 1: line number, 2: reason. */ __( 'Line %1$d: %2$s', 'ux-studio' ), s.line, s.reason ) }</p>
					) ) }
				</div>
			) : null }
		</>
	);
}

function Maintenance(): JSX.Element {
	const status = useQuery( { queryKey: [ 'seo', 'tools', 'status' ], queryFn: () => api< Status >( 'seo/tools/status' ) } );
	const run = useMutation( {
		mutationFn: ( action: string ) => api( 'seo/tools/maintenance', { method: 'POST', body: JSON.stringify( { action } ) } ),
		onSuccess: () => queryClient.invalidateQueries( { queryKey: [ 'seo', 'tools' ] } ),
	} );
	const actions: [ string, string ][] = [
		[ 'rebuild_index', __( 'Rebuild the index', 'ux-studio' ) ],
		[ 'clear_sitemap', __( 'Clear the sitemap cache', 'ux-studio' ) ],
		[ 'clean_queue', __( 'Empty the queue', 'ux-studio' ) ],
		[ 'recreate_tables', __( 'Repair database tables', 'ux-studio' ) ],
		[ 'purge_history', __( 'Delete change history older than 90 days', 'ux-studio' ) ],
	];
	return (
		<>
			<h2 className="uxs-form__section">{ __( 'Maintenance', 'ux-studio' ) }</h2>
			{ status.data ? (
				<p className="uxs-form__help">
					{ sprintf( /* translators: 1: indexed objects, 2: waiting jobs. */ __( 'Indexed: %1$d. Waiting in the queue: %2$d.', 'ux-studio' ), status.data.indexed, status.data.queued ) }
				</p>
			) : null }
			<div className="uxs-actions">
				{ actions.map( ( [ id, label ] ) => (
					<button key={ id } type="button" className="button" disabled={ run.isPending } onClick={ () => run.mutate( id ) }>{ label }</button>
				) ) }
			</div>
			<ErrorText error={ run.error } />
			{ run.isSuccess ? <p className="uxs-form__help" role="status">{ __( 'Done.', 'ux-studio' ) }</p> : null }
		</>
	);
}

export default function Tools(): JSX.Element {
	return (
		<>
			<SettingsTransfer />
			<CsvTransfer />
			<Maintenance />
			<h2 className="uxs-form__section">{ __( 'Blocks of Rank Math and Yoast SEO', 'ux-studio' ) }</h2>
			<PartGate part="compat">
				<ConvertBlocks />
			</PartGate>
		</>
	);
}
