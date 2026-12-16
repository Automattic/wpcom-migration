import { describe, expect, it } from 'vitest';
import { screenFor, type MigrationStatus } from '../status';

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

describe( 'screenFor', () => {
	it.each( [
		[ 'none', 'start' ],
		[ 'cancelled', 'start' ],
		[ 'ready', 'start' ],
		[ 'creating_site', 'progress' ],
		[ 'running', 'progress' ],
		[ 'paused', 'attention' ],
		[ 'failed', 'attention' ],
		[ 'completed', 'completed' ],
		[ null, 'unknown' ],
	] as const )( 'shows %s as %s', ( state, screen ) => {
		expect( screenFor( status( { state } ) ) ).toBe( screen );
	} );

	it( 'shows a start under way as progress, whatever the state', () => {
		expect( screenFor( status( { state: null, started: true } ) ) ).toBe( 'progress' );
		expect( screenFor( status( { state: 'ready', started: true } ) ) ).toBe( 'progress' );
	} );

	it( 'leaves an assisted migration or an old address to the server screen', () => {
		expect( screenFor( status( { state: 'running', assisted: true } ) ) ).toBe( 'unknown' );
		expect( screenFor( status( { state: 'running', assisted: true, started: true } ) ) ).toBe( 'unknown' );
		expect( screenFor( status( { state: null, source_mismatch: true, started: true } ) ) ).toBe( 'unknown' );
		expect( screenFor( status( { state: 'running', assisted: null } ) ) ).toBe( 'progress' );
	} );
} );
