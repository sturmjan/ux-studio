/**
 * UX1 Studio - CSP source collector (audit and test mode).
 *
 * The policy is sent without report-uri, so the browser itself posts nothing. This script picks the violations up,
 * drops repeats (a video stream is one source, not one report per segment) and sends one small batch.
 */
( function () {
	'use strict';
	var tag = document.currentScript;
	if ( ! tag || ! window.navigator.sendBeacon || ! window.Blob ) {
		return;
	}
	var endpoint = tag.getAttribute( 'data-endpoint' );
	var rate = parseInt( tag.getAttribute( 'data-rate' ), 10 );
	if ( ! endpoint || ! ( rate > 0 ) ) {
		return;
	}

	var DAY = 86400000;
	var now = Date.now();
	// Pause and sleep are judged here, not by leaving the tag out: a cached page must be able to wake up again.
	if ( now < 1000 * ( tag.getAttribute( 'data-pause' ) || 0 ) ) {
		return;
	}
	var since = 1000 * ( tag.getAttribute( 'data-sleep-since' ) || 0 );
	if ( since && Math.floor( ( now - since ) / DAY ) % 7 !== 0 ) {
		return;
	}
	// A new mode period (the signed tag in the endpoint) wants to hear about every source again.
	var period = ( /[?&]p=([^&]*)/.exec( endpoint ) || [] )[ 1 ] || '';
	var store = { lot: Math.random() * 100, day: now, seen: {}, period: period };
	try {
		var saved = JSON.parse( window.localStorage.getItem( 'uxsCsp' ) );
		if ( saved && saved.seen && now - saved.day < DAY ) {
			store = saved;
		}
	} catch ( e ) {}
	if ( store.period !== period ) {
		store.period = period;
		store.seen = {};
	}
	function save() {
		try {
			window.localStorage.setItem( 'uxsCsp', JSON.stringify( store ) );
		} catch ( e ) {}
	}
	save();
	// The same visitor stays in or out for a day, whatever the page cache does.
	if ( store.lot >= rate ) {
		return;
	}

	var queue = [];
	var sent = 0;
	var timer = null;

	function strip( url ) {
		return String( url || '' ).split( /[?#]/ )[ 0 ].slice( 0, 500 );
	}

	function flush() {
		window.clearTimeout( timer );
		timer = null;
		if ( ! queue.length || sent >= 3 ) {
			return;
		}
		// The server drops a body over 16 kB, so a batch is filled by size.
		var batch = [];
		var size = 0;
		while ( queue.length && batch.length < 20 ) {
			size += JSON.stringify( queue[ 0 ].report ).length + 1;
			if ( batch.length && size > 12000 ) {
				break;
			}
			batch.push( queue.shift() );
		}
		var body = new window.Blob( [ JSON.stringify( batch.map( function ( item ) {
			return item.report;
		} ) ) ], { type: 'text/plain' } );
		if ( ! window.navigator.sendBeacon( endpoint, body ) ) {
			return;
		}
		sent++;
		batch.forEach( function ( item ) {
			store.seen[ item.key ] = 1;
		} );
		save();
		if ( queue.length && sent < 3 ) {
			timer = window.setTimeout( flush, 5000 );
		}
	}

	var queued = {};
	document.addEventListener( 'securitypolicyviolation', function ( e ) {
		if ( e.disposition === 'enforce' || sent >= 3 ) {
			return;
		}
		var blocked = strip( e.blockedURI );
		var source = strip( e.sourceFile );
		if ( /^(chrome|moz|safari|safari-web|ms-browser|edge)-extension|^about|^webviewprogressproxy/.test( blocked + ' ' ) || /-extension:/.test( source ) ) {
			return;
		}
		var origin = /^[a-z]+:\/\/[^/]+/i.exec( blocked );
		var key = e.effectiveDirective + ' ' + ( origin ? origin[ 0 ] : blocked + ' ' + source + ':' + e.lineNumber );
		if ( store.seen[ key ] || queued[ key ] || Object.keys( queued ).length >= 40 ) {
			return;
		}
		queued[ key ] = true;
		queue.push( {
			key: key,
			report: {
				type: 'csp-violation',
				body: {
					documentURL: strip( e.documentURI ),
					blockedURL: blocked,
					effectiveDirective: e.effectiveDirective,
					sourceFile: source,
					lineNumber: e.lineNumber,
					sample: String( e.sample || '' ).slice( 0, 100 )
				}
			}
		} );
		if ( timer === null ) {
			timer = window.setTimeout( flush, sent ? 30000 : 10000 );
		}
	} );

	window.addEventListener( 'pagehide', flush );
	document.addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState === 'hidden' ) {
			flush();
		}
	} );
}() );
