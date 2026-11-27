/**
 * Results page (single ts_result): "Намери себе си" marks the rows whose
 * name or team contains the typed text and opens the sections that have
 * one; "Отвори / Затвори всички" toggles every section. Without JS the
 * tools stay hidden and the page works as before.
 */
( function () {
	'use strict';
	var box = document.querySelector( '[data-tsr-results-find]' );
	if ( ! box ) {
		return;
	}
	var input = box.querySelector( 'input' );
	var status = box.querySelector( '.tsr-rh__status' );
	var secs = Array.prototype.slice.call( document.querySelectorAll( '.tsr-result-hub__section' ) );
	var initial = secs.map( function ( s ) { return s.open; } );
	box.hidden = false;

	function norm( s ) {
		return s.toLowerCase().normalize( 'NFKD' ).replace( /[̀-ͯ]/g, '' );
	}
	var timer;
	input.addEventListener( 'input', function () {
		clearTimeout( timer );
		timer = setTimeout( run, 150 );
	} );
	function run() {
		var q = norm( input.value.trim() ), total = 0, first = null;
		secs.forEach( function ( s, i ) {
			var hits = 0;
			s.querySelectorAll( 'tbody tr' ).forEach( function ( tr ) {
				var cell = tr.querySelector( '.tsr-col-runner' );
				var on = q.length >= 2 && !! cell && norm( cell.textContent ).indexOf( q ) > -1;
				tr.classList.toggle( 'is-hit', on );
				if ( on ) {
					hits++;
					first = first || tr;
				}
			} );
			s.open = q.length >= 2 ? hits > 0 : initial[ i ];
			total += hits;
		} );
		status.textContent = q.length < 2 ? '' : ( total ? 'Намерени: ' + total : 'Няма такова име или отбор в тези резултати.' );
		if ( first ) {
			first.scrollIntoView( { block: 'center', behavior: window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' } );
		}
	}
	box.querySelectorAll( '[data-open]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			var open = '1' === b.dataset.open;
			secs.forEach( function ( s ) { s.open = open; } );
		} );
	} );
}() );
