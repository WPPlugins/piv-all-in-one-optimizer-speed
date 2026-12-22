/* All-in-One Optimizer: reports class names that scripts add after the HTML was delivered (they must not be removed by "Remove unused CSS"). */
( function ( window, document ) {
	'use strict';

	var cfg = window.LumenDyn;
	if ( ! cfg || window.lumenDynRan || ! window.fetch || ! window.MutationObserver || navigator.webdriver ) {
		return;
	}
	window.lumenDynRan = true;

	var storeKey = 'lumenDyn:' + window.location.pathname;
	try { if ( window.sessionStorage.getItem( storeKey ) ) { return; } } catch ( e ) { /* no sessionStorage */ }
	if ( Math.random() > ( cfg.rate || 0.25 ) ) { return; }

	var seen = {};
	var learned = {};
	var count = 0;
	var sends = 0;

	function add( el, initial ) {
		var list = el.classList;
		if ( ! list ) { return; }
		for ( var i = 0; i < list.length; i++ ) {
			var c = list[ i ];
			if ( seen[ c ] ) { continue; }
			seen[ c ] = 1;
			if ( ! initial && count < 300 && c.length <= 80 ) { learned[ c ] = 1; count++; }
		}
	}

	var start = document.querySelectorAll( '[class]' );
	for ( var s = 0; s < start.length && s < 20000; s++ ) { add( start[ s ], true ); }
	add( document.documentElement, true );

	new MutationObserver( function ( records ) {
		records.forEach( function ( m ) {
			if ( m.type === 'attributes' ) { add( m.target, false ); return; }
			Array.prototype.forEach.call( m.addedNodes, function ( n ) {
				if ( n.nodeType !== 1 ) { return; }
				add( n, false );
				var inner = n.querySelectorAll ? n.querySelectorAll( '[class]' ) : [];
				for ( var k = 0; k < inner.length && k < 500; k++ ) { add( inner[ k ], false ); }
			} );
		} );
	} ).observe( document.documentElement, { attributes: true, attributeFilter: [ 'class' ], childList: true, subtree: true } );

	function send() {
		if ( ! count || sends >= 3 ) { return; }
		sends++;
		var body = new URLSearchParams();
		body.set( 'action', 'lumen_dyn' );
		body.set( 'token', cfg.token );
		body.set( 'results', JSON.stringify( { classes: Object.keys( learned ) } ) );
		learned = {};
		count = 0;
		fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', keepalive: true, headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString() } ).then( function () {
			try { window.sessionStorage.setItem( storeKey, '1' ); } catch ( e ) { /* ignore */ }
		} ).catch( function () { /* next visit */ } );
	}

	document.addEventListener( 'visibilitychange', function () { if ( document.visibilityState === 'hidden' ) { send(); } } );
	window.addEventListener( 'pagehide', send );
	setTimeout( send, 20000 );
}( window, document ) );
