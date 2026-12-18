import apiFetch from '@wordpress/api-fetch';
import { act, cleanup, fireEvent, render, within } from '@testing-library/react';
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { browser, MigrationScreen } from '../migration-screen';
import type { ScreenData } from '../status';
import { failedScreen, json, KEY_URL, progressScreen, readyScreen, screenData, START_FORM, startAnswer, startedScreen, startScreen } from './fixtures';

type Handler = ( url: string, init: RequestInit ) => Response | Promise< Response >;

interface Call {
	url: string;
	method: string;
	nonce: string | undefined;
	body: string | undefined;
}

let calls: Call[] = [];
let hidden = false;

beforeAll( () => {
	apiFetch.nonceEndpoint = '/wp-admin/admin-ajax.php?action=rest-nonce';
	apiFetch.nonceMiddleware = apiFetch.createNonceMiddleware( 'aaaaaaaaaa' );
	apiFetch.use( apiFetch.nonceMiddleware );
	Object.defineProperty( document, 'hidden', { configurable: true, get: () => hidden } );
} );

beforeEach( () => {
	calls = [];
	hidden = false;
	apiFetch.nonceMiddleware!.nonce = 'aaaaaaaaaa';
	vi.useFakeTimers();
	vi.spyOn( browser, 'reload' ).mockImplementation( () => {} );
	vi.spyOn( browser, 'assign' ).mockImplementation( () => {} );
	vi.spyOn( browser, 'submit' ).mockImplementation( () => {} );
} );

afterEach( () => {
	cleanup();
	vi.useRealTimers();
	vi.restoreAllMocks();
	vi.unstubAllGlobals();
	document.body.innerHTML = '';
} );

/**
 * Answers requests by route: start, status, or the nonce endpoint.
 */
function serve( routes: { start?: Handler[]; status?: Handler[]; nonce?: Handler[] } ) {
	const queues = { start: [ ...( routes.start ?? [] ) ], status: [ ...( routes.status ?? [] ) ], nonce: [ ...( routes.nonce ?? [] ) ] };
	vi.stubGlobal(
		'fetch',
		vi.fn( async ( input: RequestInfo | URL, init: RequestInit = {} ) => {
			const url = String( input );
			const headers = ( init.headers ?? {} ) as Record< string, string >;
			calls.push( { url, method: init.method ?? 'GET', nonce: headers[ 'X-WP-Nonce' ], body: init.body as string | undefined } );
			let queue = queues.status;
			if ( url.includes( 'rest-nonce' ) ) {
				queue = queues.nonce;
			} else if ( url.includes( '/migration/start' ) ) {
				queue = queues.start;
			}
			const handler = queue.length > 1 ? queue.shift()! : queue[ 0 ];
			if ( ! handler ) {
				throw new Error( 'Unexpected request: ' + url );
			}
			return handler( url, init );
		} )
	);
}

const answer =
	( body: unknown, status = 200 ): Handler =>
	() =>
		json( body, status );

const statusCalls = () => calls.filter( ( call ) => call.url.includes( '/migration/status' ) );

function draw( initial: ScreenData ) {
	const { container } = render( <MigrationScreen initial={ initial as Parameters< typeof MigrationScreen >[ 0 ][ 'initial' ] } /> );
	return { container, screen: within( container ) };
}

function drawWithRerender( initial: ScreenData ) {
	type Initial = Parameters< typeof MigrationScreen >[ 0 ][ 'initial' ];
	const result = render( <MigrationScreen initial={ initial as Initial } /> );
	return {
		container: result.container,
		screen: within( result.container ),
		rerender: ( next: ScreenData ) => result.rerender( <MigrationScreen initial={ next as Initial } /> ),
	};
}

const shown = ( container: HTMLElement ) => container.querySelector( '[data-screen]' )?.getAttribute( 'data-screen' );

async function wait( seconds: number ) {
	await act( async () => {
		await vi.advanceTimersByTimeAsync( seconds * 1000 );
	} );
}

async function press( button: HTMLElement ) {
	await act( async () => {
		fireEvent.click( button );
		await vi.advanceTimersByTimeAsync( 0 );
	} );
}

describe( 'starting', () => {
	it( 'shows that it is creating the site, then the started screen, without a reload', async () => {
		let release: ( response: Response ) => void = () => {};
		serve( { start: [ () => new Promise( ( resolve ) => ( release = resolve ) ) ] } );
		const { container, screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );
		const button = screen.getByRole( 'button', { name: 'Creating your preview site…' } ) as HTMLButtonElement;
		expect( button.disabled ).toBe( true );
		expect( calls[ 0 ] ).toMatchObject( { method: 'POST', nonce: 'aaaaaaaaaa' } );
		expect( JSON.parse( calls[ 0 ].body ?? '{}' ) ).toEqual( { kind: 'start' } );

		await act( async () => {
			release( json( startAnswer() ) );
			await vi.advanceTimersByTimeAsync( 0 );
		} );

		expect( shown( container ) ).toBe( 'started' );
		expect( screen.getByText( /Your migration has started/ ) ).toBeTruthy();
		expect( browser.reload ).not.toHaveBeenCalled();
		expect( browser.assign ).not.toHaveBeenCalled();

		// The started screen asks again.
		serve( { status: [ answer( progressScreen() ) ] } );
		await wait( 5 );
		expect( shown( container ) ).toBe( 'progress' );
		// The start's notice goes with the screen it led to.
		expect( container.querySelector( '.components-notice' ) ).toBeNull();
	} );

	it( 'shows a retryable refusal as a warning, and keeps the start', async () => {
		serve( {
			start: [
				answer(
					startAnswer( {
						result: 'failed',
						code: 'migration_plugin_start_in_progress',
						message: "WordPress.com is already starting this site's migration.",
						type: 'warning',
						status: startScreen(),
					} )
				),
			],
		} );
		const { container, screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( container.querySelector( '.components-notice.is-warning' )?.textContent ).toContain( 'already starting' );
		expect( shown( container ) ).toBe( 'start' );
		expect( ( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) as HTMLButtonElement ).disabled ).toBe( false );
	} );

	it( 'shows a refusal as an error, with the key as a link', async () => {
		serve( {
			start: [
				answer(
					startAnswer( {
						result: 'refused',
						code: 'preview_site_unavailable',
						message: "WordPress.com can't create a preview site for this account. You can still migrate by copying over the migration key: Add Migration Key.",
						type: 'error',
						actions: [ { label: 'Add Migration Key', url: KEY_URL } ],
						status: startScreen(),
					} )
				),
			],
		} );
		const { container, screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		const notice = container.querySelector( '.components-notice.is-error' ) as HTMLElement;
		expect( notice.textContent ).toContain( "can't create a preview site" );
		expect( within( notice ).getByText( 'Add Migration Key' ).closest( 'a' )?.getAttribute( 'href' ) ).toBe( KEY_URL );
	} );

	it( 'posts the form when the route refuses the browser', async () => {
		serve( { start: [ answer( { code: 'rest_forbidden' }, 403 ) ] } );
		const { screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( browser.submit ).toHaveBeenCalledTimes( 1 );
		const form = vi.mocked( browser.submit ).mock.calls[ 0 ][ 0 ];
		expect( form.method ).toBe( 'post' );
		expect( form.action ).toBe( START_FORM.url );
		expect( ( form.elements.namedItem( 'action' ) as HTMLInputElement ).value ).toBe( START_FORM.action );
		expect( ( form.elements.namedItem( '_wpnonce' ) as HTMLInputElement ).value ).toBe( START_FORM.nonce );
		expect( ( form.elements.namedItem( 'kind' ) as HTMLInputElement ).value ).toBe( 'start' );
	} );

	it( 'refreshes an expired nonce once and starts', async () => {
		serve( {
			start: [ answer( { code: 'rest_cookie_invalid_nonce' }, 403 ), answer( startAnswer() ) ],
			nonce: [ () => new Response( 'bbbbbbbbbb' ) ],
		} );
		const { container, screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( calls.map( ( call ) => call.nonce ) ).toEqual( [ 'aaaaaaaaaa', undefined, 'bbbbbbbbbb' ] );
		expect( shown( container ) ).toBe( 'started' );
		expect( browser.submit ).not.toHaveBeenCalled();
	} );

	it( 'leaves a screen it doesn’t draw to the server, with the notice', async () => {
		serve( {
			start: [
				answer(
					startAnswer( {
						result: 'not_offered',
						message: "The migration can't be started from here right now. Follow the steps below instead.",
						type: 'warning',
						status: screenData( { screen: 'continue' } ),
					} )
				),
			],
		} );
		const { screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( browser.assign ).toHaveBeenCalledTimes( 1 );
		const url = new URL( vi.mocked( browser.assign ).mock.calls[ 0 ][ 0 ] );
		expect( url.searchParams.get( 'wpcom_migration_start_notice' ) ).toBe( 'not_offered' );
	} );

	it( 'says so when the request fails', async () => {
		serve( { start: [ () => Promise.reject( new TypeError( 'Failed to fetch' ) ) ] } );
		const { container, screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( container.querySelector( '.components-notice.is-error' )?.textContent ).toContain( 'Error code: fetch_error.' );
		expect( shown( container ) ).toBe( 'start' );
	} );

	it( 'posts the form when the start route is gone, as when the start was switched off', async () => {
		serve( { start: [ answer( { code: 'rest_no_route' }, 404 ) ] } );
		const { container, screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( browser.submit ).toHaveBeenCalledTimes( 1 );
		expect( ( vi.mocked( browser.submit ).mock.calls[ 0 ][ 0 ].elements.namedItem( 'kind' ) as HTMLInputElement ).value ).toBe( 'start' );
		expect( browser.reload ).not.toHaveBeenCalled();
		expect( container.querySelector( '.components-notice' ) ).toBeNull();
	} );

	it( 'reloads when the start route is gone and there is no form to post', async () => {
		serve( { start: [ answer( { code: 'rest_no_route' }, 404 ) ] } );
		const { screen } = draw( startScreen( { start_form: null } ) );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( browser.submit ).not.toHaveBeenCalled();
		expect( browser.reload ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'asks for a reload, without posting the form, when no fresh nonce can be had', async () => {
		serve( {
			start: [ answer( { code: 'rest_cookie_invalid_nonce' }, 403 ) ],
			nonce: [ () => new Response( '0', { status: 400 } ) ],
		} );
		const { container, screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( browser.submit ).not.toHaveBeenCalled();
		expect( container.querySelector( '.components-notice.is-warning' )?.textContent ).toContain( 'Reload this page to see the latest on your migration.' );
	} );

	it( 'asks once more after WordPress.com didn’t answer in time', async () => {
		serve( {
			start: [
				answer(
					startAnswer( {
						result: 'failed',
						code: 'wpcom_timeout',
						message: "WordPress.com didn't answer in time, so your migration may still be starting.",
						type: 'warning',
						status: startScreen(),
					} )
				),
			],
			status: [ answer( startedScreen() ) ],
		} );
		const { container, screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );
		expect( shown( container ) ).toBe( 'start' );
		expect( statusCalls() ).toHaveLength( 0 );

		await wait( 60 );
		expect( statusCalls() ).toHaveLength( 1 );
		expect( shown( container ) ).toBe( 'started' );
	} );

	it( 'moves focus to the heading once the pressed button is gone', async () => {
		serve( { start: [ answer( startAnswer() ) ] } );
		const page = document.createElement( 'main' );
		page.className = 'wpcom-migration-content';
		page.innerHTML = '<h1>Migrate your site to WordPress.com</h1>';
		document.body.appendChild( page );
		const { container } = render( <MigrationScreen initial={ startScreen() } />, { container: page.appendChild( document.createElement( 'div' ) ) } );

		const button = within( container ).getByRole( 'button', { name: 'Migrate to WordPress.com' } );
		button.focus();
		await press( button );

		expect( shown( container ) ).toBe( 'started' );
		expect( document.activeElement ).toBe( page.querySelector( 'h1' ) );
		expect( page.querySelector( 'h1' )?.getAttribute( 'tabindex' ) ).toBe( '-1' );
	} );

	it( 'leaves focus alone when it was elsewhere', async () => {
		serve( { start: [ answer( startAnswer() ) ] } );
		const page = document.createElement( 'main' );
		page.className = 'wpcom-migration-content';
		page.innerHTML = '<h1>Migrate your site to WordPress.com</h1><a href="#elsewhere">Elsewhere</a>';
		document.body.appendChild( page );
		const { container } = render( <MigrationScreen initial={ startScreen() } />, { container: page.appendChild( document.createElement( 'div' ) ) } );

		const elsewhere = page.querySelector( 'a' ) as HTMLElement;
		elsewhere.focus();
		await press( within( container ).getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( shown( container ) ).toBe( 'started' );
		expect( document.activeElement ).toBe( elsewhere );
	} );
} );

describe( 'starting after connecting', () => {
	const startCalls = () => calls.filter( ( call ) => call.url.includes( '/migration/start' ) );

	it( 'starts once, without a press, when the user comes back from "Connect and migrate"', async () => {
		let release: ( response: Response ) => void = () => {};
		serve( { start: [ () => new Promise( ( resolve ) => ( release = resolve ) ) ] } );
		const { container, screen, rerender } = drawWithRerender( startScreen( { start_after_connect: true } ) );
		await wait( 0 );

		expect( startCalls() ).toHaveLength( 1 );
		expect( startCalls()[ 0 ] ).toMatchObject( { method: 'POST', nonce: 'aaaaaaaaaa' } );
		expect( JSON.parse( startCalls()[ 0 ].body ?? '{}' ) ).toEqual( { kind: 'start' } );
		expect( ( screen.getByRole( 'button', { name: 'Creating your preview site…' } ) as HTMLButtonElement ).disabled ).toBe( true );

		// Drawn again with the same data, it doesn't start a second time.
		rerender( startScreen( { start_after_connect: true } ) );
		await wait( 0 );
		expect( startCalls() ).toHaveLength( 1 );

		await act( async () => {
			release( json( startAnswer() ) );
			await vi.advanceTimersByTimeAsync( 0 );
		} );
		expect( shown( container ) ).toBe( 'started' );
		expect( startCalls() ).toHaveLength( 1 );
	} );

	it( 'leaves the Migrate button after a failed start, and doesn’t try again by itself', async () => {
		serve( { start: [ () => Promise.reject( new TypeError( 'Failed to fetch' ) ) ] } );
		const { container, screen } = draw( startScreen( { start_after_connect: true } ) );
		await wait( 0 );

		expect( container.querySelector( '.components-notice.is-error' )?.textContent ).toContain( 'Error code: fetch_error.' );
		expect( ( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) as HTMLButtonElement ).disabled ).toBe( false );
		await wait( 120 );
		expect( startCalls() ).toHaveLength( 1 );
	} );

	it( 'waits for a press without the flag', async () => {
		serve( {} );
		const { screen } = draw( startScreen() );
		await wait( 60 );

		expect( calls ).toHaveLength( 0 );
		expect( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) ).toBeTruthy();
	} );

	it( 'starts nothing on a screen other than the start screen', async () => {
		serve( { status: [ answer( readyScreen() ) ] } );
		draw( readyScreen( { start_after_connect: true } ) );
		await wait( 0 );

		expect( startCalls() ).toHaveLength( 0 );
	} );
} );

describe( 'Try again', () => {
	it( 'starts again, and offers the key once WordPress.com won’t', async () => {
		serve( {
			start: [
				answer(
					startAnswer( {
						result: 'refused',
						code: 'retry_unavailable',
						message: "WordPress.com couldn't try your migration again. You can still migrate by copying over the migration key: Add Migration Key.",
						type: 'error',
						actions: [ { label: 'Add Migration Key', url: KEY_URL } ],
						status: failedScreen( { can_retry: false, start_form: null } ),
					} )
				),
			],
		} );
		const { container, screen } = draw( failedScreen() );
		expect( container.querySelector( 'a.wpcom-migration-text-link' ) ).toBeNull();

		await press( screen.getByRole( 'button', { name: 'Try again' } ) );

		expect( calls[ 0 ] ).toMatchObject( { method: 'POST' } );
		expect( JSON.parse( calls[ 0 ].body ?? '{}' ) ).toEqual( { kind: 'retry' } );
		expect( screen.queryByRole( 'button', { name: 'Try again' } ) ).toBeNull();
		expect( container.querySelector( 'a.wpcom-migration-text-link' )?.getAttribute( 'href' ) ).toBe( KEY_URL );
	} );

	it( 'goes to the progress when WordPress.com tries again', async () => {
		serve( { start: [ answer( startAnswer( { status: progressScreen( { state: 'running' } ) } ) ) ] } );
		const { container, screen } = draw( failedScreen() );

		await press( screen.getByRole( 'button', { name: 'Try again' } ) );

		expect( shown( container ) ).toBe( 'progress' );
	} );
} );

describe( 'Start migration on the ready screen', () => {
	it( 'starts, and shows the started screen', async () => {
		serve( { start: [ answer( startAnswer() ) ] } );
		const { container, screen } = draw( readyScreen() );

		await press( screen.getByRole( 'button', { name: 'Start migration' } ) );

		expect( calls[ 0 ] ).toMatchObject( { method: 'POST' } );
		expect( JSON.parse( calls[ 0 ].body ?? '{}' ) ).toEqual( { kind: 'start' } );
		expect( shown( container ) ).toBe( 'started' );
	} );

	it( 'offers the start again after WordPress.com couldn’t queue the copy', async () => {
		serve( {
			start: [
				answer(
					startAnswer( {
						result: 'failed',
						code: 'site_migration_not_queued',
						message: "WordPress.com has set up your site but couldn't start copying it yet. Wait a moment, then press Start migration.",
						type: 'warning',
						status: readyScreen(),
					} )
				),
			],
		} );
		const { container, screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( container.querySelector( '.components-notice.is-warning' )?.textContent ).toContain( "couldn't start copying it yet" );
		expect( shown( container ) ).toBe( 'ready' );
		expect( ( screen.getByRole( 'button', { name: 'Start migration' } ) as HTMLButtonElement ).disabled ).toBe( false );
	} );

	it( 'posts the start form when the route refuses the browser', async () => {
		serve( { start: [ answer( { code: 'rest_forbidden' }, 403 ) ] } );
		const { screen } = draw( readyScreen() );

		await press( screen.getByRole( 'button', { name: 'Start migration' } ) );

		expect( browser.submit ).toHaveBeenCalledTimes( 1 );
		const form = vi.mocked( browser.submit ).mock.calls[ 0 ][ 0 ];
		expect( ( form.elements.namedItem( 'kind' ) as HTMLInputElement ).value ).toBe( 'start' );
	} );
} );

describe( 'polling', () => {
	it( 'asks after poll_after, bounded, and moves to the next screen', async () => {
		serve( { status: [ answer( screenData( { screen: 'completed', state: 'completed', poll: false } ) ) ] } );
		const { container } = draw( progressScreen( { poll_after: 1 } ) );

		await wait( 4 );
		expect( statusCalls() ).toHaveLength( 0 );
		await wait( 1 );
		expect( statusCalls() ).toHaveLength( 1 );
		expect( shown( container ) ).toBe( 'completed' );

		// A completed migration stops asking.
		await wait( 3600 );
		expect( statusCalls() ).toHaveLength( 1 );
	} );

	it( 'stops on the old-address screen', async () => {
		serve( { status: [ answer( screenData( { screen: 'source_mismatch', state: null, poll: false } ) ) ] } );
		const { container } = draw( progressScreen() );

		await wait( 5 );
		expect( shown( container ) ).toBe( 'source_mismatch' );
		await wait( 3600 );
		expect( statusCalls() ).toHaveLength( 1 );
	} );

	it( 'doesn’t ask on a screen that doesn’t poll', async () => {
		serve( { status: [] } );
		draw( screenData( { screen: 'completed', state: 'completed', poll: false } ) );
		await wait( 3600 );
		expect( calls ).toHaveLength( 0 );
	} );

	it( 'never moves the bar back within a state', async () => {
		serve( {
			status: [
				answer( progressScreen( { percent: 40 } ) ),
				answer( progressScreen( { percent: 55 } ) ),
				answer( progressScreen( { state: 'creating_site', percent: 10 } ) ),
			],
		} );
		const { container } = draw( progressScreen( { percent: 50 } ) );
		const fill = () => ( container.querySelector( '.wpcom-migration-progress-bar__fill' ) as HTMLElement ).style.width;
		const now = () => container.querySelector( '[role="progressbar"]' )?.getAttribute( 'aria-valuenow' );

		expect( fill() ).toBe( '50%' );
		await wait( 5 );
		expect( fill() ).toBe( '50%' );
		expect( now() ).toBe( '50' );
		await wait( 5 );
		expect( fill() ).toBe( '55%' );
		// Another state starts afresh.
		await wait( 5 );
		expect( fill() ).toBe( '10%' );
	} );

	it( 'announces the step only when it changes', async () => {
		serve( {
			status: [
				answer( progressScreen( { step: 2, percent: 30 } ) ),
				answer( progressScreen( { step: 3, percent: 60 } ) ),
			],
		} );
		const { container } = draw( progressScreen( { step: 2, percent: 20 } ) );
		const region = container.querySelector( '.screen-reader-text[aria-live="polite"]' ) as HTMLElement;
		expect( region.hidden ).toBe( false );
		expect( region.textContent ).toBe( 'Step 2 of 4: Checking your site' );
		expect( container.querySelectorAll( '[aria-live]' ) ).toHaveLength( 1 );

		const changes: MutationRecord[] = [];
		const observer = new MutationObserver( ( records ) => changes.push( ...records ) );
		observer.observe( region, { childList: true, characterData: true, subtree: true } );

		await wait( 5 );
		observer.takeRecords().forEach( ( record ) => changes.push( record ) );
		expect( changes ).toHaveLength( 0 );

		await wait( 5 );
		observer.takeRecords().forEach( ( record ) => changes.push( record ) );
		expect( changes.length ).toBeGreaterThan( 0 );
		expect( region.textContent ).toBe( 'Step 3 of 4: Copying your site' );
		observer.disconnect();
	} );

	it( 'refreshes an expired nonce once, then asks to refresh the page', async () => {
		serve( {
			status: [ answer( { code: 'rest_cookie_invalid_nonce' }, 403 ) ],
			nonce: [ () => new Response( 'bbbbbbbbbb' ) ],
		} );
		const { container } = draw( progressScreen() );

		await wait( 5 );
		expect( statusCalls().map( ( call ) => call.nonce ) ).toEqual( [ 'aaaaaaaaaa', 'bbbbbbbbbb' ] );
		expect( calls.filter( ( call ) => call.url.includes( 'rest-nonce' ) ) ).toHaveLength( 1 );
		expect( container.querySelector( '.components-notice' )?.textContent ).toContain( 'Reload this page to see the latest on your migration.' );

		await wait( 3600 );
		expect( statusCalls() ).toHaveLength( 2 );
		expect( shown( container ) ).toBe( 'progress' );
	} );

	it( 'carries on with a refreshed nonce', async () => {
		serve( {
			status: [ answer( { code: 'rest_cookie_invalid_nonce' }, 403 ), answer( progressScreen( { step: 3 } ) ) ],
			nonce: [ () => new Response( 'bbbbbbbbbb' ) ],
		} );
		const { container } = draw( progressScreen() );

		await wait( 5 );
		expect( container.querySelector( '.is-current' )?.textContent ).toBe( 'Copying your site' );
		expect( container.querySelector( '.components-notice' ) ).toBeNull();
	} );

	it( 'gives up without a nonce to be had', async () => {
		serve( {
			status: [ answer( { code: 'rest_cookie_invalid_nonce' }, 403 ) ],
			nonce: [ () => new Response( '0', { status: 400 } ) ],
		} );
		const { container } = draw( progressScreen() );

		await wait( 5 );
		expect( statusCalls() ).toHaveLength( 1 );
		expect( container.querySelector( '.components-notice' )?.textContent ).toContain( 'Reload this page to see the latest on your migration.' );
	} );

	it( 'keeps the screen and backs off on errors', async () => {
		serve( {
			status: [
				answer( { code: 'internal_server_error' }, 500 ),
				() => Promise.reject( new TypeError( 'Failed to fetch' ) ),
				answer( progressScreen( { step: 3 } ) ),
			],
		} );
		const { container } = draw( progressScreen( { poll_after: 5 } ) );

		await wait( 5 );
		expect( statusCalls() ).toHaveLength( 1 );
		expect( shown( container ) ).toBe( 'progress' );
		// 10 seconds after one failure, 20 after two.
		await wait( 9 );
		expect( statusCalls() ).toHaveLength( 1 );
		await wait( 1 );
		expect( statusCalls() ).toHaveLength( 2 );
		await wait( 19 );
		expect( statusCalls() ).toHaveLength( 2 );
		await wait( 1 );
		expect( statusCalls() ).toHaveLength( 3 );
		expect( container.querySelector( '.is-current' )?.textContent ).toBe( 'Copying your site' );
	} );

	it( 'keeps the screen while WordPress.com doesn’t answer', async () => {
		serve( { status: [ answer( screenData( { screen: 'continue', state: null, known: false, poll_after: 120 } ) ) ] } );
		const { container } = draw( progressScreen() );

		await wait( 5 );
		expect( shown( container ) ).toBe( 'progress' );
		expect( browser.reload ).not.toHaveBeenCalled();
		await wait( 119 );
		expect( statusCalls() ).toHaveLength( 1 );
		await wait( 1 );
		expect( statusCalls() ).toHaveLength( 2 );
	} );

	it( 'reloads for a screen the server draws', async () => {
		serve( { status: [ answer( screenData( { screen: 'continue', state: 'none' } ) ) ] } );
		draw( startedScreen() );

		await wait( 5 );
		expect( browser.reload ).toHaveBeenCalledTimes( 1 );
		await wait( 3600 );
		expect( statusCalls() ).toHaveLength( 1 );
	} );

	it( 'waits while the tab is hidden', async () => {
		serve( { status: [ answer( progressScreen( { step: 3 } ) ) ] } );
		hidden = true;
		const { container } = draw( progressScreen() );

		await wait( 60 );
		expect( statusCalls() ).toHaveLength( 0 );

		hidden = false;
		await act( async () => {
			document.dispatchEvent( new Event( 'visibilitychange' ) );
			await vi.advanceTimersByTimeAsync( 0 );
		} );
		expect( statusCalls() ).toHaveLength( 1 );
		expect( container.querySelector( '.is-current' )?.textContent ).toBe( 'Copying your site' );
	} );

	it( 'drops an answer that arrives after a start', async () => {
		let release: ( response: Response ) => void = () => {};
		serve( {
			status: [ () => new Promise( ( resolve ) => ( release = resolve ) ) ],
			start: [ answer( startAnswer( { status: progressScreen( { step: 4 } ) } ) ) ],
		} );
		const { container, screen } = draw( failedScreen( { poll_after: 5 } ) );

		await wait( 5 );
		expect( statusCalls() ).toHaveLength( 1 );
		await press( screen.getByRole( 'button', { name: 'Try again' } ) );
		expect( shown( container ) ).toBe( 'progress' );

		await act( async () => {
			release( json( failedScreen() ) );
			await vi.advanceTimersByTimeAsync( 0 );
		} );
		expect( shown( container ) ).toBe( 'progress' );
	} );
} );

describe( 'WordPress.com’s start switched off', () => {
	const offAnswer = ( overrides: Partial< ScreenData > = {} ) =>
		startAnswer( {
			result: 'unavailable',
			message: "Starting a migration from here isn't available right now. You can still migrate on WordPress.com.",
			type: 'info',
			status: screenData( { screen: 'set_up', state: null, ...overrides } as Partial< ScreenData > ),
		} );

	it( 'goes once to the server’s screen, with its notice, when the start answers unavailable', async () => {
		serve( { start: [ answer( offAnswer() ) ] } );
		const { screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( browser.assign ).toHaveBeenCalledTimes( 1 );
		const url = new URL( vi.mocked( browser.assign ).mock.calls[ 0 ][ 0 ] );
		expect( url.searchParams.get( 'wpcom_migration_start_notice' ) ).toBe( 'unavailable' );
		expect( browser.reload ).not.toHaveBeenCalled();
		expect( browser.submit ).not.toHaveBeenCalled();
		await wait( 3600 );
		expect( calls ).toHaveLength( 1 );
	} );

	it( 'goes to the server’s screen on unavailable even with a screen it draws', async () => {
		serve( { start: [ answer( offAnswer( { screen: 'start' } ) ) ] } );
		const { screen } = draw( startScreen() );

		await press( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) );

		expect( browser.assign ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'reloads once, and asks no more, when a poll answers with the server’s screen', async () => {
		serve( { status: [ answer( screenData( { screen: 'continue', state: null } ) ) ] } );
		draw( progressScreen() );

		await wait( 5 );
		expect( browser.reload ).toHaveBeenCalledTimes( 1 );
		await wait( 3600 );
		expect( browser.reload ).toHaveBeenCalledTimes( 1 );
		expect( statusCalls() ).toHaveLength( 1 );
	} );
} );
