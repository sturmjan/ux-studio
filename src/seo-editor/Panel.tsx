/**
 * The panel used by every editor: tabs, loaded only when opened.
 */
import { lazy, Suspense, useId, useState, type ComponentType, type LazyExoticComponent } from 'react';
import { __ } from '@wordpress/i18n';
import type { Engine } from './engine';
import { useEngine } from './useEngine';
import type { Boot } from './types';

export interface TabProps {
	engine: Engine;
}

interface Tab {
	id: string;
	label: () => string;
	show: ( boot: Boot ) => boolean;
	component: LazyExoticComponent< ComponentType< TabProps > >;
}

const TABS: Tab[] = [
	{ id: 'general', label: () => __( 'General', 'ux-studio' ), show: ( b ) => b.sections.general, component: lazy( () => import( './tabs/General' ) ) },
	{ id: 'previews', label: () => __( 'Previews', 'ux-studio' ), show: ( b ) => b.sections.general || b.sections.social, component: lazy( () => import( './tabs/Previews' ) ) },
	{ id: 'social', label: () => __( 'Social', 'ux-studio' ), show: ( b ) => b.sections.social, component: lazy( () => import( './tabs/Social' ) ) },
	{ id: 'schema', label: () => __( 'Schema', 'ux-studio' ), show: ( b ) => b.features.schema, component: lazy( () => import( './tabs/Schema' ) ) },
	{ id: 'advanced', label: () => __( 'Advanced', 'ux-studio' ), show: ( b ) => b.sections.advanced, component: lazy( () => import( './tabs/Advanced' ) ) },
	{ id: 'links', label: () => __( 'Links', 'ux-studio' ), show: ( b ) => b.sections.links, component: lazy( () => import( './tabs/Links' ) ) },
];

export const theme = (): string => ( 'dark' === window.localStorage.getItem( 'uxstudio-theme' ) ? 'dark' : 'light' );

export function Score( { engine }: TabProps ): JSX.Element {
	const { analysis, values } = useEngine( engine );
	const score = analysis?.score ?? values.score;
	return (
		<span className={ `uxs-seo__score is-${ score >= 80 ? 'good' : score >= 50 ? 'ok' : 'bad' }` }>
			{ analysis || score ? `${ score } / 100` : '…' }
		</span>
	);
}

export function Panel( { engine }: TabProps ): JSX.Element {
	const tabs = TABS.filter( ( t ) => t.show( engine.boot ) );
	const [ active, setActive ] = useState( tabs[ 0 ]?.id ?? '' );
	const { error } = useEngine( engine );
	const base = useId();
	const Current = tabs.find( ( t ) => t.id === active )?.component;

	return (
		<div className="uxs-seo" data-theme={ theme() }>
			<div className="uxs-seo__tabs" role="tablist" aria-label={ __( 'SEO', 'ux-studio' ) }>
				{ tabs.map( ( t ) => (
					<button key={ t.id } type="button" role="tab" id={ `${ base }-${ t.id }` } aria-selected={ t.id === active } onClick={ () => setActive( t.id ) }>
						{ t.label() }
					</button>
				) ) }
			</div>
			{ error ? <p className="uxs-seo__error" role="alert">{ error }</p> : null }
			<div role="tabpanel" aria-labelledby={ `${ base }-${ active }` }>
				<Suspense fallback={ <p>{ __( 'Loading…', 'ux-studio' ) }</p> }>{ Current ? <Current engine={ engine } /> : null }</Suspense>
			</div>
		</div>
	);
}
