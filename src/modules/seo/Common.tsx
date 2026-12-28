/**
 * Pieces shared by the tabs of the SEO page.
 */
import { LoaderCircle } from 'lucide-react';
import { __ } from '@wordpress/i18n';

export function Loading(): JSX.Element {
	return (
		<div className="uxs-loading">
			<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
		</div>
	);
}

export function SaveButton( { pending, saved, error, onClick }: { pending: boolean; saved: boolean; error: unknown; onClick: () => void } ): JSX.Element {
	return (
		<>
			{ error instanceof Error ? <p className="uxs-notice__error" role="alert">{ error.message }</p> : null }
			<button type="button" className="button button-primary" disabled={ pending } onClick={ onClick }>
				{ saved ? __( 'Saved', 'ux-studio' ) : __( 'Save changes', 'ux-studio' ) }
			</button>
		</>
	);
}
