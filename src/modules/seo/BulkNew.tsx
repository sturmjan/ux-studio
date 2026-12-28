/**
 * New bulk job: which pages, what to write, the rules and limits, and the estimate before anything starts.
 */
import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { api, queryClient } from '../../app/api';
import { hashParam } from '../../app/route';
import { useSection } from './api';
import { type Job, fieldLabel } from './ai';
import { useRules } from './BulkRules';
import { SaveButton } from './Common';

interface ContentType {
	kind: string;
	name: string;
	label: string;
}

interface Estimate {
	count: number;
	requests: number;
	input_tokens: number;
	output_tokens: number;
	cost_usd: number;
}

interface Scope {
	object_type: 'post' | 'term' | 'attachment';
	subtype: string;
	/** "<filter>:<value>", e.g. "missing:description". */
	problem: string;
	score_below: number;
}

const TEXT_FIELDS = [ 'title', 'description', 'og_title', 'og_description', 'keywords' ];

function Prices(): JSX.Element | null {
	const { data, save, saved } = useSection( 'ai' );
	const [ draft, setDraft ] = useState< Record< string, number > >( {} );
	if ( ! data ) {
		return null;
	}
	const row = ( key: 'price_input' | 'price_output', label: string, fallback: number ): JSX.Element => (
		<div className="uxs-form__row">
			<label>{ label }</label>
			<input
				type="number"
				min={ 0 }
				step="0.01"
				aria-label={ label }
				value={ draft[ key ] ?? Number( data.values[ key ] ?? fallback ) }
				onChange={ ( e ) => setDraft( { ...draft, [ key ]: Number( e.target.value ) } ) }
			/>
		</div>
	);
	return (
		<details>
			<summary>{ __( 'Prices used for the estimate (USD per million tokens)', 'ux-studio' ) }</summary>
			{ row( 'price_input', __( 'Input', 'ux-studio' ), 3 ) }
			{ row( 'price_output', __( 'Output', 'ux-studio' ), 15 ) }
			<SaveButton pending={ save.isPending } saved={ saved } error={ save.error } onClick={ () => save.mutate( draft ) } />
		</details>
	);
}

export default function BulkNew( { onCreated }: { onCreated: ( id: number ) => void } ): JSX.Element {
	const titles = useSection( 'titles' );
	const rules = useRules();
	// Rows ticked in the bulk editor arrive in the address.
	const [ ids, setIds ] = useState< number[] >( () => ( hashParam( 'ids' ) ?? '' ).split( ',' ).map( Number ).filter( ( id ) => id > 0 ) );
	const [ scope, setScope ] = useState< Scope >( () => ( {
		object_type: ids.length && 'term' === hashParam( 'type' ) ? 'term' : 'post',
		subtype: '',
		problem: ids.length ? '' : 'missing:description',
		score_below: 0,
	} ) );
	const [ fields, setFields ] = useState< string[] >( [ 'title', 'description' ] );
	const [ rulesId, setRulesId ] = useState( '' );
	const [ includeManual, setIncludeManual ] = useState( false );
	const [ limitItems, setLimitItems ] = useState( 100 );
	const [ limitCost, setLimitCost ] = useState( 0 );

	const types = ( ( titles.data as { types?: ContentType[] } | undefined )?.types ?? [] ).filter( ( t ) => ( 'term' === scope.object_type ? 'tax' : 'pt' ) === t.kind );
	const attachment = 'attachment' === scope.object_type;
	const [ problem, value ] = scope.problem.split( ':' );
	const body = {
		filter: {
			object_type: scope.object_type,
			subtypes: scope.subtype ? [ scope.subtype ] : [],
			...( problem ? { [ problem ]: value } : {} ),
			score_below: scope.score_below,
			...( ids.length ? { ids } : {} ),
		},
		fields: attachment ? [ 'alt' ] : fields,
		rules_id: rulesId,
		include_manual: includeManual,
		limit_items: limitItems,
		limit_cost: limitCost,
	};
	const key = JSON.stringify( body );

	const estimate = useMutation( {
		mutationFn: async ( json: string ) => ( { json, data: await api< Estimate >( 'seo/ai/jobs/estimate', { method: 'POST', body: json } ) } ),
	} );
	const create = useMutation( {
		mutationFn: ( json: string ) => api< Job >( 'seo/ai/jobs', { method: 'POST', body: json } ),
		onSuccess: ( job ) => {
			void queryClient.invalidateQueries( { queryKey: [ 'seo', 'ai', 'jobs' ] } );
			onCreated( job.id );
		},
	} );
	// An estimate of other settings is not an estimate of this job.
	const current = estimate.data?.json === key ? estimate.data.data : null;
	const error = estimate.error ?? create.error;

	const select = ( label: string, selected: string, options: [ string, string ][], change: ( v: string ) => void ): JSX.Element => (
		<div className="uxs-form__row">
			<label>{ label }</label>
			<select aria-label={ label } value={ selected } onChange={ ( e ) => change( e.target.value ) }>
				{ options.map( ( [ id, name ] ) => <option key={ id } value={ id }>{ name }</option> ) }
			</select>
		</div>
	);
	const number = ( label: string, shown: number, change: ( v: number ) => void, step = 1 ): JSX.Element => (
		<div className="uxs-form__row">
			<label>{ label }</label>
			<input type="number" min={ 0 } step={ step } aria-label={ label } value={ shown || '' } onChange={ ( e ) => change( Number( e.target.value ) ) } />
		</div>
	);

	const problems: [ string, string ][] = attachment
		? [ [ 'missing:alt', __( 'Without an alt text', 'ux-studio' ) ], [ '', __( 'All', 'ux-studio' ) ] ]
		: [
			[ 'missing:description', __( 'Without a description', 'ux-studio' ) ],
			[ 'missing:title', __( 'Without a title', 'ux-studio' ) ],
			[ 'duplicate:title', __( 'Duplicate title', 'ux-studio' ) ],
			[ 'duplicate:description', __( 'Duplicate description', 'ux-studio' ) ],
			[ 'short:title', __( 'Short title', 'ux-studio' ) ],
			[ 'long:title', __( 'Long title', 'ux-studio' ) ],
			[ 'short:description', __( 'Short description', 'ux-studio' ) ],
			[ 'long:description', __( 'Long description', 'ux-studio' ) ],
			[ '', __( 'All', 'ux-studio' ) ],
		];

	return (
		<div className="uxs-form">
			{ ids.length ? (
				<p role="status">
					{ sprintf( /* translators: %d: pages. */ __( 'Only the pages ticked in the bulk editor: %d', 'ux-studio' ), ids.length ) }{ ' ' }
					<button type="button" className="button button-small" onClick={ () => setIds( [] ) }>{ __( 'Use the filters instead', 'ux-studio' ) }</button>
				</p>
			) : null }
			{ select(
				__( 'Content', 'ux-studio' ),
				scope.object_type,
				[ [ 'post', __( 'Posts and pages', 'ux-studio' ) ], [ 'term', __( 'Categories and tags', 'ux-studio' ) ], [ 'attachment', __( 'Images', 'ux-studio' ) ] ],
				( v ) => {
					setIds( [] );
					setScope( { ...scope, object_type: v as Scope[ 'object_type' ], subtype: '', problem: 'attachment' === v ? 'missing:alt' : 'missing:description', score_below: 0 } );
				}
			) }
			{ ! attachment && select(
				__( 'Type', 'ux-studio' ),
				scope.subtype,
				[ [ '', __( 'All', 'ux-studio' ) ], ...types.map( ( t ): [ string, string ] => [ t.name, t.label ] ) ],
				( v ) => setScope( { ...scope, subtype: v } )
			) }
			{ select( __( 'Which ones', 'ux-studio' ), scope.problem, problems, ( v ) => setScope( { ...scope, problem: v } ) ) }
			{ ! attachment && (
				<>
					{ number( __( 'Only with a SEO score below', 'ux-studio' ), scope.score_below, ( v ) => setScope( { ...scope, score_below: v } ) ) }
					<div className="uxs-form__row">
						<label>{ __( 'Write', 'ux-studio' ) }</label>
						<div className="uxs-checklist">
							{ TEXT_FIELDS.map( ( field ) => (
								<label key={ field } className="uxs-checklist__item">
									<input
										type="checkbox"
										checked={ fields.includes( field ) }
										onChange={ () => setFields( fields.includes( field ) ? fields.filter( ( f ) => f !== field ) : [ ...fields, field ] ) }
									/>
									{ fieldLabel( field ) }
								</label>
							) ) }
						</div>
					</div>
				</>
			) }
			{ select( __( 'Rule set', 'ux-studio' ), rulesId, [ [ '', __( 'None', 'ux-studio' ) ], ...( rules.data ?? [] ).map( ( r ): [ string, string ] => [ r.id, r.name ] ) ], setRulesId ) }
			{ number( __( 'At most this many items', 'ux-studio' ), limitItems, setLimitItems ) }
			{ number( __( 'Stop at this cost in USD (0 = no limit)', 'ux-studio' ), limitCost, setLimitCost, 0.1 ) }
			<label className="uxs-checklist__item">
				<input type="checkbox" checked={ includeManual } onChange={ ( e ) => setIncludeManual( e.target.checked ) } />
				{ __( 'Also propose replacements for texts written by hand', 'ux-studio' ) }
			</label>

			{ current ? (
				<p role="status">
					{ sprintf(
						/* translators: 1: number of items, 2: number of AI requests, 3: cost in USD. */
						__( 'Items: %1$d, AI requests: %2$d, estimated cost: about %3$s USD.', 'ux-studio' ),
						current.count,
						current.requests,
						current.cost_usd.toFixed( 2 )
					) }
				</p>
			) : null }
			{ error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null }
			<div className="uxs-actions">
				<button type="button" className="button" disabled={ estimate.isPending } onClick={ () => estimate.mutate( key ) }>
					{ __( 'Estimate', 'ux-studio' ) }
				</button>
				<button type="button" className="button button-primary" disabled={ ! current?.count || create.isPending } onClick={ () => create.mutate( key ) }>
					{ __( 'Start', 'ux-studio' ) }
				</button>
			</div>
			<p className="uxs-form__help">{ __( 'Nothing is saved to your pages until you approve it.', 'ux-studio' ) }</p>
			<Prices />
		</div>
	);
}
