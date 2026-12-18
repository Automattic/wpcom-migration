import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { backOff, boundPollAfter, Poller } from '../poller';

describe( 'boundPollAfter', () => {
	it.each( [
		[ 30, 30 ],
		[ 0, 5 ],
		[ -10, 5 ],
		[ 1.5, 5 ],
		[ 99999, 3600 ],
		[ Infinity, 60 ],
		[ NaN, 60 ],
		[ '30', 60 ],
		[ null, 60 ],
		[ undefined, 60 ],
	] )( 'bounds %s to %s', ( given, expected ) => {
		expect( boundPollAfter( given ) ).toBe( expected );
	} );

	it( 'backs off by doubling, up to an hour', () => {
		expect( backOff( 5, 1 ) ).toBe( 10 );
		expect( backOff( 5, 3 ) ).toBe( 40 );
		expect( backOff( 'x', 1 ) ).toBe( 120 );
		expect( backOff( 600, 4 ) ).toBe( 3600 );
	} );
} );

describe( 'Poller', () => {
	beforeEach( () => vi.useFakeTimers() );
	afterEach( () => vi.useRealTimers() );

	it( 'keeps one chain when scheduled twice', async () => {
		const ask = vi.fn( async () => 10 );
		const poller = new Poller( ask );

		poller.schedule( 10 );
		poller.schedule( 10 );
		await vi.advanceTimersByTimeAsync( 10_000 );
		expect( ask ).toHaveBeenCalledTimes( 1 );
		await vi.advanceTimersByTimeAsync( 10_000 );
		expect( ask ).toHaveBeenCalledTimes( 2 );
		poller.stop();
		await vi.advanceTimersByTimeAsync( 60_000 );
		expect( ask ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'stops when the ask says so', async () => {
		const ask = vi.fn( async () => null );
		new Poller( ask ).schedule( 5 );
		await vi.advanceTimersByTimeAsync( 3_600_000 );
		expect( ask ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'tells an ask in flight that it was stopped', async () => {
		let current: ( () => boolean ) | undefined;
		let answer: ( seconds: number ) => void = () => {};
		const ask = vi.fn( ( isCurrent: () => boolean ) => {
			current = isCurrent;
			return new Promise< number >( ( resolve ) => ( answer = resolve ) );
		} );
		const poller = new Poller( ask );
		poller.schedule( 5 );
		await vi.advanceTimersByTimeAsync( 5_000 );
		expect( current?.() ).toBe( true );
		poller.stop();
		expect( current?.() ).toBe( false );

		// Its answer schedules nothing.
		answer( 5 );
		await vi.advanceTimersByTimeAsync( 60_000 );
		expect( ask ).toHaveBeenCalledTimes( 1 );
	} );
} );
