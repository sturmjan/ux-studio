/**
 * Data of the sharing images and the preview refresh (uxstudio/v1/seo/social/...).
 */
export interface ShareImageData {
	url: string;
	width: number;
	height: number;
}

export interface ShareImageInfo {
	source: string;
	reason: string;
	image: ShareImageData | null;
	generated: boolean;
	bytes: number;
	checks: Array< { code: string; level: 'error' | 'warning'; text: string } >;
	reachable: { ok: boolean; http: number } | null;
}

export interface ShareNetwork {
	id: string;
	label: string;
	mode: 'auto' | 'manual' | 'handled';
	status: string;
	error?: string;
	title?: string;
	image?: string;
	note: string;
	link: string;
}

export interface ShareStatus {
	url: string;
	state: string;
	time: number;
	networks: ShareNetwork[];
}

export interface ShareOverview {
	has_keys: boolean;
	fonts: { supported: boolean; found: boolean };
	engine: string;
	ai: boolean;
	queue: number;
	legacy: { social: boolean; source: string };
}
