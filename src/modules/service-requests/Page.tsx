import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { useMutation, useQuery } from '@tanstack/react-query';
import { ArrowLeft, ArrowDown, ArrowUp, LoaderCircle, Paperclip, Plus, RefreshCw, Save, Search, Send, Trash2, TriangleAlert, X } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { navigate } from '../../app/route';
import { SettingsFields, useModuleSettings } from '../../app/SettingsForm';
import { TabsNav } from '../../app/SubNav';
import { formatDate } from '../../app/date';
import DatePicker from '../../components/DatePicker';

type Tab = 'requests' | 'settings';
type Status = 'open' | 'in_progress' | 'done' | 'rejected';
type SyncState = 'pending' | 'synced' | 'error' | 'local' | 'legacy';

interface ThreadMessage {
	id: number;
	author: string;
	author_kind: 'operator' | 'client' | 'system';
	body: string;
	created_at: string;
}

interface Attachment {
	/** File key (private files) or "media-<id>" for a request filed before attachments became private. */
	id: string;
	/** Private files can be removed; the old media library ones are shown read-only. */
	private: boolean;
	url: string;
	filename: string;
	size: number;
	mime: string;
}

interface Revision {
	at: string;
	user: string;
	changes: Record< string, { old: string; new: string } >;
}

interface ServiceRequest {
	id: number;
	created_at: string;
	updated_at: string;
	title: string;
	description: string | null;
	status: Status;
	/** True when UX1 Network app owns the status of this request. */
	status_locked: boolean;
	requester_email: string;
	requester_name: string;
	requester_phone: string;
	budget: string;
	deadline: string;
	admin_note: string;
	revisions: Revision[];
	page_url: string;
	type: string;
	priority: string;
	environment: Record< string, string >;
	attachments: Attachment[];
	/** Everything below mirrors UX1 Network app, when the site is paired with it. */
	central_ticket_id: number;
	central_number: string;
	central_status: string;
	thread: ThreadMessage[];
	sync_state: SyncState;
	sync_error: string;
	synced_at: string | null;
	sync_enabled?: boolean;
}

interface ListResponse {
	items: ServiceRequest[];
	total: number;
	pages: number;
	page: number;
	per_page: number;
	counts: Record< string, number >;
	sync_enabled: boolean;
}

const KEY = [ 'service-requests', 'items' ];

const CENTRAL_STATUS_LABELS: Record< string, string > = {
	new: __( 'New', 'ux-studio' ),
	triaged: __( 'Triaged', 'ux-studio' ),
	in_progress: __( 'In progress', 'ux-studio' ),
	waiting_client: __( 'Waiting for you', 'ux-studio' ),
	waiting_vendor: __( 'Waiting for a third party', 'ux-studio' ),
	resolved: __( 'Resolved', 'ux-studio' ),
	closed: __( 'Closed', 'ux-studio' ),
	rejected: __( 'Rejected', 'ux-studio' ),
};

const LOCAL_STATUS_LABELS: Record< string, string > = {
	open: __( 'New', 'ux-studio' ),
	in_progress: __( 'In progress', 'ux-studio' ),
	done: __( 'Done', 'ux-studio' ),
	rejected: __( 'Rejected', 'ux-studio' ),
	// Statuses of the old module, still present in migrated history.
	new: __( 'New', 'ux-studio' ),
	completed: __( 'Done', 'ux-studio' ),
};

const STATUS_OPTIONS: Status[] = [ 'open', 'in_progress', 'done', 'rejected' ];

const TYPE_LABELS: Record< string, string > = {
	bug: __( 'Something is broken', 'ux-studio' ),
	change: __( 'Change request', 'ux-studio' ),
	question: __( 'Question', 'ux-studio' ),
	task: __( 'Task', 'ux-studio' ),
};

const PRIORITY_LABELS: Record< string, string > = {
	low: __( 'Low', 'ux-studio' ),
	normal: __( 'Normal', 'ux-studio' ),
	high: __( 'High', 'ux-studio' ),
	critical: __( 'Critical - the site is unusable', 'ux-studio' ),
};

const FIELD_LABELS: Record< string, string > = {
	title: __( 'Title', 'ux-studio' ),
	description: __( 'Description', 'ux-studio' ),
	page_url: __( 'Page', 'ux-studio' ),
	requester_phone: __( 'Phone', 'ux-studio' ),
	budget: __( 'Budget', 'ux-studio' ),
	deadline: __( 'Deadline', 'ux-studio' ),
	admin_note: __( 'Internal note', 'ux-studio' ),
	status: __( 'Status', 'ux-studio' ),
	type: __( 'Type', 'ux-studio' ),
	priority: __( 'Urgency', 'ux-studio' ),
	attachments: __( 'Attachments', 'ux-studio' ),
	// Legacy names.
	subject: __( 'Title', 'ux-studio' ),
	url: __( 'Page', 'ux-studio' ),
};

/** What the person sees as the state of a request. */
function statusLabel( item: ServiceRequest, syncEnabled: boolean ): string {
	if ( syncEnabled && item.central_status ) {
		return CENTRAL_STATUS_LABELS[ item.central_status ] ?? item.central_status;
	}
	if ( syncEnabled && item.central_ticket_id === 0 ) {
		if ( item.sync_state === 'error' ) {
			return __( 'Not delivered', 'ux-studio' );
		}
		if ( item.sync_state === 'pending' ) {
			return __( 'Sending…', 'ux-studio' );
		}
	}
	return LOCAL_STATUS_LABELS[ item.status ] ?? item.status;
}

function isOverdue( item: ServiceRequest ): boolean {
	if ( ! item.deadline || item.status === 'done' || item.status === 'rejected' ) {
		return false;
	}
	const today = new Date();
	const pad = ( n: number ): string => String( n ).padStart( 2, '0' );
	return item.deadline < `${ today.getFullYear() }-${ pad( today.getMonth() + 1 ) }-${ pad( today.getDate() ) }`;
}

function formatSize( bytes: number ): string {
	if ( bytes <= 0 ) {
		return '';
	}
	if ( bytes < 1024 * 1024 ) {
		return `${ Math.max( 1, Math.round( bytes / 1024 ) ) } KB`;
	}
	return `${ ( bytes / ( 1024 * 1024 ) ).toFixed( 1 ) } MB`;
}

function revisionValue( field: string, value: string ): string {
	if ( field === 'status' ) {
		return LOCAL_STATUS_LABELS[ value ] ?? value;
	}
	if ( field === 'type' ) {
		return TYPE_LABELS[ value ] ?? value;
	}
	if ( field === 'priority' ) {
		return PRIORITY_LABELS[ value ] ?? value;
	}
	if ( field === 'attachments' ) {
		return value;
	}
	return value === '' ? '—' : value;
}

/**
 * Files are uploaded one by one to a private folder (not the media library, so
 * they have no public address) and attached to the request by key. Choose
 * files or drop them on the box.
 */
function AttachmentPicker( {
	attachments,
	onChange,
}: {
	attachments: Attachment[];
	onChange: ( attachments: Attachment[] ) => void;
} ): JSX.Element {
	const [ busy, setBusy ] = useState( false );
	const [ over, setOver ] = useState( false );
	const [ error, setError ] = useState( '' );

	const upload = async ( files: FileList | File[] ): Promise< void > => {
		const boot = window.uxStudioBoot;
		const next = [ ...attachments ];
		setBusy( true );
		setError( '' );
		for ( const file of Array.from( files ) ) {
			if ( next.length >= 10 ) {
				setError( __( 'A request can have at most 10 files.', 'ux-studio' ) );
				break;
			}
			const body = new FormData();
			body.append( 'file', file );
			try {
				const res = await fetch( `${ boot.restUrl }/service-requests/files`, {
					method: 'POST',
					headers: { 'X-WP-Nonce': boot.nonce },
					body,
				} );
				const json: { data?: { key: string; name: string; size: number; mime: string }; message?: string } = await res.json().catch( () => ( {} ) );
				if ( ! res.ok || ! json.data ) {
					setError( `${ file.name }: ${ json.message ?? `HTTP ${ res.status }` }` );
					continue;
				}
				next.push( { id: json.data.key, private: true, url: '', filename: json.data.name, size: json.data.size, mime: json.data.mime } );
			} catch ( e ) {
				setError( `${ file.name }: ${ e instanceof Error ? e.message : String( e ) }` );
			}
		}
		onChange( next );
		setBusy( false );
	};

	return (
		<div className="uxs-media">
			<div
				onDragOver={ ( e ) => {
					e.preventDefault();
					setOver( true );
				} }
				onDragLeave={ () => setOver( false ) }
				onDrop={ ( e ) => {
					e.preventDefault();
					setOver( false );
					if ( e.dataTransfer.files.length > 0 ) {
						void upload( e.dataTransfer.files );
					}
				} }
				style={ {
					border: `2px dashed ${ over ? 'var(--uxs-accent, #2271b1)' : 'var(--uxs-border, #c3c4c7)' }`,
					borderRadius: 6,
					padding: 'var(--uxs-sp-3)',
					textAlign: 'center',
				} }
			>
				{ busy ? <LoaderCircle size={ 14 } /> : <Paperclip size={ 14 } /> }{ ' ' }
				{ __( 'Drop files here or', 'ux-studio' ) }{ ' ' }
				<label className="button" style={ { cursor: 'pointer' } }>
					{ __( 'choose files', 'ux-studio' ) }
					<input
						type="file"
						multiple
						style={ { display: 'none' } }
						onChange={ ( e ) => {
							if ( e.target.files && e.target.files.length > 0 ) {
								void upload( e.target.files );
							}
							e.target.value = '';
						} }
					/>
				</label>
				<p className="uxs-form__help" style={ { margin: 'var(--uxs-sp-1) 0 0' } }>
					{ __( 'Up to 10 files, 10 MB each (images, PDF, Office documents, text, ZIP). They are stored privately and only administrators can download them.', 'ux-studio' ) }
				</p>
			</div>
			{ error ? <p className="uxs-form__help" style={ { color: 'var(--uxs-danger, #b32d2e)' } }>{ error }</p> : null }
			{ attachments.length > 0 ? (
				<ul style={ { listStyle: 'none', padding: 0, margin: 'var(--uxs-sp-2) 0 0' } }>
					{ attachments.map( ( a ) => (
						<li key={ a.id } style={ { display: 'flex', gap: 'var(--uxs-sp-2)', alignItems: 'center' } }>
							{ a.url ? (
								<a href={ a.url } target="_blank" rel="noreferrer">
									{ a.filename }
								</a>
							) : (
								<span>{ a.filename }</span>
							) }
							<span className="uxs-form__help">{ formatSize( a.size ) }</span>
							{ a.private ? (
								<button
									type="button"
									className="button-link"
									aria-label={ __( 'Remove', 'ux-studio' ) }
									onClick={ () => onChange( attachments.filter( ( x ) => x.id !== a.id ) ) }
									style={ { background: 'none', border: 'none', cursor: 'pointer', padding: 0 } }
								>
									<X size={ 14 } />
								</button>
							) : null }
						</li>
					) ) }
				</ul>
			) : null }
		</div>
	);
}

function Field( {
	label,
	htmlFor,
	wide,
	help,
	children,
}: {
	label: string;
	htmlFor?: string;
	wide?: boolean;
	help?: string;
	children: React.ReactNode;
} ): JSX.Element {
	return (
		<div className={ `uxs-sr__field${ wide ? ' uxs-sr__wide' : '' }` }>
			<label htmlFor={ htmlFor }>{ label }</label>
			{ children }
			{ help ? <span className="uxs-form__help" style={ { margin: 0 } }>{ help }</span> : null }
		</div>
	);
}

function TypeSelect( { id, value, onChange }: { id: string; value: string; onChange: ( v: string ) => void } ): JSX.Element {
	return (
		<select id={ id } value={ value } onChange={ ( e ) => onChange( e.target.value ) }>
			{ Object.entries( TYPE_LABELS ).map( ( [ v, label ] ) => (
				<option key={ v } value={ v }>
					{ label }
				</option>
			) ) }
		</select>
	);
}

function PrioritySelect( { id, value, onChange }: { id: string; value: string; onChange: ( v: string ) => void } ): JSX.Element {
	return (
		<select id={ id } value={ value } onChange={ ( e ) => onChange( e.target.value ) }>
			{ Object.entries( PRIORITY_LABELS ).map( ( [ v, label ] ) => (
				<option key={ v } value={ v }>
					{ label.split( ' - ' )[ 0 ] }
				</option>
			) ) }
		</select>
	);
}

function NewRequestForm( { syncEnabled, onDone }: { syncEnabled: boolean; onDone: () => void } ): JSX.Element {
	const [ title, setTitle ] = useState( '' );
	const [ description, setDescription ] = useState( '' );
	const [ requesterEmail, setRequesterEmail ] = useState( '' );
	const [ phone, setPhone ] = useState( '' );
	const [ budget, setBudget ] = useState( '' );
	const [ deadline, setDeadline ] = useState( '' );
	const [ pageUrl, setPageUrl ] = useState( window.location.origin );
	const [ type, setType ] = useState( 'bug' );
	const [ priority, setPriority ] = useState( 'normal' );
	const [ attachments, setAttachments ] = useState< Attachment[] >( [] );

	const create = useMutation( {
		mutationFn: () =>
			api< ServiceRequest >( 'service-requests/items', {
				method: 'POST',
				body: JSON.stringify( {
					title,
					description,
					requester_email: requesterEmail,
					requester_phone: phone,
					budget,
					deadline,
					page_url: pageUrl,
					type,
					priority,
					file_keys: attachments.filter( ( a ) => a.private ).map( ( a ) => a.id ),
				} ),
			} ),
		onSuccess: () => {
			void queryClient.invalidateQueries( { queryKey: KEY } );
			onDone();
		},
	} );

	return (
		<div className="uxs-form" style={ { marginBottom: 'var(--uxs-sp-5)' } }>
			<h3 style={ { marginTop: 0 } }>{ __( 'New service request', 'ux-studio' ) }</h3>
			<div className="uxs-sr__grid">
				<Field label={ __( 'What is it about?', 'ux-studio' ) } htmlFor="uxs-sr-title" wide help={ __( 'A short title that tells the problem in one line.', 'ux-studio' ) }>
					<input id="uxs-sr-title" className="uxs-input" type="text" value={ title } onChange={ ( e ) => setTitle( e.target.value ) } />
				</Field>
				<Field label={ __( 'Type', 'ux-studio' ) } htmlFor="uxs-sr-type">
					<TypeSelect id="uxs-sr-type" value={ type } onChange={ setType } />
				</Field>
				<Field label={ __( 'Urgency', 'ux-studio' ) } htmlFor="uxs-sr-priority">
					<PrioritySelect id="uxs-sr-priority" value={ priority } onChange={ setPriority } />
				</Field>
				<Field label={ __( 'Deadline', 'ux-studio' ) } htmlFor="uxs-sr-deadline">
					<DatePicker id="uxs-sr-deadline" value={ deadline } onChange={ setDeadline } min={ undefined } />
				</Field>
				<Field label={ __( 'Budget', 'ux-studio' ) } htmlFor="uxs-sr-budget">
					<input id="uxs-sr-budget" className="uxs-input" type="text" value={ budget } onChange={ ( e ) => setBudget( e.target.value ) } />
				</Field>
				<Field label={ __( 'Contact e-mail', 'ux-studio' ) } htmlFor="uxs-sr-email">
					<input
						id="uxs-sr-email"
						className="uxs-input"
						type="email"
						value={ requesterEmail }
						onChange={ ( e ) => setRequesterEmail( e.target.value ) }
						placeholder={ __( 'Your account e-mail', 'ux-studio' ) }
					/>
				</Field>
				<Field label={ __( 'Phone', 'ux-studio' ) } htmlFor="uxs-sr-phone">
					<input id="uxs-sr-phone" className="uxs-input" type="tel" value={ phone } onChange={ ( e ) => setPhone( e.target.value ) } />
				</Field>
			</div>
			<div className="uxs-sr__pair">
				<Field label={ __( 'Description', 'ux-studio' ) } htmlFor="uxs-sr-description">
					<textarea
						id="uxs-sr-description"
						className="uxs-input"
						rows={ 5 }
						value={ description }
						onChange={ ( e ) => setDescription( e.target.value ) }
						placeholder={ __( 'What happens, where it is visible, and what you expected instead.', 'ux-studio' ) }
					/>
				</Field>
				<div className="uxs-sr__field">
					<Field label={ __( 'Page it happens on', 'ux-studio' ) } htmlFor="uxs-sr-url" help={ __( 'The address of the page where the problem is seen. It saves time on finding it.', 'ux-studio' ) }>
						<input id="uxs-sr-url" className="uxs-input" type="url" value={ pageUrl } onChange={ ( e ) => setPageUrl( e.target.value ) } />
					</Field>
					<Field label={ __( 'Attachments', 'ux-studio' ) }>
						<AttachmentPicker attachments={ attachments } onChange={ setAttachments } />
					</Field>
				</div>
			</div>
			<p className="uxs-form__help">
				{ __(
					'Details about this site (WordPress and PHP version, theme, plugins, your browser) are attached automatically, so nobody has to look them up.',
					'ux-studio'
				) }{ ' ' }
				{ syncEnabled
					? __( 'The request is also sent to UX1 Network app.', 'ux-studio' )
					: __( 'The request is kept on this site and e-mailed to the notification address.', 'ux-studio' ) }
			</p>
			<div className="uxs-sr__actions">
				<button type="button" className="button button-primary" disabled={ title.trim() === '' || create.isPending } onClick={ () => create.mutate() }>
					{ create.isPending ? <LoaderCircle size={ 14 } /> : <Plus size={ 14 } /> } { __( 'Send request', 'ux-studio' ) }
				</button>
				<button type="button" className="button" onClick={ onDone }>
					{ __( 'Cancel', 'ux-studio' ) }
				</button>
			</div>
			{ create.isError ? <p className="uxs-form__help">{ ( create.error as Error ).message }</p> : null }
		</div>
	);
}

function RequestDetail( { id, onClose }: { id: number; onClose: () => void } ): JSX.Element {
	const detailKey = [ ...KEY, 'detail', id ];
	const { data: item, isLoading } = useQuery( {
		queryKey: detailKey,
		queryFn: () => api< ServiceRequest >( `service-requests/items/${ id }` ),
	} );

	const [ draft, setDraft ] = useState< {
		title: string;
		description: string;
		page_url: string;
		requester_phone: string;
		budget: string;
		deadline: string;
		admin_note: string;
		type: string;
		priority: string;
		attachments: Attachment[];
	} | null >( null );
	const [ body, setBody ] = useState( '' );

	// Fill the form once per loaded version of the request.
	useEffect( () => {
		if ( item ) {
			setDraft( {
				title: item.title,
				description: item.description ?? '',
				page_url: item.page_url,
				requester_phone: item.requester_phone,
				budget: item.budget,
				deadline: item.deadline,
				admin_note: item.admin_note,
				type: item.type,
				priority: item.priority,
				attachments: item.attachments,
			} );
		}
	}, [ item ] );

	const refresh = (): void => {
		void queryClient.invalidateQueries( { queryKey: KEY } );
	};

	const save = useMutation( {
		mutationFn: () =>
			api< ServiceRequest >( `service-requests/items/${ id }`, {
				method: 'POST',
				body: JSON.stringify( { ...draft, file_keys: ( draft?.attachments ?? [] ).filter( ( a ) => a.private ).map( ( a ) => a.id ), attachments: undefined } ),
			} ),
		onSuccess: refresh,
	} );

	const setStatus = useMutation( {
		mutationFn: ( status: Status ) =>
			api< ServiceRequest >( `service-requests/items/${ id }/status`, { method: 'POST', body: JSON.stringify( { status } ) } ),
		onSuccess: refresh,
	} );

	const reply = useMutation( {
		mutationFn: () => api( `service-requests/items/${ id }/reply`, { method: 'POST', body: JSON.stringify( { body } ) } ),
		onSuccess: () => {
			setBody( '' );
			refresh();
		},
	} );

	const resync = useMutation( {
		mutationFn: () => api( `service-requests/items/${ id }/resync`, { method: 'POST' } ),
		onSuccess: refresh,
	} );

	if ( isLoading || ! item || ! draft ) {
		return (
			<div className="uxs-loading">
				<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
			</div>
		);
	}

	const syncEnabled = Boolean( item.sync_enabled );
	const envEntries = Object.entries( item.environment ?? {} );
	const notSent = syncEnabled && item.central_ticket_id === 0;
	const set = < K extends keyof typeof draft >( key: K, value: ( typeof draft )[ K ] ): void => setDraft( { ...draft, [ key ]: value } );

	return (
		<div className="uxs-form" style={ { marginBottom: 'var(--uxs-sp-5)' } }>
			<button type="button" className="button" onClick={ onClose }>
				<ArrowLeft size={ 14 } /> { __( 'Back to the list', 'ux-studio' ) }
			</button>

			<h2 style={ { margin: 'var(--uxs-sp-3) 0 var(--uxs-sp-1)' } }>
				{ item.central_number ? `${ item.central_number } - ` : `#${ item.id } - ` }
				{ item.title }
			</h2>
			<p className="uxs-form__help" style={ { marginTop: 0 } }>
				{ statusLabel( item, syncEnabled ) } · { formatDate( item.created_at ) }
				{ item.requester_name || item.requester_email ? ` · ${ item.requester_name || item.requester_email }` : '' }
			</p>

			{ item.sync_state === 'error' && syncEnabled ? (
				<p className="uxs-form__help">
					<TriangleAlert size={ 14 } /> { __( 'This request has not reached UX1 Network app yet:', 'ux-studio' ) } { item.sync_error }
				</p>
			) : null }

			<div className="uxs-sr__grid">
				<Field
					label={ __( 'Status', 'ux-studio' ) }
					htmlFor="uxs-srd-status"
					help={ item.status_locked ? __( 'The status of this request is managed in UX1 Network app.', 'ux-studio' ) : undefined }
				>
					<select id="uxs-srd-status" value={ item.status } disabled={ item.status_locked || setStatus.isPending } onChange={ ( e ) => setStatus.mutate( e.target.value as Status ) }>
						{ STATUS_OPTIONS.map( ( s ) => (
							<option key={ s } value={ s }>
								{ LOCAL_STATUS_LABELS[ s ] }
							</option>
						) ) }
					</select>
				</Field>
				<Field label={ __( 'Type', 'ux-studio' ) } htmlFor="uxs-srd-type">
					<TypeSelect id="uxs-srd-type" value={ draft.type } onChange={ ( v ) => set( 'type', v ) } />
				</Field>
				<Field label={ __( 'Urgency', 'ux-studio' ) } htmlFor="uxs-srd-priority">
					<PrioritySelect id="uxs-srd-priority" value={ draft.priority } onChange={ ( v ) => set( 'priority', v ) } />
				</Field>
				<Field
					label={ __( 'Deadline', 'ux-studio' ) }
					htmlFor="uxs-srd-deadline"
					help={ isOverdue( item ) ? __( 'Past the deadline.', 'ux-studio' ) : undefined }
				>
					<DatePicker id="uxs-srd-deadline" value={ draft.deadline } onChange={ ( v ) => set( 'deadline', v ) } />
				</Field>
				<Field label={ __( 'Budget', 'ux-studio' ) } htmlFor="uxs-srd-budget">
					<input id="uxs-srd-budget" className="uxs-input" type="text" value={ draft.budget } onChange={ ( e ) => set( 'budget', e.target.value ) } />
				</Field>
				<Field label={ __( 'Phone', 'ux-studio' ) } htmlFor="uxs-srd-phone">
					<input id="uxs-srd-phone" className="uxs-input" type="tel" value={ draft.requester_phone } onChange={ ( e ) => set( 'requester_phone', e.target.value ) } />
				</Field>
				<Field label={ __( 'Title', 'ux-studio' ) } htmlFor="uxs-srd-title" wide>
					<input id="uxs-srd-title" className="uxs-input" type="text" value={ draft.title } onChange={ ( e ) => set( 'title', e.target.value ) } />
				</Field>
			</div>

			<div className="uxs-sr__pair">
				<Field label={ __( 'Description', 'ux-studio' ) } htmlFor="uxs-srd-description">
					<textarea id="uxs-srd-description" className="uxs-input" rows={ 5 } value={ draft.description } onChange={ ( e ) => set( 'description', e.target.value ) } />
				</Field>
				<Field label={ __( 'Internal note', 'ux-studio' ) } htmlFor="uxs-srd-note" help={ __( 'Stays on this site. It is never sent to UX1 Network app.', 'ux-studio' ) }>
					<textarea id="uxs-srd-note" className="uxs-input" rows={ 5 } value={ draft.admin_note } onChange={ ( e ) => set( 'admin_note', e.target.value ) } />
				</Field>
			</div>

			<div className="uxs-sr__pair">
				<Field label={ __( 'Page it happens on', 'ux-studio' ) } htmlFor="uxs-srd-url">
					<input id="uxs-srd-url" className="uxs-input" type="url" value={ draft.page_url } onChange={ ( e ) => set( 'page_url', e.target.value ) } />
					{ draft.page_url ? (
						<a href={ draft.page_url } target="_blank" rel="noreferrer">
							{ __( 'Open the page', 'ux-studio' ) }
						</a>
					) : null }
				</Field>
				<Field label={ __( 'Attachments', 'ux-studio' ) }>
					<AttachmentPicker attachments={ draft.attachments } onChange={ ( a ) => set( 'attachments', a ) } />
				</Field>
			</div>

			<div className="uxs-sr__actions">
				<button type="button" className="button button-primary" disabled={ save.isPending || draft.title.trim() === '' } onClick={ () => save.mutate() }>
					{ save.isPending ? <LoaderCircle size={ 14 } /> : <Save size={ 14 } /> } { __( 'Save changes', 'ux-studio' ) }
				</button>
				{ save.isSuccess ? <span className="uxs-form__help" style={ { margin: 0 } }>{ __( 'Saved', 'ux-studio' ) }</span> : null }
				{ save.isError ? <span className="uxs-form__help" style={ { margin: 0 } }>{ ( save.error as Error ).message }</span> : null }
				{ setStatus.isError ? <span className="uxs-form__help" style={ { margin: 0 } }>{ ( setStatus.error as Error ).message }</span> : null }
			</div>

			{ syncEnabled ? (
				<details className="uxs-sr__section" open={ item.thread.length > 0 || notSent }>
					<summary>
						{ __( 'Conversation', 'ux-studio' ) }
						{ item.thread.length > 0 ? ` (${ item.thread.length })` : '' }
					</summary>
					{ item.thread.length === 0 ? (
						<p className="uxs-form__help">{ __( 'No replies yet.', 'ux-studio' ) }</p>
					) : (
						<ul style={ { listStyle: 'none', padding: 0 } }>
							{ item.thread.map( ( message ) => (
								<li key={ message.id } style={ { marginBottom: 'var(--uxs-sp-3)' } }>
									<strong>{ message.author }</strong> <span className="uxs-form__help">{ formatDate( message.created_at ) }</span>
									<div style={ { whiteSpace: 'pre-wrap' } }>{ message.body }</div>
								</li>
							) ) }
						</ul>
					) }
					<Field label={ __( 'Add a message', 'ux-studio' ) } htmlFor="uxs-sr-reply" help={ __( 'Your reply is added to the request and sent to the team.', 'ux-studio' ) }>
						<textarea id="uxs-sr-reply" className="uxs-input" rows={ 3 } value={ body } onChange={ ( e ) => setBody( e.target.value ) } />
					</Field>
					<div className="uxs-sr__actions" style={ { marginTop: 'var(--uxs-sp-2)' } }>
						<button
							type="button"
							className="button button-primary"
							disabled={ body.trim() === '' || reply.isPending || item.central_ticket_id === 0 }
							onClick={ () => reply.mutate() }
						>
							{ reply.isPending ? <LoaderCircle size={ 14 } /> : <Send size={ 14 } /> } { __( 'Send', 'ux-studio' ) }
						</button>
						<button type="button" className="button" disabled={ resync.isPending } onClick={ () => resync.mutate() }>
							<RefreshCw size={ 14 } /> { notSent ? __( 'Send to UX1 Network app now', 'ux-studio' ) : __( 'Refresh', 'ux-studio' ) }
						</button>
					</div>
					{ reply.isError ? <p className="uxs-form__help">{ ( reply.error as Error ).message }</p> : null }
					{ notSent ? <p className="uxs-form__help">{ __( 'You can reply once the request reaches UX1 Network app.', 'ux-studio' ) }</p> : null }
				</details>
			) : null }

			{ item.revisions.length > 0 ? (
				<details className="uxs-sr__section">
					<summary>
						{ __( 'History of changes', 'ux-studio' ) } ({ item.revisions.length })
					</summary>
					<ul style={ { listStyle: 'none', padding: 0 } }>
						{ item.revisions.map( ( rev, index ) => (
							<li key={ `${ rev.at }-${ index }` } style={ { marginBottom: 'var(--uxs-sp-3)' } }>
								<strong>{ rev.user }</strong> <span className="uxs-form__help">{ rev.at ? formatDate( rev.at ) : '' }</span>
								<ul style={ { margin: 0, paddingLeft: 'var(--uxs-sp-4)' } }>
									{ Object.entries( rev.changes ).map( ( [ field, change ] ) => (
										<li key={ field }>
											{ FIELD_LABELS[ field ] ?? field }: { revisionValue( field, String( change.old ) ) } →{ ' ' }
											{ revisionValue( field, String( change.new ) ) }
										</li>
									) ) }
								</ul>
							</li>
						) ) }
					</ul>
				</details>
			) : null }

			{ envEntries.length > 0 ? (
				<details className="uxs-sr__section">
					<summary>{ __( 'Site details sent with this request', 'ux-studio' ) }</summary>
					<div className="uxs-table-wrap">
						<table className="uxs-table">
							<tbody>
								{ envEntries.map( ( [ key, value ] ) => (
									<tr key={ key }>
										<td>{ key }</td>
										<td>{ value }</td>
									</tr>
								) ) }
							</tbody>
						</table>
					</div>
				</details>
			) : null }
		</div>
	);
}


type SortKey = 'created_at' | 'title' | 'status' | 'requester_name' | 'priority' | 'deadline';

function RequestsTable(): JSX.Element {
	const [ openId, setOpenId ] = useState< number | null >( null );
	const [ showForm, setShowForm ] = useState( false );
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ status, setStatusFilter ] = useState( '' );
	const [ dateFrom, setDateFrom ] = useState( '' );
	const [ dateTo, setDateTo ] = useState( '' );
	const [ orderby, setOrderby ] = useState< SortKey >( 'created_at' );
	const [ order, setOrder ] = useState< 'asc' | 'desc' >( 'desc' );
	const [ page, setPage ] = useState( 1 );
	const [ perPage, setPerPage ] = useState( 20 );
	const [ selected, setSelected ] = useState< number[] >( [] );
	const [ bulkStatus, setBulkStatus ] = useState< Status >( 'in_progress' );

	// Typing does not hit the server on every key.
	useEffect( () => {
		const t = window.setTimeout( () => {
			setQuery( search );
			setPage( 1 );
		}, 300 );
		return () => window.clearTimeout( t );
	}, [ search ] );

	const params = new URLSearchParams( {
		page: String( page ),
		per_page: String( perPage ),
		orderby,
		order,
	} );
	if ( query ) {
		params.set( 'search', query );
	}
	if ( status ) {
		params.set( 'status', status );
	}
	if ( dateFrom ) {
		params.set( 'date_from', dateFrom );
	}
	if ( dateTo ) {
		params.set( 'date_to', dateTo );
	}

	const { data, isLoading } = useQuery( {
		queryKey: [ ...KEY, 'list', params.toString() ],
		queryFn: () => api< ListResponse >( `service-requests/items?${ params.toString() }` ),
		// When paired, the status and the conversation live in UX1 Network app,
		// so the list goes stale on its own schedule, not on ours.
		refetchInterval: 60000,
	} );

	const refresh = (): void => {
		void queryClient.invalidateQueries( { queryKey: KEY } );
	};

	const remove = useMutation( {
		mutationFn: ( id: number ) => api( `service-requests/items/${ id }`, { method: 'DELETE' } ),
		onSuccess: refresh,
	} );

	const inlineStatus = useMutation( {
		mutationFn: ( { id, value }: { id: number; value: Status } ) =>
			api( `service-requests/items/${ id }/status`, { method: 'POST', body: JSON.stringify( { status: value } ) } ),
		onSuccess: refresh,
	} );

	const bulk = useMutation( {
		mutationFn: ( payload: { action: 'delete' | 'status'; status?: Status } ) =>
			api( 'service-requests/items/bulk', { method: 'POST', body: JSON.stringify( { ids: selected, ...payload } ) } ),
		onSuccess: () => {
			setSelected( [] );
			refresh();
		},
	} );

	if ( openId !== null ) {
		return <RequestDetail id={ openId } onClose={ () => setOpenId( null ) } />;
	}

	const syncEnabled = Boolean( data?.sync_enabled );
	const items = data?.items ?? [];
	const allSelected = items.length > 0 && items.every( ( i ) => selected.includes( i.id ) );

	const sortBy = ( key: SortKey ): void => {
		if ( key === orderby ) {
			setOrder( order === 'asc' ? 'desc' : 'asc' );
		} else {
			setOrderby( key );
			setOrder( key === 'created_at' ? 'desc' : 'asc' );
		}
		setPage( 1 );
	};

	const header = ( key: SortKey, label: string ): JSX.Element => (
		<th>
			<button
				type="button"
				onClick={ () => sortBy( key ) }
				style={ { background: 'none', border: 'none', cursor: 'pointer', padding: 0, font: 'inherit', fontWeight: 600 } }
			>
				{ label }
				{ orderby === key ? order === 'asc' ? <ArrowUp size={ 12 } /> : <ArrowDown size={ 12 } /> : null }
			</button>
		</th>
	);

	return (
		<>
			{ showForm ? (
				<NewRequestForm syncEnabled={ syncEnabled } onDone={ () => setShowForm( false ) } />
			) : (
				<p>
					<button type="button" className="button button-primary" onClick={ () => setShowForm( true ) }>
						<Plus size={ 14 } /> { __( 'New service request', 'ux-studio' ) }
					</button>
				</p>
			) }

			<div style={ { display: 'flex', flexWrap: 'wrap', gap: 'var(--uxs-sp-2)', alignItems: 'center', marginBottom: 'var(--uxs-sp-3)' } }>
				<span style={ { position: 'relative' } }>
					<Search size={ 14 } style={ { position: 'absolute', left: 8, top: 9 } } />
					<input
						type="search"
						value={ search }
						onChange={ ( e ) => setSearch( e.target.value ) }
						placeholder={ __( 'Search requests…', 'ux-studio' ) }
						aria-label={ __( 'Search requests', 'ux-studio' ) }
						style={ { paddingLeft: 28 } }
					/>
				</span>
				<select
					value={ status }
					aria-label={ __( 'Filter by status', 'ux-studio' ) }
					onChange={ ( e ) => {
						setStatusFilter( e.target.value );
						setPage( 1 );
					} }
				>
					<option value="">{ __( 'All statuses', 'ux-studio' ) }</option>
					{ STATUS_OPTIONS.map( ( s ) => (
						<option key={ s } value={ s }>
							{ LOCAL_STATUS_LABELS[ s ] }
							{ data ? ` (${ data.counts[ s ] ?? 0 })` : '' }
						</option>
					) ) }
				</select>
				<span style={ { display: 'inline-flex', alignItems: 'center', gap: 6 } }>
					<span className="uxs-form__help" style={ { margin: 0 } }>{ __( 'From', 'ux-studio' ) }</span>
					<DatePicker
						ariaLabel={ __( 'From', 'ux-studio' ) }
						value={ dateFrom }
						onChange={ ( v ) => {
							setDateFrom( v );
							setPage( 1 );
						} }
					/>
				</span>
				<span style={ { display: 'inline-flex', alignItems: 'center', gap: 6 } }>
					<span className="uxs-form__help" style={ { margin: 0 } }>{ __( 'To', 'ux-studio' ) }</span>
					<DatePicker
						ariaLabel={ __( 'To', 'ux-studio' ) }
						value={ dateTo }
						onChange={ ( v ) => {
							setDateTo( v );
							setPage( 1 );
						} }
					/>
				</span>
				<select
					value={ perPage }
					aria-label={ __( 'Requests per page', 'ux-studio' ) }
					onChange={ ( e ) => {
						setPerPage( Number( e.target.value ) );
						setPage( 1 );
					} }
				>
					{ [ 10, 20, 50, 100 ].map( ( n ) => (
						<option key={ n } value={ n }>
							{ n }
						</option>
					) ) }
				</select>
			</div>

			{ selected.length > 0 ? (
				<div style={ { display: 'flex', flexWrap: 'wrap', gap: 'var(--uxs-sp-2)', alignItems: 'center', marginBottom: 'var(--uxs-sp-3)' } }>
					<strong>{ selected.length }</strong> { __( 'selected', 'ux-studio' ) }
					<select value={ bulkStatus } onChange={ ( e ) => setBulkStatus( e.target.value as Status ) } aria-label={ __( 'New status', 'ux-studio' ) }>
						{ STATUS_OPTIONS.map( ( s ) => (
							<option key={ s } value={ s }>
								{ LOCAL_STATUS_LABELS[ s ] }
							</option>
						) ) }
					</select>
					<button type="button" className="button" disabled={ bulk.isPending } onClick={ () => bulk.mutate( { action: 'status', status: bulkStatus } ) }>
						{ __( 'Change status', 'ux-studio' ) }
					</button>
					<button
						type="button"
						className="button"
						disabled={ bulk.isPending }
						onClick={ () => {
							if ( window.confirm( __( 'Delete the selected service requests?', 'ux-studio' ) ) ) {
								bulk.mutate( { action: 'delete' } );
							}
						} }
					>
						<Trash2 size={ 14 } /> { __( 'Delete selected', 'ux-studio' ) }
					</button>
				</div>
			) : null }
			{ bulk.isError ? <p className="uxs-form__help">{ ( bulk.error as Error ).message }</p> : null }

			{ isLoading ? (
				<div className="uxs-loading">
					<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
				</div>
			) : null }
			{ ! isLoading && items.length === 0 ? <p>{ __( 'No service requests found.', 'ux-studio' ) }</p> : null }
			{ ! isLoading && items.length > 0 ? (
				<div className="uxs-table-wrap">
					<table className="uxs-table">
						<thead>
							<tr>
								<th style={ { width: 28 } }>
									<input
										type="checkbox"
										checked={ allSelected }
										aria-label={ __( 'Select all', 'ux-studio' ) }
										onChange={ () => setSelected( allSelected ? [] : items.map( ( i ) => i.id ) ) }
									/>
								</th>
								<th>{ __( 'Number', 'ux-studio' ) }</th>
								{ header( 'title', __( 'Title', 'ux-studio' ) ) }
								{ header( 'requester_name', __( 'Requester', 'ux-studio' ) ) }
								{ header( 'priority', __( 'Urgency', 'ux-studio' ) ) }
								{ header( 'status', __( 'Status', 'ux-studio' ) ) }
								{ header( 'deadline', __( 'Deadline', 'ux-studio' ) ) }
								{ header( 'created_at', __( 'Created', 'ux-studio' ) ) }
								<th>{ __( 'Actions', 'ux-studio' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ items.map( ( item ) => (
								<tr key={ item.id }>
									<td>
										<input
											type="checkbox"
											checked={ selected.includes( item.id ) }
											aria-label={ __( 'Select', 'ux-studio' ) }
											onChange={ () =>
												setSelected( selected.includes( item.id ) ? selected.filter( ( x ) => x !== item.id ) : [ ...selected, item.id ] )
											}
										/>
									</td>
									<td>{ item.central_number || `#${ item.id }` }</td>
									<td>
										<button
											type="button"
											className="button-link"
											style={ { background: 'none', border: 'none', cursor: 'pointer', padding: 0 } }
											onClick={ () => setOpenId( item.id ) }
										>
											{ item.title }
										</button>
										{ item.attachments.length > 0 ? (
											<span className="uxs-form__help" title={ __( 'Attachments', 'ux-studio' ) }>
												{ ' ' }
												<Paperclip size={ 12 } /> { item.attachments.length }
											</span>
										) : null }
										{ item.thread.length > 0 ? <span className="uxs-form__help"> · { item.thread.length }</span> : null }
									</td>
									<td>{ item.requester_name || item.requester_email }</td>
									<td>{ PRIORITY_LABELS[ item.priority ]?.split( ' - ' )[ 0 ] ?? item.priority }</td>
									<td>
										{ item.status_locked || ( syncEnabled && item.central_status ) ? (
											statusLabel( item, syncEnabled )
										) : (
											<select
												value={ item.status }
												aria-label={ __( 'Status', 'ux-studio' ) }
												disabled={ inlineStatus.isPending }
												onChange={ ( e ) => inlineStatus.mutate( { id: item.id, value: e.target.value as Status } ) }
											>
												{ STATUS_OPTIONS.map( ( s ) => (
													<option key={ s } value={ s }>
														{ LOCAL_STATUS_LABELS[ s ] }
													</option>
												) ) }
											</select>
										) }
										{ syncEnabled && item.central_ticket_id === 0 ? <span className="uxs-form__help"> · { statusLabel( item, true ) }</span> : null }
										{ syncEnabled && item.sync_state === 'error' ? (
											<span title={ item.sync_error }>
												{ ' ' }
												<TriangleAlert size={ 14 } />
											</span>
										) : null }
									</td>
									<td style={ isOverdue( item ) ? { color: 'var(--uxs-danger, #b32d2e)', fontWeight: 600 } : undefined }>
										{ item.deadline ? formatDate( item.deadline ) : '—' }
										{ isOverdue( item ) ? <TriangleAlert size={ 12 } /> : null }
									</td>
									<td>{ formatDate( item.created_at ) }</td>
									<td>
										<button
											type="button"
											className="button"
											disabled={ remove.isPending }
											onClick={ () => {
												if ( window.confirm( __( 'Delete this service request?', 'ux-studio' ) ) ) {
													remove.mutate( item.id );
												}
											} }
										>
											<Trash2 size={ 14 } /> { __( 'Delete', 'ux-studio' ) }
										</button>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			) : null }

			{ data && data.pages > 1 ? (
				<p style={ { display: 'flex', gap: 'var(--uxs-sp-2)', alignItems: 'center' } }>
					<button type="button" className="button" disabled={ data.page <= 1 } onClick={ () => setPage( data.page - 1 ) }>
						{ __( 'Previous', 'ux-studio' ) }
					</button>
					<span>
						{ data.page } / { data.pages } ({ data.total })
					</span>
					<button type="button" className="button" disabled={ data.page >= data.pages } onClick={ () => setPage( data.page + 1 ) }>
						{ __( 'Next', 'ux-studio' ) }
					</button>
				</p>
			) : null }
			{ syncEnabled ? (
				<p className="uxs-form__help">
					{ __(
						'Deleting removes the copy on this site only. The request itself stays in UX1 Network app so nothing gets lost mid-conversation.',
						'ux-studio'
					) }
				</p>
			) : null }
		</>
	);
}

export default function Page(): JSX.Element {
	const [ tab, setTab ] = useState< Tab >( 'requests' );
	const { data, isLoading, draft, setDraft, save, saved } = useModuleSettings( 'service-requests' );

	return (
		<>
			<header className="uxs-pagehead">
				<h1>
					<button
						type="button"
						onClick={ () => navigate( '' ) }
						aria-label={ __( 'Back to modules', 'ux-studio' ) }
						style={ { background: 'none', border: 'none', cursor: 'pointer', verticalAlign: 'middle' } }
					>
						<ArrowLeft size={ 18 } />
					</button>{ ' ' }
					{ __( 'Service Requests', 'ux-studio' ) }
				</h1>
			</header>
			<TabsNav>
				<button className={ tab === 'requests' ? 'is-active' : '' } onClick={ () => setTab( 'requests' ) }>
					{ __( 'Requests', 'ux-studio' ) }
				</button>
				<button className={ tab === 'settings' ? 'is-active' : '' } onClick={ () => setTab( 'settings' ) }>
					{ __( 'Settings', 'ux-studio' ) }
				</button>
			</TabsNav>
			{ tab === 'requests' && <RequestsTable /> }
			{ tab === 'settings' && ( isLoading || ! data ) && (
				<div className="uxs-loading">
					<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
				</div>
			) }
			{ tab === 'settings' && data && (
				<>
					<SettingsFields schema={ data.schema } draft={ draft } setDraft={ setDraft } />
					<button type="button" className="button button-primary" onClick={ () => save.mutate() }>
						{ saved ? __( 'Saved', 'ux-studio' ) : __( 'Save changes', 'ux-studio' ) }
					</button>
				</>
			) }
		</>
	);
}
