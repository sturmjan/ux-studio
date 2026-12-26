/**
 * Form pieces of the panel.
 */
import { useId, useRef, useState, type ReactNode } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Image as ImageIcon, Undo2, Variable, X } from 'lucide-react';
import { textWidth, DESCRIPTION_FONT_SIZE, DESCRIPTION_MAX_WIDTH, TITLE_FONT_SIZE, TITLE_MAX_WIDTH } from '../../packages/seo-analyzer/src/measure';
import { boot } from './boot';
import { widthState, type WidthState } from './logic';
import type { ImageData } from './types';

/** The state in words, so the colour of the bar is never the only signal. */
export const widthNotes = (): Record< WidthState, string > => ( {
	empty: __( 'Empty', 'ux-studio' ),
	short: __( 'Short, there is room for more', 'ux-studio' ),
	good: __( 'Good length', 'ux-studio' ),
	long: __( 'Too long, it will be cut off', 'ux-studio' ),
} );

export function WidthBar( { text, kind }: { text: string; kind: 'title' | 'description' } ): JSX.Element {
	const max = 'title' === kind ? TITLE_MAX_WIDTH : DESCRIPTION_MAX_WIDTH;
	const width = textWidth( text, 'title' === kind ? TITLE_FONT_SIZE : DESCRIPTION_FONT_SIZE );
	const state = widthState( width, max );
	return (
		<div className="uxs-seo__width">
			<div className="uxs-seo__bar" role="meter" aria-valuemin={ 0 } aria-valuemax={ max } aria-valuenow={ Math.min( width, max ) } aria-label={ __( 'Width in search results', 'ux-studio' ) }>
				<span className={ `is-${ state }` } style={ { width: `${ Math.min( 100, ( width / max ) * 100 ) }%` } } />
			</div>
			<small>{ sprintf( /* translators: 1: width in pixels, 2: limit in pixels, 3: number of characters. */ __( '%1$d of %2$d px, %3$d characters', 'ux-studio' ), width, max, text.length ) } · { widthNotes()[ state ] }</small>
		</div>
	);
}

interface TextProps {
	label: string;
	value: string;
	onChange: ( value: string ) => void;
	placeholder?: string;
	multiline?: boolean;
	/** Offer the template variables. */
	variables?: boolean;
	onUndo?: () => void;
	children?: ReactNode;
}

export function TextField( { label, value, onChange, placeholder, multiline, variables, onUndo, children }: TextProps ): JSX.Element {
	const id = useId();
	const ref = useRef< HTMLInputElement & HTMLTextAreaElement >( null );
	const [ picking, setPicking ] = useState( false );
	const insert = ( name: string ): void => {
		const at = ref.current?.selectionStart ?? value.length;
		const to = ref.current?.selectionEnd ?? at;
		onChange( `${ value.slice( 0, at ) }%${ name }%${ value.slice( to ) }` );
		setPicking( false );
		ref.current?.focus();
	};
	const props = { id, ref, value, placeholder, onChange: ( e: { target: { value: string } } ) => onChange( e.target.value ) };
	return (
		<div className="uxs-seo__field">
			<div className="uxs-seo__label">
				<label htmlFor={ id }>{ label }</label>
				<span>
					{ onUndo ? <button type="button" className="uxs-seo__icon" onClick={ onUndo } aria-label={ __( 'Undo', 'ux-studio' ) } title={ __( 'Undo', 'ux-studio' ) }><Undo2 size={ 14 } /></button> : null }
					{ variables ? <button type="button" className="uxs-seo__icon" aria-expanded={ picking } onClick={ () => setPicking( ! picking ) } aria-label={ __( 'Insert variable', 'ux-studio' ) } title={ __( 'Insert variable', 'ux-studio' ) }><Variable size={ 14 } /></button> : null }
				</span>
			</div>
			{ picking ? (
				<ul className="uxs-seo__vars">
					{ boot().variables.filter( ( v ) => ! v.args ).map( ( v ) => (
						<li key={ v.name }><button type="button" onClick={ () => insert( v.name ) }><code>{ `%${ v.name }%` }</code> { v.label }</button></li>
					) ) }
				</ul>
			) : null }
			{ multiline ? <textarea rows={ 3 } { ...props } /> : <input type="text" { ...props } /> }
			{ children }
		</div>
	);
}

export function Select( { label, value, options, onChange }: { label: string; value: string; options: [ string, string ][]; onChange: ( value: string ) => void } ): JSX.Element {
	const id = useId();
	return (
		<div className="uxs-seo__field">
			<label htmlFor={ id }>{ label }</label>
			<select id={ id } value={ value } onChange={ ( e ) => onChange( e.target.value ) }>
				{ options.map( ( [ key, text ] ) => <option key={ key } value={ key }>{ text }</option> ) }
			</select>
		</div>
	);
}

export function Check( { label, checked, onChange }: { label: string; checked: boolean; onChange: ( value: boolean ) => void } ): JSX.Element {
	return (
		<label className="uxs-seo__check">
			<input type="checkbox" checked={ checked } onChange={ ( e ) => onChange( e.target.checked ) } /> { label }
		</label>
	);
}

interface MediaFrame {
	on: ( event: string, callback: () => void ) => void;
	open: () => void;
	state: () => { get: ( key: string ) => { first: () => { toJSON: () => { id: number } } } };
}

export function ImagePicker( { label, image, chosen, onChange }: { label: string; image: ImageData | null; chosen: boolean; onChange: ( id: number ) => void } ): JSX.Element {
	const open = (): void => {
		const media = window.wp?.media as ( ( options: unknown ) => MediaFrame ) | undefined;
		if ( ! media ) {
			return;
		}
		const frame = media( { title: label, library: { type: 'image' }, multiple: false } );
		frame.on( 'select', () => onChange( frame.state().get( 'selection' ).first().toJSON().id ) );
		frame.open();
	};
	return (
		<div className="uxs-seo__field">
			<span className="uxs-seo__label">{ label }</span>
			{ chosen && image ? <img className="uxs-seo__thumb" src={ image.url } alt="" /> : null }
			<span className="uxs-seo__row">
				<button type="button" className="button" onClick={ open }><ImageIcon size={ 14 } /> { __( 'Choose from the library', 'ux-studio' ) }</button>
				{ chosen ? <button type="button" className="button" onClick={ () => onChange( 0 ) }><X size={ 14 } /> { __( 'Remove', 'ux-studio' ) }</button> : null }
			</span>
		</div>
	);
}

/** The point of the picture that stays visible when it is cropped. Click, or move with the arrow keys. */
export function FocalPicker( { image, focal, onChange }: { image: ImageData; focal: [ number, number ] | null; onChange: ( value: [ number, number ] | null ) => void } ): JSX.Element {
	const [ x, y ] = focal ?? [ 0.5, 0.5 ];
	const clamp = ( n: number ): number => Math.round( Math.max( 0, Math.min( 1, n ) ) * 100 ) / 100;
	return (
		<div className="uxs-seo__field">
			<span className="uxs-seo__label">{ __( 'Focal point of the crop', 'ux-studio' ) }</span>
			<button
				type="button"
				className="uxs-seo__focal"
				aria-label={ sprintf( /* translators: 1: percent from the left, 2: percent from the top. */ __( 'Focal point at %1$d %% from the left and %2$d %% from the top. Use the arrow keys to move it.', 'ux-studio' ), Math.round( x * 100 ), Math.round( y * 100 ) ) }
				onClick={ ( e ) => {
					const box = e.currentTarget.getBoundingClientRect();
					// A click made by the keyboard has no position.
					if ( e.clientX || e.clientY ) {
						onChange( [ clamp( ( e.clientX - box.left ) / box.width ), clamp( ( e.clientY - box.top ) / box.height ) ] );
					}
				} }
				onKeyDown={ ( e ) => {
					const step: Record< string, [ number, number ] > = { ArrowLeft: [ -0.05, 0 ], ArrowRight: [ 0.05, 0 ], ArrowUp: [ 0, -0.05 ], ArrowDown: [ 0, 0.05 ] };
					const move = step[ e.key ];
					if ( move ) {
						e.preventDefault();
						onChange( [ clamp( x + move[ 0 ] ), clamp( y + move[ 1 ] ) ] );
					}
				} }
			>
				<img src={ image.url } alt="" />
				<span style={ { left: `${ x * 100 }%`, top: `${ y * 100 }%` } } />
			</button>
			{ focal ? <button type="button" className="button-link" onClick={ () => onChange( null ) }>{ __( 'Back to the centre', 'ux-studio' ) }</button> : null }
		</div>
	);
}
