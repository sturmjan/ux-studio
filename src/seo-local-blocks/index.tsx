/**
 * Editor side of the branch blocks. They are rendered by PHP, the editor only chooses the branch.
 */
import { registerBlockType, type BlockEditProps } from '@wordpress/blocks';
import { useBlockProps } from '@wordpress/block-editor';
import { TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Clock, Map, MapPin, Search } from 'lucide-react';

interface Attributes {
	id: number;
}

function register( name: string, title: string, icon: JSX.Element, choose: boolean ): void {
	registerBlockType< Attributes >( name, {
		apiVersion: 3,
		title,
		category: 'widgets',
		icon,
		attributes: { id: { type: 'number', default: 0 } },
		edit: function Edit( { attributes, setAttributes }: BlockEditProps< Attributes > ) {
			return (
				<div { ...useBlockProps() }>
					<p>
						<strong>{ title }</strong>
					</p>
					{ choose ? (
						<TextControl
							label={ __( 'Branch ID (empty = the first branch)', 'ux-studio' ) }
							type="number"
							value={ attributes.id ? String( attributes.id ) : '' }
							onChange={ ( value: string ) => setAttributes( { id: Math.max( 0, Number( value ) || 0 ) } ) }
						/>
					) : null }
				</div>
			);
		},
		save: () => null,
	} );
}

register( 'uxstudio/branch-address', __( 'Branch address', 'ux-studio' ), <MapPin />, true );
register( 'uxstudio/branch-map', __( 'Branch map', 'ux-studio' ), <Map />, true );
register( 'uxstudio/branch-hours', __( 'Branch opening hours', 'ux-studio' ), <Clock />, true );
register( 'uxstudio/branch-finder', __( 'Branch finder', 'ux-studio' ), <Search />, false );
