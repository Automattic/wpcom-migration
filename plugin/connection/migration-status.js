/**
 * Asks the plugin's status route how the migration is going while the screen
 * is open. On the progress screen, redraws the bar, the steps and the
 * message as they change, in the markup the screen renders. Reloads the
 * screen once the state differs from the one it shows, once whether
 * WordPress.com's team has the migration differs, or, on the screen that
 * says a start is under way, once it no longer is. An unknown state, or a
 * failed ask, changes nothing: it asks again when the answer says, or later.
 * A refusal, as once the nonce has expired, or a missing route, as once the
 * start is switched off, stops it: asking again would get the same. So does
 * WordPress.com's address for the site not being the site's: it reloads
 * once, to the screen that says so, which doesn't ask again.
 */
( function () {
	'use strict';

	var config = window.wpcomMigrationStatus;
	if ( ! config || ! window.fetch ) {
		return;
	}

	var progress = document.querySelector( '.wpcom-migration-progress' );
	var bar = document.querySelector( '.wpcom-migration-progress-bar' );
	var fill = bar && bar.querySelector( '.wpcom-migration-progress-bar__fill' );
	var list = document.querySelector( '.wpcom-migration-steps' );

	// Fills %1$d-style placeholders, and %% as a percent sign, in one pass:
	// the values put in aren't read as placeholders. A placeholder with no
	// value, as in a bad translation, is left as it is.
	function format( template, values ) {
		return String( template ).replace( /%(\d)\$[ds]|%%/g, function ( match, number ) {
			if ( ! number ) {
				return '%';
			}
			return number >= 1 && number <= values.length ? String( values[ number - 1 ] ) : match;
		} );
	}

	// Redraws the bar and the steps from an answer, as the screen renders
	// them: filled to the percent, or without one to the middle of the
	// current step, pulsing.
	function showProgress( status ) {
		var steps = status.steps;
		var step = status.step;
		if (
			! fill ||
			! list ||
			! Array.isArray( steps ) ||
			typeof step !== 'number' ||
			step < 1 ||
			step > steps.length
		) {
			return;
		}

		var stepText = format( config.formats.step, [ step, steps.length, steps[ step - 1 ] ] );
		var items = steps.map( function ( label, index ) {
			var item = document.createElement( 'li' );
			item.className = 'wpcom-migration-steps__step';
			if ( index + 1 < step ) {
				item.className += ' is-done';
			} else if ( index + 1 === step ) {
				item.className += ' is-current';
				item.setAttribute( 'aria-current', 'step' );
			}
			item.textContent = label;
			return item;
		} );
		list.replaceChildren.apply( list, items );

		if ( typeof status.percent === 'number' ) {
			fill.style.width = status.percent + '%';
			bar.classList.remove( 'is-estimated' );
			bar.setAttribute( 'aria-valuenow', String( status.percent ) );
			bar.setAttribute( 'aria-valuetext', format( config.formats.percent, [ status.percent, stepText ] ) );
		} else {
			fill.style.width = Math.round( ( ( step - 0.5 ) / steps.length ) * 100 ) + '%';
			bar.classList.add( 'is-estimated' );
			bar.removeAttribute( 'aria-valuenow' );
			bar.setAttribute( 'aria-valuetext', stepText );
		}
	}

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

				// The screen says so, and asking again won't change it until the
				// user acts.
				if ( status.source_mismatch === true ) {
					window.location.reload();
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

				if (
					typeof config.assisted === 'boolean' &&
					typeof status.assisted === 'boolean' &&
					status.assisted !== config.assisted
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

				showProgress( status );

				schedule( status.poll_after );
			} )
			.catch( function () {
				schedule( config.pollAfter );
			} );
	}

	schedule( config.pollAfter );
}() );
