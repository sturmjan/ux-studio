/**
 * Settings sections of the SEO module (uxstudio/v1/seo/settings/<section>).
 */
import { useEffect, useState } from 'react';
import { useMutation, useQuery } from '@tanstack/react-query';
import { api, queryClient } from '../../app/api';

export interface SchemaField {
	key: string;
	type: string;
	label: string;
	default?: unknown;
	options?: Record< string, string >;
	fields?: SchemaField[];
}

export type Tree = { [ key: string ]: unknown };

export interface SectionPayload {
	section: string;
	schema: SchemaField[];
	values: Tree;
}

export function useSection< T extends SectionPayload = SectionPayload >( section: string ) {
	const [ saved, setSaved ] = useState( false );
	const query = useQuery( {
		queryKey: [ 'seo', 'settings', section ],
		queryFn: () => api< T >( `seo/settings/${ section }` ),
	} );
	const save = useMutation( {
		mutationFn: ( patch: Tree ) => api< T >( `seo/settings/${ section }`, { method: 'POST', body: JSON.stringify( patch ) } ),
		onSuccess: ( data ) => {
			queryClient.setQueryData( [ 'seo', 'settings', section ], data );
			setSaved( true );
			window.setTimeout( () => setSaved( false ), 2000 );
		},
	} );
	useEffect( () => () => setSaved( false ), [ section ] );
	return { ...query, save, saved };
}

export function isTree( value: unknown ): value is Tree {
	return 'object' === typeof value && null !== value && ! Array.isArray( value );
}
