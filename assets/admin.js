/* All-in-One Optimizer: settings UI (no dependencies). */
( function () {
	'use strict';

	var cfg = window.lumenAdmin;
	var root = document.querySelector( '.lmn' );
	if ( ! cfg || ! root ) {
		return;
	}
	var t = cfg.i18n;
	var toastTimer = null;
	var pollTimer = null;
	var dirty = {};

	/* ---------- Helpers ---------- */

	function $( sel, ctx ) { return ( ctx || root ).querySelector( sel ); }
	function $$( sel, ctx ) { return Array.prototype.slice.call( ( ctx || root ).querySelectorAll( sel ) ); }

	function toast( message, isError ) {
		var el = $( '.lmn-toast' );
		el.textContent = message;
		el.classList.toggle( 'is-error', !! isError );
		el.classList.add( 'is-visible' );
		clearTimeout( toastTimer );
		toastTimer = setTimeout( function () { el.classList.remove( 'is-visible' ); }, isError ? 4500 : 2600 );
	}

	function post( action, data ) {
		var body = new URLSearchParams();
		body.set( 'action', action );
		body.set( 'nonce', cfg.nonce );
		Object.keys( data || {} ).forEach( function ( k ) { body.set( k, data[ k ] ); } );
		return fetch( cfg.ajax, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function ( r ) {
				return r.json().catch( function () { throw new Error( t.error + ' (HTTP ' + r.status + ')' ); } );
			} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				throw new Error( ( json && json.data && json.data.message ) || t.error );
			}
			return json.data;
		} );
	}

	/* ---------- Tabs ---------- */

	function activate( id, push ) {
		var panel = $( '[data-panel="' + id + '"]' );
		if ( ! panel ) {
			return;
		}
		$$( '.lmn-panel' ).forEach( function ( p ) { p.hidden = p !== panel; } );
		$$( '.lmn-pill' ).forEach( function ( b ) { b.setAttribute( 'aria-selected', b.dataset.tab === id ? 'true' : 'false' ); b.tabIndex = b.dataset.tab === id ? 0 : -1; } );
		if ( push && window.history && history.replaceState ) {
			history.replaceState( null, '', '#' + id );
		}
		applyShowIf( panel );
	}

	$$( '.lmn-pill' ).forEach( function ( b, i, all ) {
		b.addEventListener( 'click', function () { activate( b.dataset.tab, true ); window.scrollTo( { top: 0, behavior: 'smooth' } ); } );
		// WAI-ARIA tabs pattern: arrow keys, Home and End move between tabs.
		b.addEventListener( 'keydown', function ( e ) {
			var next = -1;
			if ( 'ArrowRight' === e.key || 'ArrowDown' === e.key ) { next = ( i + 1 ) % all.length; }
			else if ( 'ArrowLeft' === e.key || 'ArrowUp' === e.key ) { next = ( i - 1 + all.length ) % all.length; }
			else if ( 'Home' === e.key ) { next = 0; }
			else if ( 'End' === e.key ) { next = all.length - 1; }
			if ( next < 0 ) { return; }
			e.preventDefault();
			activate( all[ next ].dataset.tab, true );
			all[ next ].focus();
		} );
	} );
	$$( '[data-tab-link]' ).forEach( function ( a ) {
		a.addEventListener( 'click', function ( e ) { e.preventDefault(); activate( a.dataset.tabLink, true ); window.scrollTo( { top: 0, behavior: 'smooth' } ); } );
	} );

	/* ---------- Conditional fields ---------- */

	function fieldValue( row ) {
		var type = row.dataset.type;
		if ( type === 'toggle' ) { return $( 'input[type="checkbox"]', row ).checked; }
		var el = $( '[data-input]', row );
		return el ? el.value : '';
	}

	function ruleVisible( rule, panel ) {
		var target = $( '.lmn-row[data-key="' + rule.field + '"]', panel );
		if ( ! target ) { return true; }
		var v = fieldValue( target );
		if ( rule.value === true ) { return v === true; }
		if ( rule.value === false ) { return v === false; }
		if ( rule.value === '*' ) { return String( v ).trim() !== ''; }
		if ( Array.isArray( rule.value ) ) { return rule.value.map( String ).indexOf( String( v ) ) !== -1; }
		return String( v ) === String( rule.value );
	}

	function applyShowIf( panel ) {
		$$( '[data-show-if]', panel ).forEach( function ( row ) {
			var rules;
			try { rules = JSON.parse( row.dataset.showIf ); } catch ( e ) { return; }
			rules = Array.isArray( rules ) ? rules : [ rules ];
			row.hidden = ! rules.every( function ( rule ) { return ruleVisible( rule, panel ); } );
		} );
	}

	/* ---------- Collecting and saving ---------- */

	function collect( panel ) {
		var data = {};
		$$( '.lmn-row[data-key]', panel ).forEach( function ( row ) {
			var type = row.dataset.type;
			var key = row.dataset.key;
			if ( type === 'action' || type === 'info' ) { return; }
			if ( type === 'toggle' ) {
				data[ key ] = $( 'input[type="checkbox"]', row ).checked;
			} else if ( type === 'checklist' || type === 'sizes' ) {
				data[ key ] = $$( 'input[type="checkbox"]:checked', row ).map( function ( c ) { return c.value; } );
			} else if ( type === 'repeater' ) {
				data[ key ] = $$( '[data-rep-row]', row ).map( function ( r ) {
					var out = {};
					$$( '[data-col]', r ).forEach( function ( c ) {
						out[ c.dataset.col ] = c.type === 'checkbox' ? c.checked : c.value;
					} );
					return out;
				} );
			} else {
				data[ key ] = $( '[data-input]', row ).value;
			}
		} );
		return data;
	}

	function setDirty( panel, state ) {
		var id = panel.dataset.panel;
		var badge = $( '.lmn-dirty', panel );
		if ( ! badge ) { return; } // tabs without editable fields (Tools) have no save bar
		dirty[ id ] = state;
		badge.hidden = ! state;
	}

	root.addEventListener( 'input', function ( e ) {
		var panel = e.target.closest( '.lmn-panel' );
		if ( panel && e.target.closest( '.lmn-fields' ) ) {
			setDirty( panel, true );
			applyShowIf( panel );
		}
	} );
	/* Mode → default WebP/AVIF quality, mirrors Store::QUALITY_DEFAULTS in PHP. Only used to pre-fill
	   the quality fields in the UI when the user picks a new Compression Mode; nothing is saved until
	   "Save changes" is clicked, so this never overwrites a stored custom value on page load. */
	var IMG_QUALITY_DEFAULTS = {
		basic:  { img_jpeg_webp_quality: 85, img_jpeg_avif_quality: 75, img_png_webp_quality: 90, img_png_avif_quality: 80 },
		medium: { img_jpeg_webp_quality: 80, img_jpeg_avif_quality: 65, img_png_webp_quality: 85, img_png_avif_quality: 75 },
		super:  { img_jpeg_webp_quality: 70, img_jpeg_avif_quality: 55, img_png_webp_quality: 80, img_png_avif_quality: 65 }
	};

	function applyModeDefaults( panel, mode ) {
		var defaults = IMG_QUALITY_DEFAULTS[ mode ];
		if ( ! defaults ) { return; }
		Object.keys( defaults ).forEach( function ( key ) {
			var row = $( '.lmn-row[data-key="' + key + '"]', panel );
			var input = row && $( '[data-input]', row );
			if ( input ) { input.value = defaults[ key ]; }
		} );
	}

	root.addEventListener( 'change', function ( e ) {
		var acc = e.target.closest( '.lmn-acc' );
		if ( acc ) {
			var n = $$( 'input:checked', acc ).length;
			$( '[data-acc-count]', acc ).textContent = n ? String( n ) : '';
		}
		var panel = e.target.closest( '.lmn-panel' );
		if ( panel && e.target.closest( '.lmn-fields' ) ) {
			var row = e.target.closest( '.lmn-row' );
			if ( row && row.dataset.key === 'img_compression_mode' ) {
				applyModeDefaults( panel, e.target.value );
			}
			setDirty( panel, true );
			applyShowIf( panel );
		}
	} );

	$$( '[data-save]' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var panel = btn.closest( '.lmn-panel' );
			btn.disabled = true;
			post( 'lumen_save', { tab: btn.dataset.save, data: JSON.stringify( collect( panel ) ) } )
				.then( function ( res ) {
					setDirty( panel, false );
					$$( '.lmn-row[data-type="lines"]', panel ).forEach( function ( row ) {
						var v = res.values[ row.dataset.key ];
						if ( Array.isArray( v ) ) { $( 'textarea', row ).value = v.join( '\n' ); }
					} );
					toast( res.message || t.saved );
				} )
				.catch( function ( err ) { toast( err.message, true ); } )
				.then( function () { btn.disabled = false; } );
		} );
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( Object.keys( dirty ).some( function ( k ) { return dirty[ k ]; } ) ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );

	/* ---------- Repeater rows ---------- */

	root.addEventListener( 'click', function ( e ) {
		var add = e.target.closest( '[data-rep-add]' );
		var remove = e.target.closest( '[data-rep-remove]' );
		var gear = e.target.closest( '[data-rep-gear]' );
		var rep = e.target.closest( '[data-repeater]' );
		if ( ! rep ) { return; }

		if ( add ) {
			var tpl = $( '.lmn-rep-tpl', rep );
			var node = tpl.content.cloneNode( true );
			$( '.lmn-rep-rows', rep ).appendChild( node );
			var last = $( '.lmn-rep-rows', rep ).lastElementChild;
			var first = last && $( 'input[type="text"], select', last );
			if ( first ) { first.focus(); }
			setDirty( rep.closest( '.lmn-panel' ), true );
		} else if ( remove ) {
			remove.closest( '[data-rep-row]' ).remove();
			setDirty( rep.closest( '.lmn-panel' ), true );
		} else if ( gear ) {
			var adv = $( '.lmn-rep-adv', gear.closest( '[data-rep-row]' ) );
			if ( adv ) {
				adv.hidden = ! adv.hidden;
				gear.setAttribute( 'aria-expanded', adv.hidden ? 'false' : 'true' );
			}
		}
	} );

	/* ---------- Actions ---------- */

	function statusEl( btn ) {
		var wrap = btn.closest( '.lmn-action' );
		return wrap ? $( '[data-action-status]', wrap ) : null;
	}

	function itemLabel( key ) { return ( t.items && t.items[ key ] ) || key; }

	function renderScan( data ) {
		var total = 0;
		Object.keys( data ).forEach( function ( k ) {
			var badge = $( '.lmn-stat[data-stat="' + k + '"]' );
			if ( badge ) {
				badge.hidden = false;
				badge.textContent = data[ k ] + ' ' + t.found;
			}
			if ( k !== 'tables' ) { total += data[ k ]; }
		} );
		return total;
	}

	function renderLast( last ) {
		var box = $( '[data-last]' );
		if ( ! box || ! last ) { return; }
		var keys = Object.keys( last.counts || {} ).filter( function ( k ) { return last.counts[ k ] > 0; } );
		var when = new Date( last.time * 1000 ).toLocaleString();
		var html = '<strong>' + esc( t.last ) + ': ' + esc( when ) + '</strong>';
		html += keys.length ? keys.map( function ( k ) { return esc( itemLabel( k ) ) + ': ' + last.counts[ k ]; } ).join( '<br>' ) : esc( t.nothing );
		box.innerHTML = html;
		box.hidden = false;
	}

	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = String( s );
		return d.innerHTML;
	}

	function renderJob( status ) {
		var job = $( '[data-job]' );
		var optimize = $( '[data-action="db_optimize"]' );
		if ( ! job ) { return; }
		job.hidden = ! status.running;
		if ( optimize ) { optimize.disabled = status.running; }
		if ( status.running ) {
			var pct = status.total ? Math.round( ( status.done / status.total ) * 100 ) : 0;
			$( '.lmn-progress span', job ).style.width = Math.max( pct, 6 ) + '%';
			$( '.lmn-progress', job ).setAttribute( 'aria-valuenow', pct );
			$( '[data-job-text]', job ).textContent = t.step + ' ' + Math.min( status.done + 1, status.total ) + '/' + status.total + ': ' + itemLabel( status.current );
		}
		if ( status.last ) { renderLast( status.last ); }
	}

	var preloadTimer = null;

	function renderPreload( status ) {
		var job = $( '[data-preload-job]' );
		if ( ! job || ! status ) { return; }
		var pl = t.pl || {};
		var active = status.state === 'discovering' || status.state === 'running';
		job.hidden = ! ( active || status.total > 0 );
		var done = status.completed + status.failed;
		var pct = status.total ? Math.round( ( done / status.total ) * 100 ) : ( active ? 6 : 0 );
		$( '.lmn-progress span', job ).style.width = Math.max( pct, active ? 6 : 0 ) + '%';
		$( '.lmn-progress', job ).setAttribute( 'aria-valuenow', pct );
		var text = pl[ status.state ] || '';
		if ( status.total ) {
			text += ( text ? ': ' : '' ) + status.completed + '/' + status.total + ' ' + ( pl.pages || '' );
			if ( status.failed ) { text += ', ' + status.failed + ' ' + ( pl.failed || '' ); }
		}
		$( '[data-preload-text]', job ).textContent = text;
		clearTimeout( preloadTimer );
		if ( active ) { preloadTimer = setTimeout( pollPreload, 5000 ); }
	}

	function pollPreload() {
		post( 'lumen_preload', { op: 'status' } ).then( function ( res ) { renderPreload( res.status ); } ).catch( function () { /* will retry */ } );
	}

	var imgTimer = null;

	function renderImgJob( status ) {
		var job = $( '[data-img-job]' );
		if ( ! job ) { return; }
		job.hidden = ! status.running;
		[ 'img_optimize', 'img_reoptimize', 'img_restore' ].forEach( function ( a ) {
			var b = $( '[data-action="' + a + '"]' );
			if ( b ) { b.disabled = status.running; }
		} );
		if ( status.running ) {
			var pct = status.total ? Math.round( ( status.done / status.total ) * 100 ) : 0;
			$( '.lmn-progress span', job ).style.width = Math.max( pct, 6 ) + '%';
			$( '.lmn-progress', job ).setAttribute( 'aria-valuenow', pct );
			$( '[data-img-text]', job ).textContent = status.done + ' / ' + status.total;
		}
	}

	function pollImg() {
		clearTimeout( imgTimer );
		post( 'lumen_img_status' ).then( function ( res ) {
			renderImgJob( res.status );
			if ( res.status.running ) { imgTimer = setTimeout( pollImg, 2500 ); } else { toast( t.saved ); }
		} ).catch( function ( err ) { toast( err.message, true ); } );
	}

	function poll() {
		clearTimeout( pollTimer );
		post( 'lumen_db_status' ).then( function ( res ) {
			renderJob( res.status );
			if ( res.status.running ) {
				pollTimer = setTimeout( poll, 2500 );
			} else {
				toast( t.last );
			}
		} ).catch( function ( err ) { toast( err.message, true ); } );
	}

	/* ---------- Import / export ---------- */

	function readFile( file ) {
		return new Promise( function ( resolve, reject ) {
			var reader = new FileReader();
			reader.onload = function () { resolve( String( reader.result ) ); };
			reader.onerror = function () { reject( new Error( t.readError ) ); };
			reader.readAsText( file );
		} );
	}

	function downloadExport() {
		var a = document.createElement( 'a' );
		a.href = cfg.exportUrl;
		a.setAttribute( 'download', '' );
		document.body.appendChild( a );
		a.click();
		document.body.removeChild( a );
	}

	function afterTransfer( res, status ) {
		var text = res.message + ( res.warnings && res.warnings.length ? ' ' + res.warnings.join( ' ' ) : '' );
		if ( status ) { status.textContent = text; }
		toast( text, false );
		if ( res.reload ) { setTimeout( function () { window.location.reload(); }, res.warnings && res.warnings.length ? 4000 : 1500 ); }
	}

	$$( '[data-import-file]' ).forEach( function ( input ) {
		input.addEventListener( 'change', function () {
			var btn = $( '[data-action="import_settings"]', input.closest( '.lmn-action' ) );
			if ( btn ) { btn.disabled = ! input.files || ! input.files.length; }
		} );
	} );

	root.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '[data-action]' );
		if ( ! btn ) { return; }
		var action = btn.dataset.action;
		if ( action === 'db_optimize' && ! window.confirm( t.confirmDb ) ) { return; }
		if ( action === 'one_click' && t.confirmOneClick && ! window.confirm( t.confirmOneClick ) ) { return; }
		if ( action === 'disable_all' && t.confirmDisableAll && ! window.confirm( t.confirmDisableAll ) ) { return; }
		if ( ( action === 'img_reoptimize' || action === 'img_restore' ) && t.confirmImg && ! window.confirm( t.confirmImg ) ) { return; }
		var status = statusEl( btn );
		var label = btn.textContent;
		btn.disabled = true;
		if ( status ) { status.textContent = t.working; }

		var req;
		if ( action === 'purge_all' ) {
			btn.textContent = t.working;
			req = post( 'lumen_action', { id: action } ).then( function ( res ) {
				toast( res.message );
				pollPreload();
			} );
		} else if ( action === 'one_click' || action === 'disable_all' ) {
			btn.textContent = t.working;
			req = post( 'lumen_action', { id: action } ).then( function ( res ) { afterTransfer( res, null ); } );
		} else if ( action === 'db_scan' ) {
			req = post( 'lumen_db_scan' ).then( function ( res ) {
				var total = renderScan( res.data );
				if ( status ) { status.textContent = t.total + ': ' + total; }
			} );
		} else if ( action === 'db_optimize' ) {
			var items = $$( '.lmn-row[data-key]', $( '[data-panel="database"]' ) ).filter( function ( r ) {
				return r.dataset.type === 'toggle' && $( 'input[type="checkbox"]', r ).checked;
			} ).map( function ( r ) { return r.dataset.key; } );
			req = post( 'lumen_db_optimize', { items: JSON.stringify( items ) } ).then( function ( res ) {
				if ( status ) { status.textContent = ''; }
				renderJob( res.status );
				poll();
			} );
		} else if ( action === 'export_settings' ) {
			downloadExport();
			req = Promise.resolve();
		} else if ( action === 'import_settings' ) {
			var fileInput = $( '[data-import-file]', btn.closest( '.lmn-action' ) );
			var file = fileInput && fileInput.files && fileInput.files[ 0 ];
			req = file ? readFile( file ).then( function ( text ) { return post( 'lumen_import', { data: text } ); } ).then( function ( res ) { afterTransfer( res, status ); } )
				: Promise.reject( new Error( t.chooseFile ) );
		} else if ( action === 'restore_settings' ) {
			req = post( 'lumen_restore' ).then( function ( res ) { afterTransfer( res, status ); } );
		} else if ( action === 'preload_start' ) {
			req = post( 'lumen_preload', { op: 'start' } ).then( function ( res ) {
				renderPreload( res.status );
				if ( status ) { status.textContent = ''; }
			} );
		} else if ( action === 'img_optimize' || action === 'img_reoptimize' || action === 'img_restore' ) {
			var imgEndpoints = { img_optimize: 'lumen_img_optimize', img_reoptimize: 'lumen_img_reoptimize', img_restore: 'lumen_img_restore' };
			req = post( imgEndpoints[ action ] ).then( function ( res ) {
				if ( status ) { status.textContent = ''; }
				renderImgJob( res.status );
				pollImg();
			} );
		} else if ( action === 'img_cancel' ) {
			req = post( 'lumen_img_cancel' ).then( function ( res ) {
				clearTimeout( imgTimer );
				renderImgJob( res.status );
				toast( res.message );
			} );
		} else if ( action === 'db_cancel' ) {
			req = post( 'lumen_db_cancel' ).then( function ( res ) {
				clearTimeout( pollTimer );
				renderJob( res.status );
				toast( res.message );
			} );
		} else {
			btn.disabled = false;
			return;
		}
		req.catch( function ( err ) {
			if ( status ) { status.textContent = ''; }
			toast( err.message, true );
		} ).then( function () {
			if ( action === 'import_settings' ) {
				var chosen = $( '[data-import-file]', btn.closest( '.lmn-action' ) );
				btn.disabled = ! ( chosen && chosen.files && chosen.files.length );
			} else if ( action !== 'db_optimize' && action !== 'img_optimize' && action !== 'img_reoptimize' && action !== 'img_restore' ) {
				btn.disabled = false;
			}
			btn.textContent = label;
		} );
	} );

	/* ---------- Start ---------- */

	var start = ( location.hash || '' ).replace( '#', '' );
	activate( $( '[data-panel="' + start + '"]' ) ? start : root.dataset.active, false );
	$$( '.lmn-panel' ).forEach( applyShowIf );

	if ( cfg.preloadStatus ) { renderPreload( cfg.preloadStatus ); }

	if ( cfg.imgStatus ) {
		renderImgJob( cfg.imgStatus );
		if ( cfg.imgStatus.running ) { pollImg(); }
	}

	if ( cfg.dbStatus ) {
		renderJob( cfg.dbStatus );
		if ( cfg.dbStatus.running ) { poll(); }
	}
}() );
