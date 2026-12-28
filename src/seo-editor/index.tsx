/**
 * Entry of the SEO panel: block editor, classic editor, Elementor, term edit and user profile.
 */
import { lazy, Suspense, useState, type ComponentType, type ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { __, sprintf } from '@wordpress/i18n';
import { SearchCheck, X } from 'lucide-react';
import { boot } from './boot';
import { Engine } from './engine';
import { blockHost, elementorHost, formHost, type SaveStatus } from './hosts';
import { useEngine } from './useEngine';
import './editor.scss';

const Panel = lazy( () => import( './Panel' ).then( ( m ) => ( { default: m.Panel } ) ) );

interface BlockApi {
	PluginSidebar?: ComponentType< { name: string; title: string; icon: JSX.Element; children: ReactNode } >;
	PluginSidebarMoreMenuItem?: ComponentType< { target: string; icon: JSX.Element; children: ReactNode } >;
	PluginDocumentSettingPanel?: ComponentType< { name: string; title: string; children: ReactNode } >;
}

const loading = (): JSX.Element => <p>{ __( 'Loading…', 'ux-studio' ) }</p>;

function Summary( { engine, open }: { engine: Engine; open: () => void } ): JSX.Element {
	const state = useEngine( engine );
	const score = state.analysis?.score ?? state.values.score;
	return (
		<div className="uxs-seo">
			<p>{ sprintf( /* translators: %s: score from 0 to 100. */ __( 'Score: %s', 'ux-studio' ), state.analysis || score ? `${ score } / 100` : '…' ) }</p>
			<p className="uxs-seo__resolved">{ state.title }</p>
			<p><small>{ state.description }</small></p>
			<button type="button" className="button" onClick={ open }>{ __( 'Open SEO panel', 'ux-studio' ) }</button>
		</div>
	);
}

function mountBlock(): void {
	const wp = window.wp ?? {};
	const slots = { ...( wp.editPost as BlockApi | undefined ), ...( wp.editor as BlockApi | undefined ) };
	const register = ( wp.plugins as { registerPlugin?: ( name: string, settings: { render: () => JSX.Element } ) => void } | undefined )?.registerPlugin;
	const { PluginSidebar, PluginSidebarMoreMenuItem, PluginDocumentSettingPanel } = slots;
	if ( ! register || ! PluginSidebar ) {
		return;
	}
	let shared: Engine | null = null;
	const open = (): void => {
		( window.wp?.data?.dispatch( 'core/edit-post' ) as { openGeneralSidebar?: ( name: string ) => void } | undefined )?.openGeneralSidebar?.( 'uxstudio-seo/uxstudio-seo-sidebar' );
	};
	const Plugin = (): JSX.Element => {
		const [ engine ] = useState( () => ( shared ??= new Engine( boot(), blockHost( boot() ) ) ) );
		const icon = <SearchCheck size={ 20 } className="uxs-seo-logo" />;
		return (
			<>
				{ PluginSidebarMoreMenuItem ? <PluginSidebarMoreMenuItem target="uxstudio-seo-sidebar" icon={ icon }>{ __( 'SEO', 'ux-studio' ) }</PluginSidebarMoreMenuItem> : null }
				<PluginSidebar name="uxstudio-seo-sidebar" title={ __( 'SEO', 'ux-studio' ) } icon={ icon }>
					<div className="uxs-seo__sidebar"><Suspense fallback={ loading() }><Panel engine={ engine } /></Suspense></div>
				</PluginSidebar>
				{ PluginDocumentSettingPanel ? <PluginDocumentSettingPanel name="uxstudio-seo-summary" title={ __( 'SEO', 'ux-studio' ) }><Summary engine={ engine } open={ open } /></PluginDocumentSettingPanel> : null }
			</>
		);
	};
	register( 'uxstudio-seo', { render: () => <Plugin /> } );
}

function mountForm(): void {
	const root = document.getElementById( 'uxstudio-seo-root' );
	if ( root ) {
		const engine = new Engine( boot(), formHost( boot() ) );
		createRoot( root ).render( <Suspense fallback={ loading() }><Panel engine={ engine } /></Suspense> );
	}
}

function statusText( status: SaveStatus ): string {
	if ( 'object' === typeof status ) {
		return `${ __( 'Saving failed.', 'ux-studio' ) } ${ status.error }`;
	}
	return { saving: __( 'Saving…', 'ux-studio' ), saved: __( 'Saved', 'ux-studio' ), edited: '' }[ status ];
}

function Drawer(): JSX.Element {
	const [ open, setOpen ] = useState( false );
	const [ session, setSession ] = useState< { engine: Engine; save: () => Promise< void > } | null >( null );
	const [ status, setStatus ] = useState< SaveStatus >( 'edited' );
	const report = ( next: SaveStatus ): void => {
		setStatus( next );
		if ( 'object' === typeof next ) {
			setOpen( true ); // The builder says it saved, so a failure must not stay hidden.
		}
	};
	const toggle = (): void => {
		if ( ! session ) {
			// Created on first use: the preview of the builder is loaded by then.
			const host = elementorHost( boot(), report );
			setSession( { engine: new Engine( boot(), host ), save: host.save } );
		}
		setOpen( ! open );
	};
	return (
		<>
			<button type="button" className="uxs-seo__launch" aria-expanded={ open } onClick={ toggle }><SearchCheck size={ 16 } className="uxs-seo-logo" /> { __( 'SEO', 'ux-studio' ) }</button>
			{ session ? (
				<div className="uxs-seo__drawer" hidden={ ! open }>
					<div className="uxs-seo__row">
						<button type="button" className="button button-primary" onClick={ () => void session.save() }>{ __( 'Save SEO', 'ux-studio' ) }</button>
						<span role="status">{ statusText( status ) }</span>
						<button type="button" className="uxs-seo__icon" aria-label={ __( 'Close', 'ux-studio' ) } onClick={ () => setOpen( false ) }><X size={ 16 } /></button>
					</div>
					<Suspense fallback={ loading() }><Panel engine={ session.engine } /></Suspense>
				</div>
			) : null }
		</>
	);
}

function mount(): void {
	const screen = window.uxStudioSeoEditor?.screen;
	if ( ! screen ) {
		return;
	}
	// Components of other parts use the client of the admin app, which reads this.
	const data = boot();
	const host = window as unknown as { uxStudioBoot?: unknown };
	host.uxStudioBoot ??= { restUrl: data.restUrl, nonce: data.nonce, locale: data.locale };

	if ( 'block' === screen ) {
		mountBlock();
	} else if ( 'elementor' === screen ) {
		const node = document.body.appendChild( document.createElement( 'div' ) );
		createRoot( node ).render( <Drawer /> );
	} else {
		mountForm();
	}
}

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', mount );
} else {
	mount();
}
