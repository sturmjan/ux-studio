/**
 * Editor side of the branch blocks. They are rendered by PHP, the editor only chooses the branch.
 */
import { registerBlockType, type BlockEditProps } from '@wordpress/blocks';
import { useBlockProps } from '@wordpress/block-editor';
import { SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Clock, Map, MapPin, Search } from 'lucide-react';

interface Attributes {
	id: number;
}

/** Handed over by PHP with the script. */
const branches = (): { id: number; name: string }[] => ( window as unknown as { uxStudioBranches?: { id: number; name: string }[] } ).uxStudioBranches ?? [];

/** A stored branch that is gone stays visible as its number. */
function options( current: number ): { value: string; label: string }[] {
	const list = branches().map( ( b ) => ( { value: String( b.id ), label: b.name || `ID ${ b.id }` } ) );
	const missing = current && ! list.some( ( o ) => o.value === String( current ) );
	return [ { value: '0', label: __( 'The first branch', 'ux-studio' ) }, ...( missing ? [ { value: String( current ), label: `ID ${ current }` } ] : [] ), ...list ];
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
						<SelectControl
							label={ __( 'Branch', 'ux-studio' ) }
							value={ String( attributes.id || 0 ) }
							options={ options( attributes.id ) }
							onChange={ ( value: string ) => setAttributes( { id: Number( value ) || 0 } ) }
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
