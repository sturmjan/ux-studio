/**
 * Live preview next to the fields. The document is rendered by the same PHP renderer as the public form (POST
 * forms/{id}/preview, from the unsaved fields) and runs in a frame with `allow-scripts` only: no same origin, so it
 * can not reach the admin, its cookies or the REST nonce, and no forms, so nothing can be submitted.
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { LoaderCircle } from 'lucide-react';
import { api } from '../../app/api';
import type { FormField } from './types';

export type PreviewDevice = 'desktop' | 'tablet' | 'mobile';

export default function FormPreview( {
	formId,
	version,
	fields,
	device,
}: {
	formId: number;
	/** Changes when the stored form changes (title, appearance), so the preview is drawn again. */
	version: string;
	fields: FormField[];
	device: PreviewDevice;
} ): JSX.Element {
	const frame = useRef< HTMLIFrameElement >( null );
	// The frame is rebuilt on every change: the step the admin looks at and the height survive it here.
	const step = useRef( 0 );
	const [ height, setHeight ] = useState( 320 );

	const snapshot = JSON.stringify( fields );
	const [ settled, setSettled ] = useState( snapshot );
	useEffect( () => {
		const timer = window.setTimeout( () => setSettled( snapshot ), 500 );
		return () => window.clearTimeout( timer );
	}, [ snapshot ] );

	const preview = useQuery( {
		queryKey: [ 'forms', 'preview', formId, version, settled ],
		queryFn: () => api< { document: string } >( `forms/${ formId }/preview`, { method: 'POST', body: `{"fields":${ settled }}` } ),
		placeholderData: keepPreviousData,
		staleTime: 0,
		gcTime: 30_000,
		enabled: fields.length > 0,
	} );
	const stale = fields.length > 0 && ( snapshot !== settled || preview.isFetching );

	// The frame has an opaque origin, so '*' is the only possible target. Nothing secret is sent.
	const send = useCallback( ( message: { uxsPreview: 'device'; device: PreviewDevice } | { uxsPreview: 'step'; step: number } ) => {
		frame.current?.contentWindow?.postMessage( message, '*' );
	}, [] );

	useEffect( () => send( { uxsPreview: 'device', device } ), [ device, send ] );

	useEffect( () => {
		const onMessage = ( event: MessageEvent< unknown > ): void => {
			if ( ! frame.current || event.source !== frame.current.contentWindow || typeof event.data !== 'object' || event.data === null ) {
				return;
			}
			const data = event.data as { uxsPreview?: unknown; step?: unknown; height?: unknown };
			if ( data.uxsPreview === 'step' && typeof data.step === 'number' ) {
				step.current = data.step;
			} else if ( data.uxsPreview === 'height' && typeof data.height === 'number' ) {
				setHeight( Math.min( 4000, Math.max( 160, Math.ceil( data.height ) ) ) );
			}
		};
		window.addEventListener( 'message', onMessage );
		return () => window.removeEventListener( 'message', onMessage );
	}, [] );

	return (
		<aside className="uxs-fb-preview" aria-label={ __( 'Form preview', 'ux-studio' ) }>
			<div className="uxs-fb-preview__bar">
				<strong>{ __( 'Live preview', 'ux-studio' ) }</strong>
				{ stale && <LoaderCircle size={ 14 } className="uxs-mail__spin" aria-label={ __( 'Updating the preview', 'ux-studio' ) } /> }
			</div>
			{ preview.isError && (
				<p className="uxs-form__help" role="alert">
					{ preview.error instanceof Error ? preview.error.message : __( 'The preview could not be loaded.', 'ux-studio' ) }
				</p>
			) }
			{ fields.length === 0 ? (
				<p className="uxs-form__help">{ __( 'Add a field to see the preview.', 'ux-studio' ) }</p>
			) : (
				preview.data && (
					// A new element per document: changing srcdoc of a live frame would add browser history entries.
					<iframe
						key={ preview.dataUpdatedAt }
						ref={ frame }
						title={ __( 'Form preview', 'ux-studio' ) }
						sandbox="allow-scripts"
						srcDoc={ preview.data.document }
						style={ { height } }
						className={ `is-${ device }` }
						onLoad={ () => {
							send( { uxsPreview: 'device', device } );
							send( { uxsPreview: 'step', step: step.current } );
						} }
					/>
				)
			) }
			<p className="uxs-form__help">{ __( 'Nothing is sent from the preview. Fonts and colors of your theme are not applied here.', 'ux-studio' ) }</p>
		</aside>
	);
}
