/**
 * Own texts and image for sharing, and why this image is used.
 */
import { Suspense } from 'react';
import { __ } from '@wordpress/i18n';
import type { ImageSource, SuggestField } from '../logic';
import type { TabProps } from '../Panel';
import { slots } from '../slots';
import { Check, FocalPicker, ImagePicker, Select, TextField } from '../ui';
import { useEngine } from '../useEngine';
import Suggest from './Suggest';

const reasons = (): Record< ImageSource, string > => ( {
	own: __( 'Used: the image chosen for this page.', 'ux-studio' ),
	featured: __( 'Used: the featured image, because no own image is chosen.', 'ux-studio' ),
	term: __( 'Used: the image of the category or tag.', 'ux-studio' ),
	template: __( 'Used: the image of the template of this content type.', 'ux-studio' ),
	default: __( 'Used: the default sharing image of the site.', 'ux-studio' ),
	content: __( 'Used: the first image of the content, because nothing else is set.', 'ux-studio' ),
	none: __( 'No image would be sent. Choose one, set a featured image or a default image of the site.', 'ux-studio' ),
} );

export default function SocialTab( { engine }: TabProps ): JSX.Element {
	const state = useEngine( engine );
	const { store, boot } = engine;
	const { values } = state;
	const { image } = state;
	const Share = slots.share;
	const text = ( path: SuggestField, label: string, value: string, shown: string, multiline = false ): JSX.Element => (
		<>
			<TextField label={ label } value={ value } placeholder={ shown } multiline={ multiline } variables
				onChange={ ( v ) => store.set( path, v ) } onUndo={ store.canUndo( path ) ? () => store.undo( path ) : undefined } />
			<Suggest engine={ engine } field={ path } />
		</>
	);

	return (
		<>
			{ text( 'og.title', __( 'Social title', 'ux-studio' ), values.og.title, state.ogTitle ) }
			{ text( 'og.description', __( 'Social description', 'ux-studio' ), values.og.description, state.ogDescription, true ) }
			<ImagePicker label={ __( 'Social image', 'ux-studio' ) } image={ state.ownImage } chosen={ values.og.image_id > 0 } onChange={ ( id ) => store.set( 'og.image_id', id || null ) } />
			<p><small>{ reasons()[ state.imageSource ] }</small></p>
			{ image ? <FocalPicker image={ image } focal={ values.og.focal } onChange={ ( focal ) => store.set( 'og.focal', focal ) } /> : null }

			<h3>X</h3>
			<Check label={ __( 'Same texts and image as above', 'ux-studio' ) } checked={ values.x.use_og } onChange={ ( v ) => store.set( 'x.use_og', v ) } />
			{ values.x.use_og ? null : (
				<>
					{ text( 'x.title', __( 'Title on X', 'ux-studio' ), values.x.title, state.xTitle ) }
					{ text( 'x.description', __( 'Description on X', 'ux-studio' ), values.x.description, state.xDescription, true ) }
					<ImagePicker label={ __( 'Image on X', 'ux-studio' ) } image={ engine.imageFor( values.x.image_id ) } chosen={ values.x.image_id > 0 } onChange={ ( id ) => store.set( 'x.image_id', id || null ) } />
				</>
			) }
			<Select
				label={ __( 'Card on X', 'ux-studio' ) }
				value={ values.x.card }
				onChange={ ( v ) => store.set( 'x.card', v ) }
				options={ [
					[ '', 'summary' === boot.twitterCard ? __( 'Site default (small image)', 'ux-studio' ) : __( 'Site default (large image)', 'ux-studio' ) ],
					[ 'summary_large_image', __( 'Large image', 'ux-studio' ) ],
					[ 'summary', __( 'Small image', 'ux-studio' ) ],
				] }
			/>
			{ boot.refresh ? (
				<>
					<h3>{ __( 'Social preview and search engines', 'ux-studio' ) }</h3>
					<p><small>{ boot.refresh.status }</small></p>
					{ boot.refresh.url ? (
						<>
							<p><a className="button" href={ boot.refresh.url }>{ __( 'Refresh social preview', 'ux-studio' ) }</a></p>
							<p><small>{ __( 'Save your changes first. Facebook and the search engines are told right away.', 'ux-studio' ) }</small></p>
						</>
					) : null }
					{ boot.refresh.linkedin ? (
						<p>
							<a href={ boot.refresh.linkedin } target="_blank" rel="noopener noreferrer">{ __( 'Open the LinkedIn Post Inspector', 'ux-studio' ) }</a>
							<small>{ __( 'LinkedIn has no automatic refresh. The inspector fetches the page again when you open it.', 'ux-studio' ) }</small>
						</p>
					) : null }
				</>
			) : null }
			{ Share && boot.features.share ? <Suspense fallback={ null }><Share shareRef={ `${ boot.type }:${ boot.id }` } /></Suspense> : null }
		</>
	);
}
