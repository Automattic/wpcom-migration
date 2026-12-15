/**
 * Asks the plugin's status route how the migration is going while the screen
 * is open. Updates the progress line as it changes, and reloads the screen
 * once the state differs from the one it shows. An unknown state, or a failed
 * ask, changes nothing: it asks again later. A refusal, as once the nonce has
 * expired, stops it: asking again would be refused too.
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
				if ( response.status === 401 || response.status === 403 ) {
					return false;
				}
				return response.ok ? response.json() : null;
			} )
			.then( function ( status ) {
				if ( status === false ) {
					return;
				}

				if ( ! status || typeof status.state !== 'string' ) {
					schedule( config.pollAfter );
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
