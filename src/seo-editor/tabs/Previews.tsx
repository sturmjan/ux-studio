/**
 * Search results and link cards as they would look right now.
 */
import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { Maximize2, X } from 'lucide-react';
import { SeoPreviews } from '../../../packages/seo-preview/src/SeoPreviews';
import '../../../packages/seo-preview/src/styles.css';
import type { PreviewData } from '../../../packages/seo-preview/src/types';
import { api } from '../api';
import { previewLabels } from '../i18n';
import { plainText, primaryTermName, richFromGraph, schemaPreviewPath, type Rich } from '../logic';
import { theme, type TabProps } from '../Panel';
import { useEngine } from '../useEngine';

export default function Previews( { engine }: TabProps ): JSX.Element {
	const state = useEngine( engine );
	const { boot } = engine;
	const { values, snapshot, image } = state;
	const [ rich, setRich ] = useState< Rich >( {} );
	const [ large, setLarge ] = useState( false );
	const schema = JSON.stringify( values.schema );

	useEffect( () => {
		const path = schemaPreviewPath( boot.type, boot.id );
		if ( ! boot.features.schema || ! path ) {
			return;
		}
		const timer = window.setTimeout( () => {
			api< { graph: unknown } >( path, { schema: JSON.parse( schema ) as unknown } )
				.then( ( r ) => setRich( richFromGraph( r.graph ) ) )
				.catch( () => setRich( {} ) );
		}, 500 );
		return () => window.clearTimeout( timer );
	}, [ schema, boot ] );

	const picture = image ? { ...image, focal: values.og.focal ?? undefined } : undefined;
	const own = ! values.x.use_og && ( values.x.image_id || values.x.image_url ) ? engine.imageFor( values.x.image_id, values.x.image_url ) : null;
	const data: PreviewData = {
		title: state.title,
		description: state.description,
		url: state.url,
		siteName: boot.siteName,
		faviconUrl: boot.favicon,
		breadcrumbs: [ primaryTermName( snapshot, values.primary ), values.breadcrumb || plainText( snapshot.title ) ].filter( Boolean ),
		date: snapshot.date || undefined,
		keywords: values.keywords,
		image: picture,
		rich,
		social: { title: state.ogTitle, description: state.ogDescription, image: picture },
		x: { title: state.xTitle, description: state.xDescription, image: own ?? picture, card: values.x.card || boot.twitterCard },
	};
	const previews = ( picker: 'tabs' | 'select' ): JSX.Element => <SeoPreviews data={ data } labels={ previewLabels() } theme={ 'dark' === theme() ? 'dark' : 'light' } picker={ picker } />;

	return (
		<>
			<button type="button" className="button button-small" onClick={ () => setLarge( true ) }><Maximize2 size={ 14 } /> { __( 'Large view', 'ux-studio' ) }</button>
			<div className="uxs-seo__previews">{ previews( 'select' ) }</div>
			{ large ? (
				<div className="uxs-seo__modal" role="dialog" aria-modal="true" aria-label={ __( 'Previews', 'ux-studio' ) } onKeyDown={ ( e ) => 'Escape' === e.key && setLarge( false ) }>
					<div>
						<button type="button" className="button" autoFocus onClick={ () => setLarge( false ) }><X size={ 14 } /> { __( 'Close', 'ux-studio' ) }</button>
						{ previews( 'tabs' ) }
					</div>
				</div>
			) : null }
		</>
	);
}
