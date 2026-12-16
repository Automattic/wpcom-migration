/**
 * The status route's response and which screen it calls for.
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * The status route's apiFetch path, also the preload's key. Mirrors
 * Migration_Screen::STATUS_PATH.
 */
export const STATUS_PATH = '/wpcom-migration/v1/migration/status';

export type MigrationState =
	| 'none'
	| 'ready'
	| 'creating_site'
	| 'running'
	| 'paused'
	| 'failed'
	| 'completed'
	| 'cancelled';

/**
 * GET wpcom-migration/v1/migration/status response. A null state is unknown
 * or not shown here.
 */
export interface MigrationStatus {
	state: MigrationState | null;
	message: string;
	started: boolean;
	/** Whether WordPress.com's team has the migration; null when unknown. */
	assisted: boolean | null;
	/** Whether WordPress.com has an old address for this site. */
	source_mismatch: boolean;
	steps: string[];
	step: number;
	percent: number | null;
	poll_after: number;
}

export type Screen = 'start' | 'progress' | 'completed' | 'attention' | 'unknown';

/**
 * Picks the screen for a status. A start under way shows progress whatever
 * the state. An assisted migration or an old address has no screen here yet,
 * so the server screen stays.
 *
 * @param status The route's response.
 * @return The screen.
 */
export function screenFor( status: MigrationStatus ): Screen {
	if ( status.assisted === true || status.source_mismatch ) {
		return 'unknown';
	}

	if ( status.started || status.state === 'creating_site' || status.state === 'running' ) {
		return 'progress';
	}

	switch ( status.state ) {
		case 'none':
		case 'cancelled':
		case 'ready':
			return 'start';
		case 'paused':
		case 'failed':
			return 'attention';
		case 'completed':
			return 'completed';
		default:
			return 'unknown';
	}
}

/**
 * Fetches the status. The first call is served from the page's preload.
 *
 * @return The route's response.
 */
export function fetchStatus(): Promise< MigrationStatus > {
	return apiFetch< MigrationStatus >( { path: STATUS_PATH } );
}
