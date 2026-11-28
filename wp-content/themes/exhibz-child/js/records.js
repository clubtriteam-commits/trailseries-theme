/**
 * /rekordi/: search by race or runner, men / women / both, and keep the
 * toolbar under the fixed site header.
 */
( function () {
	'use strict';
	var root = document.querySelector( '[data-tsr-rec]' );
	if ( ! root ) {
		return;
	}
	var bar = root.querySelector( '[data-tsr-rec-bar]' );
	var head = document.getElementById( 'masthead' );
	function place() {
		if ( bar ) {
			bar.style.top = ( head ? Math.round( head.getBoundingClientRect().height ) : 0 ) + 'px';
		}
	}
	place();
	window.addEventListener( 'resize', place );

	var q = root.querySelector( '[data-tsr-rec-q]' );
	var empty = root.querySelector( '[data-tsr-rec-empty]' );
	var items = root.querySelectorAll( '.tsr-rec__card, .tsr-rec__old' );
	if ( q ) {
		q.addEventListener( 'input', function () {
			var v = q.value.trim().toLowerCase(), shown = 0;
			items.forEach( function ( el ) {
				var hit = '' === v || ( el.getAttribute( 'data-s' ) || '' ).indexOf( v ) >= 0;
				el.hidden = ! hit;
				if ( hit ) {
					shown++;
					if ( '' !== v && 'DETAILS' === el.tagName ) {
						el.open = true;
					}
				}
			} );
			if ( empty ) {
				empty.hidden = shown > 0;
			}
		} );
	}

	root.querySelectorAll( '.tsr-rec__seg button' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			root.querySelectorAll( '.tsr-rec__seg button' ).forEach( function ( o ) {
				o.setAttribute( 'aria-pressed', o === b ? 'true' : 'false' );
			} );
			root.classList.remove( 'is-only-m', 'is-only-f' );
			if ( b.getAttribute( 'data-g' ) ) {
				root.classList.add( 'is-only-' + b.getAttribute( 'data-g' ) );
			}
		} );
	} );
}() );
