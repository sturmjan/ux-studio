/**
 * Lets one screen with unsaved changes refuse navigation inside the app. Imported by the entry point, so this
 * listener is registered before the router's: on `window` the listeners run in registration order, and a listener
 * added later by the screen itself would only run after the router had already unmounted it.
 */
let guard: ( () => boolean ) | null = null;

window.addEventListener( 'hashchange', ( event ) => {
	if ( guard && ! guard() ) {
		event.stopImmediatePropagation();
		window.history.replaceState( window.history.state, '', event.oldURL );
	}
} );

/** `mayLeave` runs after the address has changed. Returns the function that removes the guard. */
export function setLeaveGuard( mayLeave: () => boolean ): () => void {
	guard = mayLeave;
	return () => {
		if ( guard === mayLeave ) {
			guard = null;
		}
	};
}
