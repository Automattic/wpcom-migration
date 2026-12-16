import { cleanup, render, within } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { MigrationScreen } from '../migration-screen';
import type { MigrationStatus } from '../status';

function status( overrides: Partial< MigrationStatus > = {} ): MigrationStatus {
	return {
		state: 'none',
		message: '',
		started: false,
		assisted: false,
		source_mismatch: false,
		steps: [],
		step: 1,
		percent: null,
		poll_after: 60,
		...overrides,
	};
}

function shown( container: HTMLElement ) {
	return container.querySelector( '.wpcom-migration-screen' )?.getAttribute( 'data-screen' );
}

describe( 'MigrationScreen', () => {
	afterEach( cleanup );

	it( 'shows the progress: the bar, the step and the message', () => {
		const { container } = render(
			<MigrationScreen
				status={ status( {
					state: 'running',
					steps: [ 'Getting started', 'Preparing WordPress.com', 'Copying your site' ],
					step: 3,
					percent: 42,
					message: 'Copying <uploads> & more',
				} ) }
			/>
		);

		expect( shown( container ) ).toBe( 'progress' );
		expect( within( container ).getByRole( 'progressbar' ) ).toBeTruthy();
		expect( within( container ).getByText( 'Step 3 of 3: Copying your site' ) ).toBeTruthy();
		// WordPress.com's message renders as text, not markup.
		expect( within( container ).getByText( 'Copying <uploads> & more' ) ).toBeTruthy();
	} );

	it( 'shows a migration that needs the user', () => {
		const { container } = render( <MigrationScreen status={ status( { state: 'paused' } ) } /> );
		expect( shown( container ) ).toBe( 'attention' );
		expect( within( container ).getByText( 'Your migration has stopped and needs your attention.' ) ).toBeTruthy();
	} );

	it( 'shows a completed migration', () => {
		const { container } = render( <MigrationScreen status={ status( { state: 'completed' } ) } /> );
		expect( shown( container ) ).toBe( 'completed' );
		expect( within( container ).getByText( 'Your migration is complete. Your site is on WordPress.com.' ) ).toBeTruthy();
	} );

	it( 'shows what a migration does when none is under way', () => {
		const { container } = render( <MigrationScreen status={ status() } /> );
		expect( shown( container ) ).toBe( 'start' );
	} );

	// mount() never draws an unknown state, but a later poll can reach one.
	it( 'waits on an unknown state, once drawn', () => {
		const { container } = render( <MigrationScreen status={ status( { state: null } ) } /> );
		expect( shown( container ) ).toBe( 'unknown' );
		expect( within( container ).getByText( 'Checking on your migration…' ) ).toBeTruthy();
	} );
} );
