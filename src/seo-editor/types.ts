/** Shapes shared by the SEO panel. Mirrors Seo\Meta and Seo\Editor\Assets::data(). */

export interface Robots {
	index: boolean | null;
	follow: boolean | null;
	noarchive: boolean;
	noimageindex: boolean;
	nosnippet: boolean;
	max_snippet: number | null;
	max_video_preview: number | null;
	max_image_preview: 'none' | 'standard' | 'large' | null;
}

export interface Social {
	title: string;
	description: string;
	image_id: number;
	image_url: string;
}

export interface SchemaItem {
	id: string;
	type: string;
	data: Record< string, unknown >;
	primary?: boolean;
	source?: 'template' | 'custom';
}

export interface Values {
	title: string;
	description: string;
	canonical: string;
	breadcrumb: string;
	keywords: string[];
	score: number;
	robots: Robots;
	og: Social & { focal: [ number, number ] | null; template: string };
	x: Social & { card: '' | 'summary' | 'summary_large_image'; use_og: boolean };
	primary: Record< string, number >;
	pillar: boolean;
	lock_modified: boolean;
	schema: SchemaItem[];
	news: { exclude?: boolean };
}

/** Partial values; null removes a stored value (back to "inherit"). */
export type Patch = { [ key: string ]: unknown };

export interface TermItem {
	id: number;
	name: string;
}

export interface TermGroup {
	taxonomy: string;
	label: string;
	restBase: string;
	hierarchical: boolean;
	items: TermItem[];
}

/** What is being edited right now, saved or not. */
export interface Snapshot {
	title: string;
	content: string;
	excerpt: string;
	slug: string;
	url: string;
	urlPattern: string;
	date: string;
	featured: number;
	terms: TermGroup[];
	/** Text outside of the content (ACF). */
	extra: string;
	commentsOpen: boolean;
}

export interface ImageData {
	url: string;
	width: number;
	height: number;
	bytes?: number;
	alt?: string;
}

export interface HistoryEntry {
	title: string;
	description: string;
	source: string;
	time: number;
}

export interface Boot {
	screen: 'block' | 'classic' | 'elementor' | 'term' | 'user';
	type: 'post' | 'term' | 'user';
	id: number;
	subtype: string;
	kind: string;
	restUrl: string;
	wpRestUrl: string;
	nonce: string;
	locale: string;
	siteUrl: string;
	siteName: string;
	favicon: string;
	separator: string;
	capitalize: boolean;
	meta: Partial< Values >;
	history: HistoryEntry[];
	sections: Record< 'general' | 'social' | 'schema' | 'advanced' | 'links', boolean >;
	templates: {
		title: string;
		defaultTitle: string;
		description: string;
		ogTitle: string;
		ogDescription: string;
		titleSource: 'template' | 'default';
		descriptionSource: 'template' | 'default';
	};
	variables: { name: string; label: string; group: string; args: string }[];
	values: Record< string, string >;
	object: Snapshot;
	images: { term: ImageData | null; template: ImageData | null; fallback: ImageData | null };
	twitterCard: 'summary' | 'summary_large_image';
	features: { ai: boolean; schema: boolean; redirects: boolean; share: boolean; news?: boolean };
	/** Refresh of the cached preview at the networks; null when that module is off. */
	refresh?: { status: string; url: string; linkedin: string } | null;
}
