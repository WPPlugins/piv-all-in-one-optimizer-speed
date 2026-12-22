/* All-in-One Optimizer: lazy loading of CSS background images.
 * Rules like `selector{--lmn-bg-HASH:url(...)}` are added when the element approaches the viewport. */
( function ( window, document ) {
	'use strict';

	var pairs = window.LumenBgPairs || [];
	if ( ! pairs.length ) {
		return;
	}
	var threshold = ( window.LumenBgConfig && window.LumenBgConfig.threshold ) || 300;
	var injected = {};
	var cs = document.currentScript;
	var nonce = cs ? ( cs.nonce || cs.getAttribute( 'nonce' ) || '' ) : '';
	var container = null;
	var observed = typeof WeakSet === 'function' ? new WeakSet() : null;

	function inject( pair ) {
		if ( injected[ pair.hash ] ) { return; }
		injected[ pair.hash ] = true;
		var style = document.createElement( 'style' );
		if ( nonce ) { style.setAttribute( 'nonce', nonce ); }
		style.textContent = pair.style;
		if ( container && container.parentNode ) {
			container.parentNode.insertBefore( style, container.nextSibling );
		} else {
			document.head.appendChild( style );
		}
	}

	function matches( el, selector ) {
		try { return el.matches( selector ); } catch ( e ) { return false; }
	}

	function init() {
		container = document.getElementById( 'lmn-bg-container' );

		if ( ! ( 'IntersectionObserver' in window ) ) {
			pairs.forEach( inject );
			return;
		}

		var io = new IntersectionObserver( function ( entries ) {
			entries.forEach( function ( entry ) {
				if ( ! entry.isIntersecting ) { return; }
				io.unobserve( entry.target );
				pairs.forEach( function ( pair ) {
					if ( ! injected[ pair.hash ] && matches( entry.target, pair.selector ) ) { inject( pair ); }
				} );
			} );
		}, { rootMargin: threshold + 'px 0px' } );

		function scan() {
			pairs.forEach( function ( pair ) {
				if ( injected[ pair.hash ] ) { return; }
				var list;
				try { list = document.querySelectorAll( pair.selector ); } catch ( e ) { return; }
				for ( var i = 0; i < list.length; i++ ) {
					if ( observed && observed.has( list[ i ] ) ) { continue; }
					if ( observed ) { observed.add( list[ i ] ); }
					io.observe( list[ i ] );
				}
			} );
		}

		scan();

		if ( 'MutationObserver' in window && document.body ) {
			var queued = false;
			new MutationObserver( function () {
				if ( queued ) { return; }
				queued = true;
				( window.requestAnimationFrame || window.setTimeout )( function () { queued = false; scan(); } );
			} ).observe( document.body, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'class', 'style', 'id' ] } );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}( window, document ) );
