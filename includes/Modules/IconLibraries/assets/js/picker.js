/* Icon picker shared by the block editor, the classic editor and the menu screen: window.uxsIconPicker.open( onPick ). */
( function () {
	'use strict';
	var config = window.uxStudioIconPicker || { libraries: {}, i18n: {} };
	var t = config.i18n;

	function el( tag, props, children ) {
		var node = document.createElement( tag );
		Object.keys( props || {} ).forEach( function ( key ) {
			node[ key ] = props[ key ];
		} );
		( children || [] ).forEach( function ( child ) {
			node.appendChild( child );
		} );
		return node;
	}

	function open( onPick ) {
		var offset = 0;
		var request = 0;
		var opener = document.activeElement;
		var search = el( 'input', { type: 'search', placeholder: t.search, className: 'uxs-picker__search' } );
		search.setAttribute( 'aria-label', t.search );
		var library = el( 'select', {}, [ el( 'option', { value: '', textContent: t.all } ) ] );
		library.setAttribute( 'aria-label', t.library );
		Object.keys( config.libraries ).forEach( function ( id ) {
			library.appendChild( el( 'option', { value: id, textContent: config.libraries[ id ] } ) );
		} );
		var grid = el( 'div', { className: 'uxs-picker__grid' } );
		var status = el( 'p', { className: 'uxs-picker__status' } );
		status.setAttribute( 'role', 'status' );
		var more = el( 'button', { type: 'button', className: 'button', textContent: t.more, hidden: true } );
		var close = el( 'button', { type: 'button', className: 'button', textContent: t.close } );
		var dialog = el( 'dialog', { className: 'uxs-picker' }, [
			el( 'div', { className: 'uxs-picker__head' }, [ el( 'h2', { textContent: t.title } ), close ] ),
			el( 'div', { className: 'uxs-picker__filters' }, [ search, library ] ),
			status,
			grid,
			more,
			el( 'p', { className: 'uxs-picker__note', textContent: t.note } ),
		] );

		function done() {
			dialog.close();
			dialog.remove();
			if ( opener && opener.focus ) {
				opener.focus();
			}
		}

		function pick( item, button ) {
			button.disabled = true;
			window.wp
				.apiFetch( { path: '/uxstudio/v1/icons/set', method: 'POST', data: { ref: item.ref } } )
				.then( function ( response ) {
					done();
					onPick( item.ref, response.data.svg );
				} )
				.catch( function ( error ) {
					button.disabled = false;
					status.textContent = ( error && error.message ) || t.failed;
				} );
		}

		function load( reset ) {
			var current = ++request;
			if ( reset ) {
				offset = 0;
			}
			window.wp
				.apiFetch( {
					path: '/uxstudio/v1/icons/search?q=' + encodeURIComponent( search.value ) + '&library=' + encodeURIComponent( library.value ) + '&offset=' + offset,
				} )
				.then( function ( response ) {
					if ( current !== request ) {
						return;
					}
					if ( reset ) {
						grid.textContent = '';
					}
					response.data.items.forEach( function ( item ) {
						var preview = el( 'span', { className: 'uxs-picker__preview' } );
						preview.style.maskImage = preview.style.webkitMaskImage = 'url("' + item.url + '")';
						var button = el( 'button', { type: 'button', className: 'uxs-picker__item', title: item.ref }, [
							preview,
							el( 'span', { textContent: item.name } ),
							el( 'small', { textContent: config.libraries[ item.library ] || item.library } ),
						] );
						button.setAttribute( 'aria-label', item.ref );
						button.addEventListener( 'click', function () {
							pick( item, button );
						} );
						grid.appendChild( button );
					} );
					offset = grid.children.length;
					status.textContent = response.data.total ? '' : t.none;
					more.hidden = offset >= response.data.total;
				} )
				.catch( function ( error ) {
					status.textContent = ( error && error.message ) || t.failed;
				} );
		}

		var timer;
		search.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( function () {
				load( true );
			}, 250 );
		} );
		library.addEventListener( 'change', function () {
			load( true );
		} );
		more.addEventListener( 'click', function () {
			load( false );
		} );
		close.addEventListener( 'click', done );
		dialog.addEventListener( 'cancel', function ( event ) {
			event.preventDefault();
			done();
		} );

		document.body.appendChild( dialog );
		dialog.showModal();
		search.focus();
		load( true );
	}

	window.uxsIconPicker = { open: open };

	// Classic editor button.
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest && event.target.closest( '.uxs-icon-insert' );
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		window.wpActiveEditor = button.getAttribute( 'data-editor' );
		open( function ( ref ) {
			if ( window.send_to_editor ) {
				window.send_to_editor( '[uxs_icon name="' + ref + '"]' );
			}
		} );
	} );
} )();
