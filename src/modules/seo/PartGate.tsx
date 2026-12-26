/**
 * The content of a tab only while its part is switched on (its REST routes do not exist otherwise).
 */
import type { ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import { isTree, useSection } from './api';
import { Loading } from './Common';

export default function PartGate( { part, children }: { part: string; children: ReactNode } ): JSX.Element {
	const { data } = useSection( 'general' );
	if ( ! data ) {
		return <Loading />;
	}
	if ( isTree( data.values.parts ) && data.values.parts[ part ] ) {
		return <>{ children }</>;
	}
	return <p className="uxs-form__help">{ __( 'This part is switched off. Switch it on in the Overview tab.', 'ux-studio' ) }</p>;
}
