/**
 * Draws the screen into the container the plugin's admin page renders.
 *
 * The container holds the server-rendered screen. It stays until the status
 * arrives, from the page's preload, and stays for good if the status can't
 * be had: the screen is never left empty.
 */
import { createRoot } from '@wordpress/element';
import { MigrationScreen } from './migration-screen';
import { fetchStatus } from './status';

/**
 * Id of the element the screen mounts into; see Migration_Screen::CONTAINER_ID.
 */
export const CONTAINER_ID = 'wpcom-migration-screen';

/**
 * Replaces the container's contents with the screen once the status is in.
 *
 * @param container The element to draw into.
 * @return Whether the screen was drawn.
 */
export function mount( container: HTMLElement ): Promise< boolean > {
	return fetchStatus().then(
		( status ) => {
			createRoot( container ).render( <MigrationScreen status={ status } /> );
			container.dataset.mounted = 'true';
			return true;
		},
		() => false
	);
}
