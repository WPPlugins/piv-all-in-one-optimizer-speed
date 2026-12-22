/* All-in-One Optimizer: preloads links on hover (link rel=prefetch). */
( function ( window, document ) {
	'use strict';

	var cfg = window.LumenPreloadLinks;
	if ( ! cfg ) {
		return;
	}

	var probe = document.createElement( 'link' );
	if ( ! ( probe.relList && probe.relList.supports && probe.relList.supports( 'prefetch' ) ) ) {
		return;
	}
	var conn = navigator.connection;
	if ( conn && ( conn.saveData || /(^|-)2g$/.test( conn.effectiveType || '' ) ) ) {
		return;
	}

	var prefetched = new Set();
	var recent = 0;
	var re = {
		exclude: new RegExp( cfg.excludeUris || '$^', 'i' ),
		image: new RegExp( '\\.(' + cfg.imageExt + ')$', 'i' ),
		file: new RegExp( '\\.(' + cfg.fileExt + ')$', 'i' )
	};
	var opts = { capture: true, passive: true };

	function pathOf( href ) {
		var path = href.substring( cfg.siteUrl.length );
		if ( path.charAt( 0 ) !== '/' ) {
			path = '/' + path;
		}
		if ( cfg.usesTrailingSlash && path.slice( -1 ) !== '/' && ! re.file.test( path ) ) {
			path += '/';
		}
		return path;
	}

	function prepare( a ) {
		if ( ! a || typeof a.href !== 'string' || [ 'http:', 'https:' ].indexOf( a.protocol ) === -1 ) {
			return null;
		}
		if ( a.href.substring( 0, cfg.siteUrl.length ) !== cfg.siteUrl ) {
			return null;
		}
		var href = cfg.siteUrl + pathOf( a.href );
		if ( prefetched.has( href ) || href.indexOf( '?' ) !== -1 || href.indexOf( '#' ) !== -1 ) {
			return null;
		}
		if ( re.exclude.test( href ) || re.image.test( href ) ) {
			return null;
		}
		return href;
	}

	function add( href ) {
		prefetched.add( href );
		var l = document.createElement( 'link' );
		l.rel = 'prefetch';
		l.href = href;
		document.head.appendChild( l );
	}

	function onHover( a, href ) {
		var timer = setTimeout( function () {
			timer = null;
			if ( recent === 0 ) {
				setTimeout( function () { recent = 0; }, 1000 );
			} else if ( recent > cfg.rateThrottle ) {
				return;
			}
			recent++;
			add( href );
		}, cfg.onHoverDelay );

		var reset = function () {
			a.removeEventListener( 'mouseout', reset, { passive: true } );
			if ( timer !== null ) {
				clearTimeout( timer );
				timer = null;
			}
		};
		a.addEventListener( 'mouseout', reset, { passive: true } );
	}

	function listener( e ) {
		var a = e.target && e.target.closest ? e.target.closest( 'a' ) : null;
		var href = prepare( a );
		if ( href === null ) {
			return;
		}
		if ( e.type === 'mouseover' ) {
			onHover( a, href );
		} else {
			add( href );
		}
	}

	if ( cfg.onHoverDelay > -1 ) {
		document.addEventListener( 'mouseover', listener, opts );
	}
	document.addEventListener( 'mousedown', listener, opts );
	document.addEventListener( 'touchstart', listener, opts );
}( window, document ) );
