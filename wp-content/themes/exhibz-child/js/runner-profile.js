/**
 * Runner profile charts (/runner/): drawn as inline SVG from the JSON block
 * #tsr-rp-data that inc/runner.php prints. No library. The chart cards are
 * `hidden` in the markup and shown here, so without JS nothing empty appears.
 */
( function () {
	'use strict';
	var src = document.getElementById( 'tsr-rp-data' );
	if ( ! src ) {
		return;
	}
	var ROWS = JSON.parse( src.textContent );
	var fins = ROWS.filter( function ( r ) { return r.fin; } );
	var years = ROWS.map( function ( r ) { return r.y; } ).filter( function ( y, i, a ) { return a.indexOf( y ) === i; } ).sort();
	var COL = { 'short': '#00aadd', medium: '#0a1628', 'long': '#e05c1e' };
	var CAT = { 'short': 'къса', medium: 'средна', 'long': 'дълга' };
	var thisYear = years[ years.length - 1 ];

	function esc( s ) { return String( s ).replace( /[&<>"]/g, function ( c ) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ c ]; } ); }
	function hms( s ) { return Math.floor( s / 3600 ) + ':' + String( Math.floor( s % 3600 / 60 ) ).padStart( 2, '0' ) + ':' + String( s % 60 ).padStart( 2, '0' ); }
	function km( k ) { return String( +k ).replace( '.', ',' ) + ' км'; }
	function yy( y ) { return '’' + String( y ).slice( 2 ); }
	function avg( a ) { return a.length ? a.reduce( function ( t, x ) { return t + x; }, 0 ) / a.length : null; }
	function median( a ) { var s = a.slice().sort( function ( x, y ) { return x - y; } ); return s.length ? s[ Math.floor( s.length / 2 ) ] : null; }
	function box( name ) { return document.querySelector( '[data-chart="' + name + '"]' ); }
	function show( el ) { el.closest( '[data-tsr-rp-chart]' ).hidden = false; }

	// ── Form: one chip per start (percent of finishers beaten), a row per year ──
	// Owner 2026-11-28: the axis chart was hard to read (every dot sat at the top).
	( function () {
		var el = box( 'form' ), pts = fins.filter( function ( r ) { return r.pct !== null; } );
		if ( ! el || pts.length < 3 ) { return; }
		var clean = function ( a ) { return a.filter( function ( r ) { return r.pct !== null && ! r.odd; } ).map( function ( r ) { return r.pct; } ); };
		var band = function ( p ) { return p >= 90 ? 'a' : p >= 75 ? 'b' : p >= 50 ? 'c' : 'd'; };
		var all = avg( clean( pts ) ), per = [], best = null;
		years.forEach( function ( yr ) {
			var list = ROWS.filter( function ( r ) { return r.y === yr; } ), a = avg( clean( list ) );
			per.push( { y: yr, list: list, a: a } );
			if ( a !== null && ( best === null || Math.round( a ) >= Math.round( best.a ) ) ) { best = { y: yr, a: a }; }
		} );
		var last = null;
		per.forEach( function ( p ) { if ( p.a !== null ) { last = p; } } );
		var tile = function ( k, v, n ) { return '<div class="tsr-rp-form__tile"><small>' + k + '</small><b>' + v + '</b><span>' + n + '</span></div>'; };
		var s = '<div class="tsr-rp-form__tiles">';
		if ( all !== null ) { s += tile( 'Средно за всички години', 'пред ' + Math.round( all ) + '%', pts.length + ( pts.length === 1 ? ' финиш' : ' финиша' ) ); }
		if ( best && per.length > 1 ) { s += tile( 'Най-добра година', best.y, 'средно пред ' + Math.round( best.a ) + '%' ); }
		if ( last && per.length > 1 && all !== null ) {
			var d = Math.round( last.a ) - Math.round( all );
			s += tile( 'Последна година', last.y, 'пред ' + Math.round( last.a ) + '% · ' + ( d === 0 ? 'колкото средното' : ( d > 0 ? 'с ' + d + ' над средното' : 'с ' + ( -d ) + ' под средното' ) ) );
		}
		s += '</div>';
		var chips = [];
		per.slice().reverse().forEach( function ( p ) {
			s += '<div class="tsr-rp-fy"><b class="tsr-rp-fy__y">' + ( p.y || '-' ) + '</b><div class="tsr-rp-fy__c">';
			p.list.forEach( function ( r ) {
				var i = chips.push( r ) - 1, has = r.fin && r.pct !== null;
				s += '<button type="button" class="tsr-rp-chip is-' + ( has ? band( r.pct ) : 'x' ) + ( r.odd ? ' is-odd' : '' ) + '" data-i="' + i + '" aria-label="' + esc( r.e + ' ' + r.y + ( has ? ': пред ' + r.pct + '%' : ': без финиш' ) ) + '">' + ( has ? r.pct : 'DNF' ) + '</button>';
			} );
			s += '</div><div class="tsr-rp-fy__a">' + ( p.a !== null ? '<b>' + Math.round( p.a ) + '%</b>' : '<b>-</b>' ) + p.list.length + ( p.list.length === 1 ? ' старт' : ' старта' ) + '</div></div>';
		} );
		el.innerHTML = s;
		show( el );
		var out = el.parentNode.querySelector( '.tsr-rp-readout' );
		el.querySelectorAll( '.tsr-rp-chip' ).forEach( function ( c ) {
			c.addEventListener( 'click', function () {
				el.querySelectorAll( '.tsr-rp-chip.is-on' ).forEach( function ( o ) { o.classList.remove( 'is-on' ); } );
				c.classList.add( 'is-on' );
				var r = chips[ +c.dataset.i ], has = r.fin && r.pct !== null;
				out.innerHTML = '<b>' + esc( r.e + ' ' + r.y ) + '</b>' + ( r.km ? ' · ' + esc( km( r.km ) ) + ( CAT[ r.cat ] ? ' (' + CAT[ r.cat ] + ')' : '' ) : '' ) +
					( has ? ' · място ' + r.pl + ' от ' + r.n + ' · ' + hms( r.sec ) + ' · пред <b>' + r.pct + '%</b>' + ( r.odd ? ' · скъсено трасе?' : '' ) : ' · без финиш' );
			} );
		} );
	}() );

	// ── Volume: km and starts per year ───────────────────────────────
	( function () {
		var el = box( 'volume' );
		if ( ! el || years.length < 2 ) { return; }
		var W = 340, H = 170, L = 6, T = 18, B = 22, ph = H - T - B, bw = ( W - 2 * L ) / years.length;
		var sums = years.map( function ( yr ) { return fins.filter( function ( r ) { return r.y === yr; } ).reduce( function ( t, r ) { return t + ( r.k || 0 ); }, 0 ); } ), mx = Math.max.apply( null, sums ) || 1;
		var s = '<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Километри и стартове по години">';
		years.forEach( function ( yr, i ) {
			var h = Math.max( 2, ph * sums[ i ] / mx ), w = Math.min( bw - 8, 44 ), x0 = L + i * bw + ( bw - w ) / 2, cnt = ROWS.filter( function ( r ) { return r.y === yr; } ).length;
			s += '<rect x="' + x0 + '" y="' + ( T + ph - h ) + '" width="' + w + '" height="' + h + '" rx="5" fill="' + ( yr === thisYear ? '#e05c1e' : '#0088bb' ) + '"/>' +
				'<text x="' + ( x0 + w / 2 ) + '" y="' + ( T + ph - h - 5 ) + '" text-anchor="middle" style="fill:#111827;font-weight:700">' + cnt + '</text>' +
				( h > 18 && w > 18 ? '<text x="' + ( x0 + w / 2 ) + '" y="' + ( T + ph - h + 13 ) + '" text-anchor="middle" style="fill:#fff;font-size:9px">' + Math.round( sums[ i ] ) + '</text>' : '' ) +
				'<text x="' + ( x0 + w / 2 ) + '" y="' + ( H - 6 ) + '" text-anchor="middle">' + yy( yr ) + '</text>';
		} );
		el.innerHTML = s + '</svg>';
		show( el );
	}() );

	// ── Terrain-adjusted pace: yearly median ─────────────────────────
	( function () {
		var el = box( 'pace' );
		if ( ! el ) { return; }
		var ys = [], v = [];
		years.forEach( function ( yr ) {
			var m = median( fins.filter( function ( r ) { return r.y === yr && r.eff !== null && ! r.odd; } ).map( function ( r ) { return r.eff; } ) );
			if ( m !== null ) { ys.push( yr ); v.push( m ); }
		} );
		if ( ys.length < 2 ) { return; }
		var W = 340, H = 150, L = 34, R = 10, T = 16, B = 22, pw = W - L - R, ph = H - T - B;
		var lo = Math.floor( Math.min.apply( null, v ) * 2 ) / 2 - 0.5, hi = Math.ceil( Math.max.apply( null, v ) * 2 ) / 2 + 0.5;
		var x = function ( i ) { return L + pw * i / ( ys.length - 1 ); }, y = function ( t ) { return T + ph * ( t - lo ) / ( hi - lo ); };
		var mm = function ( t ) { var m = Math.floor( t ), sec = Math.round( ( t - m ) * 60 ); if ( sec === 60 ) { m++; sec = 0; } return m + ':' + String( sec ).padStart( 2, '0' ); };
		var step = ( hi - lo ) > 4 ? 1 : 0.5, s = '<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Медианно изравнено темпо по години">';
		for ( var t = lo; t <= hi + 0.001; t += step ) { s += '<line x1="' + L + '" x2="' + ( W - R ) + '" y1="' + y( t ) + '" y2="' + y( t ) + '" stroke="#e2e6ea"/><text x="' + ( L - 5 ) + '" y="' + ( y( t ) + 3 ) + '" text-anchor="end">' + mm( t ) + '</text>'; }
		s += '<path d="' + v.map( function ( t, i ) { return ( i ? 'L' : 'M' ) + x( i ) + ' ' + y( t ); } ).join( '' ) + '" fill="none" stroke="#0a1628" stroke-width="2.5" stroke-linejoin="round"/>';
		var bi = v.indexOf( Math.min.apply( null, v ) );
		ys.forEach( function ( yr, i ) { s += '<circle cx="' + x( i ) + '" cy="' + y( v[ i ] ) + '" r="' + ( i === bi ? 5.5 : 4 ) + '" fill="' + ( i === bi ? '#16a34a' : '#0a1628' ) + '" stroke="#fff" stroke-width="1.5"/><text x="' + x( i ) + '" y="' + ( H - 6 ) + '" text-anchor="middle">' + yy( yr ) + '</text>'; } );
		s += '<text x="' + Math.min( Math.max( x( bi ), L + 36 ), W - R - 36 ) + '" y="' + ( y( v[ bi ] ) - 9 ) + '" text-anchor="middle" style="fill:#14532d;font-weight:700">' + mm( v[ bi ] ) + ' най-бърз</text>';
		el.innerHTML = s + '</svg>';
		show( el );
	}() );
}() );
