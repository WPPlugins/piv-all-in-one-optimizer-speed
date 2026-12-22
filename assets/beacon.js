/* All-in-One Optimizer: measures LCP, above-the-fold images and fonts. Runs once per page and device type. */
( function ( window, document ) {
	'use strict';

	var cfg = window.LumenBeacon;
	if ( ! cfg || window.lumenBeaconRan || ! window.fetch || navigator.webdriver ) {
		return;
	}
	window.lumenBeaconRan = true;

	var storeKey = 'lumenBeacon:' + cfg.device + ':' + cfg.key;
	try { if ( window.sessionStorage.getItem( storeKey ) ) { return; } } catch ( e ) { /* no sessionStorage */ }

	var lcp = null;
	var fcp = 0;
	var interacted = false;

	try {
		new PerformanceObserver( function ( list ) {
			var entries = list.getEntries();
			if ( entries.length ) { lcp = entries[ entries.length - 1 ]; }
		} ).observe( { type: 'largest-contentful-paint', buffered: true } );
	} catch ( e ) { /* LCP API is not available */ }
	try {
		new PerformanceObserver( function ( list ) {
			list.getEntries().forEach( function ( en ) { if ( en.name === 'first-contentful-paint' ) { fcp = en.startTime; } } );
		} ).observe( { type: 'paint', buffered: true } );
	} catch ( e ) { /* Paint Timing is not available */ }

	[ 'keydown', 'pointerdown', 'wheel', 'touchstart', 'scroll' ].forEach( function ( type ) {
		window.addEventListener( type, function () { interacted = true; }, { once: true, passive: true, capture: true } );
	} );

	function abs( url ) {
		try { return new URL( url, document.baseURI ).href; } catch ( e ) { return ''; }
	}

	function absSrcset( value ) {
		return ( value || '' ).split( ',' ).map( function ( candidate ) {
			var bits = candidate.trim().split( /\s+/ );
			var url = abs( bits[ 0 ] );
			return url ? url + ( bits[ 1 ] ? ' ' + bits[ 1 ] : '' ) : '';
		} ).filter( Boolean ).join( ', ' );
	}

	function attr( el, name ) { return el.getAttribute( name ) || el.getAttribute( 'data-lazy-' + name ) || ''; }

	function imageInfo( img ) {
		var src = img.currentSrc || img.getAttribute( 'src' ) || '';
		if ( ! src || src.indexOf( 'data:' ) === 0 ) { src = img.getAttribute( 'data-lazy-src' ) || ''; }
		src = abs( src );
		if ( ! src ) { return null; }

		var parent = img.parentElement;
		if ( parent && parent.tagName === 'PICTURE' ) {
			var sources = [];
			Array.prototype.forEach.call( parent.querySelectorAll( 'source' ), function ( s ) {
				var set = absSrcset( attr( s, 'srcset' ) );
				if ( set ) { sources.push( { srcset: set, sizes: attr( s, 'sizes' ), media: s.getAttribute( 'media' ) || '', type: s.getAttribute( 'type' ) || '' } ); }
			} );
			if ( sources.length ) { return { type: 'picture', src: src, sources: sources }; }
		}
		var srcset = absSrcset( attr( img, 'srcset' ) );
		if ( srcset ) { return { type: 'img-srcset', src: src, srcset: srcset, sizes: attr( img, 'sizes' ) }; }
		return { type: 'img', src: src };
	}

	function backgroundUrls( el ) {
		var bg = window.getComputedStyle( el ).backgroundImage;
		var out = [];
		if ( ! bg || bg === 'none' ) { return out; }
		var re = /url\((?:"([^"]+)"|'([^']+)'|([^)]+))\)/g;
		var m;
		while ( ( m = re.exec( bg ) ) ) {
			var u = abs( m[ 1 ] || m[ 2 ] || m[ 3 ] );
			if ( u && u.indexOf( 'data:' ) !== 0 ) { out.push( u ); }
		}
		return out;
	}

	function inView( r, vw, vh ) {
		return r.width > 0 && r.height > 0 && r.bottom > 0 && r.top < vh && r.right > 0 && r.left < vw;
	}

	function collectImages( vw, vh ) {
		var found = [];
		var seen = {};
		function add( info, label ) {
			if ( ! info || seen[ info.src ] ) { return; }
			seen[ info.src ] = true;
			info.label = label;
			found.push( info );
		}

		// LCP
		if ( lcp && lcp.element ) {
			if ( lcp.element.tagName === 'IMG' ) { add( imageInfo( lcp.element ), 'lcp' ); }
			else if ( lcp.url ) { add( { type: 'bg-img', src: abs( lcp.url ) }, 'lcp' ); }
		}

		// Above-the-fold images
		Array.prototype.forEach.call( document.images, function ( img ) {
			var r = img.getBoundingClientRect();
			if ( ! inView( r, vw, vh ) || r.width < 16 || r.height < 16 ) { return; }
			if ( window.getComputedStyle( img ).visibility === 'hidden' ) { return; }
			add( imageInfo( img ), 'above-the-fold' );
		} );

		// Background images
		var all = document.body ? document.body.querySelectorAll( '*' ) : [];
		for ( var i = 0; i < all.length && i < 4000; i++ ) {
			var r2 = all[ i ].getBoundingClientRect();
			if ( ! inView( r2, vw, vh ) || r2.width * r2.height < 1024 ) { continue; }
			backgroundUrls( all[ i ] ).forEach( function ( u ) { add( { type: 'bg-img', src: u }, 'above-the-fold' ); } );
		}
		return found;
	}

	function normalizeFamily( value ) {
		return ( value || '' ).split( ',' )[ 0 ].replace( /["']/g, '' ).trim().toLowerCase();
	}

	function collectFonts( vw, vh ) {
		var downloaded = {};
		var order = [];
		( performance.getEntriesByType ? performance.getEntriesByType( 'resource' ) : [] ).forEach( function ( e ) {
			if ( /\.(woff2?|ttf|otf)(\?|#|$)/i.test( e.name ) ) { downloaded[ e.name ] = e; order.push( e ); }
		} );
		if ( ! order.length ) { return []; }

		// Font families of the text above the fold
		var families = {};
		var walker = document.createTreeWalker( document.body || document.documentElement, NodeFilter.SHOW_TEXT );
		var count = 0;
		while ( walker.nextNode() && count < 3000 ) {
			count++;
			var node = walker.currentNode;
			if ( ! node.nodeValue.trim() || ! node.parentElement ) { continue; }
			if ( inView( node.parentElement.getBoundingClientRect(), vw, vh ) ) {
				families[ normalizeFamily( window.getComputedStyle( node.parentElement ).fontFamily ) ] = true;
			}
		}

		// Match @font-face rules with the files that were actually downloaded
		var urls = [];
		var readable = false;
		Array.prototype.forEach.call( document.styleSheets, function ( sheet ) {
			var rules;
			try { rules = sheet.cssRules; } catch ( e ) { return; }
			readable = true;
			Array.prototype.forEach.call( rules || [], function ( rule ) {
				if ( ! ( rule.type === 5 || ( window.CSSFontFaceRule && rule instanceof window.CSSFontFaceRule ) ) || ! families[ normalizeFamily( rule.style.getPropertyValue( 'font-family' ) ) ] ) { return; }
				var src = rule.style.getPropertyValue( 'src' ) || rule.cssText || '';
				var re = /url\((?:"([^"]+)"|'([^']+)'|([^)]+))\)/g;
				var m;
				while ( ( m = re.exec( src ) ) ) {
					try { var u = new URL( m[ 1 ] || m[ 2 ] || m[ 3 ], sheet.href || document.baseURI ).href; } catch ( e ) { continue; }
					if ( downloaded[ u ] && urls.indexOf( u ) === -1 ) { urls.push( u ); }
				}
			} );
		} );
		if ( urls.length || readable ) { return urls; }

		// Fallback: fonts downloaded before the first paint
		var cutoff = Math.max( lcp ? lcp.startTime : 0, fcp ) + 200;
		return order.filter( function ( e ) { return e.responseEnd <= cutoff; } ).map( function ( e ) { return e.name; } );
	}

	function send( results ) {
		var body = new URLSearchParams();
		body.set( 'action', 'lumen_beacon' );
		body.set( 'key', cfg.key );
		body.set( 'device', cfg.device );
		body.set( 'token', cfg.token );
		body.set( 'results', JSON.stringify( results ) );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', keepalive: true, headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString() } );
	}

	function run() {
		var vw = window.innerWidth;
		var vh = window.innerHeight;
		if ( document.hidden || interacted || window.scrollY > 0 || vw < 200 || vh < 200 ) { return; }

		var results = { lcp: collectImages( vw, vh ), lcp_ms: lcp ? Math.round( lcp.renderTime || lcp.loadTime || lcp.startTime || 0 ) : 0, fonts: collectFonts( vw, vh ) };
		send( results ).then( function () {
			try { window.sessionStorage.setItem( storeKey, '1' ); } catch ( e ) { /* ignore */ }
		} ).catch( function () { /* will retry on the next visit */ } );
	}

	function schedule() {
		setTimeout( function () { ( window.requestIdleCallback || window.setTimeout )( run ); }, cfg.delay || 2000 );
	}

	if ( document.readyState === 'complete' ) { schedule(); } else { window.addEventListener( 'load', schedule, { once: true } ); }
}( window, document ) );
