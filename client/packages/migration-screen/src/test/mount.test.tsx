import apiFetch from '@wordpress/api-fetch';
import { act } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { mount } from '../mount';
import { isDrawn, STATUS_PATH, type ScreenData } from '../status';
import { progressScreen, screenData } from './fixtures';

/**
 * Preloads the status as Migration_Screen::enqueue() does. apiFetch keeps
 * every middleware, but each preload answers once, so tests stay independent.
 *
 * @param status The response to preload.
 */
function preload( status: ScreenData ) {
	apiFetch.use( apiFetch.createPreloadingMiddleware( { [ STATUS_PATH ]: { body: status, headers: {} } } ) );
}

function serverRendered() {
	const container = document.createElement( 'div' );
	const paragraph = document.createElement( 'p' );
	paragraph.className = 'server-rendered';
	paragraph.textContent = 'The screen the server drew.';
	container.appendChild( paragraph );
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
		preload( progressScreen( { poll: false } ) );
		const fetch = vi.fn();
		vi.stubGlobal( 'fetch', fetch );

		const container = serverRendered();

		expect( await mounted( container ) ).toBe( true );
		expect( fetch ).not.toHaveBeenCalled();
		expect( container.dataset.mounted ).toBe( 'true' );
		expect( container.dataset.fallback ).toBeUndefined();
		expect( container.querySelector( '.server-rendered' ) ).toBeNull();
		expect( container.querySelector( '[data-screen="progress"]' ) ).not.toBeNull();
	} );

	it.each( [ 'continue', 'set_up', 'connect', 'key_added', 'refused', 'unknown' ] )( 'keeps the server-rendered %s screen', async ( screen ) => {
		preload( screenData( { screen: screen as ScreenData[ 'screen' ] } ) );
		const fetch = vi.fn();
		vi.stubGlobal( 'fetch', fetch );

		const container = serverRendered();

		expect( await mounted( container ) ).toBe( false );
		expect( fetch ).not.toHaveBeenCalled();
		expect( container.dataset.mounted ).toBeUndefined();
		// Shows the server's line to reload.
		expect( container.dataset.fallback ).toBe( 'true' );
		expect( container.querySelector( '.server-rendered' ) ).not.toBeNull();
		expect( container.querySelector( '[data-screen]' ) ).toBeNull();
	} );

	it( 'keeps the server-rendered screen when the status can’t be had', async () => {
		// No preload, so this calls fetch, which fails.
		const fetch = vi.fn( () => Promise.reject( new TypeError( 'Failed to fetch' ) ) );
		vi.stubGlobal( 'fetch', fetch );

		const container = serverRendered();

		expect( await mounted( container ) ).toBe( false );
		expect( fetch ).toHaveBeenCalledTimes( 1 );
		expect( container.dataset.mounted ).toBeUndefined();
		expect( container.dataset.fallback ).toBe( 'true' );
		expect( container.querySelector( '.server-rendered' ) ).not.toBeNull();
	} );
} );

describe( 'isDrawn', () => {
	it( 'knows the screens the script draws', () => {
		expect( isDrawn( 'attention' ) ).toBe( true );
		expect( isDrawn( 'connect' ) ).toBe( false );
		expect( isDrawn( undefined ) ).toBe( false );
	} );
} );
