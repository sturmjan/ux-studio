/**
 * Icons: the wizard (what the site already loads, what to load) and the icons the site uses.
 * Route: #/module?id=icon-libraries
 */
import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { ArrowLeft, Check, Copy, LoaderCircle, Plus, RefreshCw, Trash2 } from 'lucide-react';
import { api, queryClient } from '../../app/api';
import { navigate } from '../../app/route';
import { TabsNav } from '../../app/SubNav';

type Tab = 'setup' | 'icons';
type Mode = '' | 'icons' | 'full';
type Source = '' | 'local' | 'cdn';

interface Library {
	id: string;
	label: string;
	license: string;
	full_kb: number | null;
}

interface Found {
	versions: string[];
	sources: string[];
	pages: string[];
}

interface Scan {
	time: number;
	pages: { url: string; ok: boolean }[];
	found: Record< string, Found > | [];
}

interface State {
	libraries: Library[];
	icons: { ref: string; svg: string }[];
	max: number;
	scan: Scan | null;
	choices: { done: boolean; libs: Record< string, { source: Source } > };
}

interface SearchResult {
	total: number;
	items: { ref: string; name: string; library: string; url: string }[];
}

const KEY = [ 'icon-libraries' ];

function Spinner(): JSX.Element {
	return (
		<div className="uxs-loading">
			<LoaderCircle size={ 24 } aria-label={ __( 'Loading…', 'ux-studio' ) } />
		</div>
	);
}

function ErrorText( { error }: { error: unknown } ): JSX.Element | null {
	return error ? (
		<p role="alert" className="uxs-badge is-danger">
			{ error instanceof Error ? error.message : String( error ) }
		</p>
	) : null;
}

/** "plugin:elementor" and friends in words. */
function sourceName( source: string ): string {
	const [ kind = '', name ] = source.split( ':' );
	const words: Record< string, string > = {
		plugin: __( 'plugin', 'ux-studio' ),
		theme: __( 'theme', 'ux-studio' ),
		uploads: __( 'uploads folder of', 'ux-studio' ),
		cache: __( 'merged file of a cache plugin', 'ux-studio' ),
		inline: __( 'code inside the page', 'ux-studio' ),
		core: 'WordPress',
		site: __( 'this website', 'ux-studio' ),
	};
	return `${ words[ kind ] ?? kind }${ name ? ` ${ name }` : '' }`;
}

function Setup( { state }: { state: State } ): JSX.Element {
	const found: Record< string, Found > = state.scan && ! Array.isArray( state.scan.found ) ? state.scan.found : {};
	const [ modes, setModes ] = useState< Record< string, Mode > >( {} );
	const [ sources, setSources ] = useState< Record< string, Source > >( {} );

	// Stored answers; a library the site already loads stays unanswered until the administrator decides.
	useEffect( () => {
		const nextModes: Record< string, Mode > = {};
		const nextSources: Record< string, Source > = {};
		state.libraries.forEach( ( { id } ) => {
			const stored = state.choices.libs[ id ];
			if ( stored ) {
				nextModes[ id ] = 'full';
				nextSources[ id ] = stored.source;
			} else {
				nextModes[ id ] = state.choices.done || ! found[ id ] ? 'icons' : '';
			}
		} );
		setModes( nextModes );
		setSources( nextSources );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ state.choices, state.scan?.time ] );

	const [ progress, setProgress ] = useState< { checked: number; total: number } | null >( null );
	const scan = useMutation( {
		// One page per request: slow sites would not fit into a single one.
		mutationFn: async () => {
			let restart = true;
			for ( let i = 0; i < 20; i++ ) {
				const step: { done: boolean; checked: number; total: number } = await api( 'icons/scan', { method: 'POST', body: JSON.stringify( { restart } ) } );
				restart = false;
				setProgress( { checked: step.checked, total: step.total } );
				if ( step.done ) {
					return;
				}
			}
		},
		onSettled: () => setProgress( null ),
		onSuccess: () => queryClient.invalidateQueries( { queryKey: KEY } ),
	} );
	const progressText = progress
		? sprintf( /* translators: 1: pages checked, 2: pages to check */ __( 'Checked %1$d of %2$d pages…', 'ux-studio' ), progress.checked, progress.total )
		: '';
	// The analysis runs by itself the first time the module is opened.
	const started = useRef( false );
	useEffect( () => {
		if ( ! state.scan && ! started.current ) {
			started.current = true;
			scan.mutate();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ state.scan ] );

	const full = state.libraries.filter( ( l ) => 'full' === modes[ l.id ] );
	const unanswered = state.libraries.some( ( l ) => '' === modes[ l.id ] || ( 'full' === modes[ l.id ] && ! sources[ l.id ] ) );

	const save = useMutation( {
		mutationFn: () =>
			api( 'icons/wizard', {
				method: 'POST',
				body: JSON.stringify( {
					libs: Object.fromEntries( full.map( ( l ) => [ l.id, { source: sources[ l.id ] } ] ) ),
					// Choosing "load ours too" for a library that is already there is the confirmation.
					confirmed: full.filter( ( l ) => found[ l.id ] ).map( ( l ) => l.id ),
				} ),
			} ),
		onSuccess: () => queryClient.invalidateQueries( { queryKey: KEY } ),
	} );

	if ( ! state.scan ) {
		return (
			<>
				<p>{ __( 'Looking for icon libraries your website already loads…', 'ux-studio' ) }</p>
				<p role="status">{ progressText }</p>
				{ scan.isError ? <ErrorText error={ scan.error } /> : <Spinner /> }
			</>
		);
	}

	const failed = state.scan.pages.filter( ( p ) => ! p.ok );

	return (
		<>
			<p>
				{ sprintf(
					/* translators: 1: number of pages, 2: date and time */
					__( 'Checked %1$d pages (%2$s). Content shown only to signed-in users or added by scripts after a click cannot be seen.', 'ux-studio' ),
					state.scan.pages.length - failed.length,
					new Date( state.scan.time * 1000 ).toLocaleString( window.uxStudioBoot.locale.replace( '_', '-' ) )
				) }{ ' ' }
				<button type="button" className="button" disabled={ scan.isPending } onClick={ () => scan.mutate() }>
					<RefreshCw size={ 14 } /> { __( 'Scan again', 'ux-studio' ) }
				</button>
			</p>
			{ failed.length > 0 && (
				<p className="uxs-badge is-danger">
					{ __( 'These pages could not be read:', 'ux-studio' ) } { failed.map( ( p ) => p.url ).join( ', ' ) }
				</p>
			) }
			<ErrorText error={ scan.error } />
			{ progressText && <p role="status">{ progressText }</p> }
			{ failed.length === state.scan.pages.length && (
				<p role="alert" className="uxs-badge is-danger">
					{ __( 'No page of the website could be read, so it is not known what it already loads. Whole libraries cannot be turned on until a check succeeds.', 'ux-studio' ) }
				</p>
			) }

			{ state.libraries.map( ( lib ) => {
				const hit = found[ lib.id ];
				const mode = modes[ lib.id ] ?? '';
				return (
					<fieldset key={ lib.id } className="uxs-form__row" style={ { marginBottom: 'var(--uxs-sp-5)' } }>
						<legend>
							<strong>{ lib.label }</strong> <small>({ lib.license })</small>{ ' ' }
							{ hit ? (
								<span className="uxs-badge is-success">
									{ __( 'Already loaded', 'ux-studio' ) }
									{ hit.versions.length ? ` ${ hit.versions.join( ', ' ) }` : '' }: { hit.sources.map( sourceName ).join( ', ' ) }
								</span>
							) : null }
						</legend>
						<label style={ { display: 'block', margin: 'var(--uxs-sp-2) 0' } }>
							<input type="radio" name={ `mode-${ lib.id }` } checked={ 'icons' === mode } onChange={ () => setModes( { ...modes, [ lib.id ]: 'icons' } ) } />{ ' ' }
							{ hit
								? __( 'Do not load it again. Use what the website has; icons I insert are drawn directly into the page. (recommended)', 'ux-studio' )
								: __( 'Only the icons I choose, drawn directly into the page: no extra files. (recommended)', 'ux-studio' ) }
						</label>
						{ lib.full_kb !== null && (
							<label style={ { display: 'block', margin: 'var(--uxs-sp-2) 0' } }>
								<input type="radio" name={ `mode-${ lib.id }` } checked={ 'full' === mode } onChange={ () => setModes( { ...modes, [ lib.id ]: 'full' } ) } />{ ' ' }
								{ sprintf(
									hit
										? /* translators: %d: size in kB */
										  __( 'Load it a second time anyway: the whole library, up to %d kB of files.', 'ux-studio' )
										: /* translators: %d: size in kB */
										  __( 'Load the whole library (needed for icon classes written in the theme or content), up to %d kB of files.', 'ux-studio' ),
									lib.full_kb
								) }
							</label>
						) }
						{ 'full' === mode && (
							<div style={ { marginInlineStart: 'var(--uxs-sp-5)' } }>
								<label style={ { display: 'block', margin: 'var(--uxs-sp-2) 0' } }>
									<input type="radio" name={ `source-${ lib.id }` } checked={ 'local' === sources[ lib.id ] } onChange={ () => setSources( { ...sources, [ lib.id ]: 'local' } ) } />{ ' ' }
									{ __( 'From this website (recommended: no third party sees your visitors)', 'ux-studio' ) }
								</label>
								<label style={ { display: 'block', margin: 'var(--uxs-sp-2) 0' } }>
									<input type="radio" name={ `source-${ lib.id }` } checked={ 'cdn' === sources[ lib.id ] } onChange={ () => setSources( { ...sources, [ lib.id ]: 'cdn' } ) } />{ ' ' }
									{ __( 'From the jsDelivr CDN (visitor IP addresses go to a third party; mention it in your privacy policy and allow it in your Content Security Policy)', 'ux-studio' ) }
								</label>
							</div>
						) }
					</fieldset>
				);
			} ) }

			<ErrorText error={ save.error } />
			<button type="button" className="button button-primary" disabled={ unanswered || save.isPending } onClick={ () => save.mutate() }>
				{ save.isSuccess ? <Check size={ 14 } /> : null } { __( 'Save the choice', 'ux-studio' ) }
			</button>
			{ unanswered && <p className="uxs-form__help">{ __( 'Answer every library marked as already loaded, and choose the source for whole libraries.', 'ux-studio' ) }</p> }
		</>
	);
}

/** Monochrome preview of a catalogue file. */
function Preview( { url }: { url: string } ): JSX.Element {
	const mask = `url("${ url }") center / contain no-repeat`;
	return <span aria-hidden="true" style={ { display: 'inline-block', width: 28, height: 28, background: 'currentColor', mask, WebkitMask: mask } } />;
}

function Icons( { state }: { state: State } ): JSX.Element {
	const [ input, setInput ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ library, setLibrary ] = useState( '' );
	const [ copied, setCopied ] = useState( '' );

	useEffect( () => {
		const timer = setTimeout( () => setQuery( input ), 250 );
		return () => clearTimeout( timer );
	}, [ input ] );

	const search = useQuery( {
		queryKey: [ 'icon-search', query, library ],
		queryFn: () => api< SearchResult >( `icons/search?q=${ encodeURIComponent( query ) }&library=${ library }` ),
		enabled: query.length > 1,
	} );
	const refresh = () => queryClient.invalidateQueries( { queryKey: KEY } );
	const add = useMutation( { mutationFn: ( ref: string ) => api( 'icons/set', { method: 'POST', body: JSON.stringify( { ref } ) } ), onSuccess: refresh } );
	const remove = useMutation( { mutationFn: ( ref: string ) => api( `icons/set?ref=${ encodeURIComponent( ref ) }`, { method: 'DELETE' } ), onSuccess: refresh } );
	const have = new Set( state.icons.map( ( i ) => i.ref ) );

	const copy = ( ref: string ) => {
		void navigator.clipboard.writeText( `[uxs_icon name="${ ref }"]` ).then( () => setCopied( ref ) );
	};
	const grid = { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(150px, 1fr))', gap: 'var(--uxs-sp-2)' } as const;
	const tile = { display: 'flex', flexDirection: 'column', alignItems: 'center', gap: 'var(--uxs-sp-2)', padding: 'var(--uxs-sp-3)', overflowWrap: 'anywhere' } as const;

	return (
		<>
			<h2>{ sprintf( /* translators: 1: used, 2: limit */ __( 'Icons on this website (%1$d of %2$d)', 'ux-studio' ), state.icons.length, state.max ) }</h2>
			{ ! state.icons.length && <p>{ __( 'No icons yet. Find one below, or use "Add icon" in the editor.', 'ux-studio' ) }</p> }
			<div style={ grid }>
				{ state.icons.map( ( icon ) => (
					<div key={ icon.ref } style={ tile }>
						<span dangerouslySetInnerHTML={ { __html: icon.svg } } />
						<code>{ icon.ref }</code>
						<span>
							<button type="button" className="button" onClick={ () => copy( icon.ref ) } aria-label={ __( 'Copy shortcode', 'ux-studio' ) }>
								{ copied === icon.ref ? <Check size={ 14 } /> : <Copy size={ 14 } /> }
							</button>{ ' ' }
							<button
								type="button"
								className="button"
								aria-label={ __( 'Remove icon', 'ux-studio' ) }
								onClick={ () => {
									// eslint-disable-next-line no-alert
									if ( window.confirm( __( 'Remove this icon? Places that use it will show nothing.', 'ux-studio' ) ) ) {
										remove.mutate( icon.ref );
									}
								} }
							>
								<Trash2 size={ 14 } />
							</button>
						</span>
					</div>
				) ) }
			</div>

			<h2>{ __( 'Find an icon', 'ux-studio' ) }</h2>
			<div className="uxs-form uxs-form--inline">
				<input type="search" value={ input } onChange={ ( e ) => setInput( e.target.value ) } placeholder={ __( 'Search, for example: house, phone, facebook', 'ux-studio' ) } aria-label={ __( 'Search', 'ux-studio' ) } />
				<select value={ library } onChange={ ( e ) => setLibrary( e.target.value ) } aria-label={ __( 'Library', 'ux-studio' ) }>
					<option value="">{ __( 'All libraries', 'ux-studio' ) }</option>
					{ state.libraries.map( ( l ) => (
						<option key={ l.id } value={ l.id }>
							{ l.label }
						</option>
					) ) }
				</select>
			</div>
			<p className="uxs-form__help">{ __( 'Previews load from the jsDelivr CDN. Your visitors get only the icons you choose, from your own website.', 'ux-studio' ) }</p>
			<ErrorText error={ add.error ?? remove.error ?? search.error } />
			{ search.isFetching && <Spinner /> }
			{ search.data && 0 === search.data.total && <p>{ __( 'Nothing found.', 'ux-studio' ) }</p> }
			<div style={ grid }>
				{ search.data?.items.map( ( item ) => (
					<button key={ item.ref } type="button" className="button" style={ { ...tile, height: 'auto' } } disabled={ have.has( item.ref ) || add.isPending } onClick={ () => add.mutate( item.ref ) }>
						<Preview url={ item.url } />
						<span>{ item.name }</span>
						<small>{ state.libraries.find( ( l ) => l.id === item.library )?.label }</small>
						{ have.has( item.ref ) ? <Check size={ 14 } /> : <Plus size={ 14 } /> }
					</button>
				) ) }
			</div>
		</>
	);
}

export default function Page(): JSX.Element {
	const [ tab, setTab ] = useState< Tab >( 'setup' );
	const { data, error } = useQuery( { queryKey: KEY, queryFn: () => api< State >( 'icons' ) } );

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
					{ __( 'Icons', 'ux-studio' ) }
				</h1>
			</header>
			<TabsNav>
				<button className={ tab === 'setup' ? 'is-active' : '' } onClick={ () => setTab( 'setup' ) }>
					{ __( 'Libraries', 'ux-studio' ) }
				</button>
				<button className={ tab === 'icons' ? 'is-active' : '' } onClick={ () => setTab( 'icons' ) }>
					{ __( 'My icons', 'ux-studio' ) }
				</button>
			</TabsNav>
			<ErrorText error={ error } />
			{ ! data && ! error && <Spinner /> }
			{ data && ( 'setup' === tab ? <Setup state={ data } /> : <Icons state={ data } /> ) }
		</>
	);
}
