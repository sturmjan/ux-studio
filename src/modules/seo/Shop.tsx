/**
 * WooCommerce: product data, indexing and addresses.
 */
import { useMutation, useQuery } from '@tanstack/react-query';
import { RefreshCw } from 'lucide-react';
import { __ } from '@wordpress/i18n';
import { api } from '../../app/api';
import { Loading } from './Common';
import { PartGate } from './parts';
import SectionForm from './SectionForm';

interface Status {
	active: boolean;
	collisions: { path: string; with: string }[];
}

function Content(): JSX.Element {
	const { data, isLoading, error } = useQuery( { queryKey: [ 'seo', 'woo', 'status' ], queryFn: () => api< Status >( 'seo/woo/status' ) } );
	const rebuild = useMutation( { mutationFn: () => api< boolean >( 'seo/woo/rebuild', { method: 'POST' } ) } );

	if ( isLoading ) {
		return <Loading />;
	}
	if ( ! data ) {
		return <p className="uxs-notice__error">{ error instanceof Error ? error.message : '' }</p>;
	}
	if ( ! data.active ) {
		return <p className="uxs-form__help">{ __( 'WooCommerce is not active, so there is nothing to set up here.', 'ux-studio' ) }</p>;
	}
	return (
		<>
			<SectionForm
				section="woo"
				intro={ <p className="uxs-form__help">{ __( 'The product data of UX1 Studio replaces the structured data of WooCommerce. Changed addresses are redirected from the old ones.', 'ux-studio' ) }</p> }
			/>
			{ data.collisions.length ? (
				<div className="uxs-notice">
					<p>{ __( 'These addresses are also used by other content, so they keep their base:', 'ux-studio' ) }</p>
					<ul>
						{ data.collisions.map( ( item ) => (
							<li key={ `${ item.path }-${ item.with }` }><code>{ item.path }</code> ({ item.with })</li>
						) ) }
					</ul>
				</div>
			) : null }
			<p className="uxs-form__help">{ __( 'Product data is computed when a product is saved. Compute it again after a change of prices made outside WooCommerce.', 'ux-studio' ) }</p>
			<button type="button" className="button" disabled={ rebuild.isPending } onClick={ () => rebuild.mutate() }>
				<RefreshCw size={ 14 } aria-hidden="true" /> { rebuild.isSuccess ? __( 'Scheduled', 'ux-studio' ) : __( 'Compute product data again', 'ux-studio' ) }
			</button>
		</>
	);
}

export default function Shop(): JSX.Element {
	return (
		<PartGate parts={ [ 'woo' ] } label={ __( 'Online shop', 'ux-studio' ) }>
			<Content />
		</PartGate>
	);
}
