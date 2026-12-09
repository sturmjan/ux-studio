import { useEffect, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useQuery } from '@tanstack/react-query';
import { ArrowLeft, LoaderCircle } from 'lucide-react';
import { api } from '../../app/api';
import { currentRoute, hashParam, navigate } from '../../app/route';
import { SettingsFields, useModuleSettings } from '../../app/SettingsForm';
import { TopicSettings } from '../../app/TopicSettings';
import { ChatTab } from './ChatTab';
import { KnowledgeHubTab } from './KnowledgeHubTab';
import { RagTrainingTab } from './RagTrainingTab';
import { HandoffTab } from './HandoffTab';
import { InquiriesTab, useNewInquiryCount } from './InquiriesTab';
import { ContentCreatorTab } from './ContentCreatorTab';
import { BlogPilotTab } from './BlogPilotTab';
import { InternalChatTab } from './InternalChatTab';
import { McpTab } from './McpTab';
import { TabsNav } from '../../app/SubNav';

/**
 * Tab registry for this module's page - covers every AI Assistant sub-feature
 * (chat, RAG, handoff, content generation, blog pilot, internal chat, MCP).
 */
type TabId =
	| 'settings'
	| 'widget'
	| 'usage'
	| 'conversations'
	| 'knowledge'
	| 'rag'
	| 'handoff'
	| 'inquiries'
	| 'content'
	| 'blog-pilot'
	| 'internal-chat'
	| 'mcp';

const TABS: { id: TabId; label: string }[] = [
	{ id: 'settings', label: __( 'Settings', 'ux-studio' ) },
	{ id: 'widget', label: __( 'Widget', 'ux-studio' ) },
	{ id: 'usage', label: __( 'Usage', 'ux-studio' ) },
	{ id: 'conversations', label: __( 'Conversations', 'ux-studio' ) },
	{ id: 'handoff', label: __( 'Handoff', 'ux-studio' ) },
	{ id: 'inquiries', label: __( 'Inquiries', 'ux-studio' ) },
	{ id: 'knowledge', label: __( 'Knowledge Hub', 'ux-studio' ) },
	{ id: 'rag', label: __( 'RAG Training', 'ux-studio' ) },
	{ id: 'content', label: __( 'Content Creator', 'ux-studio' ) },
	{ id: 'blog-pilot', label: __( 'Blog Pilot', 'ux-studio' ) },
	{ id: 'internal-chat', label: __( 'Internal Chat', 'ux-studio' ) },
	{ id: 'mcp', label: __( 'MCP', 'ux-studio' ) },
];

interface UsageStatRow {
	provider: string;
	model: string;
	feature: string;
	requests: number | string;
	total_input: number | string;
	total_output: number | string;
}

interface UsageSummary {
	requests: number;
	input_tokens: number;
	output_tokens: number;
	sessions: number;
}

interface LimitStatus {
	used: number;
	limit: number;
	percent: number;
	remaining: number;
}

interface UsageResponse {
	summary: UsageSummary;
	stats: UsageStatRow[];
	limit_status: Record< string, LimitStatus >;
}

const LIMIT_LABELS: Record< string, string > = {
	monthly_tokens: __( 'Monthly tokens', 'ux-studio' ),
	daily_requests: __( 'Daily requests (site-wide)', 'ux-studio' ),
	user_daily_requests: __( 'Daily requests (per user)', 'ux-studio' ),
};

/**
 * The module has one flat settings schema; each tab shows the slice that
 * belongs to it. Settings that live in another tab are hidden here.
 */
const isWidgetKey = ( key: string ): boolean => key.startsWith( 'widget_' );
const isInternalChatKey = ( key: string ): boolean => key.startsWith( 'chatbot_' ) || key.startsWith( 'internal_' );
const isContentKey = ( key: string ): boolean => [ 'default_tone', 'default_length', 'content_language' ].includes( key );
const isIndexKey = ( key: string ): boolean => key.startsWith( 'index_' );
const isUsageKey = ( key: string ): boolean =>
	[ 'monthly_token_limit', 'daily_request_limit', 'user_daily_request_limit', 'usage_retention_days' ].includes( key );
const isHandoffKey = ( key: string ): boolean =>
	[ 'handoff_enabled', 'operator_notifications_enabled', 'operator_notification_email', 'contact_email', 'notification_email_hourly_limit' ].includes( key );
const isMcpKey = ( key: string ): boolean => 'mcp_enabled' === key;
const isInternalChatTopicKey = ( key: string ): boolean =>
	isInternalChatKey( key ) || 'chat_history_retention_days' === key || 'chat_images_enabled' === key;
const isSpamKey = ( key: string ): boolean => key.startsWith( 'spam_' ) || 'captcha_api_key' === key;
const isGeneralKey = ( key: string ): boolean =>
	! isWidgetKey( key ) &&
	! isSpamKey( key ) &&
	! isInternalChatTopicKey( key ) &&
	! isContentKey( key ) &&
	! isIndexKey( key ) &&
	! isUsageKey( key ) &&
	! isHandoffKey( key ) &&
	! isMcpKey( key );

export function SettingsTab( {
	filter = isGeneralKey,
	showKeyStatus = false,
	showSpamStatus = false,
}: {
	filter?: ( key: string ) => boolean;
	showKeyStatus?: boolean;
	showSpamStatus?: boolean;
} ): JSX.Element {
	const { data, isLoading, draft, setDraft, save, saved } = useModuleSettings( 'ai-assistant' );

	if ( isLoading || ! data ) {
		return (
			<div className="uxs-loading">
				<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
			</div>
		);
	}

	return (
		<>
			<SettingsFields schema={ data.schema.filter( ( f ) => filter( f.key ) ) } draft={ draft } setDraft={ setDraft } />
			{ showSpamStatus && (
				<p>
					{ sprintf(
						/* translators: %d: number of blocked attempts */
						__( 'Blocked attempts of robots and spam in the last 30 days: %d. Details are in the error log (type "spam").', 'ux-studio' ),
						Number( draft.spam_blocked_30d ?? 0 )
					) }
				</p>
			) }
			{ showKeyStatus && (
			<p>
				{ draft.has_claude_api_key
					? __( 'A Claude API key is currently set.', 'ux-studio' )
					: __( 'No Claude API key set yet.', 'ux-studio' ) }
				{ ' · ' }
				{ draft.has_openai_api_key
					? __( 'An OpenAI API key is currently set.', 'ux-studio' )
					: __( 'No OpenAI API key set yet.', 'ux-studio' ) }
				{ ' · ' }
				{ draft.has_deepseek_api_key
					? __( 'A DeepSeek API key is currently set.', 'ux-studio' )
					: __( 'No DeepSeek API key set yet.', 'ux-studio' ) }
				{ ' · ' }
				{ draft.has_image_gemini_api_key
					? __( 'A Gemini image API key is currently set.', 'ux-studio' )
					: __( 'No Gemini image API key set yet.', 'ux-studio' ) }
				{ ' · ' }
				{ draft.has_image_openai_api_key
					? __( 'An OpenAI image API key is currently set.', 'ux-studio' )
					: __( 'No OpenAI image API key set yet.', 'ux-studio' ) }
			</p>
			) }
			<button type="button" className="button button-primary" onClick={ () => save.mutate() }>
				{ saved ? __( 'Saved', 'ux-studio' ) : __( 'Save changes', 'ux-studio' ) }
			</button>
		</>
	);
}

/** Collapsible settings slice shown above a feature tab. */
function SettingsPanel( { title, filter }: { title: string; filter: ( key: string ) => boolean } ): JSX.Element {
	return <TopicSettings moduleId="ai-assistant" include={ ( f ) => filter( f.key ) } collapsible={ title } />;
}

function LimitBar( { id, status }: { id: string; status: LimitStatus } ): JSX.Element {
	return (
		<div className="uxs-form__row">
			<label>{ LIMIT_LABELS[ id ] ?? id }</label>
			<div>
				<div
					style={ {
						background: 'var(--uxs-border, #e2e2e2)',
						borderRadius: 4,
						height: 8,
						overflow: 'hidden',
					} }
				>
					<div
						style={ {
							width: `${ status.percent }%`,
							background: status.percent >= 100 ? 'var(--uxs-danger, #d63638)' : 'var(--uxs-primary, #2271b1)',
							height: '100%',
						} }
					/>
				</div>
				<p className="uxs-form__help">
					{ status.used.toLocaleString() } / { status.limit.toLocaleString() } ({ status.percent }%)
				</p>
			</div>
		</div>
	);
}

function UsageTab(): JSX.Element {
	const [ days, setDays ] = useState( 30 );

	const { data, isLoading } = useQuery( {
		queryKey: [ 'ai-assistant', 'usage', days ],
		queryFn: () => api< UsageResponse >( `ai-assistant/usage?days=${ days }` ),
	} );

	if ( isLoading || ! data ) {
		return (
			<div className="uxs-loading">
				<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
			</div>
		);
	}

	const limitEntries = Object.entries( data.limit_status );

	return (
		<>
			<div className="uxs-form__row">
				<label htmlFor="uxs-ai-usage-days">{ __( 'Period (days)', 'ux-studio' ) }</label>
				<input
					id="uxs-ai-usage-days"
					type="number"
					min={ 1 }
					value={ days }
					onChange={ ( e ) => setDays( Math.max( 1, Number( e.target.value ) ) ) }
				/>
			</div>

			<p>
				{ __( 'Requests:', 'ux-studio' ) } { data.summary.requests } { ' · ' }
				{ __( 'Input tokens:', 'ux-studio' ) } { data.summary.input_tokens } { ' · ' }
				{ __( 'Output tokens:', 'ux-studio' ) } { data.summary.output_tokens } { ' · ' }
				{ __( 'Sessions:', 'ux-studio' ) } { data.summary.sessions }
			</p>

			{ limitEntries.length > 0 && (
				<div className="uxs-form" style={ { marginBottom: 'var(--uxs-sp-5)' } }>
					{ limitEntries.map( ( [ id, status ] ) => (
						<LimitBar key={ id } id={ id } status={ status } />
					) ) }
				</div>
			) }

			{ data.stats.length === 0 ? (
				<p>{ __( 'No usage recorded for this period.', 'ux-studio' ) }</p>
			) : (
				<div className="uxs-table-wrap"><table className="uxs-table">
					<thead>
						<tr>
							<th>{ __( 'Provider', 'ux-studio' ) }</th>
							<th>{ __( 'Model', 'ux-studio' ) }</th>
							<th>{ __( 'Feature', 'ux-studio' ) }</th>
							<th>{ __( 'Requests', 'ux-studio' ) }</th>
							<th>{ __( 'Input tokens', 'ux-studio' ) }</th>
							<th>{ __( 'Output tokens', 'ux-studio' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ data.stats.map( ( row, i ) => (
							<tr key={ `${ row.provider }-${ row.model }-${ row.feature }-${ i }` }>
								<td>{ row.provider }</td>
								<td>{ row.model }</td>
								<td>{ row.feature }</td>
								<td>{ row.requests }</td>
								<td>{ row.total_input }</td>
								<td>{ row.total_output }</td>
							</tr>
						) ) }
					</tbody>
				</table></div>
			) }
		</>
	);
}

const TAB_IDS = TABS.map( ( t ) => t.id );

/** Allows a deep link like `#/module?id=ai-assistant&tab=content` (e.g. from UX1 Network app's site view) to open directly on a specific tab instead of always defaulting to Settings. */
function initialTab(): TabId {
	const requested = hashParam( 'tab' );
	return requested && ( TAB_IDS as string[] ).includes( requested ) ? ( requested as TabId ) : 'settings';
}

/** Warns on the Handoff tab that the feature is switched off (the button is gone from the chat). */
function HandoffOffNotice(): JSX.Element | null {
	const { draft } = useModuleSettings( 'ai-assistant' );
	if ( false !== draft.handoff_enabled && '0' !== draft.handoff_enabled && 0 !== draft.handoff_enabled ) {
		return null;
	}
	return (
		<p className="uxs-notice is-warning" role="status">
			{ __( 'Calling an operator is turned off: the button is not shown in the chat and the server refuses such requests. Turn on "Let visitors call an operator" below to use this tab.', 'ux-studio' ) }
		</p>
	);
}

export default function Page(): JSX.Element {
	const [ tab, setTab ] = useState< TabId >( initialTab );
	const newInquiries = useNewInquiryCount();

	// The tab lives in the address (`&tab=`), so the WordPress menu sub-items and the browser's back button switch it.
	useEffect( () => {
		const onHash = (): void => {
			if ( 'module' === currentRoute() && 'ai-assistant' === hashParam( 'id' ) ) {
				setTab( initialTab() );
			}
		};
		window.addEventListener( 'hashchange', onHash );
		return () => window.removeEventListener( 'hashchange', onHash );
	}, [] );
	const chooseTab = ( id: TabId ): void => {
		setTab( id );
		navigate( 'module', { id: 'ai-assistant', tab: id } );
	};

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
					{ __( 'AI Assistant', 'ux-studio' ) }
				</h1>
			</header>
			<TabsNav>
				{ TABS.map( ( t ) => (
					<button key={ t.id } className={ tab === t.id ? 'is-active' : '' } onClick={ () => chooseTab( t.id ) }>
						{ t.label }
						{ 'inquiries' === t.id && newInquiries > 0 && <span className="uxs-badge is-danger">{ newInquiries }</span> }
					</button>
				) ) }
			</TabsNav>
			{ tab === 'settings' && <SettingsTab showKeyStatus /> }
			{ tab === 'widget' && <SettingsTab filter={ ( key ) => isWidgetKey( key ) || isSpamKey( key ) } showSpamStatus /> }
			{ tab === 'usage' && (
				<>
					<SettingsPanel title={ __( 'Limits and retention', 'ux-studio' ) } filter={ isUsageKey } />
					<UsageTab />
				</>
			) }
			{ tab === 'conversations' && <ChatTab /> }
			{ tab === 'inquiries' && <InquiriesTab /> }
			{ tab === 'handoff' && (
				<>
					<HandoffOffNotice />
					<SettingsPanel title={ __( 'Notifications and contact e-mail', 'ux-studio' ) } filter={ isHandoffKey } />
					<HandoffTab />
				</>
			) }
			{ tab === 'knowledge' && <KnowledgeHubTab /> }
			{ tab === 'rag' && (
				<>
					<SettingsPanel title={ __( 'Indexing settings', 'ux-studio' ) } filter={ isIndexKey } />
					<RagTrainingTab />
				</>
			) }
			{ tab === 'content' && (
				<>
					<SettingsPanel title={ __( 'Generation defaults', 'ux-studio' ) } filter={ isContentKey } />
					<ContentCreatorTab />
				</>
			) }
			{ tab === 'blog-pilot' && <BlogPilotTab /> }
			{ tab === 'internal-chat' && (
				<>
					<SettingsPanel title={ __( 'Internal chatbot settings', 'ux-studio' ) } filter={ isInternalChatTopicKey } />
					<InternalChatTab />
				</>
			) }
			{ tab === 'mcp' && (
				<>
					<TopicSettings moduleId="ai-assistant" include={ ( f ) => isMcpKey( f.key ) } />
					<McpTab />
				</>
			) }
		</>
	);
}
