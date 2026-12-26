/**
 * Variants of a title or description: rules at once, AI on request.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Lightbulb, Sparkles } from 'lucide-react';
import { suggestDescriptions, suggestTitles } from '../../../packages/seo-analyzer/src/suggest';
import { textWidth, DESCRIPTION_FONT_SIZE, TITLE_FONT_SIZE } from '../../../packages/seo-analyzer/src/measure';
import { GooglePreview } from '../../../packages/seo-preview/src/search';
import '../../../packages/seo-preview/src/styles.css';
import { api } from '../api';
import type { Engine } from '../engine';
import { message, previewLabels } from '../i18n';
import { plainText, unverifiedValues } from '../logic';

interface Variant {
	text: string;
	note: string;
	score?: number;
	width: number;
	source: 'rule' | 'ai';
	/** Figures of an AI text that the page does not contain. */
	missing?: string[];
}

export default function Suggest( { engine, field }: { engine: Engine; field: 'title' | 'description' } ): JSX.Element {
	const [ items, setItems ] = useState< Variant[] | null >( null );
	const [ hover, setHover ] = useState< string | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const { boot, store } = engine;
	const size = 'title' === field ? TITLE_FONT_SIZE : DESCRIPTION_FONT_SIZE;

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
		setItems( ( 'title' === field ? suggestTitles( input ) : suggestDescriptions( input ) )
			.map( ( s ) => ( { text: s.text, note: message( s.reason ), score: s.score, width: s.width, source: 'rule' as const } ) ) );
	};

	const ai = async (): Promise< void > => {
		setBusy( true );
		setError( '' );
		try {
			const result = await api< { items: { text: string; flags?: unknown[] }[] } >( 'seo/ai/suggest', {
				type: boot.type, id: boot.id, kind: 'title' === field ? 'titles' : 'descriptions', keyword: store.values().keywords[ 0 ] ?? '',
			} );
			setItems( result.items.map( ( item ) => ( {
				text: item.text,
				note: __( 'AI', 'ux-studio' ),
				missing: unverifiedValues( item.flags ),
				width: textWidth( item.text, size ),
				source: 'ai' as const,
			} ) ) );
		} catch ( e ) {
			setError( e instanceof Error ? e.message : String( e ) );
		}
		setBusy( false );
	};

	const state = engine.get();
	return (
		<div className="uxs-seo__suggest">
			<span className="uxs-seo__row">
				<button type="button" className="button button-small" aria-expanded={ null !== items } onClick={ () => ( items ? setItems( null ) : rules() ) }>
					<Lightbulb size={ 14 } /> { __( 'Suggest', 'ux-studio' ) }
				</button>
				{ boot.features.ai ? (
					<button type="button" className="button button-small" disabled={ busy } onClick={ () => void ai() }>
						<Sparkles size={ 14 } /> { busy ? __( 'Loading…', 'ux-studio' ) : __( 'AI suggestions', 'ux-studio' ) }
					</button>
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
								<small>{ item.note } · { sprintf( /* translators: %d: width in pixels. */ __( '%d px', 'ux-studio' ), item.width ) }{ undefined !== item.score ? ` · ${ item.score }/100` : '' }</small>
								{ item.missing?.length ? <small className="uxs-seo__warn">{ sprintf( /* translators: %s: list of values, e.g. prices. */ __( 'Not in the text: %s', 'ux-studio' ), item.missing.join( ', ' ) ) }</small> : null }
							</button>
						</li>
					) ) }
				</ul>
			) : null }
			{ hover ? (
				<GooglePreview
					device="mobile"
					labels={ previewLabels() }
					data={ { title: 'title' === field ? hover : state.title, description: 'description' === field ? hover : state.description, url: state.url, siteName: boot.siteName, faviconUrl: boot.favicon } }
				/>
			) : null }
		</div>
	);
}
