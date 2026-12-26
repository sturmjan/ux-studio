/**
 * Editor side of the blocks uxstudio/faq, howto, toc and schema. save() writes plain markup, so the content stays
 * readable without the plugin; on the site PHP renders the same markup from the attributes.
 */
import { useEffect, useState } from 'react';
import { registerBlockType, type BlockEditProps } from '@wordpress/blocks';
import { InspectorControls, RichText, useBlockProps } from '@wordpress/block-editor';
import { Button, PanelBody, TextControl, ToggleControl } from '@wordpress/components';
import { useSelect, type EditorBlock } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { CircleHelp, ListOrdered, ListTree, Braces } from 'lucide-react';
import { SchemaEntryForm, useSchemaRegistry, type SchemaRegistry } from '../modules/seo/SchemaEditor';

interface FaqItem {
	question: string;
	answer: string;
}

interface Step {
	title: string;
	text: string;
	imageUrl: string;
}

interface FaqAttributes {
	items: FaqItem[];
}

interface HowToAttributes {
	name: string;
	description: string;
	totalTime: string;
	steps: Step[];
}

interface Heading {
	level: number;
	text: string;
	anchor: string;
}

interface TocAttributes {
	title: string;
	maxLevel: number;
	ordered: boolean;
	headings: Heading[];
}

interface SchemaAttributes {
	schemaId: string;
	schemaType: string;
	data: Record< string, unknown >;
	preview: { title: string; rows: { label: string; value: string }[] };
}

const str = { type: 'string', default: '' };
const list = { type: 'array', default: [] };

const replace = < T, >( items: T[], index: number, patch: Partial< T > ): T[] => items.map( ( item, i ) => ( i === index ? { ...item, ...patch } : item ) );
const without = < T, >( items: T[], index: number ): T[] => items.filter( ( _, i ) => i !== index );

/* ---------------------------------------------------------------------------------------------------------- FAQ */

function FaqEdit( { attributes, setAttributes }: BlockEditProps< FaqAttributes > ): JSX.Element {
	const items = attributes.items.length ? attributes.items : [ { question: '', answer: '' } ];
	return (
		<div { ...useBlockProps( { className: 'uxs-faq' } ) }>
			{ items.map( ( item, index ) => (
				<div key={ index } className="uxs-faq__item">
					<RichText tagName="h3" className="uxs-faq__question" allowedFormats={ [] } placeholder={ __( 'Question', 'ux-studio' ) } value={ item.question } onChange={ ( question ) => setAttributes( { items: replace( items, index, { question } ) } ) } />
					<RichText tagName="div" className="uxs-faq__answer" placeholder={ __( 'Answer', 'ux-studio' ) } value={ item.answer } onChange={ ( answer ) => setAttributes( { items: replace( items, index, { answer } ) } ) } />
					{ items.length > 1 ? (
						<Button variant="link" isDestructive onClick={ () => setAttributes( { items: without( items, index ) } ) }>{ __( 'Remove question', 'ux-studio' ) }</Button>
					) : null }
				</div>
			) ) }
			<Button variant="secondary" onClick={ () => setAttributes( { items: [ ...items, { question: '', answer: '' } ] } ) }>{ __( 'Add question', 'ux-studio' ) }</Button>
		</div>
	);
}

registerBlockType< FaqAttributes >( 'uxstudio/faq', {
	apiVersion: 3,
	title: __( 'FAQ', 'ux-studio' ),
	description: __( 'Questions and answers, also described for search engines.', 'ux-studio' ),
	category: 'widgets',
	icon: <CircleHelp />,
	attributes: { items: list },
	edit: FaqEdit,
	save: ( { attributes } ) => (
		<div { ...useBlockProps.save( { className: 'uxs-faq' } ) }>
			{ attributes.items
				.filter( ( i ) => i.question && i.answer )
				.map( ( item, index ) => (
					<div key={ index } className="uxs-faq__item">
						<RichText.Content tagName="h3" className="uxs-faq__question" value={ item.question } />
						<RichText.Content tagName="div" className="uxs-faq__answer" value={ item.answer } />
					</div>
				) ) }
		</div>
	),
} );

/* -------------------------------------------------------------------------------------------------------- How-to */

const emptyStep = (): Step => ( { title: '', text: '', imageUrl: '' } );

function HowToEdit( { attributes, setAttributes, isSelected }: BlockEditProps< HowToAttributes > ): JSX.Element {
	const steps = attributes.steps.length ? attributes.steps : [ emptyStep() ];
	return (
		<div { ...useBlockProps( { className: 'uxs-howto' } ) }>
			<InspectorControls>
				<PanelBody title={ __( 'How-to guide', 'ux-studio' ) }>
					<TextControl label={ __( 'Total time (ISO 8601)', 'ux-studio' ) } value={ attributes.totalTime } onChange={ ( totalTime ) => setAttributes( { totalTime } ) } />
				</PanelBody>
			</InspectorControls>
			<RichText tagName="h2" className="uxs-howto__title" allowedFormats={ [] } placeholder={ __( 'Name of the guide', 'ux-studio' ) } value={ attributes.name } onChange={ ( name ) => setAttributes( { name } ) } />
			<RichText tagName="p" placeholder={ __( 'Description', 'ux-studio' ) } value={ attributes.description } onChange={ ( description ) => setAttributes( { description } ) } />
			<ol>
				{ steps.map( ( step, index ) => (
					<li key={ index } className="uxs-howto__step">
						<RichText tagName="strong" allowedFormats={ [] } placeholder={ __( 'Step name', 'ux-studio' ) } value={ step.title } onChange={ ( title ) => setAttributes( { steps: replace( steps, index, { title } ) } ) } />
						<RichText tagName="div" placeholder={ __( 'What to do', 'ux-studio' ) } value={ step.text } onChange={ ( text ) => setAttributes( { steps: replace( steps, index, { text } ) } ) } />
						{ step.imageUrl ? <img src={ step.imageUrl } alt="" /> : null }
						{ isSelected ? <TextControl label={ __( 'Image address', 'ux-studio' ) } type="url" value={ step.imageUrl } onChange={ ( imageUrl ) => setAttributes( { steps: replace( steps, index, { imageUrl } ) } ) } /> : null }
						{ steps.length > 1 ? (
							<Button variant="link" isDestructive onClick={ () => setAttributes( { steps: without( steps, index ) } ) }>{ __( 'Remove step', 'ux-studio' ) }</Button>
						) : null }
					</li>
				) ) }
			</ol>
			<Button variant="secondary" onClick={ () => setAttributes( { steps: [ ...steps, emptyStep() ] } ) }>{ __( 'Add step', 'ux-studio' ) }</Button>
		</div>
	);
}

registerBlockType< HowToAttributes >( 'uxstudio/howto', {
	apiVersion: 3,
	title: __( 'How-to', 'ux-studio' ),
	description: __( 'A guide in steps, also described for search engines.', 'ux-studio' ),
	category: 'widgets',
	icon: <ListOrdered />,
	attributes: { name: str, description: str, totalTime: str, steps: list },
	edit: HowToEdit,
	save: ( { attributes } ) => (
		<div { ...useBlockProps.save( { className: 'uxs-howto' } ) }>
			{ attributes.name ? <RichText.Content tagName="h2" className="uxs-howto__title" value={ attributes.name } /> : null }
			{ attributes.description ? <RichText.Content tagName="p" value={ attributes.description } /> : null }
			<ol>
				{ attributes.steps
					.filter( ( s ) => s.text )
					.map( ( step, index ) => (
						<li key={ index } className="uxs-howto__step">
							{ step.title ? <RichText.Content tagName="strong" value={ step.title } /> : null }
							<RichText.Content tagName="div" value={ step.text } />
							{ step.imageUrl ? <img src={ step.imageUrl } alt="" /> : null }
						</li>
					) ) }
			</ol>
		</div>
	),
} );

/* ------------------------------------------------------------------------------------------------ Table of contents */

const plain = ( html: string ): string => new window.DOMParser().parseFromString( html, 'text/html' ).body.textContent?.trim() ?? '';

function collect( blocks: EditorBlock[] ): Heading[] {
	return blocks.flatMap( ( block ) => {
		if ( 'core/heading' === block.name ) {
			const text = plain( String( block.attributes.content ?? '' ) );
			return text ? [ { level: Number( block.attributes.level ?? 2 ), text, anchor: String( block.attributes.anchor ?? '' ) } ] : [];
		}
		return collect( block.innerBlocks );
	} );
}

/** Without an id on the heading the static copy shows the text only: a link would lead nowhere. */
function TocList( { headings, ordered }: { headings: Heading[]; ordered: boolean } ): JSX.Element {
	const Tag = ordered ? 'ol' : 'ul';
	return (
		<Tag>
			{ headings.map( ( h, index ) => (
				<li key={ index } className={ `uxs-toc__l${ h.level }` }>
					{ h.anchor ? <a href={ `#${ h.anchor }` }>{ h.text }</a> : h.text }
				</li>
			) ) }
		</Tag>
	);
}

function TocEdit( { attributes, setAttributes }: BlockEditProps< TocAttributes > ): JSX.Element {
	const all = useSelect( ( select ) => JSON.stringify( collect( select( 'core/block-editor' ).getBlocks() ) ), [] );
	const headings = ( JSON.parse( all ) as Heading[] ).filter( ( h ) => h.level >= 2 && h.level <= attributes.maxLevel );
	const next = JSON.stringify( headings );
	useEffect( () => {
		if ( next !== JSON.stringify( attributes.headings ) ) {
			setAttributes( { headings } );
		}
		// Only a change of the headings themselves matters.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ next ] );
	return (
		<div { ...useBlockProps( { className: 'uxs-toc' } ) }>
			<InspectorControls>
				<PanelBody title={ __( 'Table of contents', 'ux-studio' ) }>
					<TextControl label={ __( 'Deepest heading level (2 to 6)', 'ux-studio' ) } type="number" value={ String( attributes.maxLevel ) } onChange={ ( v ) => setAttributes( { maxLevel: Math.max( 2, Math.min( 6, Number( v ) || 3 ) ) } ) } />
					<ToggleControl label={ __( 'Numbered list', 'ux-studio' ) } checked={ attributes.ordered } onChange={ ( ordered ) => setAttributes( { ordered } ) } />
				</PanelBody>
			</InspectorControls>
			<RichText tagName="p" className="uxs-toc__title" allowedFormats={ [] } placeholder={ __( 'Contents', 'ux-studio' ) } value={ attributes.title } onChange={ ( title ) => setAttributes( { title } ) } />
			{ headings.length ? <TocList headings={ headings } ordered={ attributes.ordered } /> : <p>{ __( 'Add headings to the content and they appear here.', 'ux-studio' ) }</p> }
		</div>
	);
}

registerBlockType< TocAttributes >( 'uxstudio/toc', {
	apiVersion: 3,
	title: __( 'Table of contents', 'ux-studio' ),
	description: __( 'Links to the headings of the content.', 'ux-studio' ),
	category: 'widgets',
	icon: <ListTree />,
	attributes: { title: str, maxLevel: { type: 'number', default: 3 }, ordered: { type: 'boolean', default: false }, headings: list },
	edit: TocEdit,
	save: ( { attributes } ) => (
		<nav { ...useBlockProps.save( { className: 'uxs-toc' } ) }>
			{ attributes.title ? <RichText.Content tagName="p" className="uxs-toc__title" value={ attributes.title } /> : null }
			<TocList headings={ attributes.headings } ordered={ attributes.ordered } />
		</nav>
	),
} );

/* -------------------------------------------------------------------------------------------------------- Schema */

/** The visible copy kept in the content, built from the filled fields. */
function previewOf( registry: SchemaRegistry, type: string, data: Record< string, unknown > ): SchemaAttributes[ 'preview' ] {
	let title = '';
	const rows: { label: string; value: string }[] = [];
	( registry.types.find( ( t ) => t.id === type )?.fields ?? [] ).forEach( ( field ) => {
		const raw = data[ field.key ];
		// Variables are only known on the site.
		if ( 'string' !== typeof raw || ! raw || /%[a-z_]+(\(.*\))?%/i.test( raw ) ) {
			return;
		}
		if ( ! title && [ 'name', 'headline', 'title' ].includes( field.key ) ) {
			title = raw;
		} else {
			rows.push( { label: field.label, value: field.options?.find( ( o ) => o.value === raw )?.label ?? raw } );
		}
	} );
	return { title, rows };
}

function SchemaEdit( { attributes, setAttributes, isSelected }: BlockEditProps< SchemaAttributes > ): JSX.Element {
	const { data: registry } = useSchemaRegistry();
	// The form works on its own copy, so typing does not wait for the block store.
	const [ entry, setEntry ] = useState( { id: 'block', type: attributes.schemaType, data: attributes.data } );
	return (
		<div { ...useBlockProps( { className: 'uxs-schema' } ) }>
			{ isSelected && registry ? (
				<SchemaEntryForm
					entry={ entry }
					registry={ registry }
					onChange={ ( next ) => {
						setEntry( { ...entry, type: next.type, data: next.data } );
						setAttributes( { schemaType: next.type, data: next.data, preview: previewOf( registry, next.type, next.data ) } );
					} }
				/>
			) : (
				<>
					<h3>{ attributes.preview.title || attributes.schemaType || __( 'Schema', 'ux-studio' ) }</h3>
					<dl>
						{ attributes.preview.rows.map( ( row ) => (
							<div key={ row.label }>
								<dt>{ row.label }</dt>
								<dd>{ row.value }</dd>
							</div>
						) ) }
					</dl>
				</>
			) }
		</div>
	);
}

registerBlockType< SchemaAttributes >( 'uxstudio/schema', {
	apiVersion: 3,
	title: __( 'Structured data', 'ux-studio' ),
	description: __( 'A visible box with data described for search engines.', 'ux-studio' ),
	category: 'widgets',
	icon: <Braces />,
	attributes: { schemaId: str, schemaType: str, data: { type: 'object', default: {} }, preview: { type: 'object', default: { title: '', rows: [] } } },
	edit: SchemaEdit,
	save: ( { attributes } ) => (
		<div { ...useBlockProps.save( { className: 'uxs-schema' } ) }>
			{ attributes.preview.title ? <h3>{ attributes.preview.title }</h3> : null }
			{ attributes.preview.rows.length ? (
				<dl>
					{ attributes.preview.rows.map( ( row ) => [ <dt key={ `t-${ row.label }` }>{ row.label }</dt>, <dd key={ `d-${ row.label }` }>{ row.value }</dd> ] ) }
				</dl>
			) : null }
		</div>
	),
} );
