/**
 * The status route's answer: the screen the server chose and what it shows.
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * The status route's apiFetch path, also the preload's key. Mirrors
 * Migration_Screen::STATUS_PATH.
 */
export const STATUS_PATH = '/wpcom-migration/v1/migration/status';

/**
 * The start route's apiFetch path.
 */
export const START_PATH = '/wpcom-migration/v1/migration/start';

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
 * Screens this script draws. Mirrors Screen_State::DRAWN_IN_BROWSER; the
 * server draws the rest.
 */
export const DRAWN_SCREENS = [
	'start',
	'started',
	'progress',
	'ready',
	'attention',
	'preview',
	'expired',
	'kept',
	'completed',
	'assisted',
	'source_mismatch',
] as const;

export type DrawnScreen = ( typeof DRAWN_SCREENS )[ number ];

export type ScreenId = DrawnScreen | 'set_up' | 'continue' | 'key_added' | 'connect' | 'refused';

/**
 * Screen_State::current(), as the status route answers it.
 */
export interface ScreenData {
	state: MigrationState | null;
	message: string;
	started: boolean;
	assisted: boolean | null;
	source_mismatch: boolean;
	steps: string[];
	step: number;
	percent: number | null;
	poll_after: number;
	screen: ScreenId;
	/** Whether WordPress.com's status was had. */
	known: boolean;
	/** Whether the screen asks again while it shows. */
	poll: boolean;
	/** Whether the screen offers a start: the start screen, or ready with a live preview. */
	can_start: boolean;
	can_retry: boolean;
	/** The Migrate form's fields, for when the start route refuses the browser. */
	start_form: { url: string; action: string; nonce: string; kind: 'start' | 'retry' } | null;
	/** Whether the connect screen's button reads "Connect and migrate". */
	connect_start: boolean;
	/**
	 * Whether to start at once: the user pressed "Connect and migrate" and
	 * has just come back connected. Only ever true in the page's preload.
	 */
	start_after_connect: boolean;
	key: {
		url: string;
		button: '' | 'add' | 'manage' | 'instead';
		/** Whether to show the quiet link to the key. */
		link: boolean;
		stored: boolean;
	};
	links: {
		continue: string;
		follow: string;
		preview: string;
		connect: string;
		site: string;
	};
	error: string;
	findings: string[];
	connection_failed: boolean;
	/** The preview's last day, formatted, or ''. */
	expires: string;
	domain: string;
	/** Whether the migration goes into a preview site. */
	into_preview: boolean;
}

export interface NoticeAction {
	label: string;
	url: string;
}

/**
 * POST wpcom-migration/v1/migration/start response.
 */
export interface StartAnswer {
	result: string;
	code: string;
	message: string;
	type: '' | 'success' | 'warning' | 'error';
	actions: NoticeAction[];
	status: ScreenData;
}

/**
 * Whether this script draws a screen.
 *
 * @param screen A screen id from the server.
 */
export function isDrawn( screen: unknown ): screen is DrawnScreen {
	return ( DRAWN_SCREENS as readonly unknown[] ).includes( screen );
}

/**
 * Fetches the status. The first call is served from the page's preload.
 *
 * @return The route's response.
 */
export function fetchStatus(): Promise< ScreenData > {
	return apiFetch< ScreenData >( { path: STATUS_PATH } );
}
