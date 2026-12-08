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

	function row( title, label, onClick ) {
		var li = document.createElement( 'li' );
		var span = document.createElement( 'span' );
		span.textContent = title;
		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'button button-small';
		btn.textContent = label;
		btn.addEventListener( 'click', function () {
			btn.disabled = true;
			onClick( li, btn );
		} );
		li.appendChild( span );
		li.appendChild( btn );
		return li;
	}

	function section( heading, items ) {
		var h = document.createElement( 'h3' );
		h.textContent = heading;
		body.appendChild( h );
		var ul = document.createElement( 'ul' );
		ul.className = 'uxs-dw-live-list';
		if ( ! items.length ) {
			var li = document.createElement( 'li' );
			li.textContent = t.none;
			ul.appendChild( li );
		}
		items.forEach( function ( li ) {
			ul.appendChild( li );
		} );
		body.appendChild( ul );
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

	function render() {
		body.textContent = '';
		var shown = visibleBoxes().filter( function ( b ) {
			return ! ( state.rules[ b.id ] && state.rules[ b.id ].hidden );
		} ).map( function ( b ) {
			return row( b.title, t.hide, function ( li, btn ) {
				save( b.id, true ).then( function () {
					b.el.style.display = 'none';
					render();
				} ).catch( function () {
					btn.disabled = false;
				} );
			} );
		} );
		var hiddenIds = Object.keys( state.rules ).filter( function ( id ) {
			return state.rules[ id ] && state.rules[ id ].hidden;
		} );
		var hiddenRows = hiddenIds.map( function ( id ) {
			return row( state.titles[ id ] || id, t.show, function ( li, btn ) {
				save( id, false ).then( function () {
					needsReload = true;
					note.textContent = t.saved + ' ' + t.reloadN;
					render();
				} ).catch( function () {
					btn.disabled = false;
				} );
			} );
		} );
		section( t.visible, shown );
		section( t.hidden, hiddenRows );
		if ( needsReload ) {
			var reload = document.createElement( 'button' );
			reload.type = 'button';
			reload.className = 'button button-primary';
			reload.textContent = t.reload;
			reload.addEventListener( 'click', function () {
				window.location.reload();
			} );
			body.appendChild( reload );
		}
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
