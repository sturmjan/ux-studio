/**
 * Drag and drop ordering of a wp-admin list table (jQuery UI sortable from WordPress core).
 *
 * SortableJS was dropped: on table rows its drag made the dragged row and the
 * pointer jump around.
 */
( function ( $ ) {
	'use strict';

	$( function () {
		var cfg = window.uxStudioPostOrder;
		var list = document.getElementById( 'the-list' );
		var ROW = 'tr[id^="post-"]';

		if ( ! cfg || ! list || ! $( list ).children( ROW ).length ) {
			return;
		}

		var $list = $( list );
		var children = [];

		function rowId( row ) {
			return parseInt( row.id.replace( 'post-', '' ), 10 );
		}

		function level( row ) {
			var match = /(?:^|\s)level-(\d+)/.exec( row.className );
			return match ? parseInt( match[ 1 ], 10 ) : 0;
		}

		function parentId( row ) {
			return parseInt( $( row ).find( '.post_parent' ).text(), 10 ) || 0;
		}

		// A child row must still sit under its own parent (rows whose parent is not on screen are free).
		function treeIsValid() {
			var stack = [];
			return $list.children( ROW ).toArray().every( function ( row ) {
				var depth = level( row );
				var ok = 0 === depth || ! stack[ depth - 1 ] || stack[ depth - 1 ] === parentId( row );
				stack.length = depth;
				stack[ depth ] = rowId( row );
				return ok;
			} );
		}

		function toast( message, isError, keep ) {
			$( '.uxstudio-order-toast' ).remove();
			var $toast = $( '<div class="uxstudio-order-toast" role="status"></div>' ).text( message ).toggleClass( 'is-error', !! isError ).appendTo( document.body );
			if ( ! keep ) {
				window.setTimeout( function () {
					$toast.remove();
				}, isError ? 8000 : 2000 );
			}
		}

		function save() {
			var items = $list.children( ROW ).toArray().map( function ( row, index ) {
				return { id: rowId( row ), order: index + 1 };
			} );

			toast( cfg.i18n.updating, false, true );
			$list.sortable( 'disable' );

			window.fetch( cfg.restUrl + '/post-order/reorder', {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.restNonce },
				body: JSON.stringify( { items: items } ),
			} )
				.then( function ( response ) {
					return response.json().then( function ( body ) {
						if ( ! response.ok ) {
							throw new Error( body && body.message ? body.message : cfg.i18n.failed );
						}
						return body;
					} );
				} )
				.then( function ( body ) {
					var data = body.data || {};
					if ( data.errors && data.errors.length ) {
						throw new Error( data.errors[ 0 ].message );
					}
					// Keep the "Order" column and the Quick Edit values in step.
					$.each( data.order || {}, function ( id, order ) {
						$( '#post-' + id ).find( 'td.column-uxstudio_order' ).text( order );
						$( '#inline_' + id ).find( '.menu_order' ).text( order );
					} );
					$list.sortable( 'enable' );
					toast( cfg.i18n.saved );
				} )
				.catch( function ( error ) {
					// The screen no longer shows what is stored: say why and reload.
					toast( error.message || cfg.i18n.failed, true );
					window.setTimeout( function () {
						window.location.reload();
					}, 3000 );
				} );
		}

		function addGrips() {
			$list.children( ROW ).each( function () {
				if ( this.cells[ 0 ] && ! this.querySelector( '.uxstudio-grip' ) ) {
					$( '<span class="uxstudio-grip" aria-hidden="true">⋮⋮</span>' ).attr( 'title', cfg.i18n.move ).appendTo( this.cells[ 0 ] );
				}
			} );
		}

		addGrips();
		// Quick Edit swaps a row for fresh server HTML, which has no grip.
		new window.MutationObserver( addGrips ).observe( list, { childList: true } );
		$list.addClass( 'uxstudio-sortable-enabled' );

		// The folder manager makes rows natively draggable (drop onto a folder). On such
		// rows ordering starts from the grip only, everywhere else from the whole row.
		list.addEventListener(
			'mousedown',
			function ( event ) {
				var row = event.target.closest( ROW );
				if ( ! row || ! row.hasAttribute( 'draggable' ) ) {
					return;
				}
				if ( ! event.target.closest( '.uxstudio-grip' ) ) {
					event.stopPropagation();
					return;
				}
				row.removeAttribute( 'draggable' );
				document.addEventListener(
					'mouseup',
					function () {
						row.setAttribute( 'draggable', 'true' );
					},
					{ once: true }
				);
			},
			true
		);

		$list.sortable( {
			items: '> ' + ROW,
			axis: 'y',
			cursor: 'move',
			distance: 4,
			tolerance: 'pointer',
			containment: 'parent',
			cancel: 'input, textarea, button, select, option, a, .inline-edit-row',
			helper: function ( event, row ) {
				// A row taken out of the table would lose its column widths.
				row.children().each( function () {
					$( this ).width( $( this ).width() );
				} );
				return row;
			},
			start: function ( event, ui ) {
				var row = ui.item[ 0 ];
				var depth = level( row );
				var next = ui.item.next();

				// Child pages travel with their parent.
				children = [];
				while ( next.length ) {
					if ( next.is( ROW ) ) {
						if ( level( next[ 0 ] ) <= depth ) {
							break;
						}
						children.push( next[ 0 ] );
					}
					next = next.next();
				}
				$( children ).hide();
				ui.placeholder.height( ui.item.outerHeight() ).html( '<td colspan="' + row.cells.length + '"></td>' );
				// Positions were cached before the children were hidden.
				$list.sortable( 'refreshPositions' );
			},
			stop: function ( event, ui ) {
				ui.item.children().css( 'width', '' );
				ui.item.after( $( children ).show() );
				if ( ! treeIsValid() ) {
					$list.sortable( 'cancel' );
					ui.item.after( $( children ) );
				}
				children = [];
			},
			update: function () {
				// Runs before stop(): wait until children are back under their parent.
				window.setTimeout( function () {
					if ( treeIsValid() ) {
						save();
					}
				}, 0 );
			},
		} );
	} );
} )( window.jQuery );
