/**
 * Indexing, canonical address, breadcrumbs, primary term.
 */
import { __, sprintf } from '@wordpress/i18n';
import type { TabProps } from '../Panel';
import { Check, Select, TextField } from '../ui';
import { useEngine } from '../useEngine';

const toChoice = ( value: boolean | null ): string => ( null === value ? '' : value ? '1' : '0' );
const fromChoice = ( value: string ): boolean | null => ( '' === value ? null : '1' === value );
const toNumber = ( value: string ): number | null => ( /^-?\d+$/.test( value.trim() ) ? Number( value ) : null );

export default function Advanced( { engine }: TabProps ): JSX.Element {
	const state = useEngine( engine );
	const { store, boot } = engine;
	const { values, snapshot } = state;
	const { robots } = values;
	const inherit: [ string, string ] = [ '', __( 'From the template', 'ux-studio' ) ];

	return (
		<>
			<Select label={ __( 'Show in search engines', 'ux-studio' ) } value={ toChoice( robots.index ) } onChange={ ( v ) => store.set( 'robots.index', fromChoice( v ) ) }
				options={ [ inherit, [ '1', __( 'Index', 'ux-studio' ) ], [ '0', __( 'Noindex', 'ux-studio' ) ] ] } />
			<Select label={ __( 'Follow links', 'ux-studio' ) } value={ toChoice( robots.follow ) } onChange={ ( v ) => store.set( 'robots.follow', fromChoice( v ) ) }
				options={ [ inherit, [ '1', __( 'Follow', 'ux-studio' ) ], [ '0', __( 'Nofollow', 'ux-studio' ) ] ] } />
			<Check label={ __( 'No cached copy (noarchive)', 'ux-studio' ) } checked={ robots.noarchive } onChange={ ( v ) => store.set( 'robots.noarchive', v ) } />
			<Check label={ __( 'Do not index images (noimageindex)', 'ux-studio' ) } checked={ robots.noimageindex } onChange={ ( v ) => store.set( 'robots.noimageindex', v ) } />
			<Check label={ __( 'No text snippet (nosnippet)', 'ux-studio' ) } checked={ robots.nosnippet } onChange={ ( v ) => store.set( 'robots.nosnippet', v ) } />
			<TextField label={ __( 'Longest snippet in characters (-1 is no limit)', 'ux-studio' ) } value={ String( robots.max_snippet ?? '' ) } onChange={ ( v ) => store.set( 'robots.max_snippet', toNumber( v ) ?? ( '-' === v ? v : null ) ) } />
			<TextField label={ __( 'Longest video preview in seconds (-1 is no limit)', 'ux-studio' ) } value={ String( robots.max_video_preview ?? '' ) } onChange={ ( v ) => store.set( 'robots.max_video_preview', toNumber( v ) ?? ( '-' === v ? v : null ) ) } />
			<Select label={ __( 'Image preview size', 'ux-studio' ) } value={ robots.max_image_preview ?? '' } onChange={ ( v ) => store.set( 'robots.max_image_preview', v ) }
				options={ [ inherit, [ 'none', __( 'None', 'ux-studio' ) ], [ 'standard', __( 'Standard', 'ux-studio' ) ], [ 'large', __( 'Large', 'ux-studio' ) ] ] } />
			<TextField label={ __( 'Canonical address', 'ux-studio' ) } value={ values.canonical } placeholder={ snapshot.url } onChange={ ( v ) => store.set( 'canonical', v.trim() ) } />
			{ 'post' === boot.type ? (
				<>
					<TextField label={ __( 'Title in breadcrumbs', 'ux-studio' ) } value={ values.breadcrumb } placeholder={ snapshot.title } onChange={ ( v ) => store.set( 'breadcrumb', v ) } />
					{ snapshot.terms.filter( ( g ) => g.hierarchical && g.items.length > 1 ).map( ( group ) => (
						<Select key={ group.taxonomy } label={ sprintf( /* translators: %s: taxonomy. */ __( 'Primary: %s', 'ux-studio' ), group.label ) }
							value={ String( values.primary[ group.taxonomy ] ?? '' ) }
							onChange={ ( v ) => store.set( `primary.${ group.taxonomy }`, v ? Number( v ) : null ) }
							options={ [ [ '', __( 'Automatic', 'ux-studio' ) ], ...group.items.map( ( item ): [ string, string ] => [ String( item.id ), item.name || `#${ item.id }` ] ) ] } />
					) ) }
					<Check label={ __( 'Pillar content (the main page of its topic)', 'ux-studio' ) } checked={ values.pillar } onChange={ ( v ) => store.set( 'pillar', v ) } />
					<Check label={ __( 'Keep the date of the last change when saving', 'ux-studio' ) } checked={ values.lock_modified } onChange={ ( v ) => store.set( 'lock_modified', v ) } />
					{ boot.features.news ? (
						// Unchecked removes the value instead of storing "false".
						<Check label={ __( 'Leave out of the news sitemap', 'ux-studio' ) } checked={ !! values.news?.exclude } onChange={ ( v ) => store.set( 'news.exclude', v ? true : null ) } />
					) : null }
				</>
			) : null }
		</>
	);
}
