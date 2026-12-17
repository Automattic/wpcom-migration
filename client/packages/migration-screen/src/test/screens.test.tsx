/// <reference types="vite/client" />
import { cleanup, render, within } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { withValue } from '../parts';
import { Screen, type ScreenProps } from '../screens';
import { CONTINUE_URL, failedScreen, KEY_URL, MANAGE_URL, progressScreen, readyScreen, screenData, startedScreen, startScreen } from './fixtures';

function draw( data: ScreenProps[ 'data' ], props: Partial< ScreenProps > = {} ) {
	const { container } = render( <Screen data={ data } busy={ null } attempt={ 0 } onStart={ () => {} } onRetry={ () => {} } { ...props } /> );
	return { container, screen: within( container ) };
}

function link( container: HTMLElement, text: string ) {
	return within( container ).getByText( text ).closest( 'a' )?.getAttribute( 'href' );
}

describe( 'Screen', () => {
	afterEach( cleanup );

	it( 'start: Migrate and the key button', () => {
		const { container, screen } = draw( startScreen() );
		expect( screen.getByText( /into a free preview site/ ) ).toBeTruthy();
		expect( screen.getByRole( 'button', { name: 'Migrate to WordPress.com' } ) ).toBeTruthy();
		expect( link( container, 'Add Migration Key' ) ).toBe( KEY_URL );
	} );

	it( 'start, while starting: disabled, with what it is doing', () => {
		const { screen } = draw( startScreen(), { busy: 'start' } );
		const button = screen.getByRole( 'button', { name: 'Creating your preview site…' } ) as HTMLButtonElement;
		expect( button.disabled ).toBe( true );
	} );

	it( 'started: the first step, the follow link and the quiet key link', () => {
		const { container, screen } = draw( startedScreen() );
		expect( screen.getByRole( 'progressbar' ).getAttribute( 'aria-valuetext' ) ).toBe( 'Step 1 of 4: Creating your site' );
		expect( container.querySelector( '.is-current' )?.textContent ).toBe( 'Creating your site' );
		expect( link( container, 'Follow on WordPress.com' ) ).toBe( MANAGE_URL );
		expect( link( container, 'Add Migration Key' ) ).toBe( KEY_URL );
		expect( screen.getByText( /ready to preview/ ) ).toBeTruthy();
	} );

	it( 'progress: the percent, the steps and the message as text', () => {
		const { container, screen } = draw( progressScreen( { percent: 42, message: 'Copying <uploads> & more', into_preview: false } ) );
		const bar = screen.getByRole( 'progressbar' );
		expect( bar.getAttribute( 'aria-valuenow' ) ).toBe( '42' );
		expect( bar.getAttribute( 'aria-valuetext' ) ).toBe( '42% · Step 2 of 4: Checking your site' );
		expect( ( container.querySelector( '.wpcom-migration-progress-bar__fill' ) as HTMLElement ).style.width ).toBe( '42%' );
		expect( container.querySelectorAll( '.is-done' ) ).toHaveLength( 1 );
		expect( screen.getByText( 'Copying <uploads> & more' ).getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( screen.getByText( /when it’s finished/ ) ).toBeTruthy();
		expect( screen.queryByText( 'Add Migration Key' ) ).toBeNull();
	} );

	it( 'progress without a message: the live region is already in place, hidden', () => {
		const { container } = draw( progressScreen() );
		const message = container.querySelector( '.wpcom-migration-progress' ) as HTMLElement;
		expect( message.getAttribute( 'aria-live' ) ).toBe( 'polite' );
		expect( message.hidden ).toBe( true );
	} );

	it( 'says in words, not with a label on the arrow, that a link opens a new tab', () => {
		const { container } = draw( progressScreen() );
		const external = container.querySelector( '.wpcom-migration-external-link' ) as HTMLElement;
		expect( external.querySelector( '.screen-reader-text' )?.textContent ).toBe( ' (opens in a new tab)' );
		const icon = external.querySelector( '.wpcom-migration-external-link__icon' ) as HTMLElement;
		expect( icon.getAttribute( 'aria-hidden' ) ).toBe( 'true' );
		expect( icon.hasAttribute( 'aria-label' ) ).toBe( false );
	} );

	it( 'progress without a percent: the middle of the step, pulsing', () => {
		const { container, screen } = draw( progressScreen() );
		expect( container.querySelector( '.is-estimated' ) ).not.toBeNull();
		expect( screen.getByRole( 'progressbar' ).hasAttribute( 'aria-valuenow' ) ).toBe( false );
		expect( ( container.querySelector( '.wpcom-migration-progress-bar__fill' ) as HTMLElement ).style.width ).toBe( '38%' );
	} );

	it( 'ready: Continue and the key button', () => {
		const { container } = draw(
			screenData( { screen: 'ready', state: 'ready', key: { url: KEY_URL, button: 'add', link: false, stored: false }, links: { continue: MANAGE_URL, follow: '', preview: '', connect: '', site: '' } } )
		);
		expect( container.textContent ).toContain( 'Your site is ready to migrate.' );
		expect( link( container, 'Continue on WordPress.com' ) ).toBe( MANAGE_URL );
		expect( link( container, 'Add Migration Key' ) ).toBe( KEY_URL );
		expect( container.querySelector( 'button' ) ).toBeNull();
		expect( container.querySelector( 'a.wpcom-migration-text-link' ) ).toBeNull();
		expect( container.querySelector( '.wpcom-migration-button--secondary' )?.textContent ).toBe( 'Add Migration Key' );
	} );

	it( 'ready, with a start offered: Start migration first, then Continue, and the quiet key link', () => {
		let started = 0;
		const { container, screen } = draw( readyScreen(), { onStart: () => started++ } );
		expect( container.textContent ).toContain(
			'Your site is set up on WordPress.com but hasn’t started copying yet. Start the migration here, or manage it on WordPress.com.'
		);
		expect( container.textContent ).not.toContain( 'Head over to WordPress.com to start' );
		const actions = container.querySelector( '.wpcom-migration-actions' )!;
		expect( Array.from( actions.children ).map( ( child ) => [ child.textContent, child.className ] ) ).toEqual( [
			[ 'Start migration', 'wpcom-migration-button' ],
			[ 'Continue on WordPress.com', 'wpcom-migration-button wpcom-migration-button--secondary' ],
		] );
		expect( link( container, 'Continue on WordPress.com' ) ).toBe( MANAGE_URL );
		expect( container.querySelector( 'a.wpcom-migration-text-link' )?.getAttribute( 'href' ) ).toBe( KEY_URL );
		screen.getByRole( 'button', { name: 'Start migration' } ).click();
		expect( started ).toBe( 1 );
	} );

	it( 'ready, starting: disabled', () => {
		const { screen } = draw( readyScreen(), { busy: 'start' } );
		expect( ( screen.getByRole( 'button', { name: 'Starting your migration…' } ) as HTMLButtonElement ).disabled ).toBe( true );
	} );

	it( 'only ready offers the start', () => {
		const { screen } = draw( screenData( { screen: 'completed', state: 'completed', can_start: true } ) );
		expect( screen.queryByRole( 'button' ) ).toBeNull();
	} );

	it( 'attention: the error, findings, Continue and Try again', () => {
		const { container, screen } = draw( failedScreen( { findings: [ 'A plugin is too large' ] } ) );
		expect( screen.getByText( 'The copy stopped.' ) ).toBeTruthy();
		expect( screen.getByText( 'A plugin is too large' ).tagName ).toBe( 'LI' );
		expect( link( container, 'Continue on WordPress.com' ) ).toBe( MANAGE_URL );
		expect( screen.getByRole( 'button', { name: 'Try again' } ) ).toBeTruthy();
		// The key waits until no try is left.
		expect( screen.queryByText( 'Add Migration Key' ) ).toBeNull();
	} );

	it( 'attention with no try left: the quiet key link instead', () => {
		const { container, screen } = draw( failedScreen( { can_retry: false } ) );
		expect( screen.queryByRole( 'button', { name: 'Try again' } ) ).toBeNull();
		expect( container.querySelector( 'a.wpcom-migration-text-link' )?.getAttribute( 'href' ) ).toBe( KEY_URL );
	} );

	it( 'attention, paused: no Try again', () => {
		const { screen } = draw( failedScreen( { state: 'paused', can_retry: false, key: { url: KEY_URL, button: '', link: false, stored: false } } ) );
		expect( screen.queryByRole( 'button' ) ).toBeNull();
		expect( screen.queryByText( 'Add Migration Key' ) ).toBeNull();
	} );

	it( 'attention, retrying: disabled', () => {
		const { screen } = draw( failedScreen(), { busy: 'retry' } );
		expect( ( screen.getByRole( 'button', { name: 'Trying again…' } ) as HTMLButtonElement ).disabled ).toBe( true );
	} );

	it( 'attention, connection failed with a key stored: replace it', () => {
		const { container } = draw(
			failedScreen( { connection_failed: true, can_retry: false, key: { url: KEY_URL, button: 'manage', link: false, stored: true } } )
		);
		expect( container.textContent ).toContain( 'replace the one stored here' );
		expect( link( container, 'Manage Migration Key' ) ).toBe( KEY_URL );
	} );

	it( 'preview: the preview button and the date', () => {
		const { container } = draw(
			screenData( { screen: 'preview', state: 'completed', expires: 'January 31, 2027', links: { continue: CONTINUE_URL, follow: '', preview: 'https://preview.wordpress.com/', connect: '', site: '' } } )
		);
		expect( link( container, 'Preview your site' ) ).toBe( 'https://preview.wordpress.com/' );
		expect( container.querySelector( 'strong' )?.textContent ).toBe( 'January 31, 2027' );
		expect( container.textContent ).toContain( 'The preview is available until January 31, 2027.' );
	} );

	it( 'expired: Continue', () => {
		const { container } = draw( screenData( { screen: 'expired', state: 'completed', links: { continue: CONTINUE_URL, follow: '', preview: '', connect: '', site: '' } } ) );
		expect( container.textContent ).toContain( 'has expired' );
		expect( link( container, 'Continue on WordPress.com' ) ).toBe( CONTINUE_URL );
	} );

	it( 'kept: connect the domain, then Continue', () => {
		const { container } = draw(
			screenData( {
				screen: 'kept',
				state: 'completed',
				domain: 'example.com',
				links: { continue: CONTINUE_URL, follow: '', preview: '', connect: 'https://wordpress.com/domains/add/example.com', site: '' },
			} )
		);
		expect( link( container, 'Connect example.com' ) ).toBe( 'https://wordpress.com/domains/add/example.com' );
		expect( container.querySelectorAll( '.wpcom-migration-button--secondary' ) ).toHaveLength( 1 );
		expect( container.querySelector( 'strong' )?.textContent ).toBe( 'example.com' );
	} );

	it( 'completed: Continue, and a stored key keeps its button', () => {
		const { container } = draw(
			screenData( {
				screen: 'completed',
				state: 'completed',
				key: { url: KEY_URL, button: 'manage', link: false, stored: true },
				links: { continue: CONTINUE_URL, follow: '', preview: '', connect: '', site: '' },
			} )
		);
		expect( container.textContent ).toContain( 'Your migration is complete.' );
		expect( link( container, 'Manage Migration Key' ) ).toBe( KEY_URL );
	} );

	it( 'assisted: the team has it, and the site link', () => {
		const { container, screen } = draw( screenData( { screen: 'assisted', state: 'running', assisted: true, links: { continue: '', follow: '', preview: '', connect: '', site: MANAGE_URL } } ) );
		expect( container.textContent ).toContain( 'migration team is taking care' );
		expect( link( container, 'Open your site on WordPress.com' ) ).toBe( MANAGE_URL );
		expect( screen.queryByRole( 'button' ) ).toBeNull();
	} );

	it( 'source mismatch: the key as the primary button', () => {
		const { container } = draw( screenData( { screen: 'source_mismatch', state: null, source_mismatch: true, key: { url: KEY_URL, button: 'add', link: false, stored: false } } ) );
		expect( container.textContent ).toContain( 'old address for this site' );
		const key = within( container ).getByText( 'Add Migration Key' );
		expect( key.className ).toBe( 'wpcom-migration-button' );
	} );

	it( 'keeps WordPress.com text as text', () => {
		const { container } = draw( failedScreen( { error: '<img src=x onerror=alert(1)>' } ) );
		expect( container.querySelector( 'img' ) ).toBeNull();
		expect( within( container ).getByText( '<img src=x onerror=alert(1)>' ) ).toBeTruthy();
	} );
} );

describe( 'withValue', () => {
	it( 'puts the element in place of the placeholder', () => {
		const parts = withValue( 'Connect %s to it, 100%% sure.', 'X' );
		expect( parts[ 0 ] ).toBe( 'Connect ' );
		expect( parts[ 2 ] ).toBe( ' to it, 100% sure.' );
	} );

	it( 'puts it after a translation without one', () => {
		expect( withValue( 'Connect it.', 'X' ) ).toEqual( [ 'Connect it.', ' ', 'X' ] );
	} );
} );

describe( 'the source', () => {
	it( 'never sets HTML', () => {
		const sources = import.meta.glob< string >( '../*.{ts,tsx}', { query: '?raw', import: 'default', eager: true } );
		expect( Object.keys( sources ).length ).toBeGreaterThan( 5 );
		for ( const [ file, source ] of Object.entries( sources ) ) {
			expect( source, file ).not.toMatch( /dangerouslySetInnerHTML|innerHTML|insertAdjacentHTML/ );
		}
	} );
} );
