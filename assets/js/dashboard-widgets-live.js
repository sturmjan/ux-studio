/*
 * Live editor of the wp-admin dashboard (administrators). Every widget of the module screen is listed with its
 * switches: "Enabled" (the widgets of UX1 Studio), "Shown" (hide for everybody) and "Show to" (roles). Each change is
 * saved at once through the module's REST route, and the box on the page follows when it can.
 */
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
		// The welcome panel is not a postbox; its DOM id differs from the widget id.
		var DOM_ID = { dashboard_welcome: 'welcome-panel' };
		var state = { rules: {}, toggles: {}, widgets: [], roles: [] };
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

		function applyPayload( json ) {
			var p = json && json.data ? json.data : json;
			state.rules = ( p && p.rules && ! Array.isArray( p.rules ) ) ? p.rules : {};
			state.toggles = ( p && p.toggles && ! Array.isArray( p.toggles ) ) ? p.toggles : {};
			state.widgets = ( p && p.widgets ) || [];
			state.roles = ( p && p.roles ) || [];
		}

		function save( body_ ) {
			note.textContent = t.saving;
			return request( 'POST', body_ ).then( function ( json ) {
				applyPayload( json );
				note.textContent = t.saved + ( needsReload ? ' ' + t.reloadN : '' );
			} ).catch( function ( e ) {
				note.textContent = t.error;
				throw e;
			} );
		}

		function boxOf( id ) {
			return document.getElementById( DOM_ID[ id ] || id );
		}

		function markReload() {
			needsReload = true;
			if ( ! document.getElementById( 'uxs-dw-live-reload' ) ) {
				var b = document.createElement( 'button' );
				b.type = 'button';
				b.id = 'uxs-dw-live-reload';
				b.className = 'button button-primary';
				b.textContent = t.reload;
				b.addEventListener( 'click', function () {
					window.location.reload();
				} );
				document.getElementById( 'uxs-dw-live-actions' ).prepend( b );
			}
		}

		/** A switch button; onChange( want ) returns a promise, the switch follows when it resolves. */
		function makeSwitch( label, on, onChange ) {
			var sw = document.createElement( 'button' );
			sw.type = 'button';
			sw.setAttribute( 'role', 'switch' );
			sw.setAttribute( 'aria-label', label );
			function paint( v ) {
				sw.className = 'uxs-dw-switch' + ( v ? ' is-on' : '' );
				sw.setAttribute( 'aria-checked', v ? 'true' : 'false' );
			}
			paint( on );
			sw.addEventListener( 'click', function () {
				var want = sw.getAttribute( 'aria-checked' ) !== 'true';
				sw.disabled = true;
				onChange( want ).then( function () {
					paint( want );
				} ).catch( function () {
					/* the note says what went wrong */
				} ).then( function () {
					sw.disabled = false;
				} );
			} );
			return sw;
		}

		function cell( cls ) {
			var d = document.createElement( 'div' );
			d.className = 'uxs-dw-cell ' + cls;
			return d;
		}

		function rolesSummary( roles ) {
			if ( ! roles.length ) {
				return t.everybody;
			}
			var names = state.roles.filter( function ( r ) {
				return roles.indexOf( r.id ) !== -1;
			} ).map( function ( r ) {
				return r.name;
			} );
			return names.length > 2 ? names.slice( 0, 2 ).join( ', ' ) + ' +' + ( names.length - 2 ) : names.join( ', ' );
		}

		function rolesCell( w ) {
			var det = document.createElement( 'details' );
			det.className = 'uxs-dw-roles';
			var sum = document.createElement( 'summary' );
			var current = function () {
				return ( state.rules[ w.id ] && state.rules[ w.id ].roles ) || [];
			};
			sum.textContent = rolesSummary( current() );
			det.appendChild( sum );
			var box = document.createElement( 'div' );
			box.className = 'uxs-dw-roles__list';
			state.roles.forEach( function ( r ) {
				var lab = document.createElement( 'label' );
				var cb = document.createElement( 'input' );
				cb.type = 'checkbox';
				// No role selected means everybody: show every box ticked then.
				cb.checked = ! current().length || current().indexOf( r.id ) !== -1;
				cb.addEventListener( 'change', function () {
					var ticked = [];
					box.querySelectorAll( 'input' ).forEach( function ( x, i ) {
						if ( x.checked ) {
							ticked.push( state.roles[ i ].id );
						}
					} );
					if ( ! ticked.length ) {
						cb.checked = true; // at least one role
						return;
					}
					// Every role ticked = everybody (the server stores no roles then).
					var all = ticked.length === state.roles.length;
					box.querySelectorAll( 'input' ).forEach( function ( x ) {
						x.disabled = true;
					} );
					save( { items: [ { id: w.id, roles: all ? [] : ticked } ] } ).then( function () {
						sum.textContent = rolesSummary( current() );
					} ).catch( function () {
						cb.checked = ! cb.checked;
					} ).then( function () {
						box.querySelectorAll( 'input' ).forEach( function ( x ) {
							x.disabled = false;
						} );
					} );
				} );
				lab.appendChild( cb );
				lab.appendChild( document.createTextNode( ' ' + r.name ) );
				box.appendChild( lab );
			} );
			det.appendChild( box );
			return det;
		}

		function widgetRow( w ) {
			var row = document.createElement( 'div' );
			row.className = 'uxs-dw-row';
			row.setAttribute( 'role', 'row' );

			var c1 = cell( 'uxs-dw-cell--title' );
			var name = document.createElement( 'strong' );
			name.textContent = w.title;
			c1.appendChild( name );
			if ( w.type_name ) {
				var src = document.createElement( 'small' );
				src.textContent = w.type_name;
				c1.appendChild( src );
			}
			row.appendChild( c1 );

			var c2 = cell( 'uxs-dw-cell--switch' );
			if ( w.toggle && w.state !== 'module_off' ) {
				var enabled = w.toggle.key in state.toggles ? !! state.toggles[ w.toggle.key ] : !! w.toggle.enabled;
				c2.appendChild( makeSwitch( t.enabled + ': ' + w.title, enabled, function ( want ) {
					var data = {};
					data[ w.toggle.key ] = want;
					return save( { toggles: data } ).then( function () {
						if ( ! want && boxOf( w.id ) ) {
							boxOf( w.id ).style.display = 'none';
						} else {
							markReload();
						}
					} );
				} ) );
			} else {
				var off = document.createElement( 'span' );
				off.className = 'uxs-dw-muted';
				off.textContent = w.state === 'module_off' ? t.moduleOff : '–';
				c2.appendChild( off );
			}
			row.appendChild( c2 );

			var c3 = cell( 'uxs-dw-cell--switch' );
			var hidden = !! ( state.rules[ w.id ] && state.rules[ w.id ].hidden );
			c3.appendChild( makeSwitch( t.shown + ': ' + w.title, ! hidden, function ( want ) {
				return save( { items: [ { id: w.id, hidden: ! want } ] } ).then( function () {
					var el = boxOf( w.id );
					if ( el ) {
						el.style.display = want ? '' : 'none';
					} else if ( want ) {
						markReload();
					}
				} );
			} ) );
			row.appendChild( c3 );

			var c4 = cell( 'uxs-dw-cell--roles' );
			c4.appendChild( rolesCell( w ) );
			row.appendChild( c4 );
			return row;
		}

		function render() {
			body.textContent = '';
			var head = document.createElement( 'div' );
			head.className = 'uxs-dw-row uxs-dw-row--head';
			[ t.widget, t.enabled, t.shown, t.showTo ].forEach( function ( label, i ) {
				var c = cell( i === 0 ? 'uxs-dw-cell--title' : ( i < 3 ? 'uxs-dw-cell--switch' : 'uxs-dw-cell--roles' ) );
				c.textContent = label;
				head.appendChild( c );
			} );
			body.appendChild( head );
			var list = state.widgets.filter( function ( w ) {
				return ! w.stale;
			} ).sort( function ( a, b ) {
				return a.title.localeCompare( b.title );
			} );
			if ( ! list.length ) {
				var p = document.createElement( 'p' );
				p.textContent = t.none;
				body.appendChild( p );
			}
			list.forEach( function ( w ) {
				body.appendChild( widgetRow( w ) );
			} );
		}

		document.getElementById( 'uxs-dw-live-open' ).addEventListener( 'click', function () {
			note.textContent = t.loading;
			body.textContent = '';
			dlg.showModal();
			request( 'GET' ).then( function ( json ) {
				applyPayload( json );
				note.textContent = '';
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
