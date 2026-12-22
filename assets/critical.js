/* All-in-One Optimizer: reports which classes, ids and tags are used above the fold. The server cuts the critical CSS from the site's own stylesheets. */
( function ( window, document ) {
	'use strict';

	var cfg = window.LumenCritical;
	if ( ! cfg || window.lumenCriticalRan || ! window.fetch || navigator.webdriver ) {
		return;
	}
	window.lumenCriticalRan = true;

	var storeKey = 'lumenCritical:' + cfg.device + ':' + cfg.key;
	try { if ( window.sessionStorage.getItem( storeKey ) ) { return; } } catch ( e ) { /* no sessionStorage */ }

	var interacted = false;
	[ 'keydown', 'pointerdown', 'wheel', 'touchstart', 'scroll' ].forEach( function ( type ) {
		window.addEventListener( type, function () { interacted = true; }, { once: true, passive: true, capture: true } );
	} );

	function inView( r, vw, vh ) {
		return ( r.width > 0 || r.height > 0 ) && r.bottom > 0 && r.top < vh && r.right > 0 && r.left < vw;
	}

	function run() {
		var vw = window.innerWidth;
		var vh = window.innerHeight;
		if ( document.hidden || interacted || window.scrollY > 0 || vw < 200 || vh < 200 ) { return; }

		var classes = {};
		var ids = {};
		var tags = { html: 1, body: 1 };
		[ document.documentElement, document.body ].forEach( function ( el ) {
			if ( ! el ) { return; }
			Array.prototype.forEach.call( el.classList || [], function ( c ) { classes[ c ] = 1; } );
			if ( el.id ) { ids[ el.id ] = 1; }
		} );

		var all = document.body ? document.body.querySelectorAll( '*' ) : [];
		for ( var i = 0; i < all.length && i < 8000; i++ ) {
			var el = all[ i ];
			if ( ! inView( el.getBoundingClientRect(), vw, vh ) ) { continue; }
			tags[ el.localName ] = 1;
			if ( el.id ) { ids[ el.id ] = 1; }
			Array.prototype.forEach.call( el.classList || [], function ( c ) { classes[ c ] = 1; } );
		}

		var body = new URLSearchParams();
		body.set( 'action', 'lumen_ccss' );
		body.set( 'key', cfg.key );
		body.set( 'device', cfg.device );
		body.set( 'token', cfg.token );
		body.set( 'url', window.location.href.split( '#' )[ 0 ] );
		body.set( 'results', JSON.stringify( { classes: Object.keys( classes ), ids: Object.keys( ids ), tags: Object.keys( tags ) } ) );
		fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', keepalive: true, headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString() } ).then( function () {
			try { window.sessionStorage.setItem( storeKey, '1' ); } catch ( e ) { /* ignore */ }
		} ).catch( function () { /* will retry on the next visit */ } );
	}

	function schedule() {
		setTimeout( function () { ( window.requestIdleCallback || window.setTimeout )( run ); }, cfg.delay || 2500 );
	}

	if ( document.readyState === 'complete' ) { schedule(); } else { window.addEventListener( 'load', schedule, { once: true } ); }
}( window, document ) );
