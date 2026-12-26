/**
 * Tabs of the SEO page. A new tab = a file in this folder with a default export and one line here.
 */
import { lazy, type ComponentType, type LazyExoticComponent } from 'react';
import { __ } from '@wordpress/i18n';

export interface SeoTab {
	id: string;
	/** A function, so the text is translated when the page is drawn. */
	label: () => string;
	component: LazyExoticComponent< ComponentType >;
}

export const SEO_TABS: SeoTab[] = [
	{ id: 'overview', label: () => __( 'Overview', 'ux-studio' ), component: lazy( () => import( './Overview' ) ) },
	{ id: 'titles', label: () => __( 'Titles & meta', 'ux-studio' ), component: lazy( () => import( './Titles' ) ) },
	{ id: 'bulk-editor', label: () => __( 'Bulk editor', 'ux-studio' ), component: lazy( () => import( './BulkEditor' ) ) },
	{ id: 'editor', label: () => __( 'Editor panel', 'ux-studio' ), component: lazy( () => import( './EditorAccess' ) ) },
	{ id: 'social', label: () => __( 'Social', 'ux-studio' ), component: lazy( () => import( './Social' ) ) },
	{ id: 'identity', label: () => __( 'Site identity', 'ux-studio' ), component: lazy( () => import( './Identity' ) ) },
	{ id: 'verification', label: () => __( 'Verification', 'ux-studio' ), component: lazy( () => import( './Verification' ) ) },
	{ id: 'ai', label: () => __( 'AI & markdown', 'ux-studio' ), component: lazy( () => import( './AiMarkdown' ) ) },
];
