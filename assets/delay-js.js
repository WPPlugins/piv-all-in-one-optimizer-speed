/* All-in-One Optimizer: delays JavaScript execution until the first user interaction. */
( function ( window, document ) {
	'use strict';

	if ( window.lumenDelayJS ) {
		return;
	}

	var TYPE = 'text/lumenlazyloadscript';
	var cfg = window.LumenDelay || {};
	var TRIGGERS = [ 'keydown', 'mousedown', 'mouseup', 'mousemove', 'touchstart', 'touchmove', 'touchend', 'wheel', 'click', 'dblclick', 'input' ];

	var proto = EventTarget.prototype;
	var origAdd = proto.addEventListener;
	var origRemove = proto.removeEventListener;
	var readyGetter = Object.getOwnPropertyDescriptor( Document.prototype, 'readyState' ).get;

	var state = { triggered: false, hijacked: false, done: false, firstMove: false, clicks: [], saved: [], fakeReady: null, traps: {} };
	var api = window.lumenDelayJS = { loaded: false };
	var own = { isLumen: true };

	function realReady() { return readyGetter.call( document ); }

	function isLifecycle( type, target ) {
		if ( target === document ) { return type === 'DOMContentLoaded' || type === 'readystatechange'; }
		if ( target === window ) { return type === 'DOMContentLoaded' || type === 'load' || type === 'pageshow'; }
		return false;
	}

	/* ---------- Page lifecycle hijacking ---------- */

	function hijack() {
		state.hijacked = true;
		proto.addEventListener = function ( type, fn, opts ) {
			if ( ( opts && opts.isLumen ) || ! state.hijacked || ! isLifecycle( type, this ) || ! fn ) {
				return origAdd.call( this, type, fn, opts );
			}
			state.saved.push( { t: this, type: type, fn: fn, opts: opts, done: false } );
		};
		proto.removeEventListener = function ( type, fn, opts ) {
			if ( ( opts && opts.isLumen ) || ! state.hijacked || ! isLifecycle( type, this ) ) {
				return origRemove.call( this, type, fn, opts );
			}
			state.saved = state.saved.filter( function ( s ) { return ! ( s.t === this && s.type === type && s.fn === fn ); }, this );
		};
		try {
			Object.defineProperty( document, 'readyState', { configurable: true, get: function () { return state.fakeReady || 'loading'; } } );
		} catch ( e ) { /* readyState has already been overridden by another script */ }
		trap( window, 'onload' );
		trap( window, 'onpageshow' );
		trap( document, 'onreadystatechange' );
	}

	function trap( obj, prop ) {
		var current = obj[ prop ] || null;
		state.traps[ prop ] = { obj: obj, get value() { return current; } };
		try {
			Object.defineProperty( obj, prop, { configurable: true, get: function () { return current; }, set: function ( v ) { current = v; } } );
		} catch ( e ) { /* no permission, skip */ }
	}

	function untrap() {
		Object.keys( state.traps ).forEach( function ( prop ) {
			var t = state.traps[ prop ];
			var value = t.value;
			try { delete t.obj[ prop ]; t.obj[ prop ] = value; } catch ( e ) { /* ignore */ }
		} );
	}

	function callListener( item, event ) {
		try {
			if ( typeof item.fn === 'function' ) { item.fn.call( item.t, event ); }
			else if ( item.fn && typeof item.fn.handleEvent === 'function' ) { item.fn.handleEvent( event ); }
		} catch ( e ) {
			setTimeout( function () { throw e; } );
		}
	}

	function fire( target, type, ready, prop, keep ) {
		state.fakeReady = ready || state.fakeReady;
		var event = new Event( type, { bubbles: type === 'DOMContentLoaded' } );
		var handler = state.traps[ prop ];
		if ( handler && typeof handler.value === 'function' ) { callListener( { t: target, fn: handler.value }, event ); }
		// the list may grow during the call (jQuery.ready etc.)
		for ( var i = 0; i < state.saved.length; i++ ) {
			var s = state.saved[ i ];
			if ( ! s.done && s.type === type && ( s.t === target || ( type === 'DOMContentLoaded' && ( s.t === window || s.t === document ) ) ) ) {
				s.done = ! keep; // readystatechange is fired twice (interactive, complete)
				callListener( s, event );
			}
		}
	}

	/* ---------- Running delayed scripts ---------- */

	function copyAttributes( from, to ) {
		Array.prototype.forEach.call( from.attributes, function ( a ) {
			if ( a.name === 'type' || a.name === 'defer' ) { return; } // defer makes no sense for dynamically inserted scripts
			if ( a.name === 'data-lumen-type' ) { to.setAttribute( 'type', a.value ); return; }
			if ( a.name === 'data-lumen-src' ) { to.setAttribute( 'src', a.value ); return; }
			to.setAttribute( a.name, a.value );
		} );
		// Browsers hide the nonce attribute value from scripts when a CSP is active; the property keeps it.
		if ( from.nonce ) { to.nonce = from.nonce; }
	}

	function exec( old, wait ) {
		return new Promise( function ( resolve ) {
			if ( ! old.parentNode ) { resolve(); return; }
			if ( old.hasAttribute( 'nomodule' ) && 'noModule' in HTMLScriptElement.prototype ) {
				old.parentNode.removeChild( old );
				resolve();
				return;
			}
			var s = document.createElement( 'script' );
			copyAttributes( old, s );
			var external = s.hasAttribute( 'src' );
			if ( external ) {
				s.async = ! wait;
				if ( wait ) {
					var timer = setTimeout( resolve, 15000 );
					var finish = function () { clearTimeout( timer ); resolve(); };
					origAdd.call( s, 'load', finish, own );
					origAdd.call( s, 'error', finish, own );
				}
			} else {
				s.text = old.text || old.textContent;
			}
			old.parentNode.insertBefore( s, old );
			old.parentNode.removeChild( old );
			if ( ! external || ! wait ) { resolve(); }
		} );
	}

	function sequence( list ) {
		return list.reduce( function ( chain, script ) {
			return chain.then( function () { return exec( script, true ); } );
		}, Promise.resolve() );
	}

	function preload( scripts ) {
		scripts.forEach( function ( s ) {
			var src = s.getAttribute( 'data-lumen-src' );
			if ( ! src ) { return; }
			var l = document.createElement( 'link' );
			var module = s.getAttribute( 'data-lumen-type' ) === 'module';
			l.setAttribute( 'rel', module ? 'modulepreload' : 'preload' );
			if ( ! module ) { l.setAttribute( 'as', 'script' ); }
			l.setAttribute( 'href', src );
			if ( s.hasAttribute( 'crossorigin' ) ) { l.setAttribute( 'crossorigin', s.getAttribute( 'crossorigin' ) || 'anonymous' ); }
			document.head.appendChild( l );
		} );
	}

	function collect() {
		var all = Array.prototype.slice.call( document.querySelectorAll( 'script[type="' + TYPE + '"]' ) );
		var isDefer = function ( s ) { return s.hasAttribute( 'defer' ) || s.getAttribute( 'data-lumen-type' ) === 'module'; };
		return {
			normal: all.filter( function ( s ) { return ! isDefer( s ) && ! s.hasAttribute( 'async' ); } ),
			defer: all.filter( function ( s ) { return isDefer( s ) && ! s.hasAttribute( 'async' ); } ),
			async: all.filter( function ( s ) { return s.hasAttribute( 'async' ); } ),
			all: all
		};
	}

	function replayClicks() {
		var clicks = state.clicks;
		state.clicks = [];
		clicks.forEach( function ( c ) {
			if ( c.target && c.target.isConnected ) {
				c.target.dispatchEvent( new MouseEvent( 'click', c.init ) );
			}
		} );
	}

	function finish() {
		fire( document, 'readystatechange', 'interactive', 'onreadystatechange', true );
		fire( document, 'DOMContentLoaded', 'interactive' );
		fire( document, 'readystatechange', 'complete', 'onreadystatechange' );
		fire( window, 'load', 'complete', 'onload' );
		fire( window, 'pageshow', 'complete', 'onpageshow' );

		// late listeners added during replay
		var late = state.saved.filter( function ( s ) { return ! s.done; } );
		state.hijacked = false;
		proto.addEventListener = origAdd;
		proto.removeEventListener = origRemove;
		try { delete document.readyState; } catch ( e ) { /* ignore */ }
		untrap();
		late.forEach( function ( s ) { s.done = true; setTimeout( function () { callListener( s, new Event( s.type ) ); } ); } );

		state.done = true;
		api.loaded = true;
		unbind();
		window.dispatchEvent( new Event( 'lumen-allScriptsLoaded' ) );
		replayClicks();
	}

	function run() {
		var groups = collect();
		preload( groups.normal.concat( groups.defer ) );
		sequence( groups.normal )
			.then( function () { return sequence( groups.defer ); } )
			.then( function () {
				groups.async.forEach( function ( s ) { exec( s, false ); } );
				return new Promise( function ( r ) { setTimeout( r, 0 ); } );
			} )
			.then( finish, finish );
	}

	function whenReady() {
		return Promise.all( [
			new Promise( function ( resolve ) {
				if ( realReady() !== 'loading' ) { resolve(); } else { origAdd.call( document, 'DOMContentLoaded', resolve, own ); }
			} ),
			new Promise( function ( resolve ) {
				if ( realReady() === 'complete' ) { resolve(); } else { origAdd.call( window, 'load', resolve, own ); }
			} )
		] );
	}

	function start() {
		if ( state.triggered ) { return; }
		state.triggered = true;
		hijack();
		whenReady().then( run );
	}

	/* ---------- User events ---------- */

	function onEvent( e ) {
		if ( state.done ) { return; }
		if ( ! state.triggered ) {
			if ( e.type === 'mousemove' && ! state.firstMove ) { state.firstMove = true; return; }
			start();
		}
		if ( e.type === 'click' && e.isTrusted ) {
			e.preventDefault();
			e.stopImmediatePropagation();
			state.clicks.push( { target: e.target, init: {
				bubbles: true, cancelable: true, view: window, clientX: e.clientX, clientY: e.clientY, button: e.button,
				ctrlKey: e.ctrlKey, shiftKey: e.shiftKey, altKey: e.altKey, metaKey: e.metaKey
			} } );
		}
	}

	function bind() {
		TRIGGERS.forEach( function ( type ) { origAdd.call( window, type, onEvent, { capture: true, passive: false, isLumen: true } ); } );
		origAdd.call( document, 'visibilitychange', onEvent, own );
	}

	function unbind() {
		TRIGGERS.forEach( function ( type ) { origRemove.call( window, type, onEvent, { capture: true, passive: false, isLumen: true } ); } );
		origRemove.call( document, 'visibilitychange', onEvent, own );
	}

	/* ---------- Failsafe: if anything goes wrong, scripts run without delay ---------- */

	function failsafe() {
		state.hijacked = false;
		proto.addEventListener = origAdd;
		proto.removeEventListener = origRemove;
		try { delete document.readyState; } catch ( e ) { /* ignore */ }
		untrap();
		var g = collect();
		sequence( g.normal.concat( g.defer ) ).then( function () { g.async.forEach( function ( s ) { exec( s, false ); } ); } );
	}

	try {
		bind();
		if ( cfg.timeout > 0 ) { setTimeout( start, cfg.timeout ); }
		api.start = start;
	} catch ( e ) {
		failsafe();
	}
}( window, document ) );
