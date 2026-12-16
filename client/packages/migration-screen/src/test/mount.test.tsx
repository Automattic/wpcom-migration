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

function serverRendered() {
	const container = document.createElement( 'div' );
	container.innerHTML = '<p class="server-rendered">The screen the server drew.</p>';
	document.body.appendChild( container );
	return container;
}

describe( 'mount', () => {
	afterEach( () => {
		document.body.innerHTML = '';
		vi.unstubAllGlobals();
	} );

	it( 'replaces the server-rendered screen, from the preloaded status, without a request', async () => {
		// As Migration_Screen::enqueue() prints it on the page.
		apiFetch.use( apiFetch.createPreloadingMiddleware( { [ STATUS_PATH ]: { body: RUNNING, headers: {} } } ) );
		const fetch = vi.fn();
		vi.stubGlobal( 'fetch', fetch );

		const container = serverRendered();
		let drawn = false;
		await act( async () => {
			drawn = await mount( container );
		} );

		expect( drawn ).toBe( true );
		expect( fetch ).not.toHaveBeenCalled();
		expect( container.dataset.mounted ).toBe( 'true' );
		expect( container.querySelector( '.server-rendered' ) ).toBeNull();
		expect( container.querySelector( '[data-screen="progress"]' ) ).not.toBeNull();
	} );

	it( 'keeps the server-rendered screen when the status can’t be had', async () => {
		// The preload above was used up: this asks the route, which fails.
		vi.stubGlobal(
			'fetch',
			vi.fn( () => Promise.reject( new TypeError( 'Failed to fetch' ) ) )
		);

		const container = serverRendered();
		let drawn = true;
		await act( async () => {
			drawn = await mount( container );
		} );

		expect( drawn ).toBe( false );
		expect( container.dataset.mounted ).toBeUndefined();
		expect( container.querySelector( '.server-rendered' ) ).not.toBeNull();
	} );
} );
