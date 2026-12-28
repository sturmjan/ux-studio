/**
 * Editor side of the related posts block (webpack entry `seo-related-block`, loaded only with the links part).
 * PHP renders it; the editor only chooses the number of posts and the heading.
 */
import { registerBlockType, type BlockEditProps } from '@wordpress/blocks';
import { useBlockProps } from '@wordpress/block-editor';
import { TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Newspaper } from 'lucide-react';

interface Attributes {
	count: number;
	title?: string;
}

registerBlockType< Attributes >( 'uxstudio/related', {
	apiVersion: 3,
	title: __( 'Related posts', 'ux-studio' ),
	description: __( 'Links to content on a similar topic.', 'ux-studio' ),
	category: 'widgets',
	icon: <Newspaper />,
	attributes: { count: { type: 'number', default: 5 }, title: { type: 'string', default: undefined } },
	edit: function Edit( { attributes, setAttributes }: BlockEditProps< Attributes > ) {
		return (
			<div { ...useBlockProps() }>
				<p>
					<strong>{ __( 'Related posts', 'ux-studio' ) }</strong>
				</p>
				<TextControl label={ __( 'Number of posts (1 to 8)', 'ux-studio' ) } type="number" value={ String( attributes.count ) } onChange={ ( v ) => setAttributes( { count: Math.max( 1, Math.min( 8, Number( v ) || 5 ) ) } ) } />
				<TextControl label={ __( 'Heading (empty = Related articles)', 'ux-studio' ) } value={ attributes.title ?? '' } onChange={ ( v ) => setAttributes( { title: v || undefined } ) } />
				<p>{ __( 'The list is filled in the background and shows on the published page.', 'ux-studio' ) }</p>
			</div>
		);
	},
	save: () => null,
} );
