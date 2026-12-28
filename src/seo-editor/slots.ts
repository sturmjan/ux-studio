/**
 * Places for components of other SEO parts. A branch that brings one replaces `null` with a lazy import; until
 * then the panel shows its own simple fallback.
 *
 *   schema: lazy( () => import( '../modules/seo/SchemaEditor' ) )   props { value, onChange, context }
 *   share:  lazy( () => import( '../modules/seo/SharePanel' ) )     props { shareRef }  e.g. "post:12"
 */
import { lazy, type ComponentType, type LazyExoticComponent } from 'react';
import type { SchemaItem } from './types';

export interface SchemaSlotProps {
	value: SchemaItem[];
	onChange: ( value: SchemaItem[] ) => void;
	context?: { postId?: number; postType?: string };
}

export interface ShareSlotProps {
	shareRef: string;
}

export const slots: {
	schema: LazyExoticComponent< ComponentType< SchemaSlotProps > > | null;
	share: LazyExoticComponent< ComponentType< ShareSlotProps > > | null;
} = {
	schema: lazy( () => import( '../modules/seo/SchemaEditor' ) ),
	share: lazy( () => import( '../modules/seo/SharePanel' ) ),
};
