/**
 * The server and this script each draw every screen. The e2e tests check the
 * server's against the same file, so the two can't drift apart unnoticed.
 */
import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import strings from '../../../../../tests/e2e/screen-strings.json';
import { Screen } from '../screens';
import { DRAWN_SCREENS, type DrawnScreen, type ScreenData } from '../status';
import { CONTINUE_URL, failedScreen, MANAGE_URL, progressScreen, readyScreen, screenData, startedScreen, startScreen } from './fixtures';

interface Case {
	screen?: string;
	sentence: string;
	action: string;
	also?: string[];
	absent?: string[];
	view?: Partial< Omit< ScreenData, 'key' > > & { key?: Partial< ScreenData[ 'key' ] > };
}

const cases = strings as Record< string, Case >;
const links = { continue: CONTINUE_URL, follow: MANAGE_URL, preview: 'https://preview.wordpress.com/', connect: CONTINUE_URL, site: MANAGE_URL };

// A screen's data before its case's view fields.
function base( screen: DrawnScreen ): ScreenData & { screen: DrawnScreen } {
	switch ( screen ) {
		case 'start':
			return startScreen();
		case 'started':
			return startedScreen();
		case 'progress':
			return progressScreen();
		case 'ready':
			return readyScreen();
		case 'attention':
			return failedScreen();
		default:
			return screenData( { screen, state: 'completed', links } );
	}
}

function data( name: string ): ScreenData & { screen: DrawnScreen } {
	const { screen = name, view = {} } = cases[ name ];
	const start = base( screen as DrawnScreen );
	return { ...start, ...view, key: { ...start.key, ...view.key }, links: { ...start.links, ...links } } as ScreenData & { screen: DrawnScreen };
}

// Curly apostrophes read as straight ones, as the e2e check reads them.
const text = ( element: HTMLElement ) => ( element.textContent ?? '' ).replace( /’/g, "'" );

describe( 'screen strings', () => {
	afterEach( cleanup );

	it( 'lists the screens the server draws in the browser', () => {
		const listed = [ ...new Set( Object.entries( cases ).map( ( [ name, entry ] ) => entry.screen ?? name ) ) ];
		expect( listed.sort() ).toEqual( [ ...DRAWN_SCREENS ].sort() );
	} );

	it.each( Object.keys( cases ) )( '%s shows the server’s words', ( name ) => {
		const entry = cases[ name ];
		const { container } = render( <Screen data={ data( name ) } busy={ null } attempt={ 0 } onStart={ () => {} } onRetry={ () => {} } /> );
		const shown = text( container );
		for ( const words of [ entry.sentence, ...( entry.also ?? [] ) ] ) {
			expect( shown ).toContain( words );
		}
		for ( const words of entry.absent ?? [] ) {
			expect( shown ).not.toContain( words );
		}
		const actions = Array.from( container.querySelectorAll< HTMLElement >( 'a, button' ) ).map( ( element ) => text( element ) );
		expect( actions.some( ( label ) => label.startsWith( entry.action ) ) ).toBe( true );
	} );
} );
