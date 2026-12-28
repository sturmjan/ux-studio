/**
 * Small REST client of the panel (the admin app's client is not bundled here).
 */
import { boot } from './boot';

async function send( url: string, init?: RequestInit ): Promise< unknown > {
	const response = await fetch( url, { ...init, headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': boot().nonce, ...( init?.headers ?? {} ) } } );
	const body = await response.json().catch( () => ( {} ) ) as { message?: string };
	if ( ! response.ok ) {
		throw new Error( body.message ?? `HTTP ${ response.status }` );
	}
	return body;
}

/** uxstudio/v1; returns `data` of the envelope. */
export async function api< T >( path: string, body?: unknown, method?: string ): Promise< T > {
	const init = undefined === body ? { method } : { method: method ?? 'POST', body: JSON.stringify( body ) };
	return ( await send( `${ boot().restUrl }/${ path }`, init ) as { data: T } ).data;
}

/** wp/v2; path may already carry a query. */
export async function wpRest< T >( path: string ): Promise< T > {
	const base = boot().wpRestUrl;
	return await send( `${ base }/${ base.includes( '?' ) ? path.replace( '?', '&' ) : path }` ) as T;
}
