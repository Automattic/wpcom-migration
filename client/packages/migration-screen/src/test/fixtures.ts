/**
 * Screen data as the status route answers it, for tests.
 */
import type { DrawnScreen, ScreenData, StartAnswer } from '../status';

export const KEY_URL = 'http://example.test/wp-admin/admin.php?page=wpcom-migration-key';
export const MANAGE_URL = 'https://my.wordpress.com/sites/preview.wordpress.com';
export const CONTINUE_URL = 'https://wordpress.com/sites';

export function screenData( overrides: Partial< ScreenData > = {} ): ScreenData & { screen: DrawnScreen } {
	const base: ScreenData = {
		state: 'none',
		message: '',
		started: false,
		assisted: false,
		source_mismatch: false,
		steps: [ 'Creating your site', 'Checking your site', 'Copying your site', 'Finishing up' ],
		step: 1,
		percent: null,
		poll_after: 60,
		screen: 'start',
		known: true,
		poll: false,
		can_start: false,
		can_retry: false,
		start_form: null,
		connect_start: false,
		start_after_connect: false,
		key: { url: KEY_URL, button: '', link: false, stored: false },
		links: { continue: '', follow: '', preview: '', connect: '', site: '' },
		error: '',
		findings: [],
		connection_failed: false,
		expires: '',
		domain: '',
		into_preview: false,
	};
	return { ...base, ...overrides } as ScreenData & { screen: DrawnScreen };
}

export const START_FORM = { url: 'http://example.test/wp-admin/admin-post.php', action: 'wpcom_migration_start', nonce: 'abcdef0123', kind: 'start' as const };
export const RETRY_FORM = { ...START_FORM, kind: 'retry' as const };

export function startScreen( overrides: Partial< ScreenData > = {} ) {
	return screenData( { screen: 'start', key: { url: KEY_URL, button: 'add', link: false, stored: false }, can_start: true, start_form: START_FORM, ...overrides } );
}

export function progressScreen( overrides: Partial< ScreenData > = {} ) {
	return screenData( {
		screen: 'progress',
		state: 'running',
		step: 2,
		poll: true,
		poll_after: 5,
		links: { continue: '', follow: MANAGE_URL, preview: '', connect: '', site: '' },
		into_preview: true,
		...overrides,
	} );
}

export function startedScreen( overrides: Partial< ScreenData > = {} ) {
	return progressScreen( {
		screen: 'started',
		state: null,
		started: true,
		step: 1,
		key: { url: KEY_URL, button: '', link: true, stored: false },
		...overrides,
	} );
}

export function failedScreen( overrides: Partial< ScreenData > = {} ) {
	return screenData( {
		screen: 'attention',
		state: 'failed',
		poll: true,
		can_retry: true,
		start_form: RETRY_FORM,
		error: 'The copy stopped.',
		key: { url: KEY_URL, button: '', link: true, stored: false },
		links: { continue: MANAGE_URL, follow: '', preview: '', connect: '', site: '' },
		...overrides,
	} );
}

/**
 * Set up and waiting, as after WordPress.com couldn't queue a start: the
 * start is offered again.
 */
export function readyScreen( overrides: Partial< ScreenData > = {} ) {
	return screenData( {
		screen: 'ready',
		state: 'ready',
		poll: true,
		can_start: true,
		start_form: START_FORM,
		key: { url: KEY_URL, button: '', link: true, stored: false },
		links: { continue: MANAGE_URL, follow: '', preview: '', connect: '', site: '' },
		...overrides,
	} );
}

export function startAnswer( overrides: Partial< StartAnswer > = {} ): StartAnswer {
	return {
		result: 'started',
		code: '',
		message: "Your migration has started. We'll email you when your site is ready to preview.",
		type: 'success',
		actions: [],
		status: startedScreen(),
		...overrides,
	};
}

/**
 * A JSON response, as fetch gives it.
 *
 * @param body   The body.
 * @param status The HTTP status.
 */
export function json( body: unknown, status = 200 ): Response {
	return new Response( JSON.stringify( body ), { status, headers: { 'Content-Type': 'application/json' } } );
}
