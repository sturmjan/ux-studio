/**
 * Structured data: the editor of the schema part when it is bundled, else what will be printed.
 */
import { Suspense, useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { api } from '../api';
import { schemaPreviewPath } from '../logic';
import type { TabProps } from '../Panel';
import { slots } from '../slots';
import { useEngine } from '../useEngine';

export default function Schema( { engine }: TabProps ): JSX.Element {
	const { values } = useEngine( engine );
	const { boot, store } = engine;
	const [ graph, setGraph ] = useState( '' );
	const Editor = slots.schema;
	const schema = JSON.stringify( values.schema );

	const path = schemaPreviewPath( boot.type, boot.id );

	useEffect( () => {
		if ( ! path ) {
			return;
		}
		const timer = window.setTimeout( () => {
			api< { graph: unknown } >( path, { schema: JSON.parse( schema ) as unknown } )
				.then( ( r ) => setGraph( JSON.stringify( r.graph, null, 2 ) ) )
				.catch( ( e: unknown ) => setGraph( e instanceof Error ? e.message : String( e ) ) );
		}, 500 );
		return () => window.clearTimeout( timer );
	}, [ schema, path ] );

	return (
		<>
			{ Editor ? (
				<Suspense fallback={ <p>{ __( 'Loading…', 'ux-studio' ) }</p> }>
					<Editor value={ values.schema } onChange={ ( v ) => store.set( 'schema', v ) } context={ 'post' === boot.type ? { postId: boot.id, postType: boot.subtype } : undefined } />
				</Suspense>
			) : <p>{ __( 'The structured data comes from the templates of the content type.', 'ux-studio' ) }</p> }
			{ path ? <details open={ ! Editor }>
				<summary>JSON-LD</summary>
				<pre className="uxs-seo__code">{ graph || __( 'Loading…', 'ux-studio' ) }</pre>
			</details> : <p><small>{ __( 'The preview appears after the first save.', 'ux-studio' ) }</small></p> }
		</>
	);
}
