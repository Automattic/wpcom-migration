/**
 * Entry point: mounts the screen if the page has its container.
 */
import { CONTAINER_ID, mount } from './mount';

function start() {
	const container = document.getElementById( CONTAINER_ID );
	if ( container ) {
		void mount( container );
	}
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', start );
} else {
	start();
}
