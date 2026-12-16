/**
 * Draws the screen into the container the plugin's admin page renders.
 *
 * The container holds the server-rendered screen. It stays until the status
 * arrives, from the page's preload, and stays for good if the status can't
 * be had, or doesn't say what the migration's state is: the screen is never
 * left empty, nor swapped for a wait that doesn't end.
 */
import { createRoot } from '@wordpress/element';
import { MigrationScreen } from './migration-screen';
import { fetchStatus, screenFor } from './status';

/**
 * Id of the element the screen mounts into; see Migration_Screen::CONTAINER_ID.
 */
export const CONTAINER_ID = 'wpcom-migration-screen';

/**
 * Replaces the container's contents with the screen once the status is in,
 * and names a state the screen shows. An unknown state, as when WordPress.com
 * can't be reached, keeps the server's screen: the server chose it knowing as
 * much, and it still works.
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
