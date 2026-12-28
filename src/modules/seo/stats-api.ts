/**
 * Types of uxstudio/v1/seo/stats.
 */
export interface Totals {
	clicks: number;
	impressions: number;
	ctr: number;
	position: number;
	sessions: number;
}

export interface Item {
	hash: string;
	value: string;
	clicks: number;
	impressions: number;
	position: number;
	prev_clicks: number;
	prev_impressions: number;
	prev_position: number;
	sessions: number;
	pages: number;
}

export interface Day {
	day: string;
	clicks: number;
	impressions: number;
	position: number;
	current?: boolean;
}

export interface Split {
	value: string;
	clicks: number;
	impressions: number;
}

export interface Overview {
	empty: boolean;
	period: number;
	from: string;
	to: string;
	current: Totals;
	previous: Totals;
	series: Day[];
	devices: Split[];
	countries: Split[];
	buckets: { label: string; current: number; previous: number }[];
	winners: Item[];
	losers: Item[];
}

export interface Compare {
	search: boolean;
	sessions: boolean;
}

export interface Status {
	seo_enabled: boolean;
	client_email: string;
	property: string;
	ga4_property: string;
	ready: boolean;
	psi_key: boolean;
	last_day: string;
	pending: number;
	backfill: { next: string; until: string } | null;
	preparing: boolean;
	/** By period: is there data of the period before. */
	compare: Record< number, Compare >;
	error: { where: string; message: string; time: number } | null;
	inspections: { used: number; limit: number };
}

export interface Measurement {
	strategy: 'mobile' | 'desktop';
	score: string | number;
	lcp: string | number;
	cls: string | number;
	tbt: string | number;
	fcp: string | number;
	speed_index: string | number;
	field: string;
	checked_at: string;
}

export interface PageDetail {
	url: string;
	title: string;
	edit_url: string;
	history: Day[];
	queries: Item[];
	sessions: number;
	inspection: null | {
		verdict: string;
		coverage: string;
		robots: string;
		indexing: string;
		fetch_state: string;
		google_canonical: string;
		crawled_at: string | null;
		checked_at: string;
	};
	pagespeed: Measurement[];
}

export interface QueryDetail {
	query: string;
	pages: Item[];
	history: Day[];
}

export function download( filename: string, csv: string ): void {
	const link = document.createElement( 'a' );
	link.href = URL.createObjectURL( new Blob( [ '﻿', csv ], { type: 'text/csv;charset=utf-8' } ) );
	link.download = filename;
	link.click();
	URL.revokeObjectURL( link.href );
}
