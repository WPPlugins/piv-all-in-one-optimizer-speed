/* Heartbeat stub: scripts that depend on wp.heartbeat keep working, but no requests are sent. */
( function ( window ) {
	'use strict';
	var wp = window.wp = window.wp || {};
	var noop = function () {};
	wp.heartbeat = {
		interval: noop, enqueue: noop, dequeue: noop, isQueued: function () { return false; },
		isScheduled: function () { return false; }, hasConnectionError: function () { return false; },
		connectNow: noop, suspend: noop, resume: noop, hasFocus: function () { return true; },
		checkUserActivity: noop, pause: noop, start: noop
	};
}( window ) );
