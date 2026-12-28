/**
 * SEO page (module id stays ai-markdown). Route: #/module?id=ai-markdown
 */
import { Suspense, useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { ArrowLeft } from 'lucide-react';
import { hashParam, navigate } from '../../app/route';
import { TabsNav } from '../../app/SubNav';
import { Loading } from '../seo/Common';
import { SEO_TABS } from '../seo/tabs';

export default function Page(): JSX.Element {
	const [ tab, setTab ] = useState( () => hashParam( 'tab' ) ?? 'overview' );
	// Tabs may send the visitor to another tab, for example the fix of an analyzer finding.
	useEffect( () => {
		const go = ( e: Event ): void => setTab( String( ( e as CustomEvent ).detail ) );
		window.addEventListener( 'uxs-seo-tab', go );
		return () => window.removeEventListener( 'uxs-seo-tab', go );
	}, [] );
	// A link inside the page (bulk editor to AI suggestions) changes the tab through the address.
	useEffect( () => {
		const follow = (): void => {
			const next = hashParam( 'tab' );
			if ( next ) {
				setTab( next );
			}
		};
		window.addEventListener( 'hashchange', follow );
		return () => window.removeEventListener( 'hashchange', follow );
	}, [] );
	const Active = ( SEO_TABS.find( ( t ) => t.id === tab ) ?? SEO_TABS[ 0 ] )?.component;

	return (
		<>
			<header className="uxs-pagehead">
				<h1>
					<button
						type="button"
						onClick={ () => navigate( '' ) }
						aria-label={ __( 'Back to modules', 'ux-studio' ) }
						style={ { background: 'none', border: 'none', cursor: 'pointer', verticalAlign: 'middle' } }
					>
						<ArrowLeft size={ 18 } />
					</button>{ ' ' }
					{ __( 'SEO', 'ux-studio' ) }
				</h1>
			</header>
			<TabsNav>
				{ SEO_TABS.map( ( t ) => (
					<button key={ t.id } type="button" className={ tab === t.id ? 'is-active' : '' } onClick={ () => setTab( t.id ) }>
						{ t.label() }
					</button>
				) ) }
			</TabsNav>
			<Suspense fallback={ <Loading /> }>{ Active ? <Active /> : null }</Suspense>
		</>
	);
}
