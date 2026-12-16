/**
 * Draws the screen into the admin page's container.
 *
 * The server-rendered screen inside stays until the preloaded status
 * arrives, and for good if the status fails or calls for a screen the script
 * doesn't draw, so the page is never empty or stuck on a spinner.
 */
import { createRoot } from '@wordpress/element';
import { MigrationScreen } from './migration-screen';
import { fetchStatus, isDrawn, type DrawnScreen, type ScreenData } from './status';

/**
 * Mirrors Migration_Screen::CONTAINER_ID.
 */
export const CONTAINER_ID = 'wpcom-migration-screen';

/**
 * Replaces the container's contents with the screen once the status loads,
 * when it is one this script draws.
 *
 * @param container The element to draw into.
 * @return Whether the screen was drawn.
 */
export function mount( container: HTMLElement ): Promise< boolean > {
	return fetchStatus().then(
		( data ) => {
			if ( ! data || ! isDrawn( data.screen ) ) {
				return false;
			}
			createRoot( container ).render( <MigrationScreen initial={ data as ScreenData & { screen: DrawnScreen } } /> );
			container.dataset.mounted = 'true';
			return true;
		},
		() => false
	);
}
