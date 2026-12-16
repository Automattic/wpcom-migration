/**
 * The status route's answer, and how the screen reads it.
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * The status route, as apiFetch asks it. The page preloads its answer under
 * this path; see Migration_Screen::STATUS_PATH.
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
 * What GET wpcom-migration/v1/migration/status answers. A state of null
 * means unknown, or not shown here.
 */
export interface MigrationStatus {
	state: MigrationState | null;
	message: string;
	started: boolean;
	steps: string[];
	step: number;
	percent: number | null;
	poll_after: number;
}

export type Screen = 'start' | 'progress' | 'completed' | 'attention' | 'unknown';

/**
 * Which screen a status calls for: a start under way, or a migration being
 * prepared or copied, shows its progress.
 *
 * @param status The route's answer.
 * @return The screen.
 */
export function screenFor( status: MigrationStatus ): Screen {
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
 * Asks the status route. On the screen, the first ask is answered from the
 * page's preload, without a request.
 *
 * @return The answer.
 */
export function fetchStatus(): Promise< MigrationStatus > {
	return apiFetch< MigrationStatus >( { path: STATUS_PATH } );
}
