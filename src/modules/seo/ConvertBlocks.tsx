/**
 * FAQ and How-to blocks of Rank Math and Yoast SEO turned into core blocks (seo/compat/convert).
 */
import { useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { api, ApiError } from '../../app/api';

interface Item {
	id: number;
	converted?: number;
	error?: string;
}

interface Batch {
	items: Item[];
	cursor: number;
	done: boolean;
}

interface Summary {
	posts: number;
	blocks: number;
	failed: { id: number; error: string }[];
}

async function walk( dryRun: boolean, onBatch: ( sum: Summary ) => void ): Promise< Summary > {
	const sum: Summary = { posts: 0, blocks: 0, failed: [] };
	let cursor = 0;
	let done = false;
	while ( ! done ) {
		// Writing saves revisions, so it goes in smaller steps than counting.
		const batch = await api< Batch >( 'seo/compat/convert', { method: 'POST', body: JSON.stringify( { cursor, limit: dryRun ? 20 : 5, dry_run: dryRun } ) } );
		for ( const item of batch.items ) {
			if ( item.error ) {
				sum.failed.push( { id: item.id, error: item.error } );
			} else if ( item.converted ) {
				sum.posts++;
				sum.blocks += item.converted;
			}
		}
		cursor = batch.cursor;
		done = batch.done;
		onBatch( { ...sum } );
	}
	return sum;
}

function Failed( { rows }: { rows: Summary[ 'failed' ] } ): JSX.Element | null {
	return rows.length ? (
		<>
			{ rows.slice( 0, 20 ).map( ( row ) => (
				<p key={ row.id } className="uxs-form__help">
					<a href={ `post.php?post=${ row.id }&action=edit` }>{ `#${ row.id }` }</a>{ ' ' }
					{ row.error }
				</p>
			) ) }
		</>
	) : null;
}

export default function ConvertBlocks(): JSX.Element {
	const [ asking, setAsking ] = useState( false );
	const [ handled, setHandled ] = useState( 0 );
	const count = useMutation( { mutationFn: () => walk( true, () => {} ) } );
	const run = useMutation( { mutationFn: () => walk( false, ( sum ) => setHandled( sum.posts + sum.failed.length ) ) } );
	const found = count.data;
	const total = found ? found.posts + found.failed.length : 0;
	const busy = count.isPending || run.isPending;
	const error = count.error ?? run.error;

	const recount = (): void => {
		setAsking( false );
		setHandled( 0 );
		run.reset();
		count.mutate();
	};

	return (
		<>
			<p className="uxs-form__help">{ __( 'FAQ and How-to blocks of Rank Math and Yoast SEO keep working as they are. You can turn them into standard WordPress blocks, their structured data is kept and the previous content stays as a revision.', 'ux-studio' ) }</p>
			<div className="uxs-actions">
				<button type="button" className="button" disabled={ busy } onClick={ recount }>{ __( 'Count the blocks', 'ux-studio' ) }</button>
				{ found?.posts && ! asking && ! run.data && ! run.isPending ? <button type="button" className="button button-primary" onClick={ () => setAsking( true ) }>{ __( 'Convert', 'ux-studio' ) }</button> : null }
			</div>
			{ count.isPending ? <p className="uxs-form__help" role="status">{ __( 'Counting…', 'ux-studio' ) }</p> : null }
			{ found && ! run.data ? (
				<div role="status">
					<p className="uxs-form__help">
						{ found.posts
							? sprintf( /* translators: 1: number of blocks, 2: number of posts and pages. */ __( 'Blocks to convert: %1$d, in this many posts and pages: %2$d.', 'ux-studio' ), found.blocks, found.posts )
							: __( 'There are no blocks to convert.', 'ux-studio' ) }
					</p>
					<Failed rows={ found.failed } />
				</div>
			) : null }
			{ asking && found ? (
				<div role="group" aria-label={ __( 'Confirm the conversion', 'ux-studio' ) }>
					<p className="uxs-form__help">{ __( 'The content of these posts and pages will be rewritten. To go back, restore the previous revision of each of them.', 'ux-studio' ) }</p>
					<div className="uxs-actions">
						<button type="button" className="button button-primary" onClick={ () => { setAsking( false ); run.mutate(); } }>{ __( 'Rewrite the content', 'ux-studio' ) }</button>
						<button type="button" className="button" onClick={ () => setAsking( false ) }>{ __( 'Cancel', 'ux-studio' ) }</button>
					</div>
				</div>
			) : null }
			{ run.isPending ? (
				<div role="status">
					<progress max={ Math.max( 1, total ) } value={ handled } style={ { width: '100%' } } />
					<p className="uxs-form__help">{ sprintf( /* translators: 1: handled posts, 2: all posts. */ __( '%1$d of %2$d done.', 'ux-studio' ), handled, total ) }</p>
				</div>
			) : null }
			{ run.data ? (
				<div role="status">
					<p className="uxs-form__help">{ sprintf( /* translators: 1: converted blocks, 2: posts and pages. */ __( 'Converted blocks: %1$d, in this many posts and pages: %2$d.', 'ux-studio' ), run.data.blocks, run.data.posts ) }</p>
					<Failed rows={ run.data.failed } />
				</div>
			) : null }
			{ error ? (
				<p className="uxs-notice__error" role="alert">
					{ error instanceof ApiError && 'rest_no_route' === error.code
						? __( 'The conversion is available once Rank Math and Yoast SEO are deactivated.', 'ux-studio' )
						: error.message }
				</p>
			) : null }
		</>
	);
}
