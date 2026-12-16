/**
 * One chain of timed asks: never two timers at once, none while the tab is
 * hidden.
 */

/** Fewest seconds between asks. Mirrors Migration_Status::MIN_TTL. */
export const MIN_POLL_SECONDS = 5;

/** Most seconds between asks. Mirrors Migration_Status::MAX_TTL. */
export const MAX_POLL_SECONDS = 3600;

/** Seconds to wait when the server gives no usable number. */
export const DEFAULT_POLL_SECONDS = 60;

/**
 * Bounds a wait from the server to MIN_POLL_SECONDS–MAX_POLL_SECONDS.
 *
 * @param seconds The server's poll_after, whatever its type.
 */
export function boundPollAfter( seconds: unknown ): number {
	if ( typeof seconds !== 'number' || ! Number.isFinite( seconds ) ) {
		return DEFAULT_POLL_SECONDS;
	}
	return Math.min( MAX_POLL_SECONDS, Math.max( MIN_POLL_SECONDS, seconds ) );
}

/**
 * The wait after failed asks in a row: doubling each time, up to the most.
 *
 * @param seconds  The usual wait.
 * @param failures Failed asks in a row, from 1.
 */
export function backOff( seconds: unknown, failures: number ): number {
	return Math.min( MAX_POLL_SECONDS, boundPollAfter( seconds ) * 2 ** Math.max( 0, failures ) );
}

/**
 * Asks, then waits the seconds it returns, or stops on null. isCurrent()
 * turns false once the chain is stopped or rescheduled: drop the answer then.
 */
export type Ask = ( isCurrent: () => boolean ) => Promise< number | null >;

export class Poller {
	private timer: ReturnType< typeof setTimeout > | undefined;
	private waiting = false;
	private generation = 0;

	constructor(
		private readonly ask: Ask,
		private readonly doc: Document = document
	) {}

	/**
	 * Asks after a wait, replacing any ask already scheduled or in flight.
	 *
	 * @param seconds The wait, bounded by boundPollAfter().
	 */
	schedule( seconds: unknown ): void {
		this.stop();
		const generation = this.generation;
		this.timer = setTimeout( () => {
			this.timer = undefined;
			this.whenVisible( generation );
		}, boundPollAfter( seconds ) * 1000 );
	}

	/**
	 * Cancels the scheduled ask, and drops the answer of one in flight.
	 */
	stop(): void {
		this.generation++;
		if ( this.timer !== undefined ) {
			clearTimeout( this.timer );
			this.timer = undefined;
		}
		if ( this.waiting ) {
			this.doc.removeEventListener( 'visibilitychange', this.onVisible );
			this.waiting = false;
		}
	}

	private whenVisible( generation: number ): void {
		if ( ! this.doc.hidden ) {
			void this.run( generation );
			return;
		}
		this.waiting = true;
		this.doc.addEventListener( 'visibilitychange', this.onVisible );
	}

	private readonly onVisible = (): void => {
		if ( this.doc.hidden ) {
			return;
		}
		this.doc.removeEventListener( 'visibilitychange', this.onVisible );
		this.waiting = false;
		void this.run( this.generation );
	};

	private async run( generation: number ): Promise< void > {
		const next = await this.ask( () => generation === this.generation );
		// Stopped or rescheduled meanwhile: that chain goes on instead.
		if ( generation !== this.generation || next === null ) {
			return;
		}
		this.schedule( next );
	}
}
