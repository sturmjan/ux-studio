/**
 * Unsaved rows of the bulk editor. Kept outside of the component, so leaving the screen inside the app loses
 * nothing; closing or reloading the page warns.
 */
import { useSyncExternalStore } from 'react';
import type { Drafts } from './pure';

let drafts: Drafts = {};
const listeners = new Set< () => void >();

const warn = ( event: BeforeUnloadEvent ): void => {
	event.preventDefault();
	event.returnValue = '';
};

export function updateDrafts( change: ( current: Drafts ) => Drafts ): void {
	drafts = change( drafts );
	if ( Object.keys( drafts ).length ) {
		// The same function is registered once only.
		window.addEventListener( 'beforeunload', warn );
	} else {
		window.removeEventListener( 'beforeunload', warn );
	}
	listeners.forEach( ( listener ) => listener() );
}

const subscribe = ( listener: () => void ): ( () => void ) => {
	listeners.add( listener );
	return () => {
		listeners.delete( listener );
	};
};

export const useDrafts = (): Drafts => useSyncExternalStore( subscribe, () => drafts );
