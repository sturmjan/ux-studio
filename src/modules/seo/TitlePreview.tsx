/**
 * How the templates being typed look in a search result and on a shared card, filled by the server with the
 * values of a real page of that kind (POST seo/resolve, writes nothing).
 */
import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { __, sprintf } from '@wordpress/i18n';
import { GooglePreview } from '../../../packages/seo-preview/src/search';
import { FacebookPreview } from '../../../packages/seo-preview/src/social';
import '../../../packages/seo-preview/src/styles.css';
import type { PreviewData, PreviewImage } from '../../../packages/seo-preview/src/types';
import { api } from '../../app/api';
import { getTheme } from '../../app/prefs';
import { previewLabels } from '../../seo-editor/i18n';
import './share.scss';

interface Resolved {
	title: string;
	description: string;
	og_title: string;
	og_description: string;
	url: string;
	site_name: string;
	favicon: string;
	image: PreviewImage | null;
	/** Name of the page the variables come from. */
	sample: string;
	own: { title: boolean; description: boolean };
}

interface Props {
	kind: string;
	name: string;
	templates: { title: string; description: string; og_title: string; og_description: string };
}

export default function TitlePreview( { kind, name, templates }: Props ): JSX.Element {
	const body = JSON.stringify( { type: kind, subtype: name, templates } );
	// Empty at first: the form fills its draft only after this is mounted.
	const [ request, setRequest ] = useState( '' );

	// Ask again after a pause in typing.
	useEffect( () => {
		const timer = window.setTimeout( () => setRequest( body ), 500 );
		return () => window.clearTimeout( timer );
	}, [ body ] );

	const query = useQuery( {
		queryKey: [ 'seo', 'template-preview', request ],
		queryFn: () => api< Resolved >( 'seo/resolve', { method: 'POST', body: request } ),
		enabled: '' !== request,
		placeholderData: ( previous ) => previous,
		retry: false,
	} );
	const out = query.data;
	const data: PreviewData | null = out ? {
		title: out.title,
		description: out.description,
		url: out.url,
		siteName: out.site_name,
		faviconUrl: out.favicon || undefined,
		image: out.image ?? undefined,
		social: { title: out.og_title, description: out.og_description, image: out.image ?? undefined },
	} : null;
	const sampled = [ 'pt', 'tax', 'author' ].includes( kind );

	return (
		<section className="uxs-share" aria-label={ __( 'Previews', 'ux-studio' ) }>
			<h3>{ __( 'Previews', 'ux-studio' ) }</h3>
			{ query.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ query.error.message }</p> : null }
			{ out?.sample ? <p className="uxs-form__help">{ sprintf( /* translators: %s: name of a page, category or author. */ __( 'Variables are filled from: %s', 'ux-studio' ), out.sample ) }</p> : null }
			{ out && sampled && ! out.sample ? <p className="uxs-form__help">{ __( 'There is nothing of this kind yet, so its variables stay empty.', 'ux-studio' ) }</p> : null }
			{ out?.own.title || out?.own.description ? <p className="uxs-share__check is-warning">{ __( 'This page has its own title or description, which wins over the template.', 'ux-studio' ) }</p> : null }
			{ data ? (
				<div className="uxs-share__previews">
					<GooglePreview device="mobile" data={ data } labels={ previewLabels() } theme={ getTheme() } />
					<FacebookPreview data={ data } labels={ previewLabels() } theme={ getTheme() } />
				</div>
			) : null }
		</section>
	);
}
