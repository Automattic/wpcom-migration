/**
 * Asks the plugin's status route how the migration is going while the screen
 * is open. Updates the progress line as it changes, and reloads the screen
 * once the state differs from the one it shows, or, on the screen that says a
 * start is under way, once it no longer is. An unknown state, or a failed
 * ask, changes nothing: it asks again when the answer says, or later. A
 * refusal, as once the nonce has expired, or a missing route, as once the
 * start is switched off, stops it: asking again would get the same.
 */
( function () {
	'use strict';

	var config = window.wpcomMigrationStatus;
	if ( ! config || ! window.fetch ) {
		return;
	}

	var progress = document.querySelector( '.wpcom-migration-progress' );

	function schedule( seconds ) {
		window.setTimeout( ask, Math.max( 5, seconds || 0 ) * 1000 );
	}

	function ask() {
		// A tab in the background asks once it is seen again.
		if ( document.hidden ) {
			document.addEventListener( 'visibilitychange', ask, { once: true } );
			return;
		}

		window
			.fetch( config.url, {
				credentials: 'same-origin',
				headers: { 'X-WP-Nonce': config.nonce },
			} )
			.then( function ( response ) {
				if ( [ 401, 403, 404 ].indexOf( response.status ) !== -1 ) {
					return false;
				}
				return response.ok ? response.json() : null;
			} )
			.then( function ( status ) {
				if ( status === false ) {
					return;
				}

				if ( ! status ) {
					schedule( config.pollAfter );
					return;
				}

				if (
					typeof config.started === 'boolean' &&
					typeof status.started === 'boolean' &&
					status.started !== config.started
				) {
					window.location.reload();
					return;
				}

				if ( typeof status.state !== 'string' ) {
					schedule( status.poll_after || config.pollAfter );
					return;
				}

				if ( status.state !== config.state ) {
					window.location.reload();
					return;
				}

				if ( progress && typeof status.message === 'string' ) {
					progress.textContent = status.message;
					progress.hidden = status.message === '';
				}

				schedule( status.poll_after );
			} )
			.catch( function () {
				schedule( config.pollAfter );
			} );
	}

	schedule( config.pollAfter );
}() );
