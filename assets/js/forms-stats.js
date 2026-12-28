/**
 * Anonymous form statistics of the public runtime (PLAN.md 50.4): "view", "start" and the step reached. PublicRenderer
 * inlines this file into the one public runtime script, so it is also what the CSP hash covers;
 * tests/forms-stats-js.mjs loads it in Node.
 *
 * No cookie and no storage: "once per page load" lives in memory only. Each event carries the form id, the event name
 * and the step number, nothing else. Submissions are counted by the server.
 */
function uxsFormStats( form, cfg, win ) {
	var url = cfg && cfg.statsUrl;
	if ( ! url || ! win.fetch ) { return; }
	// Never from a preview frame (sandboxed or srcdoc) or an automated browser.
	if ( win.origin === 'null' || /^(about|blob|data):/i.test( String( win.location && win.location.href ) ) ) { return; }
	if ( win.navigator && win.navigator.webdriver ) { return; }

	var started = false;
	var viewed = false;
	var furthest = 0;

	function send( event, step ) {
		try {
			win.fetch( url, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( { id: cfg.formId, e: event, s: step || 0 } ),
				credentials: 'same-origin',
				keepalive: true
			} ).catch( function () {} );
		} catch ( err ) {}
	}

	function view() {
		if ( viewed ) { return; }
		viewed = true;
		send( 'view' );
	}

	function start() {
		view();
		if ( started ) { return; }
		started = true;
		send( 'start' );
	}

	// A view is a form that was actually on screen (a form in a closed popup was not).
	if ( win.IntersectionObserver ) {
		var seen = new win.IntersectionObserver( function ( entries ) {
			if ( entries.some( function ( entry ) { return entry.isIntersecting; } ) ) {
				view();
				seen.disconnect();
			}
		} );
		seen.observe( form );
	} else {
		view();
	}

	// Only what the visitor does, not values restored or filled in by scripts.
	function touched( e ) {
		if ( e.isTrusted !== false && ! ( e.target && e.target.name === '_uxs_hp' ) ) { start(); }
	}
	form.addEventListener( 'input', touched );
	form.addEventListener( 'change', touched );
	form.addEventListener( 'submit', start );

	// The runtime keeps the current step on the form element; report every step the first time it is reached.
	if ( win.MutationObserver ) {
		new win.MutationObserver( function () {
			var now = parseInt( form.getAttribute( 'data-uxs-current-step' ) || '0', 10 );
			while ( now > furthest ) {
				start();
				furthest++;
				send( 'step', furthest );
			}
		} ).observe( form, { attributes: true, attributeFilter: [ 'data-uxs-current-step' ] } );
	}

	// After a successful submission the same page can be filled in again: that is a new attempt.
	form.addEventListener( 'uxstudio:form-submitted', function () {
		started = false;
		furthest = 0;
	} );
}

if ( typeof module !== 'undefined' && module.exports ) {
	module.exports = uxsFormStats;
}
