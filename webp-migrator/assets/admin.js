/**
 * WebP Migrator admin: live progress and confirmations.
 * Uses textContent only; never innerHTML.
 */
( function () {
	'use strict';

	var cfg = window.wpmigAdmin || {};
	var i18n = cfg.i18n || {};

	function all( selector, context ) {
		return Array.prototype.slice.call( ( context || document ).querySelectorAll( selector ) );
	}

	// Typed confirmation: submit stays disabled until the exact word is typed.
	all( '[data-wpmig-confirm]' ).forEach( function ( input ) {
		var form = input.form;
		var button = form ? form.querySelector( '[type="submit"]' ) : null;
		if ( ! button ) {
			return;
		}
		var expected = input.getAttribute( 'data-wpmig-confirm' );
		var sync = function () {
			button.disabled = input.value.trim() !== expected;
		};
		input.addEventListener( 'input', sync );
		sync();
	} );

	// Simple confirm dialogs.
	all( '[data-wpmig-confirm-message]' ).forEach( function ( element ) {
		element.addEventListener( 'click', function ( event ) {
			if ( ! window.confirm( element.getAttribute( 'data-wpmig-confirm-message' ) || i18n.confirm ) ) {
				event.preventDefault();
			}
		} );
	} );

	// Start button requires the backup checkbox.
	var backup = document.getElementById( 'wpmig-backup' );
	var start = document.getElementById( 'wpmig-start' );
	if ( backup && start && ! start.hasAttribute( 'data-blocked' ) ) {
		var syncStart = function () {
			start.disabled = ! backup.checked;
		};
		backup.addEventListener( 'change', syncStart );
		syncStart();
	}

	// Live progress.
	var panel = document.querySelector( '[data-wpmig-run]' );
	if ( ! panel || ! cfg.restUrl || ! window.fetch ) {
		return;
	}
	var runId = parseInt( panel.getAttribute( 'data-wpmig-run' ), 10 ) || 0;
	var status = panel.getAttribute( 'data-status' ) || '';
	var lastLog = parseInt( panel.getAttribute( 'data-last-log' ), 10 ) || 0;
	var failures = 0;
	var active = [ 'running', 'paused', 'awaiting' ];

	if ( active.indexOf( status ) === -1 ) {
		return;
	}

	function render( data ) {
		if ( ! data || ! data.run ) {
			return;
		}
		( data.steps || [] ).forEach( function ( step ) {
			if ( ! /^[a-z_]+$/.test( step.key ) ) {
				return;
			}
			var item = panel.querySelector( '[data-step="' + step.key + '"]' );
			if ( ! item ) {
				return;
			}
			item.className = 'wpmig-step is-' + step.state.replace( /[^a-z]/g, '' );
			var pct = step.total > 0 ? Math.min( 100, Math.round( ( step.done * 100 ) / step.total ) ) : ( step.state === 'done' ? 100 : 0 );
			var bar = item.querySelector( 'progress' );
			if ( bar ) {
				bar.value = pct;
				bar.textContent = pct + '%';
			}
			var count = item.querySelector( '.wpmig-step__count' );
			if ( count ) {
				count.textContent = step.total > 0 ? step.done + ' / ' + step.total : '';
			}
			var state = item.querySelector( '.wpmig-step__state' );
			if ( state ) {
				state.textContent = i18n[ step.state ] || step.state;
			}
		} );

		var statusEl = panel.querySelector( '.wpmig-run__status' );
		if ( statusEl ) {
			statusEl.textContent = data.run.status_label;
		}
		var message = panel.querySelector( '.wpmig-run__message' );
		if ( message ) {
			message.textContent = data.run.message || '';
		}

		var log = panel.querySelector( '.wpmig-log' );
		if ( log ) {
			( data.log || [] ).forEach( function ( entry ) {
				if ( entry.id <= lastLog ) {
					return;
				}
				lastLog = entry.id;
				var li = document.createElement( 'li' );
				li.className = 'is-' + String( entry.level ).replace( /[^a-z]/g, '' );
				var time = document.createElement( 'time' );
				time.textContent = entry.time;
				li.appendChild( time );
				li.appendChild( document.createTextNode( ' ' + entry.message ) );
				log.appendChild( li );
			} );
			while ( log.children.length > 200 ) {
				log.removeChild( log.firstChild );
			}
			log.scrollTop = log.scrollHeight;
		}

		if ( data.run.status !== status ) {
			// The available buttons depend on the status: reload to show the right ones.
			window.location.reload();
			return false;
		}
		return true;
	}

	function request() {
		var running = status === 'running';
		var url = cfg.restUrl + ( running ? 'tick' : 'status' ) + '?run=' + runId + '&after=' + lastLog;
		return window.fetch( url, {
			method: running ? 'POST' : 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, Accept: 'application/json' }
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( String( response.status ) );
			}
			return response.json();
		} );
	}

	function loop() {
		request().then( function ( data ) {
			failures = 0;
			if ( render( data ) !== false ) {
				schedule();
			}
		} ).catch( function () {
			failures++;
			var message = panel.querySelector( '.wpmig-run__message' );
			if ( message && i18n.offline ) {
				message.textContent = i18n.offline;
			}
			schedule();
		} );
	}

	function schedule() {
		var delay = status === 'running' ? 1500 : 15000;
		delay = Math.min( 60000, delay * Math.pow( 2, Math.min( failures, 5 ) ) );
		window.setTimeout( loop, delay );
	}

	schedule();
}() );
