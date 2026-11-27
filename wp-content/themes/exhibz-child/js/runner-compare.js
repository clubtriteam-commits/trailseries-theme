/**
 * Runner comparison (/runner/?runner=A&vs=B): tabs for the common races
 * (everyone / each pair). Without JS every list is shown, one after another.
 */
( function () {
	'use strict';
	document.querySelectorAll( '[data-tsr-cmp-tabs]' ).forEach( function ( box ) {
		var bar = box.querySelector( '[role="tablist"]' );
		if ( ! bar ) { return; }
		var tabs = Array.prototype.slice.call( bar.querySelectorAll( '[role="tab"]' ) );
		var panels = tabs.map( function ( t ) { return document.getElementById( t.getAttribute( 'aria-controls' ) ); } );
		function show( i, focus ) {
			tabs.forEach( function ( t, j ) {
				t.setAttribute( 'aria-selected', i === j ? 'true' : 'false' );
				t.tabIndex = i === j ? 0 : -1;
				panels[ j ].hidden = i !== j;
			} );
			if ( focus ) { tabs[ i ].focus(); }
		}
		bar.hidden = false;
		box.classList.add( 'has-tabs' );
		show( 0, false );
		tabs.forEach( function ( t, i ) {
			t.addEventListener( 'click', function () { show( i, false ); } );
			t.addEventListener( 'keydown', function ( e ) {
				var d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
				if ( d ) { e.preventDefault(); show( ( i + d + tabs.length ) % tabs.length, true ); }
			} );
		} );
	} );
}() );
