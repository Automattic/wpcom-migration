/**
 * Draws the screen into the admin page's container.
 *
 * The server-rendered screen inside stays until the preloaded status
 * arrives, and for good if the status fails or its state is unknown, so the
 * page is never empty or stuck on a spinner.
 */
import { createRoot } from '@wordpress/element';
import { MigrationScreen } from './migration-screen';
import { fetchStatus, screenFor } from './status';

/**
 * Mirrors Migration_Screen::CONTAINER_ID.
 */
export const CONTAINER_ID = 'wpcom-migration-screen';

/**
 * Replaces the container's contents with the screen once the status loads.
 * An unknown state, such as when WordPress.com can't be reached, keeps the
 * server's screen, which already accounts for that and still works.
 *
 * @param container The element to draw into.
 * @return Whether the screen was drawn.
 */
export function mount( container: HTMLElement ): Promise< boolean > {
	return fetchStatus().then(
		( status ) => {
			if ( screenFor( status ) === 'unknown' ) {
				return false;
			}
			createRoot( container ).render( <MigrationScreen status={ status } /> );
			container.dataset.mounted = 'true';
			return true;
		},
		() => false
	);
}
