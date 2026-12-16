/**
 * Mounts the migration screen into the plugin's admin page, where the page
 * has the container for it.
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
