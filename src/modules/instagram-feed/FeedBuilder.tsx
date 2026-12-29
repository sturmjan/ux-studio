import { useEffect, useRef, useState, type ReactNode } from 'react';
import { __ } from '@wordpress/i18n';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { ArrowLeft, Images, LayoutGrid, LayoutTemplate, LoaderCircle, Monitor, Palette, Pipette, RotateCcw, Settings, Smartphone, Tablet } from 'lucide-react';
import { api } from '../../app/api';
import { AddSource, NETWORKS, useSources, type Source } from './sources';
import { TEMPLATES, TemplatePicker } from './templates';
import './feed-builder.scss';

export interface FeedConfig {
	sources: string;
	tabs: string;
	height: number;
	show_title: boolean;
	show_views: boolean;
	theme: string;
	post_style: string;
	header: string;
	header_title: string;
	color_scheme: string;
	accent: string;
	c_bg: string;
	c_text: string;
	c_card: string;
	c_card_text: string;
	c_muted: string;
	c_border: string;
	c_button: string;
	c_button_text: string;
	c_overlay: string;
	c_popup_bg: string;
	c_popup_text: string;
	c_arrow_bg: string;
	c_arrow: string;
	font: string;
	font_custom: string;
	font_size: number;
	aspect: string;
	radius: number;
	gap_px: number;
	max_width: number;
	item_limit: number;
	cols_mode: string;
	cols_desktop: number;
	cols_tablet: number;
	cols_mobile: number;
	sort: string;
	click: string;
	popup_style: string;
	popup_user: boolean;
	popup_caption: boolean;
	popup_date: boolean;
	popup_stats: boolean;
	show_action: boolean;
	video_autoplay: boolean;
	language: string;
	date_style: string;
	link_target: string;
	load_more: boolean;
	arrows: boolean;
	dots: boolean;
	loop: boolean;
	scroll_by: string;
	autoplay: number;
	analytics: boolean;
	show_user: boolean;
	show_date: boolean;
	show_icon: boolean;
	show_likes: boolean;
	show_comments: boolean;
	show_share: boolean;
	show_caption: boolean;
	show_follow: boolean;
	follow_text: string;
	caption_length: number;
	custom_css: string;
	custom_js: string;
	media_types: string;
	include_hashtags: string;
	exclude_hashtags: string;
}

const NO_COLORS = {
	c_bg: '',
	c_text: '',
	c_card: '',
	c_card_text: '',
	c_muted: '',
	c_border: '',
	c_button: '',
	c_button_text: '',
	c_overlay: '',
	c_popup_bg: '',
	c_popup_text: '',
	c_arrow_bg: '',
	c_arrow: '',
};

export const DEFAULT_CONFIG: FeedConfig = {
	...NO_COLORS,
	sources: '',
	tabs: 'none',
	height: 0,
	show_title: true,
	show_views: true,
	theme: 'carousel',
	post_style: 'card',
	header: 'profile',
	header_title: '',
	color_scheme: 'soft',
	accent: '#0095f6',
	font: 'inherit',
	font_custom: '',
	font_size: 0,
	aspect: 'portrait',
	radius: 12,
	gap_px: 16,
	max_width: 0,
	item_limit: 12,
	cols_mode: 'auto',
	cols_desktop: 4,
	cols_tablet: 3,
	cols_mobile: 1,
	sort: 'newest',
	click: 'popup',
	popup_style: 'slider',
	popup_user: true,
	popup_caption: true,
	popup_date: true,
	popup_stats: true,
	show_action: true,
	video_autoplay: true,
	language: 'auto',
	date_style: 'relative',
	link_target: '_blank',
	load_more: false,
	arrows: true,
	dots: false,
	loop: true,
	scroll_by: 'item',
	autoplay: 0,
	analytics: false,
	show_user: true,
	show_date: true,
	show_icon: true,
	show_likes: true,
	show_comments: true,
	show_share: true,
	show_caption: true,
	show_follow: true,
	follow_text: '',
	caption_length: 120,
	custom_css: '',
	custom_js: '',
	media_types: 'IMAGE,VIDEO,CAROUSEL_ALBUM',
	include_hashtags: '',
	exclude_hashtags: '',
};

export const THEMES: Record< string, string > = {
	carousel: __( 'Carousel', 'ux-studio' ),
	showcase: __( 'Two-row carousel', 'ux-studio' ),
	grid: __( 'Grid', 'ux-studio' ),
	masonry: __( 'Masonry', 'ux-studio' ),
	highlight: __( 'Highlight', 'ux-studio' ),
	slider: __( 'Slider', 'ux-studio' ),
	list: __( 'List', 'ux-studio' ),
	single: __( 'One post', 'ux-studio' ),
};

const POST_STYLES: Record< string, string > = {
	card: __( 'Card', 'ux-studio' ),
	post: __( 'Post', 'ux-studio' ),
	video: __( 'Video', 'ux-studio' ),
	caption: __( 'Text below', 'ux-studio' ),
	overlay: __( 'On hover', 'ux-studio' ),
	user: __( 'Account strip', 'ux-studio' ),
	handle: __( '@username strip', 'ux-studio' ),
	badge: __( 'Icon in corner', 'ux-studio' ),
	clean: __( 'Picture only', 'ux-studio' ),
};

const HEADERS: Record< string, string > = {
	profile: __( 'Profile', 'ux-studio' ),
	cover: __( 'Cover picture', 'ux-studio' ),
	title: __( 'Heading', 'ux-studio' ),
	centered: __( 'Centred', 'ux-studio' ),
};

const SCHEMES: Record< string, string > = {
	transparent: __( 'Like the page', 'ux-studio' ),
	light: __( 'Light', 'ux-studio' ),
	outline: __( 'Outline', 'ux-studio' ),
	soft: __( 'Soft tint', 'ux-studio' ),
	deep: __( 'Deep tint', 'ux-studio' ),
	dark: __( 'Dark', 'ux-studio' ),
	dark_outline: __( 'Dark outline', 'ux-studio' ),
};

const ACCENTS = [ '#0095f6', '#2563eb', '#4f46e5', '#7c3aed', '#c026d3', '#db2777', '#e11d48', '#dc2626', '#ea580c', '#d97706', '#65a30d', '#16a34a', '#0d9488', '#475569', '#111111' ];

const POPUP_STYLES: Record< string, string > = {
	slider: __( 'One by one', 'ux-studio' ),
	feed: __( 'Scrolling list', 'ux-studio' ),
};

const ASPECTS: Record< string, string > = {
	square: __( 'Square', 'ux-studio' ),
	portrait: __( 'Portrait 4:5', 'ux-studio' ),
	original: __( 'Original', 'ux-studio' ),
};

const SORTS: Record< string, string > = {
	newest: __( 'Newest first', 'ux-studio' ),
	oldest: __( 'Oldest first', 'ux-studio' ),
	likes: __( 'Most liked', 'ux-studio' ),
	comments: __( 'Most commented', 'ux-studio' ),
	random: __( 'Random', 'ux-studio' ),
};

const CLICKS: Record< string, string > = {
	popup: __( 'Open a popup', 'ux-studio' ),
	new_tab: __( 'Original post in a new tab', 'ux-studio' ),
	same_tab: __( 'Original post in the same tab', 'ux-studio' ),
	none: __( 'Nothing', 'ux-studio' ),
};

const COLUMN_MODES: Record< string, string > = {
	auto: __( 'Automatic by available width', 'ux-studio' ),
	manual: __( 'Set by hand', 'ux-studio' ),
};

const SCROLL_BY: Record< string, string > = {
	item: __( 'One post', 'ux-studio' ),
	page: __( 'Whole page', 'ux-studio' ),
};

const DATE_STYLES: Record< string, string > = {
	relative: __( '"3 days ago" for the last week', 'ux-studio' ),
	absolute: __( 'Always the full date', 'ux-studio' ),
};

const LANGUAGES: Record< string, string > = {
	auto: __( 'Same as the page', 'ux-studio' ),
	cs_CZ: 'Čeština',
	en_US: 'English',
};

const FONTS: Record< string, string > = {
	inherit: __( 'Like the page', 'ux-studio' ),
	system: __( 'System sans-serif', 'ux-studio' ),
	serif: __( 'Serif', 'ux-studio' ),
	rounded: __( 'Rounded', 'ux-studio' ),
	mono: __( 'Monospace', 'ux-studio' ),
	custom: __( 'Other font of the site', 'ux-studio' ),
};

const MEDIA_TYPES: Record< string, string > = {
	IMAGE: __( 'Photos', 'ux-studio' ),
	VIDEO: __( 'Videos and reels', 'ux-studio' ),
	CAROUSEL_ALBUM: __( 'Albums', 'ux-studio' ),
};

const TABS: Record< string, string > = {
	none: __( 'None', 'ux-studio' ),
	sources: __( 'By source', 'ux-studio' ),
	views: __( 'Posts and photos', 'ux-studio' ),
};

type ColorKey = keyof typeof NO_COLORS;

const COLOR_GROUPS: [ string, [ ColorKey, string ][] ][] = [
	[ __( 'Background', 'ux-studio' ), [ [ 'c_bg', __( 'Feed background', 'ux-studio' ) ] ] ],
	[
		__( 'Header', 'ux-studio' ),
		[
			[ 'c_text', __( 'Text', 'ux-studio' ) ],
			[ 'c_button', __( 'Button', 'ux-studio' ) ],
			[ 'c_button_text', __( 'Text on button', 'ux-studio' ) ],
		],
	],
	[
		__( 'Post', 'ux-studio' ),
		[
			[ 'c_card', __( 'Card background', 'ux-studio' ) ],
			[ 'c_card_text', __( 'Card text', 'ux-studio' ) ],
			[ 'c_muted', __( 'Date and notes', 'ux-studio' ) ],
			[ 'c_border', __( 'Card border', 'ux-studio' ) ],
			[ 'c_overlay', __( 'Shade on hover', 'ux-studio' ) ],
		],
	],
	[
		__( 'Popup', 'ux-studio' ),
		[
			[ 'c_popup_bg', __( 'Popup background', 'ux-studio' ) ],
			[ 'c_popup_text', __( 'Popup text', 'ux-studio' ) ],
		],
	],
	[
		__( 'Arrows', 'ux-studio' ),
		[
			[ 'c_arrow_bg', __( 'Arrow background', 'ux-studio' ) ],
			[ 'c_arrow', __( 'Arrow', 'ux-studio' ) ],
		],
	],
];

type Section = 'content' | 'layout' | 'theme' | 'settings';
type Device = 'desktop' | 'tablet' | 'mobile';
type Setter = < K extends keyof FeedConfig >( key: K, value: FeedConfig[ K ] ) => void;

interface PreviewData {
	html: string;
	sample: boolean;
	can_script: boolean;
}

const DEVICE_WIDTH: Record< Device, number > = { desktop: 1200, tablet: 820, mobile: 390 };

function useDebounced< T >( value: T, delay: number ): T {
	const [ debounced, setDebounced ] = useState( value );
	useEffect( () => {
		const timer = window.setTimeout( () => setDebounced( value ), delay );
		return () => window.clearTimeout( timer );
	}, [ value, delay ] );
	return debounced;
}

/** The server-rendered feed in a frame of the chosen device width, scaled to fit. */
function Preview( { data, busy, error, device }: { data?: PreviewData; busy: boolean; error: Error | null; device: Device } ): JSX.Element {
	const box = useRef< HTMLDivElement >( null );
	const [ size, setSize ] = useState( { width: 0, height: 0 } );

	useEffect( () => {
		const element = box.current;
		if ( ! element ) {
			return undefined;
		}
		const observer = new ResizeObserver( () => setSize( { width: element.clientWidth, height: element.clientHeight } ) );
		observer.observe( element );
		return () => observer.disconnect();
	}, [] );

	const width = DEVICE_WIDTH[ device ];
	const scale = size.width ? Math.min( 1, size.width / width ) : 1;

	return (
		<div className="uxs-igb__preview">
			{ data?.sample ? <p className="uxs-form__help">{ __( 'Sample posts are shown until a source is connected.', 'ux-studio' ) }</p> : null }
			{ error ? <p className="uxs-form__help">{ error.message }</p> : null }
			<div className="uxs-igb__stage" ref={ box }>
				{ busy ? <LoaderCircle className="uxs-igb__busy" size={ 18 } aria-label={ __( 'Loading…', 'ux-studio' ) } /> : null }
				{ data ? (
					<iframe
						title={ __( 'Feed preview', 'ux-studio' ) }
						sandbox="allow-scripts allow-popups allow-popups-to-escape-sandbox"
						srcDoc={ data.html }
						style={ {
							width,
							height: size.height / scale,
							transform: `scale(${ scale })`,
							left: Math.max( 0, ( size.width - width * scale ) / 2 ),
						} }
					/>
				) : null }
			</div>
		</div>
	);
}

function Group( { title, children }: { title: string; children: ReactNode } ): JSX.Element {
	return (
		<section className="uxs-igb__group">
			<h3>{ title }</h3>
			{ children }
		</section>
	);
}

function Tiles( {
	label,
	kind,
	options,
	value,
	accent,
	onChange,
}: {
	label: string;
	kind: 'layout' | 'post' | 'header' | 'scheme' | 'popup';
	options: Record< string, string >;
	value: string;
	accent?: string;
	onChange: ( value: string ) => void;
} ): JSX.Element {
	return (
		<fieldset className="uxs-igb__field">
			<legend className="screen-reader-text">{ label }</legend>
			<div className="uxs-igb__tiles">
				{ Object.entries( options ).map( ( [ key, name ] ) => (
					<button type="button" key={ key } aria-pressed={ value === key } onClick={ () => onChange( key ) }>
						<span className={ `uxs-igb__thumb uxs-igb__thumb--${ kind } is-${ key }` } style={ accent ? ( { '--igb-accent': accent } as React.CSSProperties ) : undefined } aria-hidden="true">
							<i /><i /><i /><i /><i /><i />
						</span>
						<span>{ name }</span>
					</button>
				) ) }
			</div>
		</fieldset>
	);
}

function Toggle( { label, on, onChange }: { label: string; on: boolean; onChange: ( on: boolean ) => void } ): JSX.Element {
	return (
		<div className="uxs-igb__toggle">
			<span>{ label }</span>
			<button type="button" className={ `uxs-switch${ on ? ' is-on' : '' }` } aria-pressed={ on } aria-label={ label } onClick={ () => onChange( ! on ) } />
		</div>
	);
}

function Choice( { label, options, value, help, onChange }: { label: string; options: Record< string, string >; value: string; help?: string; onChange: ( value: string ) => void } ): JSX.Element {
	return (
		<label className="uxs-igb__field">
			<span>{ label }</span>
			<select value={ value } onChange={ ( e ) => onChange( e.target.value ) }>
				{ Object.entries( options ).map( ( [ key, name ] ) => (
					<option key={ key } value={ key }>{ name }</option>
				) ) }
			</select>
			{ help ? <small>{ help }</small> : null }
		</label>
	);
}

function Range( { label, value, min, max, onChange }: { label: string; value: number; min: number; max: number; onChange: ( value: number ) => void } ): JSX.Element {
	return (
		<label className="uxs-igb__field">
			<span>{ label }<output>{ value }</output></span>
			<input type="range" min={ min } max={ max } value={ value } onChange={ ( e ) => onChange( Number( e.target.value ) ) } />
		</label>
	);
}

function Text( { label, value, placeholder, help, onChange }: { label: string; value: string; placeholder?: string; help?: string; onChange: ( value: string ) => void } ): JSX.Element {
	return (
		<label className="uxs-igb__field">
			<span>{ label }</span>
			<input type="text" value={ value } placeholder={ placeholder } onChange={ ( e ) => onChange( e.target.value ) } />
			{ help ? <small>{ help }</small> : null }
		</label>
	);
}

/** One colour override; empty means the colour of the chosen scheme. */
function Color( { label, value, onChange }: { label: string; value: string; onChange: ( value: string ) => void } ): JSX.Element {
	return (
		<div className="uxs-igb__color">
			<span>{ label }</span>
			{ value ? (
				<button type="button" className="uxs-igb__reset" aria-label={ `${ __( 'Automatic', 'ux-studio' ) }: ${ label }` } title={ __( 'Automatic', 'ux-studio' ) } onClick={ () => onChange( '' ) }>
					<RotateCcw size={ 13 } />
				</button>
			) : (
				<small>{ __( 'Automatic', 'ux-studio' ) }</small>
			) }
			<input type="color" className={ value ? '' : 'is-auto' } aria-label={ label } value={ value || '#808081' } onChange={ ( e ) => onChange( e.target.value ) } />
		</div>
	);
}

function ContentPanel( { config, set }: { config: FeedConfig; set: Setter } ): JSX.Element {
	const { data: sources = [] } = useSources();
	const chosen = config.sources.split( ',' ).filter( Boolean );
	// A bare network name stands for every source of that network.
	const isOn = ( source: Source ): boolean => ! chosen.length || chosen.includes( source.key ) || chosen.includes( source.network );
	const toggleSource = ( key: string, on: boolean ): void => {
		const next = sources.filter( ( s ) => ( s.key === key ? on : isOn( s ) ) ).map( ( s ) => s.key );
		if ( next.length ) {
			// Everything ticked is stored as "all", so a source added later joins the feed.
			set( 'sources', next.length === sources.length ? '' : next.join( ',' ) );
		}
	};

	const types = config.media_types.split( ',' ).filter( Boolean );
	const toggleType = ( type: string, on: boolean ): void => {
		const next = on ? [ ...types, type ] : types.filter( ( t ) => t !== type );
		// An empty list means "everything", so the last type cannot be turned off.
		if ( next.length ) {
			set( 'media_types', next.join( ',' ) );
		}
	};

	return (
		<>
			<Group title={ __( 'Sources', 'ux-studio' ) }>
				{ sources.map( ( source ) => (
					<Toggle key={ source.key } label={ `${ NETWORKS[ source.network ] } · ${ source.label }` } on={ isOn( source ) } onChange={ ( on ) => toggleSource( source.key, on ) } />
				) ) }
				{ ! sources.length ? <small>{ __( 'Nothing is connected yet. The preview shows sample posts.', 'ux-studio' ) }</small> : null }
				<AddSource />
				<small>{ __( 'Single posts can be hidden on the Media tab.', 'ux-studio' ) }</small>
			</Group>
			<Group title={ __( 'Filters', 'ux-studio' ) }>
				{ Object.entries( MEDIA_TYPES ).map( ( [ key, label ] ) => (
					<Toggle key={ key } label={ label } on={ types.includes( key ) } onChange={ ( on ) => toggleType( key, on ) } />
				) ) }
				<Text label={ __( 'Include hashtags', 'ux-studio' ) } value={ config.include_hashtags } help={ __( 'Separated by commas, without #. Empty means no filter.', 'ux-studio' ) } onChange={ ( v ) => set( 'include_hashtags', v ) } />
				<Text label={ __( 'Exclude hashtags', 'ux-studio' ) } value={ config.exclude_hashtags } help={ __( 'Separated by commas, without #.', 'ux-studio' ) } onChange={ ( v ) => set( 'exclude_hashtags', v ) } />
			</Group>
		</>
	);
}

function LayoutPanel( { config, set }: { config: FeedConfig; set: Setter } ): JSX.Element {
	const hasHeader = config.header !== 'none';
	return (
		<>
			<Group title={ __( 'Layout', 'ux-studio' ) }>
				<Tiles label={ __( 'Layout', 'ux-studio' ) } kind="layout" options={ THEMES } value={ config.theme } onChange={ ( v ) => set( 'theme', v ) } />
			</Group>
			<Group title={ __( 'Header', 'ux-studio' ) }>
				<Toggle label={ __( 'Show header', 'ux-studio' ) } on={ hasHeader } onChange={ ( on ) => set( 'header', on ? 'profile' : 'none' ) } />
				{ hasHeader ? (
					<Tiles label={ __( 'Header', 'ux-studio' ) } kind="header" options={ HEADERS } value={ config.header } onChange={ ( v ) => set( 'header', v ) } />
				) : null }
				{ hasHeader && config.header !== 'title' ? <small>{ __( 'With several sources the header shows the first one.', 'ux-studio' ) }</small> : null }
				{ config.header === 'title' || config.header === 'centered' ? (
					<Text
						label={ __( 'Heading text', 'ux-studio' ) }
						value={ config.header_title }
						placeholder={ config.header === 'title' ? __( 'Latest posts', 'ux-studio' ) : '' }
						onChange={ ( v ) => set( 'header_title', v ) }
					/>
				) : null }
				<Toggle label={ __( 'Show follow button', 'ux-studio' ) } on={ config.show_follow } onChange={ ( v ) => set( 'show_follow', v ) } />
				{ config.show_follow ? (
					<Text label={ __( 'Button text', 'ux-studio' ) } value={ config.follow_text } placeholder={ __( 'Follow', 'ux-studio' ) } onChange={ ( v ) => set( 'follow_text', v ) } />
				) : null }
			</Group>
			<Group title={ __( 'Post style', 'ux-studio' ) }>
				<Tiles label={ __( 'Post style', 'ux-studio' ) } kind="post" options={ POST_STYLES } value={ config.post_style } onChange={ ( v ) => set( 'post_style', v ) } />
			</Group>
			<Group title={ __( 'Tabs', 'ux-studio' ) }>
				<Choice label={ __( 'Switches above the posts', 'ux-studio' ) } options={ TABS } value={ config.tabs } onChange={ ( v ) => set( 'tabs', v ) } />
			</Group>
			<Group title={ __( 'Popup style', 'ux-studio' ) }>
				<Tiles label={ __( 'Popup style', 'ux-studio' ) } kind="popup" options={ POPUP_STYLES } value={ config.popup_style } onChange={ ( v ) => set( 'popup_style', v ) } />
				{ config.click !== 'popup' ? <small>{ __( 'Used when a click on a post opens the popup.', 'ux-studio' ) }</small> : null }
			</Group>
		</>
	);
}

function ThemePanel( { config, set, replace }: { config: FeedConfig; set: Setter; replace: ( patch: Partial< FeedConfig > ) => void } ): JSX.Element {
	// The config as it was when the detailed editor opened, for "Cancel".
	const [ before, setBefore ] = useState< FeedConfig | null >( null );

	if ( before ) {
		return (
			<>
				<div className="uxs-igb__subbar">
					<button
						type="button"
						className="button"
						onClick={ () => {
							replace( before );
							setBefore( null );
						} }
					>
						{ __( 'Cancel', 'ux-studio' ) }
					</button>
					<button type="button" className="button button-primary" onClick={ () => setBefore( null ) }>
						{ __( 'Done', 'ux-studio' ) }
					</button>
				</div>
				{ COLOR_GROUPS.map( ( [ title, colors ] ) => (
					<Group key={ title } title={ title }>
						{ colors.map( ( [ key, label ] ) => (
							<Color key={ key } label={ label } value={ config[ key ] } onChange={ ( v ) => set( key, v ) } />
						) ) }
					</Group>
				) ) }
				<Group title={ __( 'Font', 'ux-studio' ) }>
					<Choice label={ __( 'Font family', 'ux-studio' ) } options={ FONTS } value={ config.font } onChange={ ( v ) => set( 'font', v ) } />
					{ config.font === 'custom' ? (
						<Text label={ __( 'Font name', 'ux-studio' ) } value={ config.font_custom } placeholder="Poppins" help={ __( 'The font must already be loaded by the site.', 'ux-studio' ) } onChange={ ( v ) => set( 'font_custom', v ) } />
					) : null }
					<Range label={ __( 'Text size (px, 0 = like the page)', 'ux-studio' ) } value={ config.font_size } min={ 0 } max={ 22 } onChange={ ( v ) => set( 'font_size', v ) } />
				</Group>
			</>
		);
	}

	return (
		<>
			<Group title={ __( 'Colour scheme', 'ux-studio' ) }>
				<Tiles
					label={ __( 'Colour scheme', 'ux-studio' ) }
					kind="scheme"
					options={ SCHEMES }
					value={ config.color_scheme }
					accent={ config.accent }
					// A new scheme starts from its own colours.
					onChange={ ( v ) => replace( { ...NO_COLORS, color_scheme: v } ) }
				/>
			</Group>
			<Group title={ __( 'Accent colour', 'ux-studio' ) }>
				<div className="uxs-igb__swatches">
					{ ACCENTS.map( ( color ) => (
						<button type="button" key={ color } style={ { background: color } } aria-pressed={ config.accent === color } aria-label={ color } onClick={ () => set( 'accent', color ) } />
					) ) }
					<label className={ ACCENTS.includes( config.accent ) ? '' : 'is-active' } style={ ACCENTS.includes( config.accent ) ? undefined : { background: config.accent } } title={ __( 'Own colour', 'ux-studio' ) }>
						<Pipette size={ 14 } />
						<input type="color" aria-label={ __( 'Own colour', 'ux-studio' ) } value={ config.accent } onChange={ ( e ) => set( 'accent', e.target.value ) } />
					</label>
				</div>
			</Group>
			<button type="button" className="button uxs-igb__customize" onClick={ () => setBefore( config ) }>
				<Palette size={ 14 } /> { __( 'Customize colours and font', 'ux-studio' ) }
			</button>
		</>
	);
}

function SettingsPanel( { config, set, canScript }: { config: FeedConfig; set: Setter; canScript: boolean } ): JSX.Element {
	const isTrack = [ 'carousel', 'showcase', 'slider' ].includes( config.theme );
	const style = config.post_style;
	const hasBody = [ 'card', 'caption', 'post', 'video' ].includes( style );

	return (
		<>
			<Group title={ __( 'Size and grid', 'ux-studio' ) }>
				<label className="uxs-igb__field">
					<span>{ __( 'Maximum width (px)', 'ux-studio' ) }</span>
					<input type="number" min={ 0 } step={ 20 } value={ config.max_width } onChange={ ( e ) => set( 'max_width', Number( e.target.value ) ) } />
					<small>{ __( '0 uses the full width of the place where the feed is.', 'ux-studio' ) }</small>
				</label>
				{ ! [ 'slider', 'list', 'single' ].includes( config.theme ) ? (
					<>
						<Choice label={ __( 'Columns', 'ux-studio' ) } options={ COLUMN_MODES } value={ config.cols_mode } onChange={ ( v ) => set( 'cols_mode', v ) } />
						{ config.cols_mode === 'manual' ? (
							<>
								<Range label={ __( 'Columns (desktop)', 'ux-studio' ) } value={ config.cols_desktop } min={ 1 } max={ 8 } onChange={ ( v ) => set( 'cols_desktop', v ) } />
								<Range label={ __( 'Columns (tablet)', 'ux-studio' ) } value={ config.cols_tablet } min={ 1 } max={ 6 } onChange={ ( v ) => set( 'cols_tablet', v ) } />
								<Range label={ __( 'Columns (phone)', 'ux-studio' ) } value={ config.cols_mobile } min={ 1 } max={ 3 } onChange={ ( v ) => set( 'cols_mobile', v ) } />
							</>
						) : null }
					</>
				) : null }
				{ ! isTrack ? <Range label={ __( 'Height with its own scrolling (px, 0 = off)', 'ux-studio' ) } value={ config.height } min={ 0 } max={ 1200 } onChange={ ( v ) => set( 'height', v ) } /> : null }
				<Choice label={ __( 'Picture shape', 'ux-studio' ) } options={ ASPECTS } value={ config.aspect } onChange={ ( v ) => set( 'aspect', v ) } />
				<Range label={ __( 'Gap (px)', 'ux-studio' ) } value={ config.gap_px } min={ 0 } max={ 48 } onChange={ ( v ) => set( 'gap_px', v ) } />
				<Range label={ __( 'Rounded corners (px)', 'ux-studio' ) } value={ config.radius } min={ 0 } max={ 32 } onChange={ ( v ) => set( 'radius', v ) } />
			</Group>

			{ isTrack ? (
				<Group title={ __( 'Carousel navigation', 'ux-studio' ) }>
					<Toggle label={ __( 'Arrows', 'ux-studio' ) } on={ config.arrows } onChange={ ( v ) => set( 'arrows', v ) } />
					<Toggle label={ __( 'Dots', 'ux-studio' ) } on={ config.dots } onChange={ ( v ) => set( 'dots', v ) } />
					<Toggle label={ __( 'Start again at the end', 'ux-studio' ) } on={ config.loop } onChange={ ( v ) => set( 'loop', v ) } />
					<Choice label={ __( 'Arrows move by', 'ux-studio' ) } options={ SCROLL_BY } value={ config.scroll_by } onChange={ ( v ) => set( 'scroll_by', v ) } />
					<Range label={ __( 'Move automatically every (seconds, 0 = off)', 'ux-studio' ) } value={ config.autoplay } min={ 0 } max={ 15 } onChange={ ( v ) => set( 'autoplay', v ) } />
				</Group>
			) : null }

			<Group title={ __( 'Content', 'ux-studio' ) }>
				<Choice label={ __( 'Order', 'ux-studio' ) } options={ SORTS } value={ config.sort } onChange={ ( v ) => set( 'sort', v ) } />
				<Range label={ __( 'Number of posts', 'ux-studio' ) } value={ config.item_limit } min={ 1 } max={ 60 } onChange={ ( v ) => set( 'item_limit', v ) } />
				{ ! isTrack ? <Toggle label={ __( '"Load more" button', 'ux-studio' ) } on={ config.load_more } onChange={ ( v ) => set( 'load_more', v ) } /> : null }
				<Choice label={ __( 'Language', 'ux-studio' ) } options={ LANGUAGES } value={ config.language } help={ __( 'A language must be installed on the site to take effect.', 'ux-studio' ) } onChange={ ( v ) => set( 'language', v ) } />
				<Choice label={ __( 'Dates', 'ux-studio' ) } options={ DATE_STYLES } value={ config.date_style } onChange={ ( v ) => set( 'date_style', v ) } />
			</Group>

			<Group title={ __( 'Shown on each post', 'ux-studio' ) }>
				{ style === 'video' ? (
					<>
						<Toggle label={ __( 'Title', 'ux-studio' ) } on={ config.show_title } onChange={ ( v ) => set( 'show_title', v ) } />
						<Toggle label={ __( 'Views', 'ux-studio' ) } on={ config.show_views } onChange={ ( v ) => set( 'show_views', v ) } />
					</>
				) : null }
				{ style === 'card' || style === 'post' ? (
					<>
						<Toggle label={ __( 'Account name and picture', 'ux-studio' ) } on={ config.show_user } onChange={ ( v ) => set( 'show_user', v ) } />
						<Toggle label={ __( 'Instagram icon', 'ux-studio' ) } on={ config.show_icon } onChange={ ( v ) => set( 'show_icon', v ) } />
					</>
				) : null }
				{ hasBody || style === 'user' ? <Toggle label={ __( 'Date', 'ux-studio' ) } on={ config.show_date } onChange={ ( v ) => set( 'show_date', v ) } /> : null }
				{ style !== 'clean' ? (
					<>
						<Toggle label={ __( 'Likes', 'ux-studio' ) } on={ config.show_likes } onChange={ ( v ) => set( 'show_likes', v ) } />
						<Toggle label={ __( 'Comments', 'ux-studio' ) } on={ config.show_comments } onChange={ ( v ) => set( 'show_comments', v ) } />
					</>
				) : (
					<small>{ __( 'This post style shows only the picture.', 'ux-studio' ) }</small>
				) }
				{ hasBody ? <Toggle label={ __( 'Share button', 'ux-studio' ) } on={ config.show_share } onChange={ ( v ) => set( 'show_share', v ) } /> : null }
				{ hasBody || style === 'overlay' ? <Toggle label={ __( 'Caption', 'ux-studio' ) } on={ config.show_caption } onChange={ ( v ) => set( 'show_caption', v ) } /> : null }
				{ ( hasBody || style === 'overlay' ) && config.show_caption ? (
					<Range label={ __( 'Caption length (characters)', 'ux-studio' ) } value={ config.caption_length } min={ 20 } max={ 500 } onChange={ ( v ) => set( 'caption_length', v ) } />
				) : null }
			</Group>

			<Group title={ __( 'Behaviour', 'ux-studio' ) }>
				<Choice label={ __( 'Click on a post', 'ux-studio' ) } options={ CLICKS } value={ config.click } onChange={ ( v ) => set( 'click', v ) } />
				{ config.click === 'popup' ? (
					<>
						<Toggle label={ __( 'Popup: account', 'ux-studio' ) } on={ config.popup_user } onChange={ ( v ) => set( 'popup_user', v ) } />
						<Toggle label={ __( 'Popup: caption', 'ux-studio' ) } on={ config.popup_caption } onChange={ ( v ) => set( 'popup_caption', v ) } />
						<Toggle label={ __( 'Popup: likes and comments', 'ux-studio' ) } on={ config.popup_stats } onChange={ ( v ) => set( 'popup_stats', v ) } />
						<Toggle label={ __( 'Popup: date', 'ux-studio' ) } on={ config.popup_date } onChange={ ( v ) => set( 'popup_date', v ) } />
						<Toggle label={ __( 'Popup: "View on Instagram"', 'ux-studio' ) } on={ config.show_action } onChange={ ( v ) => set( 'show_action', v ) } />
						<Toggle label={ __( 'Play videos automatically', 'ux-studio' ) } on={ config.video_autoplay } onChange={ ( v ) => set( 'video_autoplay', v ) } />
					</>
				) : null }
			</Group>

			<Group title={ __( 'Measurement', 'ux-studio' ) }>
				<Toggle label={ __( 'Google Analytics events', 'ux-studio' ) } on={ config.analytics } onChange={ ( v ) => set( 'analytics', v ) } />
				<small>{ __( 'Clicks in the feed are sent only when the site already runs Google Analytics or Tag Manager.', 'ux-studio' ) }</small>
			</Group>

			<Group title={ __( 'Advanced', 'ux-studio' ) }>
				<label className="uxs-igb__field">
					<span>{ __( 'Custom CSS (declarations for the feed wrapper)', 'ux-studio' ) }</span>
					<textarea rows={ 3 } className="code" placeholder="padding: 24px; background: #fafafa;" value={ config.custom_css } onChange={ ( e ) => set( 'custom_css', e.target.value ) } />
				</label>
				<label className="uxs-igb__field">
					<span>{ __( 'Custom JavaScript', 'ux-studio' ) }</span>
					<textarea rows={ 4 } className="code" placeholder="feed.classList.add( 'my-feed' );" value={ config.custom_js } disabled={ ! canScript } onChange={ ( e ) => set( 'custom_js', e.target.value ) } />
					<small>
						{ canScript
							? __( 'Runs on the page with the feed; "feed" is its wrapper element.', 'ux-studio' )
							: __( 'Only a user allowed to add scripts (unfiltered HTML) can change this.', 'ux-studio' ) }
					</small>
				</label>
			</Group>
		</>
	);
}

export function FeedBuilder( {
	feedId,
	initialName,
	initialConfig,
	onSubmit,
	onCancel,
	pending,
	error,
}: {
	feedId: number | null;
	initialName: string;
	initialConfig: FeedConfig;
	onSubmit: ( name: string, config: FeedConfig ) => void;
	onCancel: () => void;
	pending: boolean;
	error: Error | null;
} ): JSX.Element {
	const [ name, setName ] = useState( initialName );
	const [ config, setConfig ] = useState< FeedConfig >( initialConfig );
	const [ section, setSection ] = useState< Section >( 'layout' );
	// A new feed starts from a template.
	const [ picking, setPicking ] = useState( feedId === null );
	const [ template, setTemplate ] = useState( '' );
	const sources = useSources();
	const useTemplate = ( key: string ): void => {
		const chosen = TEMPLATES.find( ( t ) => t.key === key );
		if ( ! chosen ) {
			return;
		}
		const connected = chosen.network ? ( sources.data ?? [] ).some( ( s ) => s.network === chosen.network ) : true;
		setTemplate( key );
		// A template changes the look; own code and filters stay.
		setConfig( ( { custom_css, custom_js, include_hashtags, exclude_hashtags, analytics, language } ) => ( {
			...DEFAULT_CONFIG,
			...chosen.patch,
			custom_css,
			custom_js,
			include_hashtags,
			exclude_hashtags,
			analytics,
			language,
			sources: chosen.network ?? '',
		} ) );
		if ( ! connected ) {
			setSection( 'content' );
		}
	};
	const [ device, setDevice ] = useState< Device >( 'desktop' );

	const set: Setter = ( key, value ) => setConfig( ( c ) => ( { ...c, [ key ]: value } ) );
	const replace = ( patch: Partial< FeedConfig > ): void => setConfig( ( c ) => ( { ...c, ...patch } ) );

	const serialized = useDebounced( JSON.stringify( { config } ), 350 );
	const preview = useQuery( {
		queryKey: [ 'instagram-feed', 'preview', serialized ],
		queryFn: () => api< PreviewData >( 'instagram-feed/preview', { method: 'POST', body: serialized } ),
		placeholderData: keepPreviousData,
	} );

	// The editor covers the whole window; the page behind must not scroll.
	useEffect( () => {
		const previous = document.body.style.overflow;
		document.body.style.overflow = 'hidden';
		return () => {
			document.body.style.overflow = previous;
		};
	}, [] );

	const sections: [ Section, typeof Monitor, string ][] = [
		[ 'content', Images, __( 'Content', 'ux-studio' ) ],
		[ 'layout', LayoutGrid, __( 'Layout', 'ux-studio' ) ],
		[ 'theme', Palette, __( 'Appearance', 'ux-studio' ) ],
		[ 'settings', Settings, __( 'Settings', 'ux-studio' ) ],
	];
	const devices: [ Device, typeof Monitor, string ][] = [
		[ 'desktop', Monitor, __( 'Computer', 'ux-studio' ) ],
		[ 'tablet', Tablet, __( 'Tablet', 'ux-studio' ) ],
		[ 'mobile', Smartphone, __( 'Phone', 'ux-studio' ) ],
	];

	return (
		<div className="uxs-igb">
			<div className="uxs-igb__bar">
				<button type="button" className="button" onClick={ onCancel }>
					<ArrowLeft size={ 14 } /> { __( 'Feeds', 'ux-studio' ) }
				</button>
				<input type="text" value={ name } placeholder={ __( 'Feed name', 'ux-studio' ) } aria-label={ __( 'Feed name', 'ux-studio' ) } onChange={ ( e ) => setName( e.target.value ) } />
				{ feedId ? <code>[uxstudio_social id="{ feedId }"]</code> : null }
				<button type="button" className="button" aria-pressed={ picking } onClick={ () => setPicking( ! picking ) }>
					<LayoutTemplate size={ 14 } /> { __( 'Templates', 'ux-studio' ) }
				</button>
				{ error ? <span className="uxs-igb__error" role="alert">{ error.message }</span> : null }
				<span className="uxs-igb__devices">
					{ devices.map( ( [ key, Icon, label ] ) => (
						<button type="button" key={ key } aria-pressed={ device === key } aria-label={ label } title={ label } onClick={ () => setDevice( key ) }>
							<Icon size={ 16 } />
						</button>
					) ) }
				</span>
				<button type="button" className="button button-primary" disabled={ pending } onClick={ () => onSubmit( name, config ) }>
					{ __( 'Save feed', 'ux-studio' ) }
				</button>
			</div>

			{ picking ? (
				<div className="uxs-igb__body uxs-igb__body--picker">
					<TemplatePicker value={ template } onChange={ useTemplate } onDone={ () => setPicking( false ) } />
					<Preview data={ preview.data } busy={ preview.isFetching } error={ preview.error as Error | null } device={ device } />
				</div>
			) : (
			<div className="uxs-igb__body">
				<nav className="uxs-igb__rail">
					{ sections.map( ( [ key, Icon, label ] ) => (
						<button type="button" key={ key } aria-pressed={ section === key } onClick={ () => setSection( key ) }>
							<Icon size={ 20 } />
							<span>{ label }</span>
						</button>
					) ) }
				</nav>

				<div className="uxs-igb__panel" key={ section }>
					{ section === 'content' ? <ContentPanel config={ config } set={ set } /> : null }
					{ section === 'layout' ? <LayoutPanel config={ config } set={ set } /> : null }
					{ section === 'theme' ? <ThemePanel config={ config } set={ set } replace={ replace } /> : null }
					{ section === 'settings' ? <SettingsPanel config={ config } set={ set } canScript={ !! preview.data?.can_script } /> : null }
				</div>

				<Preview data={ preview.data } busy={ preview.isFetching } error={ preview.error as Error | null } device={ device } />
			</div>
			) }
		</div>
	);
}
