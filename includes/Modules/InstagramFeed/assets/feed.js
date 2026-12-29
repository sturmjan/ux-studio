/**
 * UX1 Studio Instagram feed: arrows, autoplay, "Load more" and the popup.
 * Without this script every post is still a plain link to Instagram.
 */
( function () {
	'use strict';

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( text ) {
			node.textContent = text;
		}
		return node;
	}

	// Only web addresses and the sample pictures of the editor preview.
	function safe( url ) {
		return /^(https?:|\/|data:image\/svg\+xml;base64,)/i.test( url || '' ) ? url : '';
	}

	function move( feed, direction ) {
		var list = feed.querySelector( '.uxstudio-ig__list' );
		var item = list && list.querySelector( '.uxstudio-ig__item' );
		if ( ! item ) {
			return;
		}
		var step = item.getBoundingClientRect().width + parseFloat( getComputedStyle( list ).columnGap || 0 );
		var end = list.scrollWidth - list.clientWidth - 2;
		if ( direction > 0 && list.scrollLeft >= end ) {
			list.scrollTo( { left: 0, behavior: 'smooth' } );
		} else if ( direction < 0 && list.scrollLeft <= 2 ) {
			list.scrollTo( { left: list.scrollWidth, behavior: 'smooth' } );
		} else {
			list.scrollBy( { left: direction * step, behavior: 'smooth' } );
		}
	}

	var dialog = null;

	function openPopup( feed, link ) {
		// Posts still waiting behind "Load more" stay out.
		var links = Array.prototype.slice.call( feed.querySelectorAll( '.uxstudio-ig__item:not([hidden]) [data-ig-popup]' ) );
		var index = links.indexOf( link );

		if ( dialog ) {
			dialog.remove();
		}
		dialog = el( 'dialog', 'uxstudio-ig-popup' );
		var inner = el( 'div', 'uxstudio-ig-popup__inner' );
		var media = el( 'div', 'uxstudio-ig-popup__media' );
		var side = el( 'div', 'uxstudio-ig-popup__side' );
		inner.append( media, side );
		dialog.append( inner );

		function button( label, symbol, attr, value ) {
			var b = el( 'button', '', symbol );
			b.type = 'button';
			b.setAttribute( 'aria-label', label || '' );
			b.setAttribute( attr, value );
			dialog.append( b );
		}
		button( feed.dataset.labelClose, '\u00d7', 'data-close', '' );
		if ( links.length > 1 ) {
			button( feed.dataset.labelPrev, '\u2039', 'data-step', '-1' );
			button( feed.dataset.labelNext, '\u203a', 'data-step', '1' );
		}

		function show() {
			var data = links[ index ].dataset;
			media.textContent = '';
			side.textContent = '';
			var node;
			if ( safe( data.video ) ) {
				node = el( 'video' );
				node.src = safe( data.video );
				node.poster = safe( data.image );
				node.controls = true;
				node.autoplay = true;
				node.playsInline = true;
			} else if ( safe( data.image ) ) {
				node = el( 'img' );
				node.src = safe( data.image );
				node.alt = '';
			}
			if ( node ) {
				media.append( node );
			}

			if ( feed.dataset.user ) {
				var user = el( 'div', 'uxstudio-ig-popup__user' );
				if ( safe( feed.dataset.avatar ) ) {
					var avatar = el( 'img' );
					avatar.src = safe( feed.dataset.avatar );
					avatar.alt = '';
					user.append( avatar );
				}
				user.append( el( 'span', '', feed.dataset.user ) );
				side.append( user );
			}
			if ( data.caption ) {
				side.append( el( 'div', 'uxstudio-ig-popup__caption', data.caption ) );
			}
			if ( data.date ) {
				side.append( el( 'div', 'uxstudio-ig-popup__date', data.date ) );
			}
			if ( safe( data.link ) ) {
				var open = el( 'a', '', feed.dataset.labelOpen );
				open.href = safe( data.link );
				open.target = '_blank';
				open.rel = 'noopener noreferrer';
				side.append( open );
			}
		}

		function step( direction ) {
			index = ( index + direction + links.length ) % links.length;
			show();
		}

		dialog.addEventListener( 'click', function ( event ) {
			var target = event.target.closest( 'button' );
			if ( event.target === dialog || ( target && target.hasAttribute( 'data-close' ) ) ) {
				dialog.close();
			} else if ( target && target.dataset.step ) {
				step( Number( target.dataset.step ) );
			}
		} );
		dialog.addEventListener( 'keydown', function ( event ) {
			if ( links.length > 1 && ( 'ArrowLeft' === event.key || 'ArrowRight' === event.key ) ) {
				step( 'ArrowLeft' === event.key ? -1 : 1 );
			}
		} );
		dialog.addEventListener( 'close', function () {
			dialog.remove();
			dialog = null;
		} );

		show();
		document.body.append( dialog );
		dialog.showModal();
	}

	document.addEventListener( 'click', function ( event ) {
		var feed = event.target.closest && event.target.closest( '.uxstudio-ig' );
		if ( ! feed ) {
			return;
		}
		var arrow = event.target.closest( '[data-ig-move]' );
		if ( arrow ) {
			move( feed, Number( arrow.dataset.igMove ) );
			return;
		}
		var more = event.target.closest( '[data-ig-more]' );
		if ( more ) {
			var waiting = feed.querySelectorAll( '.uxstudio-ig__item[hidden]' );
			var count = Number( more.dataset.igMore );
			Array.prototype.slice.call( waiting, 0, count ).forEach( function ( item ) {
				item.hidden = false;
			} );
			if ( waiting.length <= count ) {
				more.parentNode.remove();
			}
			return;
		}
		var link = event.target.closest( '[data-ig-popup]' );
		if ( link && ! event.ctrlKey && ! event.metaKey && ! event.shiftKey && window.HTMLDialogElement ) {
			event.preventDefault();
			openPopup( feed, link );
		}
	} );

	function autoplay() {
		if ( window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
			return;
		}
		document.querySelectorAll( '.uxstudio-ig[data-autoplay]' ).forEach( function ( feed ) {
			var seconds = Number( feed.dataset.autoplay );
			if ( ! seconds || feed.dataset.playing ) {
				return;
			}
			feed.dataset.playing = '1';
			setInterval( function () {
				if ( ! dialog && ! feed.matches( ':hover, :focus-within' ) ) {
					move( feed, 1 );
				}
			}, seconds * 1000 );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', autoplay );
	} else {
		autoplay();
	}
}() );
