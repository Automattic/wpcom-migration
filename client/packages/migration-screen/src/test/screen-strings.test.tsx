/**
 * The server and this script each draw every screen. The e2e tests check the
 * server's against the same file, so the two can't drift apart unnoticed.
 */
import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import strings from '../../../../../tests/e2e/screen-strings.json';
import { Screen } from '../screens';
import { DRAWN_SCREENS, type DrawnScreen, type ScreenData } from '../status';
import { CONTINUE_URL, failedScreen, KEY_URL, MANAGE_URL, progressScreen, screenData, startedScreen, startScreen } from './fixtures';

const links = { continue: CONTINUE_URL, follow: MANAGE_URL, preview: 'https://preview.wordpress.com/', connect: CONTINUE_URL, site: MANAGE_URL };

// Each screen as the status route sends it.
const screens: Record< DrawnScreen, ScreenData & { screen: DrawnScreen } > = {
	start: startScreen(),
	started: startedScreen(),
	progress: progressScreen(),
	ready: screenData( { screen: 'ready', state: 'ready', links } ),
	attention: failedScreen( { links } ),
	preview: screenData( { screen: 'preview', state: 'completed', links } ),
	expired: screenData( { screen: 'expired', state: 'completed', links } ),
	kept: screenData( { screen: 'kept', state: 'completed', domain: 'example.com', links } ),
	completed: screenData( { screen: 'completed', state: 'completed', links } ),
	assisted: screenData( { screen: 'assisted', state: 'running', assisted: true, links } ),
	source_mismatch: screenData( { screen: 'source_mismatch', state: null, key: { url: KEY_URL, button: 'add', link: false, stored: false } } ),
};

// Curly apostrophes read as straight ones, as the e2e check reads them.
const text = ( element: HTMLElement ) => ( element.textContent ?? '' ).replace( /’/g, "'" );

describe( 'screen strings', () => {
	afterEach( cleanup );

	it( 'lists the screens the server draws in the browser', () => {
		expect( Object.keys( strings ).sort() ).toEqual( [ ...DRAWN_SCREENS ].sort() );
	} );

	it.each( DRAWN_SCREENS )( '%s shows the server’s sentence and action', ( id ) => {
		const { container } = render( <Screen data={ screens[ id ] } busy={ null } attempt={ 0 } onStart={ () => {} } onRetry={ () => {} } /> );
		const expected = strings[ id as keyof typeof strings ];
		expect( text( container ) ).toContain( expected.sentence );
		const actions = Array.from( container.querySelectorAll< HTMLElement >( 'a, button' ) ).map( ( element ) => text( element ) );
		expect( actions.some( ( label ) => label.startsWith( expected.action ) ) ).toBe( true );
	} );
} );
