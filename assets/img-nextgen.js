/* All-in-One Optimizer: swaps <img> and CSS background-image URLs to local WebP/AVIF siblings for content
 * added after the page response was generated (AJAX, infinite scroll, client-rendered widgets).
 * Images already inside a <picture> are left alone: the server already handled those. */
( function () {
	'use strict';

	var config = window.LumenNextgen;
	if ( ! config || ! config.baseUrl ) {
		return;
	}

	var EXT_PATTERN = /\.(jpe?g|png)(\?[^"'()\s]*)?$/i;
	var support = { webp: false, avif: false, checked: false };
	var processedImgs = typeof WeakSet !== 'undefined' ? new WeakSet() : null;
	var processedBg = typeof WeakSet !== 'undefined' ? new WeakSet() : null;

	// 1x1 test images; a decode success proves the browser can render the format.
	var PROBES = {
		avif: 'data:image/avif;base64,AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAADybWV0YQAAAAAAAAAoaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAGxpYmF2aWYAAAAADnBpdG0AAAAAAAEAAAAeaWxvYwAAAABEAAABAAEAAAABAAABGgAAAB0AAAAoaWluZgAAAAAAAQAAABppbmZlAgAAAAABAABhdjAxQ29sb3IAAAAAamlwcnAAAABLaXBjbwAAABRpc3BlAAAAAAAAAAEAAAABAAAAEHBpeGkAAAAAAwgICAAAAAxhdjFDgQAMAAAAABNjb2xybmNseAACAAIABoAAAAAXaXBtYQAAAAAAAAABAAEEAQKDBAAAAB9tZGF0EgAKCBgABogQEDQgMgkQAAAAB8dSLfI=',
		webp: 'data:image/webp;base64,UklGRhoAAABXRUJQVlA4TA0AAAAvAAAAEAcQERGIiP4HAA=='
	};

	function detectSupport( done ) {
		if ( support.checked ) {
			done();
			return;
		}
		var remaining = 2;
		function finish() {
			remaining -= 1;
			if ( remaining <= 0 ) {
				support.checked = true;
				done();
			}
		}
		[ 'avif', 'webp' ].forEach( function ( format ) {
			var img = new Image();
			img.onload = function () { support[ format ] = img.width > 0; finish(); };
			img.onerror = function () { finish(); };
			img.src = PROBES[ format ];
		} );
	}

	function candidateFor( src ) {
		if ( 0 !== src.indexOf( config.baseUrl ) || ! EXT_PATTERN.test( src ) ) {
			return null;
		}
		var wantsAvif = 'avif' === config.format || 'both' === config.format;
		var wantsWebp = 'webp' === config.format || 'both' === config.format;
		if ( wantsAvif && support.avif ) {
			return src + '.avif';
		}
		if ( wantsWebp && support.webp ) {
			return src + '.webp';
		}
		return null;
	}

	function processImg( img ) {
		if ( processedImgs && processedImgs.has( img ) ) {
			return;
		}
		if ( processedImgs ) {
			processedImgs.add( img );
		}
		if ( img.closest && img.closest( 'picture' ) ) {
			return;
		}
		var original = img.currentSrc || img.src;
		var candidate = original ? candidateFor( original ) : null;
		if ( ! candidate ) {
			return;
		}
		var originalSrcset = img.getAttribute( 'srcset' );
		img.addEventListener( 'error', function onError() {
			img.removeEventListener( 'error', onError );
			if ( originalSrcset ) { img.setAttribute( 'srcset', originalSrcset ); }
			img.src = original;
		}, { once: true } );
		// srcset wins over src, so a responsive image must be switched as well.
		if ( originalSrcset ) {
			var swapped = originalSrcset.split( ',' ).map( function ( part ) {
				var bits = part.trim().split( /\s+/ );
				var url = bits[ 0 ] ? new URL( bits[ 0 ], document.baseURI ).href : '';
				var next = url && candidateFor( url );
				if ( ! next ) { return part.trim(); }
				return next + ( bits[ 1 ] ? ' ' + bits[ 1 ] : '' );
			} ).join( ', ' );
			img.setAttribute( 'srcset', swapped );
		}
		img.src = candidate;
	}

	function processBackground( el ) {
		if ( processedBg && processedBg.has( el ) ) {
			return;
		}
		if ( processedBg ) {
			processedBg.add( el );
		}
		var match = /url\((['"]?)([^'")]+)\1\)/i.exec( el.style.backgroundImage || '' );
		if ( ! match ) {
			return;
		}
		var original = match[ 2 ];
		var candidate = candidateFor( original );
		if ( ! candidate ) {
			return;
		}
		var probeImg = new Image();
		probeImg.onload = function () {
			el.style.backgroundImage = 'url("' + candidate + '")';
		};
		probeImg.src = candidate;
	}

	function scan( root ) {
		if ( ! root || typeof root.querySelectorAll !== 'function' ) {
			return;
		}
		var imgs = root.querySelectorAll( 'img[src]' );
		for ( var i = 0; i < imgs.length; i++ ) {
			processImg( imgs[ i ] );
		}
		var backgrounds = root.querySelectorAll( '[style*="background-image"]' );
		for ( var j = 0; j < backgrounds.length; j++ ) {
			processBackground( backgrounds[ j ] );
		}
		if ( root.nodeType === 1 && root.matches && root.matches( 'img[src]' ) ) {
			processImg( root );
		}
		if ( root.nodeType === 1 && root.style && root.style.backgroundImage ) {
			processBackground( root );
		}
	}

	function run() {
		detectSupport( function () {
			if ( ! support.avif && ! support.webp ) {
				return;
			}
			scan( document );
			if ( typeof MutationObserver === 'undefined' ) {
				return;
			}
			var observer = new MutationObserver( function ( mutations ) {
				for ( var m = 0; m < mutations.length; m++ ) {
					var added = mutations[ m ].addedNodes;
					for ( var n = 0; n < added.length; n++ ) {
						if ( added[ n ].nodeType === 1 ) {
							scan( added[ n ] );
						}
					}
				}
			} );
			observer.observe( document.body, { childList: true, subtree: true } );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', run );
	} else {
		run();
	}
} )();
