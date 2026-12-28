/**
 * Videos found in the content: structured data and the video sitemap.
 */
import { useMutation, useQuery } from '@tanstack/react-query';
import { Search } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';
import { api } from '../../app/api';
import { Loading } from './Common';
import { PartGate } from './parts';

interface Status {
	posts: number;
	output: boolean;
}

function Content(): JSX.Element {
	const { data, isLoading, error } = useQuery( { queryKey: [ 'seo', 'video', 'status' ], queryFn: () => api< Status >( 'seo/video/status' ) } );
	const scan = useMutation( { mutationFn: () => api< boolean >( 'seo/video/scan', { method: 'POST' } ) } );

	if ( isLoading ) {
		return <Loading />;
	}
	if ( ! data ) {
		return <p className="uxs-notice__error">{ error instanceof Error ? error.message : '' }</p>;
	}
	return (
		<>
			<p className="uxs-form__help">{ __( 'YouTube, Vimeo, Dailymotion, VideoPress and your own video files are recognised when content is saved. Titles and thumbnails are then asked from the video service in the background.', 'ux-studio' ) }</p>
			<p>
				{
					/* translators: %d: number of pages and posts. */
					sprintf( __( 'Published content with videos: %d', 'ux-studio' ), data.posts )
				}
			</p>
			{ scan.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ scan.error.message }</p> : null }
			<button type="button" className="button" disabled={ scan.isPending || ! data.output } onClick={ () => scan.mutate() }>
				<Search size={ 14 } aria-hidden="true" /> { scan.isSuccess ? __( 'Scheduled', 'ux-studio' ) : __( 'Find videos in existing content', 'ux-studio' ) }
			</button>
		</>
	);
}

export default function Video(): JSX.Element {
	return (
		<PartGate parts={ [ 'video' ] } label={ __( 'Video', 'ux-studio' ) }>
			<Content />
		</PartGate>
	);
}
