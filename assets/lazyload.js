/* All-in-One Optimizer: lazy loading of images, iframes and YouTube previews (IntersectionObserver). */
( function ( window, document ) {
	'use strict';

	var cfg = window.LumenLazy || {};
	var threshold = typeof cfg.threshold === 'number' ? cfg.threshold : 300;
	var SELECTOR = 'img[data-lazy-src],iframe[data-lazy-src],.lmn-yt';
	var io = null;
	var seen = typeof WeakSet === 'function' ? new WeakSet() : null;

	function unset( el, attr ) { el.removeAttribute( attr ); }

	function loadImage( img ) {
		var picture = img.parentNode && img.parentNode.nodeName === 'PICTURE' ? img.parentNode : null;
		if ( picture ) {
			var sources = picture.querySelectorAll( 'source' );
			for ( var i = 0; i < sources.length; i++ ) {
				var s = sources[ i ];
				if ( s.hasAttribute( 'data-lazy-srcset' ) ) { s.setAttribute( 'srcset', s.getAttribute( 'data-lazy-srcset' ) ); unset( s, 'data-lazy-srcset' ); }
				if ( s.hasAttribute( 'data-lazy-sizes' ) ) { s.setAttribute( 'sizes', s.getAttribute( 'data-lazy-sizes' ) ); unset( s, 'data-lazy-sizes' ); }
			}
		}
		img.classList.add( 'lmn-loading' );
		img.addEventListener( 'load', function done() {
			img.classList.remove( 'lmn-loading' );
			img.classList.add( 'lmn-loaded' );
			img.removeEventListener( 'load', done );
		} );
		if ( img.hasAttribute( 'data-lazy-sizes' ) ) { img.setAttribute( 'sizes', img.getAttribute( 'data-lazy-sizes' ) ); unset( img, 'data-lazy-sizes' ); }
		if ( img.hasAttribute( 'data-lazy-srcset' ) ) { img.setAttribute( 'srcset', img.getAttribute( 'data-lazy-srcset' ) ); unset( img, 'data-lazy-srcset' ); }
		img.setAttribute( 'src', img.getAttribute( 'data-lazy-src' ) );
		unset( img, 'data-lazy-src' );
	}

	function loadIframe( frame ) {
		frame.setAttribute( 'src', frame.getAttribute( 'data-lazy-src' ) );
		unset( frame, 'data-lazy-src' );
	}

	function loadYoutubePreview( box ) {
		if ( box.getAttribute( 'data-preview' ) ) { return; }
		box.setAttribute( 'data-preview', '1' );
		var quality = cfg.ytQuality || 'hqdefault';
		box.style.backgroundImage = 'url("https://i.ytimg.com/vi/' + encodeURIComponent( box.getAttribute( 'data-id' ) ) + '/' + quality + '.jpg")';
	}

	function activateYoutube( box ) {
		var attrs = {};
		try { attrs = JSON.parse( box.getAttribute( 'data-atts' ) || '{}' ) || {}; } catch ( e ) { attrs = {}; }
		var frame = document.createElement( 'iframe' );
		Object.keys( attrs ).forEach( function ( name ) {
			if ( /^on/i.test( name ) ) { return; }
			frame.setAttribute( name, attrs[ name ] === null ? '' : attrs[ name ] );
		} );
		var query = box.getAttribute( 'data-query' ) || '';
		query = query.replace( /(^|&)autoplay=[^&]*/g, '' ).replace( /^&/, '' );
		frame.setAttribute( 'src', box.getAttribute( 'data-src' ) + '?' + ( query ? query + '&' : '' ) + 'autoplay=1' );
		frame.setAttribute( 'allow', ( attrs.allow ? attrs.allow + '; ' : '' ) + 'autoplay' );
		box.parentNode.replaceChild( frame, box );
		frame.focus();
	}

	function reveal( el ) {
		if ( el.matches( 'img' ) ) { loadImage( el ); }
		else if ( el.matches( 'iframe' ) ) { loadIframe( el ); }
		else if ( el.classList.contains( 'lmn-yt' ) ) { loadYoutubePreview( el ); }
	}

	function watch( el ) {
		if ( seen ) {
			if ( seen.has( el ) ) { return; }
			seen.add( el );
		}
		if ( el.classList && el.classList.contains( 'lmn-yt' ) ) {
			el.addEventListener( 'click', function () { activateYoutube( el ); } );
			el.addEventListener( 'keydown', function ( e ) {
				if ( e.key === 'Enter' || e.key === ' ' ) { e.preventDefault(); activateYoutube( el ); }
			} );
		}
		if ( io ) { io.observe( el ); } else { reveal( el ); }
	}

	function scan( root ) {
		var nodes = root.querySelectorAll ? root.querySelectorAll( SELECTOR ) : [];
		for ( var i = 0; i < nodes.length; i++ ) { watch( nodes[ i ] ); }
		if ( root.matches && root.matches( SELECTOR ) ) { watch( root ); }
	}

	if ( 'IntersectionObserver' in window ) {
		io = new IntersectionObserver( function ( entries ) {
			entries.forEach( function ( entry ) {
				if ( entry.isIntersecting ) {
					io.unobserve( entry.target );
					reveal( entry.target );
				}
			} );
		}, { rootMargin: threshold + 'px 0px' } );
	}

	scan( document );

	// Content added later (sliders, AJAX).
	if ( 'MutationObserver' in window ) {
		new MutationObserver( function ( mutations ) {
			mutations.forEach( function ( m ) {
				for ( var i = 0; i < m.addedNodes.length; i++ ) {
					if ( m.addedNodes[ i ].nodeType === 1 ) { scan( m.addedNodes[ i ] ); }
				}
			} );
		} ).observe( document.documentElement, { childList: true, subtree: true } );
	}

	// Print: show everything.
	window.addEventListener( 'beforeprint', function () {
		var pending = document.querySelectorAll( 'img[data-lazy-src],iframe[data-lazy-src]' );
		for ( var i = 0; i < pending.length; i++ ) { reveal( pending[ i ] ); }
	} );

	window.lumenLazyLoad = { update: function () { scan( document ); } };
}( window, document ) );
