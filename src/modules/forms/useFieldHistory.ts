/**
 * The edited (unsaved) fields of one form with undo/redo. Held by the builder screen, not by the Fields tab, so
 * switching builder tabs loses neither the edits nor the history.
 */
import { useCallback, useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { setLeaveGuard } from '../../app/leaveGuard';
import { hashParam } from '../../app/route';
import { createHistory, pushState, redoState, sameValue, shortcutFor, undoState, type History } from './history';
import type { FormField } from './types';

export interface FieldEditor {
	fields: FormField[];
	dirty: boolean;
	canUndo: boolean;
	canRedo: boolean;
	change: ( update: ( fields: FormField[] ) => FormField[], key?: string | null ) => void;
	undo: () => void;
	redo: () => void;
	/** After a save: `sent` went to the server, `stored` is what it kept. */
	markSaved: ( sent: FormField[], stored: FormField[] ) => void;
}

interface State {
	history: History< FormField[] >;
	saved: FormField[];
}

export function useFieldHistory( server: FormField[] ): FieldEditor {
	const [ state, setState ] = useState< State >( () => ( { history: createHistory( server ), saved: server } ) );

	// The stored form changed under the editor (a restored revision, another window). With unsaved edits the new
	// version becomes one more step, so Undo brings the edits back.
	const serverText = JSON.stringify( server );
	useEffect( () => {
		setState( ( s ) => {
			if ( sameValue( s.saved, server ) ) {
				return s;
			}
			const clean = sameValue( s.history.present, s.saved );
			return { saved: server, history: clean ? createHistory( server ) : pushState( s.history, server, null, Date.now() ) };
		} );
		// eslint-disable-next-line react-hooks/exhaustive-deps -- `serverText` stands for `server`.
	}, [ serverText ] );

	const change = useCallback( ( update: ( fields: FormField[] ) => FormField[], key: string | null = null ) => {
		const now = Date.now();
		setState( ( s ) => ( { ...s, history: pushState( s.history, update( s.history.present ), key, now ) } ) );
	}, [] );
	const undo = useCallback( () => setState( ( s ) => ( { ...s, history: undoState( s.history ) } ) ), [] );
	const redo = useCallback( () => setState( ( s ) => ( { ...s, history: redoState( s.history ) } ) ), [] );
	const markSaved = useCallback( ( sent: FormField[], stored: FormField[] ) => {
		setState( ( s ) => ( {
			saved: stored,
			// Edits made while the request was running stay on screen.
			history: { ...s.history, present: sameValue( s.history.present, sent ) ? stored : s.history.present, lastKey: null },
		} ) );
	}, [] );

	return {
		fields: state.history.present,
		dirty: ! sameValue( state.history.present, state.saved ),
		canUndo: state.history.past.length > 0,
		canRedo: state.history.future.length > 0,
		change,
		undo,
		redo,
		markSaved,
	};
}

let leaveAllowed = false;

/** For a deliberate navigation that makes the unsaved edits pointless (the form was just deleted). */
export function allowLeave(): void {
	leaveAllowed = true;
}

/** Asks before unsaved edits of the form are lost: page reload/close and navigation inside the app. */
export function useLeaveGuard( dirty: boolean, formId: number ): void {
	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		leaveAllowed = false;
		const onUnload = ( event: BeforeUnloadEvent ): void => {
			event.preventDefault();
			event.returnValue = '';
		};
		const removeGuard = setLeaveGuard(
			() => leaveAllowed || Number( hashParam( 'formId' ) ) === formId || window.confirm( __( 'The form has unsaved changes. Leave without saving?', 'ux-studio' ) )
		);
		window.addEventListener( 'beforeunload', onUnload );
		return () => {
			window.removeEventListener( 'beforeunload', onUnload );
			removeGuard();
		};
	}, [ dirty, formId ] );
}

/** A place where the browser has its own undo of typed text. */
function isTypingTarget( target: EventTarget | null ): boolean {
	if ( target instanceof HTMLInputElement ) {
		return ! [ 'checkbox', 'radio', 'button', 'submit', 'reset', 'range', 'color', 'file' ].includes( target.type );
	}
	return target instanceof HTMLTextAreaElement || ( target instanceof HTMLElement && target.isContentEditable );
}

export function useUndoShortcuts( undo: () => void, redo: () => void ): void {
	useEffect( () => {
		const onKey = ( event: KeyboardEvent ): void => {
			const action = shortcutFor( event );
			if ( ! action || event.defaultPrevented || isTypingTarget( event.target ) || document.querySelector( '.uxs-overlay' ) ) {
				return;
			}
			event.preventDefault();
			( action === 'undo' ? undo : redo )();
		};
		window.addEventListener( 'keydown', onKey );
		return () => window.removeEventListener( 'keydown', onKey );
	}, [ undo, redo ] );
}
