import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useMutation, useQuery } from '@tanstack/react-query';
import { Archive, Check, LoaderCircle, ScanSearch, Trash2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { fmtDate } from '../../app/format';
import { SettingsFields, useModuleSettings } from '../../app/SettingsForm';

interface Finding {
	id: number;
	created_at: string;
	file_path: string;
	finding_type: string;
	severity: 'low' | 'medium' | 'high' | 'critical' | '';
	status: 'queued' | 'scanned' | 'quarantined' | 'approved' | 'deleted';
	hash: string;
	details: {
		score?: number;
		matches?: Array< { label: string; line?: number } >;
		message?: string;
	} | null;
	scanned_at: string | null;
}

interface ScanStatus {
	state: 'idle' | 'running';
	total: number;
	remaining: number;
	scanned: number;
	detections: number;
	read?: number;
	deep?: boolean;
	manual?: boolean;
	paused_until?: number;
	pause_reason?: 'window' | 'load';
}

interface ScanStatusResponse {
	status: ScanStatus;
	stats: { last_scan_at?: string; files_scanned?: number; files_read?: number; detections_found?: number };
}

const FINDINGS_KEY = [ 'security-optimization', 'findings' ];
const STATUS_KEY = [ 'security-optimization', 'scan-status' ];

const SEVERITY_BADGE: Record< string, string > = {
	low: 'is-info',
	medium: 'is-warning',
	high: 'is-warning',
	critical: 'is-danger',
};

/**
 * Upload Guard tab: suspicious file findings (malware/injection detection
 * on uploads + wp-content full scans + core key-file integrity changes),
 * plus manual "Scan now" trigger and progress.
 *
 * Named export (not default) - composed into the module's shared Page.tsx
 * as one tab among others.
 */
/**
 * Upload Guard configuration sub-form: the scanner enable toggle and email
 * notification options (schema keys prefixed "upload_guard"). These are hidden
 * from the generic Settings tab and surfaced here next to the findings they
 * govern.
 */
function UploadGuardConfig(): JSX.Element | null {
	const { data, isLoading, draft, setDraft, save, saved } = useModuleSettings( 'security-optimization' );

	if ( isLoading || ! data ) {
		return null;
	}

	const schema = data.schema.filter( ( f ) => f.key.startsWith( 'upload_guard' ) );
	if ( schema.length === 0 ) {
		return null;
	}

	return (
		<div style={ { marginBottom: 'var(--uxs-sp-5)' } }>
			<SettingsFields schema={ schema } draft={ draft } setDraft={ setDraft } />
			<button type="button" className="button button-primary" onClick={ () => save.mutate() }>
				{ saved ? __( 'Saved', 'ux-studio' ) : __( 'Save Upload Guard settings', 'ux-studio' ) }
			</button>
		</div>
	);
}

export function UploadGuardTab(): JSX.Element {
	const [ statusFilter, setStatusFilter ] = useState< string >( 'scanned' );

	const findings = useQuery( {
		queryKey: [ ...FINDINGS_KEY, statusFilter ],
		queryFn: () =>
			api< Finding[] >(
				`security-optimization/findings${ statusFilter ? `?status=${ statusFilter }` : '' }`
			),
	} );

	const scanStatus = useQuery( {
		queryKey: STATUS_KEY,
		queryFn: () => api< ScanStatusResponse >( 'security-optimization/scan-status' ),
		refetchInterval: ( query ) => ( query.state.data?.status.state === 'running' ? 3000 : false ),
	} );

	const triggerScan = useMutation( {
		mutationFn: () => api( 'security-optimization/scan', { method: 'POST' } ),
		onSuccess: () => void queryClient.invalidateQueries( { queryKey: STATUS_KEY } ),
	} );

	const approve = useMutation( {
		mutationFn: ( id: number ) => api( `security-optimization/findings/${ id }/approve`, { method: 'POST' } ),
		onSuccess: () => void queryClient.invalidateQueries( { queryKey: FINDINGS_KEY } ),
	} );

	const quarantine = useMutation( {
		mutationFn: ( id: number ) => api( `security-optimization/findings/${ id }/quarantine`, { method: 'POST' } ),
		onSuccess: () => void queryClient.invalidateQueries( { queryKey: FINDINGS_KEY } ),
	} );

	const confirmQuarantine = ( row: Finding ): void => {
		const message = __(
			'Move this file to quarantine?\n\n%s\n\nThe site stops loading it. If it is part of a working plugin or theme, that part may break - you can restore it with Approve.',
			'ux-studio'
		).replace( '%s', row.file_path );
		if ( window.confirm( message ) ) {
			quarantine.mutate( row.id );
		}
	};

	const remove = useMutation( {
		mutationFn: ( id: number ) => api( `security-optimization/findings/${ id }/delete`, { method: 'POST' } ),
		onSuccess: () => void queryClient.invalidateQueries( { queryKey: FINDINGS_KEY } ),
	} );

	const status = scanStatus.data?.status;
	const isRunning = status?.state === 'running';
	const pausedUntil =
		isRunning && status?.paused_until && status.paused_until * 1000 > Date.now()
			? new Date( status.paused_until * 1000 ).toLocaleString( 'cs-CZ', { weekday: 'short', hour: '2-digit', minute: '2-digit' } )
			: null;

	let progress = '';
	if ( isRunning && status ) {
		progress = `${ __( 'Scanning in batches…', 'ux-studio' ) } ${ status.scanned }/${ status.total }`;
		if ( pausedUntil ) {
			progress += ` · ${
				status.pause_reason === 'load'
					? __( 'server is busy, continuing at', 'ux-studio' )
					: __( 'waiting for the night window, continuing at', 'ux-studio' )
			} ${ pausedUntil }`;
		}
	}

	return (
		<>
			<UploadGuardConfig />

			<div
				style={ {
					display: 'flex',
					alignItems: 'center',
					justifyContent: 'space-between',
					marginBottom: 'var(--uxs-sp-4)',
					gap: 'var(--uxs-sp-3)',
				} }
			>
				<p style={ { margin: 0, color: 'var(--uxs-text-soft)' } }>
					{ __( 'New uploads are checked right away; uploads, plugins and themes are scanned at night by the schedule below, in small batches that pause when the server is busy. The scanner only reports: nothing is moved or deleted unless you quarantine a file yourself.', 'ux-studio' ) }
				</p>
				<button
					type="button"
					className="button button-primary"
					disabled={ isRunning || triggerScan.isPending }
					onClick={ () => triggerScan.mutate() }
				>
					<ScanSearch size={ 14 } />{ ' ' }
					{ isRunning ? __( 'Scan running…', 'ux-studio' ) : __( 'Scan now', 'ux-studio' ) }
				</button>
			</div>

			{ status && (
				<p style={ { color: 'var(--uxs-text-soft)', fontSize: 'var(--uxs-fs-s)' } }>
					{ isRunning
						? progress
						: scanStatus.data?.stats.last_scan_at
						? `${ __( 'Last scan:', 'ux-studio' ) } ${ fmtDate( scanStatus.data.stats.last_scan_at ) } · ${ __( 'files scanned:', 'ux-studio' ) } ${ scanStatus.data.stats.files_scanned ?? 0 } · ${ __( 'detections:', 'ux-studio' ) } ${ scanStatus.data.stats.detections_found ?? 0 }`
						: __( 'No scan has run yet.', 'ux-studio' ) }
				</p>
			) }

			{ triggerScan.isError && (
				<p>
					<span className="uxs-badge is-warning">{ ( triggerScan.error as Error ).message }</span>
				</p>
			) }

			{ quarantine.isError && (
				<p>
					<span className="uxs-badge is-danger">{ ( quarantine.error as Error ).message }</span>
				</p>
			) }

			<div style={ { margin: 'var(--uxs-sp-4) 0' } }>
				<select value={ statusFilter } onChange={ ( e ) => setStatusFilter( e.target.value ) }>
					<option value="scanned">{ __( 'Detected', 'ux-studio' ) }</option>
					<option value="quarantined">{ __( 'Quarantined', 'ux-studio' ) }</option>
					<option value="approved">{ __( 'Approved', 'ux-studio' ) }</option>
					<option value="queued">{ __( 'Queued', 'ux-studio' ) }</option>
					<option value="">{ __( 'All', 'ux-studio' ) }</option>
				</select>
			</div>

			{ findings.isLoading ? (
				<div className="uxs-loading">
					<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
				</div>
			) : ! findings.data || findings.data.length === 0 ? (
				<p>{ __( 'No findings in this category.', 'ux-studio' ) }</p>
			) : (
				<table className="uxs-table">
					<thead>
						<tr>
							<th>{ __( 'File', 'ux-studio' ) }</th>
							<th>{ __( 'Type', 'ux-studio' ) }</th>
							<th>{ __( 'Severity', 'ux-studio' ) }</th>
							<th>{ __( 'Status', 'ux-studio' ) }</th>
							<th>{ __( 'Detected', 'ux-studio' ) }</th>
							<th></th>
						</tr>
					</thead>
					<tbody>
						{ findings.data.map( ( row ) => (
							<tr key={ row.id }>
								<td>
									<div>{ row.file_path }</div>
									{ row.details?.matches && row.details.matches.length > 0 && (
										<div style={ { fontSize: 'var(--uxs-fs-s)', color: 'var(--uxs-text-soft)' } }>
											{ row.details.matches
												.slice( 0, 3 )
												.map( ( m ) => ( m.line ? `${ m.label } (${ __( 'line', 'ux-studio' ) } ${ m.line })` : m.label ) )
												.join( ', ' ) }
										</div>
									) }
								</td>
								<td>{ row.finding_type || '—' }</td>
								<td>
									{ row.severity ? (
										<span className={ `uxs-badge ${ SEVERITY_BADGE[ row.severity ] ?? 'is-info' }` }>{ row.severity }</span>
									) : (
										'—'
									) }
								</td>
								<td>{ row.status }</td>
								<td>{ fmtDate( row.scanned_at ?? row.created_at ) }</td>
								<td style={ { display: 'flex', gap: 'var(--uxs-sp-2)' } }>
									{ row.status !== 'approved' && row.status !== 'deleted' && (
										<button
											type="button"
											className="button-link"
											aria-label={ __( 'Approve', 'ux-studio' ) }
											disabled={ approve.isPending }
											onClick={ () => approve.mutate( row.id ) }
										>
											<Check size={ 14 } />
										</button>
									) }
									{ row.status === 'scanned' && row.finding_type === 'malware' && (
										<button
											type="button"
											className="button-link"
											aria-label={ __( 'Move to quarantine', 'ux-studio' ) }
											title={ __( 'Move to quarantine', 'ux-studio' ) }
											disabled={ quarantine.isPending }
											onClick={ () => confirmQuarantine( row ) }
										>
											<Archive size={ 14 } />
										</button>
									) }
									{ row.status === 'quarantined' && (
										<button
											type="button"
											className="button-link"
											aria-label={ __( 'Delete permanently', 'ux-studio' ) }
											disabled={ remove.isPending }
											onClick={ () => remove.mutate( row.id ) }
										>
											<Trash2 size={ 14 } />
										</button>
									) }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
		</>
	);
}
