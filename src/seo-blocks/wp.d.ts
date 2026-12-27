/**
 * The few parts of the editor packages used here. They are provided by WordPress (webpack externals) and are not
 * installed, so their shapes are declared by hand.
 */
declare module '@wordpress/blocks' {
	export interface BlockEditProps< A > {
		attributes: A;
		setAttributes: ( next: Partial< A > ) => void;
		isSelected: boolean;
		clientId: string;
	}
	export function registerBlockType< A >(
		name: string,
		settings: {
			apiVersion: number;
			title: string;
			description?: string;
			category: string;
			icon?: import('react').ReactElement;
			attributes: Record< string, { type: string; default: unknown } >;
			edit: ( props: BlockEditProps< A > ) => import('react').ReactNode;
			save: ( props: { attributes: A } ) => import('react').ReactNode;
		}
	): void;
}

declare module '@wordpress/block-editor' {
	import type { ComponentType, ReactNode } from 'react';
	export const useBlockProps: {
		( props?: { className?: string } ): Record< string, unknown >;
		save( props?: { className?: string } ): Record< string, unknown >;
	};
	export const InspectorControls: ComponentType< { children: ReactNode } >;
	export const RichText: {
		( props: { tagName?: string; value: string; onChange: ( v: string ) => void; placeholder?: string; className?: string; allowedFormats?: string[] } ): JSX.Element;
		Content: ( props: { tagName?: string; value: string; className?: string } ) => JSX.Element;
	};
}

declare module '@wordpress/components' {
	import type { ComponentType, ReactNode } from 'react';
	export const PanelBody: ComponentType< { title?: string; children: ReactNode } >;
	export const TextControl: ComponentType< { label: string; value: string; type?: string; onChange: ( v: string ) => void } >;
	export const SelectControl: ComponentType< { label: string; value: string; options: { value: string; label: string }[]; onChange: ( v: string ) => void } >;
	export const ToggleControl: ComponentType< { label: string; checked: boolean; onChange: ( v: boolean ) => void } >;
	export const Button: ComponentType< { variant?: 'primary' | 'secondary' | 'tertiary' | 'link'; isDestructive?: boolean; onClick: () => void; children: ReactNode } >;
}

declare module '@wordpress/data' {
	export interface EditorBlock {
		name: string;
		attributes: Record< string, unknown >;
		innerBlocks: EditorBlock[];
	}
	export function useSelect< T >( map: ( select: ( store: string ) => { getBlocks(): EditorBlock[] } ) => T, deps: unknown[] ): T;
}
