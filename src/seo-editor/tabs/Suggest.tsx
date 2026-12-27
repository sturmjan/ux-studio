/**
 * Variants of a title or description (search result, Facebook and other networks, X): rules at once, AI on
 * request. Nothing is written until a variant is clicked.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Lightbulb, Sparkles } from 'lucide-react';
import { scoreSuggestion, suggestDescriptions, suggestTitles } from '../../../packages/seo-analyzer/src/suggest';
import { textWidth, DESCRIPTION_FONT_SIZE, TITLE_FONT_SIZE } from '../../../packages/seo-analyzer/src/measure';
import { GooglePreview } from '../../../packages/seo-preview/src/search';
import { FacebookPreview, XPreview } from '../../../packages/seo-preview/src/social';
import '../../../packages/seo-preview/src/styles.css';
import type { PreviewData } from '../../../packages/seo-preview/src/types';
import { api } from '../api';
import type { Engine } from '../engine';
import { message, previewLabels } from '../i18n';
import { aiKind, aiTexts, plainText, suggestKind, type SuggestField } from '../logic';

interface Variant {
	text: string;
	note: string;
	score: number;
	width: number;
	source: 'rule' | 'ai';
	/** Figures of an AI text that the page does not contain. */
	missing?: string[];
}

export default function Suggest( { engine, field }: { engine: Engine; field: SuggestField } ): JSX.Element {
	const [ items, setItems ] = useState< Variant[] | null >( null );
	const [ hover, setHover ] = useState< string | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ tone, setTone ] = useState( '' );
	const { boot, store } = engine;
	const kind = suggestKind( field );
	const size = 'title' === kind ? TITLE_FONT_SIZE : DESCRIPTION_FONT_SIZE;

	const rules = (): void => {
		const state = engine.get();
		const { snapshot, values } = state;
		const input = {
			title: plainText( snapshot.title ),
			keyword: values.keywords[ 0 ],
			content: snapshot.content + snapshot.extra,
			excerpt: snapshot.excerpt,
			locale: boot.locale,
			siteName: boot.siteName,
			separator: boot.separator,
			year: new Date().getFullYear(),
		};
		setItems( ( 'title' === kind ? suggestTitles( input ) : suggestDescriptions( input ) )
			.map( ( s ) => ( { text: s.text, note: message( s.reason ), score: s.score, width: s.width, source: 'rule' as const } ) ) );
	};

	const ai = async (): Promise< void > => {
		setBusy( true );
		setError( '' );
		try {
			const keyword = store.values().keywords[ 0 ] ?? '';
			const result = await api< { items: unknown } >( 'seo/ai/suggest', { type: boot.type, id: boot.id, kind: aiKind( field ), keyword, tone } );
			setItems( aiTexts( result.items, field ).map( ( item ) => ( {
				...item,
				note: __( 'AI', 'ux-studio' ),
				score: scoreSuggestion( kind, item.text, { locale: boot.locale, keyword } ),
				width: textWidth( item.text, size ),
				source: 'ai' as const,
			} ) ) );
		} catch ( e ) {
			setError( e instanceof Error ? e.message : String( e ) );
		}
		setBusy( false );
	};

	const preview = ( text: string ): JSX.Element => {
		const state = engine.get();
		const picture = state.image ? { ...state.image, focal: state.values.og.focal ?? undefined } : undefined;
		const of = ( name: SuggestField, current: string ): string => ( name === field ? text : current );
		const data: PreviewData = {
			title: of( 'title', state.title ),
			description: of( 'description', state.description ),
			url: state.url,
			siteName: boot.siteName,
			faviconUrl: boot.favicon,
			image: picture,
			social: { title: of( 'og.title', state.ogTitle ), description: of( 'og.description', state.ogDescription ), image: picture },
			x: {
				title: of( 'x.title', state.xTitle ),
				description: of( 'x.description', state.xDescription ),
				image: engine.imageFor( state.values.x.image_id, state.values.x.image_url ) ?? picture,
				card: state.values.x.card || boot.twitterCard,
			},
		};
		if ( field.startsWith( 'og.' ) ) {
			return <FacebookPreview labels={ previewLabels() } data={ data } />;
		}
		if ( field.startsWith( 'x.' ) ) {
			return <XPreview labels={ previewLabels() } data={ data } />;
		}
		return <GooglePreview device="mobile" labels={ previewLabels() } data={ data } />;
	};

	return (
		<div className="uxs-seo__suggest">
			<span className="uxs-seo__row">
				<button type="button" className="button button-small" aria-expanded={ null !== items } onClick={ () => ( items ? setItems( null ) : rules() ) }>
					<Lightbulb size={ 14 } /> { __( 'Suggest', 'ux-studio' ) }
				</button>
				{ boot.features.ai ? (
					<>
						<button type="button" className="button button-small" disabled={ busy } onClick={ () => void ai() }>
							<Sparkles size={ 14 } /> { busy ? __( 'Loading…', 'ux-studio' ) : __( 'AI suggestions', 'ux-studio' ) }
						</button>
						<select aria-label={ __( 'Style of AI suggestions', 'ux-studio' ) } value={ tone } onChange={ ( e ) => setTone( e.target.value ) }>
							<option value="">{ __( 'Default style', 'ux-studio' ) }</option>
							<option value="shorter">{ __( 'Shorter', 'ux-studio' ) }</option>
							<option value="sales">{ __( 'Sales', 'ux-studio' ) }</option>
							<option value="informative">{ __( 'Informative', 'ux-studio' ) }</option>
						</select>
					</>
				) : null }
			</span>
			{ error ? <p className="uxs-seo__error" role="alert">{ error }</p> : null }
			{ items && ! items.length ? <p><small>{ __( 'Nothing to suggest yet. Write some content first.', 'ux-studio' ) }</small></p> : null }
			{ items?.length ? (
				<ul onMouseLeave={ () => setHover( null ) }>
					{ items.map( ( item ) => (
						<li key={ item.text }>
							<button type="button" onMouseEnter={ () => setHover( item.text ) } onFocus={ () => setHover( item.text ) } onClick={ () => {
								store.set( field, item.text, item.source );
								setItems( null );
								setHover( null );
							} }>
								<span>{ item.text }</span>
								<small>{ item.note } · { sprintf( /* translators: %d: width in pixels. */ __( '%d px', 'ux-studio' ), item.width ) } · { item.score }/100</small>
								{ item.missing?.length ? <small className="uxs-seo__warn">{ sprintf( /* translators: %s: list of values, e.g. prices. */ __( 'Not in the text: %s', 'ux-studio' ), item.missing.join( ', ' ) ) }</small> : null }
							</button>
						</li>
					) ) }
				</ul>
			) : null }
			{ hover ? preview( hover ) : null }
		</div>
	);
}
