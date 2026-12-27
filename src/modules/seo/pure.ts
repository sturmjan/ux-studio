/**
 * State changes of the bulk screens and the schema editor. No React, so they run in the tests as they are.
 */
export interface Draft {
	title?: string;
	description?: string;
}

/** Unsaved rows by "kind:id": a term and a post may share a number. */
export type Drafts = Record< string, Draft >;

export function chunks< T >( items: T[], size: number ): T[][] {
	const out: T[][] = [];
	for ( let i = 0; i < items.length; i += size ) {
		out.push( items.slice( i, i + size ) );
	}
	return out;
}

/** Drop what was sent and has not been typed over since. */
export function removeSent( current: Drafts, sent: Drafts ): Drafts {
	const out: Drafts = { ...current };
	for ( const [ key, done ] of Object.entries( sent ) ) {
		const draft = { ...out[ key ] };
		for ( const field of [ 'title', 'description' ] as const ) {
			if ( field in done && draft[ field ] === done[ field ] ) {
				delete draft[ field ];
			}
		}
		if ( Object.keys( draft ).length ) {
			out[ key ] = draft;
		} else {
			delete out[ key ];
		}
	}
	return out;
}

/** Ids that may be approved in one go: no warning and not unticked by the user. */
export function cleanSelection( items: { id: number; flags: unknown[] }[], ticked: Record< number, boolean > ): number[] {
	return items.filter( ( item ) => ! item.flags.length && false !== ticked[ item.id ] ).map( ( item ) => item.id );
}

/** Forget the choices of decided rows only; the other pages keep theirs. */
export function forgetDecided< T extends { ticked: Record< number, boolean >; edits: Record< number, string > } >( review: T, ids: number[] ): T {
	const ticked = { ...review.ticked };
	const edits = { ...review.edits };
	for ( const id of ids ) {
		delete ticked[ id ];
		delete edits[ id ];
	}
	return { ...review, ticked, edits };
}

/** Name and value pairs as an object; null while two names are the same, one value would be lost. */
export function fromPairs( pairs: [ string, unknown ][] ): Record< string, unknown > | null {
	return new Set( pairs.map( ( [ name ] ) => name ) ).size === pairs.length ? Object.fromEntries( pairs ) : null;
}
