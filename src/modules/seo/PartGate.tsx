/**
 * The content of a tab only while its part is switched on (its REST routes do not exist otherwise).
 */
import type { ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import { isTree, useSection } from './api';
import { Loading } from './Common';

export default function PartGate( { part, children }: { part: string; children: ReactNode } ): JSX.Element {
	const { data, save } = useSection( 'general' );
	if ( ! data ) {
		return <Loading />;
	}
	if ( isTree( data.values.parts ) && data.values.parts[ part ] ) {
		return <>{ children }</>;
	}
	return (
		<div className="uxs-form">
			<p className="uxs-form__help">{ __( 'This part is switched off.', 'ux-studio' ) }</p>
			{ save.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ save.error.message }</p> : null }
			<button type="button" className="button button-primary" disabled={ save.isPending } onClick={ () => save.mutate( { parts: { [ part ]: true } } ) }>
				{ __( 'Switch on', 'ux-studio' ) }
			</button>
		</div>
	);
}
