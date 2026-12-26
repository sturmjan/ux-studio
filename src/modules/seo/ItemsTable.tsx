/**
 * Old and new value side by side: tick, edit, see warnings, width and score. Used by bulk jobs and the chat card.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Undo2 } from 'lucide-react';
import { type Item, fieldLabel, flagLabel, measure, statusLabel } from './ai';

export interface Review {
	/** Explicit choice of a row; without one, rows with a warning stay unticked. */
	ticked: Record< number, boolean >;
	edits: Record< number, string >;
}

export const EMPTY_REVIEW: Review = { ticked: {}, edits: {} };

export const isTicked = ( item: Item, review: Review ): boolean => 'proposed' === item.status && ( review.ticked[ item.id ] ?? ! item.flags.length );

function Measure( { item, text }: { item: Item; text: string } ): JSX.Element | null {
	const result = measure( item.field, text, item.keyword, window.uxStudioBoot.locale );
	if ( ! result || ! text ) {
		return null;
	}
	return (
		<span
			className="uxs-form__help"
			style={ { color: result.width > result.max ? 'var(--uxs-danger)' : undefined } }
			title={ __( 'The score counts the width and the focus keyword; without a keyword it stays lower.', 'ux-studio' ) }
		>
			{ sprintf(
				/* translators: 1: width in pixels, 2: widest shown width, 3: score 0-100. */
				__( '%1$d of %2$d px, score %3$d', 'ux-studio' ),
				result.width,
				result.max,
				result.score
			) }
		</span>
	);
}

export function ItemsTable( { items, review, onReview, onRevert, disabled }: {
	items: Item[];
	review: Review;
	onReview: ( next: Review ) => void;
	onRevert?: ( id: number ) => void;
	disabled?: boolean;
} ): JSX.Element {
	return (
		<div className="uxs-table-wrap"><table className="uxs-table">
			<thead>
				<tr>
					<th style={ { width: 28 } }></th>
					<th>{ __( 'Page', 'ux-studio' ) }</th>
					<th>{ __( 'Now', 'ux-studio' ) }</th>
					<th>{ __( 'Proposal', 'ux-studio' ) }</th>
					<th>{ __( 'Status', 'ux-studio' ) }</th>
				</tr>
			</thead>
			<tbody>
				{ items.map( ( item ) => {
					const open = 'proposed' === item.status;
					const text = review.edits[ item.id ] ?? item.new;
					const label = `${ item.label } - ${ fieldLabel( item.field ) }`;
					return (
						<tr key={ item.id }>
							<td>
								{ open ? (
									<input
										type="checkbox"
										aria-label={ label }
										disabled={ disabled }
										checked={ isTicked( item, review ) }
										onChange={ ( e ) => onReview( { ...review, ticked: { ...review.ticked, [ item.id ]: e.target.checked } } ) }
									/>
								) : null }
							</td>
							<td>
								{ item.url ? <a href={ item.url } target="_blank" rel="noreferrer">{ item.label }</a> : item.label }
								<br />
								<span className="uxs-badge">{ fieldLabel( item.field ) }</span>
							</td>
							<td>
								{ item.old || <em>{ __( 'empty', 'ux-studio' ) }</em> }
								<br />
								<Measure item={ item } text={ item.old } />
							</td>
							<td style={ { minWidth: 260 } }>
								{ open ? (
									<textarea
										rows={ 3 }
										style={ { width: '100%' } }
										aria-label={ label }
										disabled={ disabled }
										value={ text }
										onChange={ ( e ) => onReview( { ...review, edits: { ...review.edits, [ item.id ]: e.target.value } } ) }
									/>
								) : (
									<div>{ item.new }</div>
								) }
								<Measure item={ item } text={ text } />
								{ item.flags.map( ( flag, i ) => (
									<div key={ i } className="uxs-form__help" style={ { color: 'edited' === flag.type ? undefined : 'var(--uxs-danger)' } }>{ flagLabel( flag ) }</div>
								) ) }
							</td>
							<td>
								<span className="uxs-badge">{ statusLabel( item.status ) }</span>
								{ item.error ? <div className="uxs-notice__error">{ item.error }</div> : null }
								{ 'applied' === item.status && onRevert ? (
									<button type="button" className="button button-small" disabled={ disabled } onClick={ () => onRevert( item.id ) }>
										<Undo2 size={ 12 } /> { __( 'Put back', 'ux-studio' ) }
									</button>
								) : null }
							</td>
						</tr>
					);
				} ) }
				{ ! items.length ? (
					<tr>
						<td colSpan={ 5 }>{ __( 'No items.', 'ux-studio' ) }</td>
					</tr>
				) : null }
			</tbody>
		</table></div>
	);
}
