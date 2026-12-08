/* Live editor of the wp-admin dashboard (administrators): hide / show widgets, saved through the module's REST route. */
( function () {
	'use strict';
	// The markup is printed after this script (admin_footer-index.php runs after the footer scripts): wait for it.
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	function init() {
	var cfg = window.uxsDwLive;
	var bar = document.getElementById( 'uxs-dw-live-bar' );
	var dlg = document.getElementById( 'uxs-dw-live-dialog' );
	if ( ! cfg || ! bar || ! dlg || typeof dlg.showModal !== 'function' ) {
		return;
	}
	var body = document.getElementById( 'uxs-dw-live-body' );
	var note = document.getElementById( 'uxs-dw-live-note' );
	var t = cfg.i18n;
	var WELCOME = { domId: 'welcome-panel', id: 'dashboard_welcome' };
	var state = { rules: {}, titles: {} };
	var needsReload = false;

	var wrap = document.getElementById( 'dashboard-widgets-wrap' );
	( wrap && wrap.parentNode ? wrap.parentNode : document.getElementById( 'wpbody-content' ) ).appendChild( bar );
	bar.hidden = false;

	function request( method, data ) {
		return fetch( cfg.rest, {
			method: method,
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' },
			body: data ? JSON.stringify( data ) : undefined
		} ).then( function ( r ) {
			if ( ! r.ok ) {
				throw new Error( String( r.status ) );
			}
			return r.json();
		} );
	}

	function payload( json ) {
		return json && json.data ? json.data : json;
	}

	function visibleBoxes() {
		var out = [];
		document.querySelectorAll( '#dashboard-widgets .postbox' ).forEach( function ( box ) {
			var h = box.querySelector( '.hndle, h2' );
			out.push( { id: box.id, title: h ? h.textContent.trim() : box.id, el: box } );
		} );
		var w = document.getElementById( WELCOME.domId );
		if ( w ) {
			var h2 = w.querySelector( 'h2' );
			out.push( { id: WELCOME.id, title: h2 ? h2.textContent.trim() : WELCOME.id, el: w } );
		}
		return out;
	}

	function save( id, hidden ) {
		note.textContent = t.saving;
		return request( 'POST', { items: [ { id: id, hidden: hidden } ] } ).then( function ( json ) {
			applyPayload( payload( json ) );
			note.textContent = t.saved + ( needsReload ? ' ' + t.reloadN : '' );
		} ).catch( function () {
			note.textContent = t.error;
			throw new Error( 'save' );
		} );
	}

	function applyPayload( p ) {
		state.rules = ( p && p.rules ) || {};
		( ( p && p.widgets ) || [] ).forEach( function ( w ) {
			state.titles[ w.id ] = w.title;
		} );
	}

	/* One list, one switch per widget (on = shown). The order is fixed when the dialog opens, a switch never moves a row. */
	var entries = [];

	function buildEntries() {
		var boxes = visibleBoxes();
		var seen = {};
		entries = [];
		boxes.forEach( function ( b ) {
			if ( state.rules[ b.id ] && state.rules[ b.id ].hidden ) {
				return;
			}
			seen[ b.id ] = true;
			entries.push( { id: b.id, title: b.title, el: b.el, on: true } );
		} );
		Object.keys( state.rules ).forEach( function ( id ) {
			if ( state.rules[ id ] && state.rules[ id ].hidden && ! seen[ id ] ) {
				entries.push( { id: id, title: state.titles[ id ] || id, el: null, on: false } );
			}
		} );
	}

	function switchRow( entry ) {
		var li = document.createElement( 'li' );
		var label = document.createElement( 'span' );
		label.textContent = entry.title;
		var sw = document.createElement( 'button' );
		sw.type = 'button';
		sw.className = 'uxs-dw-switch' + ( entry.on ? ' is-on' : '' );
		sw.setAttribute( 'role', 'switch' );
		sw.setAttribute( 'aria-checked', entry.on ? 'true' : 'false' );
		sw.setAttribute( 'aria-label', entry.title );
		sw.addEventListener( 'click', function () {
			var want = ! entry.on;
			sw.disabled = true;
			save( entry.id, ! want ).then( function () {
				entry.on = want;
				if ( entry.el ) {
					entry.el.style.display = want ? '' : 'none';
				} else if ( want ) {
					needsReload = true;
					note.textContent = t.saved + ' ' + t.reloadN;
				}
				sw.className = 'uxs-dw-switch' + ( want ? ' is-on' : '' );
				sw.setAttribute( 'aria-checked', want ? 'true' : 'false' );
				showReload();
			} ).catch( function () {
				/* the note already says what went wrong */
			} ).then( function () {
				sw.disabled = false;
			} );
		} );
		li.appendChild( label );
		li.appendChild( sw );
		return li;
	}

	function showReload() {
		var old = document.getElementById( 'uxs-dw-live-reload' );
		if ( ! needsReload || old ) {
			return;
		}
		var reload = document.createElement( 'button' );
		reload.type = 'button';
		reload.id = 'uxs-dw-live-reload';
		reload.className = 'button button-primary';
		reload.textContent = t.reload;
		reload.addEventListener( 'click', function () {
			window.location.reload();
		} );
		body.appendChild( reload );
	}

	function render() {
		body.textContent = '';
		buildEntries();
		var ul = document.createElement( 'ul' );
		ul.className = 'uxs-dw-live-list';
		if ( ! entries.length ) {
			var li = document.createElement( 'li' );
			li.textContent = t.none;
			ul.appendChild( li );
		}
		entries.forEach( function ( e ) {
			ul.appendChild( switchRow( e ) );
		} );
		body.appendChild( ul );
		showReload();
	}

	document.getElementById( 'uxs-dw-live-open' ).addEventListener( 'click', function () {
		note.textContent = '';
		dlg.showModal();
		request( 'GET' ).then( function ( json ) {
			applyPayload( payload( json ) );
			render();
		} ).catch( function () {
			note.textContent = t.error;
		} );
	} );
	document.getElementById( 'uxs-dw-live-close' ).addEventListener( 'click', function () {
		dlg.close();
	} );
	dlg.addEventListener( 'close', function () {
		if ( needsReload ) {
			window.location.reload();
		}
	} );
	}
}() );
