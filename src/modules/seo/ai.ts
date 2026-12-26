/**
 * Types and helpers of the AI part (uxstudio/v1/seo/ai/), shared by the bulk tab and the chat approval card.
 */
import { __ } from '@wordpress/i18n';
import { suggestDescriptions, suggestTitles } from '../../../packages/seo-analyzer/src';
import { DESCRIPTION_FONT_SIZE, DESCRIPTION_MAX_WIDTH, TITLE_FONT_SIZE, TITLE_MAX_WIDTH, textWidth } from '../../../packages/seo-analyzer/src/measure';

export interface Flag {
	type: string;
	value: string;
}

export interface Item {
	id: number;
	job_id: number;
	object_type: string;
	object_id: number;
	label: string;
	url: string;
	field: string;
	keyword: string;
	old: string;
	new: string;
	status: string;
	flags: Flag[];
	error: string;
}

export interface Job {
	id: number;
	kind: string;
	status: string;
	counts: Record< string, number >;
	total: number;
	requests: number;
	cost_usd: number;
	message: string;
	created_at: string;
}

export function fieldLabel( field: string ): string {
	const labels: Record< string, string > = {
		title: __( 'SEO title', 'ux-studio' ),
		description: __( 'Meta description', 'ux-studio' ),
		og_title: __( 'Sharing title', 'ux-studio' ),
		og_description: __( 'Sharing description', 'ux-studio' ),
		og_image: __( 'Sharing image', 'ux-studio' ),
		keywords: __( 'Keywords', 'ux-studio' ),
		alt: __( 'Image alt text', 'ux-studio' ),
		schema: __( 'Structured data', 'ux-studio' ),
	};
	return labels[ field ] ?? field;
}

export function statusLabel( status: string ): string {
	const labels: Record< string, string > = {
		scanning: __( 'Looking for pages', 'ux-studio' ),
		running: __( 'Writing', 'ux-studio' ),
		paused: __( 'Paused', 'ux-studio' ),
		review: __( 'Waiting for review', 'ux-studio' ),
		applying: __( 'Saving', 'ux-studio' ),
		done: __( 'Done', 'ux-studio' ),
		cancelled: __( 'Cancelled', 'ux-studio' ),
		rejected: __( 'Rejected', 'ux-studio' ),
		pending: __( 'Waiting', 'ux-studio' ),
		proposed: __( 'Proposed', 'ux-studio' ),
		approved: __( 'Approved', 'ux-studio' ),
		applied: __( 'Saved', 'ux-studio' ),
		reverted: __( 'Reverted', 'ux-studio' ),
		skipped: __( 'Skipped', 'ux-studio' ),
		failed: __( 'Failed', 'ux-studio' ),
		conflict: __( 'Changed meanwhile', 'ux-studio' ),
	};
	return labels[ status ] ?? status;
}

export function flagLabel( flag: Flag ): string {
	const labels: Record< string, string > = {
		number: __( 'Number not found in the content', 'ux-studio' ),
		price: __( 'Price not found in the content', 'ux-studio' ),
		date: __( 'Date not found in the content', 'ux-studio' ),
		percent: __( 'Percentage not found in the content', 'ux-studio' ),
		rating: __( 'Rating not found in the content', 'ux-studio' ),
		manual: __( 'Replaces a text written by hand', 'ux-studio' ),
		edited: __( 'Edited before saving', 'ux-studio' ),
		too_long: __( 'Longer than the rule allows', 'ux-studio' ),
		exclamation: __( 'Contains an exclamation mark', 'ux-studio' ),
		ending: __( 'Does not end as the rule says', 'ux-studio' ),
	};
	const label = labels[ flag.type ] ?? flag.type;
	return flag.value ? `${ label }: ${ flag.value }` : label;
}

export interface Measured {
	width: number;
	max: number;
	/** 0-100 from the width and the place of the focus keyword. */
	score: number;
}

/** Pixel width and score of a title or description as search results show it; null for other fields. */
export function measure( field: string, text: string, keyword: string, locale: string ): Measured | null {
	const title = 'title' === field || 'og_title' === field;
	if ( ! title && 'description' !== field && 'og_description' !== field ) {
		return null;
	}
	const width = Math.round( textWidth( text, title ? TITLE_FONT_SIZE : DESCRIPTION_FONT_SIZE ) );
	const max = title ? TITLE_MAX_WIDTH : DESCRIPTION_MAX_WIDTH;
	// The analyzer scores variants it builds itself; the unchanged text is one of them.
	const own = title
		? suggestTitles( { title: text, keyword, locale } ).find( ( s ) => 'suggest.reason.current' === s.reason )
		: suggestDescriptions( { title: '', excerpt: text, keyword, locale } ).find( ( s ) => 'suggest.reason.excerpt' === s.reason );
	const share = width / max;
	const fallback = width > max ? 0 : Math.round( Math.min( 1, share / 0.7 ) * 40 );
	return { width, max, score: own && own.text === text.replace( /\s+/g, ' ' ).trim() ? own.score : fallback };
}
