import apiFetch from '@wordpress/api-fetch';
import { act } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount } from '../mount';
import { STATUS_PATH, type MigrationStatus } from '../status';

const RUNNING: MigrationStatus = {
	state: 'running',
	message: 'Copying uploads',
	started: false,
	steps: [ 'Getting started', 'Preparing WordPress.com', 'Copying your site' ],
	step: 3,
	percent: 42,
	poll_after: 60,
};

/**
 * Preloads the status route's answer, as Migration_Screen::enqueue() prints
 * it on the page. apiFetch keeps every middleware it's given, and a preload
 * answers once: each test that preloads uses up its own preload, so no test
 * depends on another's.
 *
 * @param status The answer.
 */
function preload( status: MigrationStatus ) {
	apiFetch.use( apiFetch.createPreloadingMiddleware( { [ STATUS_PATH ]: { body: status, headers: {} } } ) );
}

function serverRendered() {
	const container = document.createElement( 'div' );
	container.innerHTML = '<p class="server-rendered">The screen the server drew.</p>';
	document.body.appendChild( container );
	return container;
}

async function mounted( container: HTMLElement ) {
	let drawn: boolean | undefined;
	await act( async () => {
		drawn = await mount( container );
	} );
	return drawn;
}

describe( 'mount', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		vi.unstubAllGlobals();
	} );

	it( 'replaces the server-rendered screen, from the preloaded status, without a request', async () => {
		preload( RUNNING );
		const fetch = vi.fn();
		vi.stubGlobal( 'fetch', fetch );

		const container = serverRendered();

		expect( await mounted( container ) ).toBe( true );
		expect( fetch ).not.toHaveBeenCalled();
		expect( container.dataset.mounted ).toBe( 'true' );
		expect( container.querySelector( '.server-rendered' ) ).toBeNull();
		expect( container.querySelector( '[data-screen="progress"]' ) ).not.toBeNull();
	} );

	it( 'keeps the server-rendered screen when the state is unknown', async () => {
		// As when WordPress.com can't be reached.
		preload( { ...RUNNING, state: null, message: '', steps: [], step: 1, percent: null } );
		const fetch = vi.fn();
		vi.stubGlobal( 'fetch', fetch );

		const container = serverRendered();

		expect( await mounted( container ) ).toBe( false );
		expect( fetch ).not.toHaveBeenCalled();
		expect( container.dataset.mounted ).toBeUndefined();
		expect( container.querySelector( '.server-rendered' ) ).not.toBeNull();
		expect( container.querySelector( '[data-screen]' ) ).toBeNull();
	} );

	it( 'keeps the server-rendered screen when the status can’t be had', async () => {
		// No preload: this asks the route, which fails.
		const fetch = vi.fn( () => Promise.reject( new TypeError( 'Failed to fetch' ) ) );
		vi.stubGlobal( 'fetch', fetch );

		const container = serverRendered();

		expect( await mounted( container ) ).toBe( false );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( container.dataset.mounted ).toBeUndefined();
		expect( container.querySelector( '.server-rendered' ) ).not.toBeNull();
	} );
} );
