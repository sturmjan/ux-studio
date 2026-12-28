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
	{ id: 'bulk', label: () => __( 'AI suggestions in bulk', 'ux-studio' ), component: lazy( () => import( './Bulk' ) ) },
	{ id: 'schema', label: () => __( 'Schema', 'ux-studio' ), component: lazy( () => import( './Schema' ) ) },
	{ id: 'social', label: () => __( 'Share images & networks', 'ux-studio' ), component: lazy( () => import( './ShareNetworks' ) ) },
	{ id: 'identity', label: () => __( 'Site identity', 'ux-studio' ), component: lazy( () => import( './Identity' ) ) },
	{ id: 'sitemaps', label: () => __( 'Sitemaps', 'ux-studio' ), component: lazy( () => import( './Sitemaps' ) ) },
	{ id: 'indexing', label: () => __( 'Indexing & URLs', 'ux-studio' ), component: lazy( () => import( './Indexing' ) ) },
	{ id: 'breadcrumbs', label: () => __( 'Breadcrumbs', 'ux-studio' ), component: lazy( () => import( './Breadcrumbs' ) ) },
	{ id: 'links', label: () => __( 'Links', 'ux-studio' ), component: lazy( () => import( './Links' ) ) },
	{ id: 'images', label: () => __( 'Images', 'ux-studio' ), component: lazy( () => import( './Images' ) ) },
	{ id: 'statistics', label: () => __( 'Statistics', 'ux-studio' ), component: lazy( () => import( './Statistics' ) ) },
	{ id: 'analysis', label: () => __( 'Analysis', 'ux-studio' ), component: lazy( () => import( './Analysis' ) ) },
	{ id: 'shop', label: () => __( 'Online shop', 'ux-studio' ), component: lazy( () => import( './Shop' ) ) },
	{ id: 'branches', label: () => __( 'Branches', 'ux-studio' ), component: lazy( () => import( './Branches' ) ) },
	{ id: 'news', label: () => __( 'News', 'ux-studio' ), component: lazy( () => import( './News' ) ) },
	{ id: 'video', label: () => __( 'Video', 'ux-studio' ), component: lazy( () => import( './Video' ) ) },
	{ id: 'ai', label: () => __( 'AI & markdown', 'ux-studio' ), component: lazy( () => import( './AiMarkdown' ) ) },
	{ id: 'editor', label: () => __( 'Editor panel', 'ux-studio' ), component: lazy( () => import( './EditorAccess' ) ) },
	{ id: 'verification', label: () => __( 'Verification', 'ux-studio' ), component: lazy( () => import( './Verification' ) ) },
	{ id: 'tools', label: () => __( 'Tools', 'ux-studio' ), component: lazy( () => import( './Tools' ) ) },
];
