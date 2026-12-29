import { useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { ArrowLeft, LoaderCircle, Monitor, Smartphone, Tablet } from 'lucide-react';
import { api } from '../../app/api';
import './feed-builder.scss';

export interface FeedConfig {
	theme: string;
	post_style: string;
	header: string;
	header_title: string;
	color_scheme: string;
	accent: string;
	aspect: string;
	radius: number;
	gap_px: number;
	max_width: number;
	item_limit: number;
	cols_desktop: number;
	cols_tablet: number;
	cols_mobile: number;
	sort: string;
	click: string;
	link_target: string;
	load_more: boolean;
	arrows: boolean;
	autoplay: number;
	show_user: boolean;
	show_date: boolean;
	show_icon: boolean;
	show_likes: boolean;
	show_comments: boolean;
	show_caption: boolean;
	show_follow: boolean;
	follow_text: string;
	caption_length: number;
	custom_css: string;
	media_types: string;
	include_hashtags: string;
	exclude_hashtags: string;
}

export const DEFAULT_CONFIG: FeedConfig = {
	theme: 'carousel',
	post_style: 'card',
	header: 'profile',
	header_title: '',
	color_scheme: 'soft',
	accent: '#0095f6',
	aspect: 'portrait',
	radius: 12,
	gap_px: 16,
	max_width: 0,
	item_limit: 12,
	cols_desktop: 4,
	cols_tablet: 3,
	cols_mobile: 1,
	sort: 'newest',
	click: 'popup',
	link_target: '_blank',
	load_more: false,
	arrows: true,
	autoplay: 0,
	show_user: true,
	show_date: true,
	show_icon: true,
	show_likes: true,
	show_comments: true,
	show_caption: true,
	show_follow: true,
	follow_text: '',
	caption_length: 120,
	custom_css: '',
	media_types: 'IMAGE,VIDEO,CAROUSEL_ALBUM',
	include_hashtags: '',
	exclude_hashtags: '',
};

export const THEMES: Record< string, string > = {
	grid: __( 'Grid', 'ux-studio' ),
	masonry: __( 'Masonry', 'ux-studio' ),
	highlight: __( 'Highlight', 'ux-studio' ),
	carousel: __( 'Carousel', 'ux-studio' ),
	showcase: __( 'Two-row carousel', 'ux-studio' ),
	slider: __( 'Slider', 'ux-studio' ),
};

const POST_STYLES: Record< string, string > = {
	card: __( 'Card', 'ux-studio' ),
	caption: __( 'Text below', 'ux-studio' ),
	overlay: __( 'On hover', 'ux-studio' ),
	clean: __( 'Picture only', 'ux-studio' ),
};

const HEADERS: Record< string, string > = {
	profile: __( 'Profile', 'ux-studio' ),
	centered: __( 'Centred', 'ux-studio' ),
	title: __( 'Heading', 'ux-studio' ),
	none: __( 'No header', 'ux-studio' ),
};

const SCHEMES: Record< string, string > = {
	transparent: __( 'Like the page', 'ux-studio' ),
	light: __( 'Light', 'ux-studio' ),
	soft: __( 'Soft', 'ux-studio' ),
	outline: __( 'Outline', 'ux-studio' ),
	dark: __( 'Dark', 'ux-studio' ),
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
	new_tab: __( 'Instagram in a new tab', 'ux-studio' ),
	same_tab: __( 'Instagram in the same tab', 'ux-studio' ),
	none: __( 'Nothing', 'ux-studio' ),
};

const MEDIA_TYPES: Record< string, string > = {
	IMAGE: __( 'Photos', 'ux-studio' ),
	VIDEO: __( 'Videos and reels', 'ux-studio' ),
	CAROUSEL_ALBUM: __( 'Albums', 'ux-studio' ),
};

type Section = 'layout' | 'style' | 'content' | 'behaviour';
type Device = 'desktop' | 'tablet' | 'mobile';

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
function Preview( { config, device }: { config: FeedConfig; device: Device } ): JSX.Element {
	const box = useRef< HTMLDivElement >( null );
	const [ size, setSize ] = useState( { width: 0, height: 0 } );
	const serialized = useDebounced( JSON.stringify( { config } ), 350 );

	const { data, isFetching, error } = useQuery( {
		queryKey: [ 'instagram-feed', 'preview', serialized ],
		queryFn: () => api< { html: string; sample: boolean } >( 'instagram-feed/preview', { method: 'POST', body: serialized } ),
		placeholderData: keepPreviousData,
	} );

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
			{ data?.sample ? <p className="uxs-form__help">{ __( 'Sample posts are shown until the account is synced.', 'ux-studio' ) }</p> : null }
			{ error ? <p className="uxs-form__help">{ ( error as Error ).message }</p> : null }
			<div className="uxs-igb__stage" ref={ box }>
				{ isFetching ? <LoaderCircle className="uxs-igb__busy" size={ 18 } aria-label={ __( 'Loading…', 'ux-studio' ) } /> : null }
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

function Tiles( {
	label,
	kind,
	options,
	value,
	onChange,
}: {
	label: string;
	kind: 'layout' | 'post' | 'header' | 'scheme';
	options: Record< string, string >;
	value: string;
	onChange: ( value: string ) => void;
} ): JSX.Element {
	return (
		<fieldset className="uxs-igb__field">
			<legend>{ label }</legend>
			<div className="uxs-igb__tiles">
				{ Object.entries( options ).map( ( [ key, name ] ) => (
					<button type="button" key={ key } aria-pressed={ value === key } onClick={ () => onChange( key ) }>
						<span className={ `uxs-igb__thumb uxs-igb__thumb--${ kind } is-${ key }` } aria-hidden="true">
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

function Choice( { label, options, value, onChange }: { label: string; options: Record< string, string >; value: string; onChange: ( value: string ) => void } ): JSX.Element {
	return (
		<label className="uxs-igb__field">
			<span>{ label }</span>
			<select value={ value } onChange={ ( e ) => onChange( e.target.value ) }>
				{ Object.entries( options ).map( ( [ key, name ] ) => (
					<option key={ key } value={ key }>{ name }</option>
				) ) }
			</select>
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
	const [ device, setDevice ] = useState< Device >( 'desktop' );

	const set = < K extends keyof FeedConfig >( key: K, value: FeedConfig[ K ] ): void =>
		setConfig( ( c ) => ( { ...c, [ key ]: value } ) );

	const types = config.media_types.split( ',' ).filter( Boolean );
	const toggleType = ( type: string, on: boolean ): void => {
		const next = on ? [ ...types, type ] : types.filter( ( t ) => t !== type );
		// An empty list means "everything", so the last type cannot be turned off.
		if ( next.length ) {
			set( 'media_types', next.join( ',' ) );
		}
	};

	const isTrack = [ 'carousel', 'showcase', 'slider' ].includes( config.theme );
	const hasText = config.post_style !== 'clean';

	const sections: Record< Section, string > = {
		layout: __( 'Layout', 'ux-studio' ),
		style: __( 'Appearance', 'ux-studio' ),
		content: __( 'Content', 'ux-studio' ),
		behaviour: __( 'Behaviour', 'ux-studio' ),
	};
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
				{ feedId ? <code>[uxstudio_instagram id="{ feedId }"]</code> : null }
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
			{ error ? <p className="uxs-form__help">{ error.message }</p> : null }

			<div className="uxs-igb__body">
				<div className="uxs-igb__panel">
					<div className="uxs-igb__sections">
						{ ( Object.keys( sections ) as Section[] ).map( ( key ) => (
							<button type="button" key={ key } aria-pressed={ section === key } onClick={ () => setSection( key ) }>{ sections[ key ] }</button>
						) ) }
					</div>

					{ section === 'layout' ? (
						<>
							<Tiles label={ __( 'Layout', 'ux-studio' ) } kind="layout" options={ THEMES } value={ config.theme } onChange={ ( v ) => set( 'theme', v ) } />
							<Tiles label={ __( 'Post style', 'ux-studio' ) } kind="post" options={ POST_STYLES } value={ config.post_style } onChange={ ( v ) => set( 'post_style', v ) } />
							<Tiles label={ __( 'Header', 'ux-studio' ) } kind="header" options={ HEADERS } value={ config.header } onChange={ ( v ) => set( 'header', v ) } />
							{ config.header === 'title' ? (
								<Text label={ __( 'Heading text', 'ux-studio' ) } value={ config.header_title } placeholder={ __( 'Latest posts', 'ux-studio' ) } onChange={ ( v ) => set( 'header_title', v ) } />
							) : null }
							{ config.theme !== 'slider' ? (
								<>
									<Range label={ __( 'Columns (desktop)', 'ux-studio' ) } value={ config.cols_desktop } min={ 1 } max={ 8 } onChange={ ( v ) => set( 'cols_desktop', v ) } />
									<Range label={ __( 'Columns (tablet)', 'ux-studio' ) } value={ config.cols_tablet } min={ 1 } max={ 6 } onChange={ ( v ) => set( 'cols_tablet', v ) } />
									<Range label={ __( 'Columns (phone)', 'ux-studio' ) } value={ config.cols_mobile } min={ 1 } max={ 3 } onChange={ ( v ) => set( 'cols_mobile', v ) } />
								</>
							) : null }
						</>
					) : null }

					{ section === 'style' ? (
						<>
							<Tiles label={ __( 'Colour scheme', 'ux-studio' ) } kind="scheme" options={ SCHEMES } value={ config.color_scheme } onChange={ ( v ) => set( 'color_scheme', v ) } />
							<label className="uxs-igb__field">
								<span>{ __( 'Accent colour', 'ux-studio' ) }</span>
								<input type="color" value={ config.accent } onChange={ ( e ) => set( 'accent', e.target.value ) } />
							</label>
							<Choice label={ __( 'Picture shape', 'ux-studio' ) } options={ ASPECTS } value={ config.aspect } onChange={ ( v ) => set( 'aspect', v ) } />
							<Range label={ __( 'Gap (px)', 'ux-studio' ) } value={ config.gap_px } min={ 0 } max={ 48 } onChange={ ( v ) => set( 'gap_px', v ) } />
							<Range label={ __( 'Rounded corners (px)', 'ux-studio' ) } value={ config.radius } min={ 0 } max={ 32 } onChange={ ( v ) => set( 'radius', v ) } />
							<label className="uxs-igb__field">
								<span>{ __( 'Maximum width (px)', 'ux-studio' ) }</span>
								<input type="number" min={ 0 } step={ 20 } value={ config.max_width } onChange={ ( e ) => set( 'max_width', Number( e.target.value ) ) } />
								<small>{ __( '0 uses the full width of the place where the feed is.', 'ux-studio' ) }</small>
							</label>
							<label className="uxs-igb__field">
								<span>{ __( 'Custom CSS (declarations for the feed wrapper)', 'ux-studio' ) }</span>
								<textarea rows={ 3 } className="code" placeholder="padding: 24px; background: #fafafa;" value={ config.custom_css } onChange={ ( e ) => set( 'custom_css', e.target.value ) } />
							</label>
						</>
					) : null }

					{ section === 'content' ? (
						<>
							<Range label={ __( 'Number of posts', 'ux-studio' ) } value={ config.item_limit } min={ 1 } max={ 60 } onChange={ ( v ) => set( 'item_limit', v ) } />
							<Choice label={ __( 'Order', 'ux-studio' ) } options={ SORTS } value={ config.sort } onChange={ ( v ) => set( 'sort', v ) } />
							<fieldset className="uxs-igb__field">
								<legend>{ __( 'Media types', 'ux-studio' ) }</legend>
								{ Object.entries( MEDIA_TYPES ).map( ( [ key, label ] ) => (
									<Toggle key={ key } label={ label } on={ types.includes( key ) } onChange={ ( on ) => toggleType( key, on ) } />
								) ) }
							</fieldset>
							<Text label={ __( 'Include hashtags', 'ux-studio' ) } value={ config.include_hashtags } help={ __( 'Separated by commas, without #. Empty means no filter.', 'ux-studio' ) } onChange={ ( v ) => set( 'include_hashtags', v ) } />
							<Text label={ __( 'Exclude hashtags', 'ux-studio' ) } value={ config.exclude_hashtags } help={ __( 'Separated by commas, without #.', 'ux-studio' ) } onChange={ ( v ) => set( 'exclude_hashtags', v ) } />
							<fieldset className="uxs-igb__field">
								<legend>{ __( 'Shown on each post', 'ux-studio' ) }</legend>
								{ config.post_style === 'card' ? (
									<>
										<Toggle label={ __( 'Account name and picture', 'ux-studio' ) } on={ config.show_user } onChange={ ( v ) => set( 'show_user', v ) } />
										<Toggle label={ __( 'Instagram icon', 'ux-studio' ) } on={ config.show_icon } onChange={ ( v ) => set( 'show_icon', v ) } />
									</>
								) : null }
								{ config.post_style === 'card' || config.post_style === 'caption' ? (
									<Toggle label={ __( 'Date', 'ux-studio' ) } on={ config.show_date } onChange={ ( v ) => set( 'show_date', v ) } />
								) : null }
								{ hasText ? (
									<>
										<Toggle label={ __( 'Likes', 'ux-studio' ) } on={ config.show_likes } onChange={ ( v ) => set( 'show_likes', v ) } />
										<Toggle label={ __( 'Comments', 'ux-studio' ) } on={ config.show_comments } onChange={ ( v ) => set( 'show_comments', v ) } />
										<Toggle label={ __( 'Caption', 'ux-studio' ) } on={ config.show_caption } onChange={ ( v ) => set( 'show_caption', v ) } />
									</>
								) : (
									<small>{ __( 'This post style shows only the picture.', 'ux-studio' ) }</small>
								) }
							</fieldset>
							{ hasText && config.show_caption ? (
								<Range label={ __( 'Caption length (characters)', 'ux-studio' ) } value={ config.caption_length } min={ 20 } max={ 500 } onChange={ ( v ) => set( 'caption_length', v ) } />
							) : null }
							<Toggle label={ __( 'Show follow button', 'ux-studio' ) } on={ config.show_follow } onChange={ ( v ) => set( 'show_follow', v ) } />
							{ config.show_follow ? (
								<Text label={ __( 'Button text', 'ux-studio' ) } value={ config.follow_text } placeholder={ __( 'Follow', 'ux-studio' ) } onChange={ ( v ) => set( 'follow_text', v ) } />
							) : null }
						</>
					) : null }

					{ section === 'behaviour' ? (
						<>
							<Choice label={ __( 'Click on a post', 'ux-studio' ) } options={ CLICKS } value={ config.click } onChange={ ( v ) => set( 'click', v ) } />
							{ isTrack ? (
								<>
									<Toggle label={ __( 'Arrows', 'ux-studio' ) } on={ config.arrows } onChange={ ( v ) => set( 'arrows', v ) } />
									<Range label={ __( 'Move automatically every (seconds, 0 = off)', 'ux-studio' ) } value={ config.autoplay } min={ 0 } max={ 15 } onChange={ ( v ) => set( 'autoplay', v ) } />
								</>
							) : (
								<Toggle label={ __( '"Load more" button', 'ux-studio' ) } on={ config.load_more } onChange={ ( v ) => set( 'load_more', v ) } />
							) }
						</>
					) : null }
				</div>

				<Preview config={ config } device={ device } />
			</div>
		</div>
	);
}
