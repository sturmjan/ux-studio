/**
 * XML sitemap: what it lists, its address and a manual rebuild. Also how to put a readable sitemap on a page.
 */
import { useMutation, useQuery } from '@tanstack/react-query';
import { ExternalLink, RefreshCw } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { api } from '../../app/api';
import type { Field } from '../../app/SettingsForm';
import { Loading } from './Common';
import { PartFields, PartGate } from './parts';

interface Named {
	name: string;
	label: string;
}

interface Status {
	url: string;
	output: boolean;
	types: Named[];
	taxonomies: Named[];
	roles: Named[];
}

const options = ( list: Named[] ): Record< string, string > => Object.fromEntries( list.map( ( item ) => [ item.name, item.label ] ) );

function Content(): JSX.Element {
	const { data, isLoading, error } = useQuery( { queryKey: [ 'seo', 'sitemap', 'status' ], queryFn: () => api< Status >( 'seo/sitemap/status' ) } );
	const rebuild = useMutation( { mutationFn: () => api< boolean >( 'seo/sitemap/rebuild', { method: 'POST' } ) } );

	if ( isLoading ) {
		return <Loading />;
	}
	if ( ! data ) {
		return <p className="uxs-notice__error">{ error instanceof Error ? error.message : '' }</p>;
	}
	const fields: Field[] = [
		{ key: 'per_page', type: 'number', label: __( 'Addresses in one sitemap file', 'ux-studio' ), default: 1000 },
		{ key: 'excluded_types', type: 'multiselect', label: __( 'Content types left out', 'ux-studio' ), options: options( data.types ), default: [] },
		{ key: 'excluded_taxonomies', type: 'multiselect', label: __( 'Taxonomies left out', 'ux-studio' ), options: options( data.taxonomies ), default: [] },
		{ key: 'authors', type: 'toggle', label: __( 'Author archives', 'ux-studio' ), default: true },
		{ key: 'exclude_roles', type: 'multiselect', label: __( 'User roles without an author sitemap', 'ux-studio' ), options: options( data.roles ), default: [] },
		{ key: 'images', type: 'toggle', label: __( 'Images', 'ux-studio' ), default: true },
		{ key: 'empty_terms', type: 'toggle', label: __( 'Categories and tags without content', 'ux-studio' ), default: false },
		{ key: 'exclude_posts', type: 'text', label: __( 'IDs of posts and pages left out', 'ux-studio' ), help: __( 'Separate the numbers with commas.', 'ux-studio' ), default: '' },
		{ key: 'exclude_terms', type: 'text', label: __( 'IDs of categories and tags left out', 'ux-studio' ), help: __( 'Separate the numbers with commas.', 'ux-studio' ), default: '' },
	];

	return (
		<>
			<p className="uxs-form__help">{ __( 'Pages set to noindex, pages with a foreign canonical address and password protected content are left out automatically.', 'ux-studio' ) }</p>
			{ data.output ? (
				<p>
					<a href={ data.url } target="_blank" rel="noopener noreferrer">
						{ data.url } <ExternalLink size={ 14 } aria-hidden="true" />
					</a>{ ' ' }
					<button type="button" className="button" disabled={ rebuild.isPending } onClick={ () => rebuild.mutate() }>
						<RefreshCw size={ 14 } aria-hidden="true" /> { rebuild.isSuccess ? __( 'Scheduled', 'ux-studio' ) : __( 'Build again', 'ux-studio' ) }
					</button>
				</p>
			) : (
				<div className="uxs-notice">
					<p>{ __( 'The sitemap is served only while SEO output is on and no other SEO plugin is active.', 'ux-studio' ) }</p>
				</div>
			) }
			<PartFields section="sitemap" fields={ fields } />
			<h2 className="uxs-form__section">{ __( 'Sitemap for visitors', 'ux-studio' ) }</h2>
			<p className="uxs-form__help">{ __( 'Add the block "HTML sitemap" to a page, or use the shortcode:', 'ux-studio' ) } <code>[uxstudio_sitemap types=&quot;page,post&quot;]</code></p>
		</>
	);
}

export default function Sitemaps(): JSX.Element {
	return (
		<PartGate parts={ [ 'sitemap' ] } label={ __( 'XML sitemap', 'ux-studio' ) }>
			<Content />
		</PartGate>
	);
}
