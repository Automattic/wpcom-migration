/**
 * The migration screen: draws the screen the server chose, starts the
 * migration, and asks again while the screen calls for it.
 */
import { Notice } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { request } from './api';
import { backOff, Poller } from './poller';
import { stepText } from './progress';
import { Screen, type Busy } from './screens';
import { isDrawn, START_PATH, STATUS_PATH, type DrawnScreen, type NoticeAction, type ScreenData, type StartAnswer } from './status';

/**
 * Query arguments the server's start notice reads. Mirror
 * Migration_Start::NOTICE_QUERY_ARG and CODE_QUERY_ARG.
 */
const NOTICE_QUERY_ARG = 'wpcom_migration_start_notice';
const CODE_QUERY_ARG = 'wpcom_migration_start_code';

/**
 * The start's result while WordPress.com's start is switched off. Mirrors
 * Migration_Start::UNAVAILABLE_RESULT.
 */
export const UNAVAILABLE_RESULT = 'unavailable';

/**
 * Leaving the page, kept apart so tests can watch it.
 */
export const browser = {
	reload: () => window.location.reload(),
	assign: ( url: string ) => window.location.assign( url ),
	submit: ( form: HTMLFormElement ) => form.submit(),
};

interface NoticeData {
	type: 'success' | 'warning' | 'error' | 'info';
	message: string;
	actions: NoticeAction[];
}

export interface MigrationScreenProps {
	initial: ScreenData & { screen: DrawnScreen };
}

export function MigrationScreen( { initial }: MigrationScreenProps ) {
	const [ data, setData ] = useState( initial );
	const [ notice, setNotice ] = useState< NoticeData | null >( null );
	const [ busy, setBusy ] = useState< Busy >( null );
	const [ attempt, setAttempt ] = useState( 0 );
	const failures = useRef( 0 );
	const latest = useRef( initial );
	latest.current = data;

	const ask = useCallback( async ( isCurrent: () => boolean ): Promise< number | null > => {
		const outcome = await request< ScreenData >( { path: STATUS_PATH } );
		if ( ! isCurrent() ) {
			return null;
		}

		if ( outcome.kind === 'ok' ) {
			failures.current = 0;
			const answer = outcome.data;
			// Without WordPress.com's answer the screen stays as it is.
			if ( ! answer || answer.known !== true ) {
				return answer?.poll_after ?? latest.current.poll_after;
			}
			// Such as after WordPress.com's start was switched off. The server
			// then draws the screen, and enqueues no script, so this happens once.
			if ( ! isDrawn( answer.screen ) ) {
				browser.reload();
				return null;
			}
			// A start's notice belongs to the screen it led to.
			if ( answer.screen !== latest.current.screen ) {
				setNotice( null );
			}
			setData( answer as MigrationScreenProps[ 'initial' ] );
			return answer.poll ? answer.poll_after : null;
		}

		if ( outcome.kind === 'error' ) {
			failures.current++;
			return backOff( latest.current.poll_after, failures.current );
		}

		// Refused even after a fresh nonce, or the route is gone: asking again
		// would get the same.
		setNotice( {
			type: 'warning',
			message: __( 'Reload this page to see the latest on your migration.', 'wpcom-migration' ),
			actions: [],
		} );
		return null;
	}, [] );

	const poller = useRef< Poller | null >( null );
	if ( poller.current === null ) {
		poller.current = new Poller( ask );
	}

	useEffect( () => {
		const chain = poller.current!;
		if ( initial.poll ) {
			chain.schedule( initial.poll_after );
		}
		return () => chain.stop();
	}, [ initial ] );

	const start = useCallback( async ( kind: 'start' | 'retry' ) => {
		const chain = poller.current!;
		chain.stop();
		setBusy( kind );
		setNotice( null );

		const outcome = await request< StartAnswer >( { path: START_PATH, method: 'POST', data: { kind } } );
		setBusy( null );

		// The route is gone, as when the start was switched off: the form
		// handler decides, and says why.
		if ( outcome.kind === 'gone' ) {
			if ( ! postForm( latest.current.start_form ) ) {
				browser.reload();
			}
			return;
		}

		// The cookie still holds but no fresh nonce could be had: the form's
		// nonce is as old, so only a reload helps. A session that ended
		// answers rest_forbidden instead, and goes to the form below.
		if ( outcome.kind === 'forbidden' && outcome.code === 'rest_cookie_invalid_nonce' ) {
			setNotice( {
				type: 'warning',
				message: __( 'Reload this page to see the latest on your migration.', 'wpcom-migration' ),
				actions: [],
			} );
			return;
		}

		if ( outcome.kind === 'forbidden' ) {
			// As for admins signed in without WordPress's cookie: the form
			// handler takes it from here.
			if ( postForm( latest.current.start_form ) ) {
				return;
			}
		}

		if ( outcome.kind !== 'ok' ) {
			let code = outcome.kind === 'forbidden' ? outcome.code || 'http_403' : 'fetch_error';
			if ( outcome.kind === 'error' && outcome.status ) {
				code = `http_${ outcome.status }`;
			}
			setNotice( {
				type: 'error',
				message:
					__( 'The migration could not start.', 'wpcom-migration' ) +
					' ' +
					/* translators: %s: error code. */
					sprintf( __( 'Error code: %s. Try again in a moment.', 'wpcom-migration' ), code ),
				actions: [],
			} );
			if ( latest.current.poll ) {
				chain.schedule( latest.current.poll_after );
			}
			return;
		}

		const answer = outcome.data;
		// WordPress.com's start is switched off: the server draws the screen
		// it shows instead, with no notice.
		if ( answer.result === UNAVAILABLE_RESULT ) {
			browser.reload();
			return;
		}

		const status = answer.status;
		if ( ! status || ! isDrawn( status.screen ) ) {
			// The server draws that screen, with the notice.
			const url = new URL( window.location.href );
			url.searchParams.set( NOTICE_QUERY_ARG, answer.result );
			if ( answer.code ) {
				url.searchParams.set( CODE_QUERY_ARG, answer.code );
			}
			browser.assign( url.toString() );
			return;
		}

		if ( answer.message ) {
			setNotice( {
				type: answer.type || 'error',
				message: answer.message,
				actions: Array.isArray( answer.actions ) ? answer.actions : [],
			} );
		}
		failures.current = 0;
		setAttempt( ( value ) => value + 1 );
		setData( status as MigrationScreenProps[ 'initial' ] );
		// After a timeout the answer is the screen from before the start,
		// which may have begun anyway: ask once more even where it wouldn't.
		if ( status.poll || ( answer.result === 'failed' && answer.code === 'wpcom_timeout' ) ) {
			chain.schedule( status.poll_after );
		}
	}, [] );

	// Back from connecting with "Connect and migrate": start once, as the
	// Migrate button would. The start route checks everything again.
	const startedAfterConnect = useRef( false );
	useEffect( () => {
		if ( initial.start_after_connect === true && initial.screen === 'start' && ! startedAfterConnect.current ) {
			startedAfterConnect.current = true;
			void start( 'start' );
		}
	}, [ initial, start ] );

	const onStart = useCallback( () => void start( 'start' ), [ start ] );
	const onRetry = useCallback( () => void start( 'retry' ), [ start ] );

	// Whether focus is in the screen before this render, which may remove
	// the element that has it, such as the Start or Try again button.
	const root = useRef< HTMLDivElement >( null );
	const focusWasInside = useRef( false );
	focusWasInside.current = !! root.current?.contains( document.activeElement );
	useEffect( () => {
		const active = document.activeElement;
		if ( focusWasInside.current && ( ! active || active === document.body ) ) {
			focusHeading( root.current );
		}
	}, [ data, busy, notice ] );

	const announced = data.screen === 'started' || data.screen === 'progress' ? stepText( data ) : '';

	return (
		<div className="wpcom-migration-screen" data-screen={ data.screen } ref={ root }>
			{ notice && (
				<Notice
					status={ notice.type }
					onRemove={ () => setNotice( null ) }
					actions={ notice.actions.map( ( action ) => ( { label: action.label, url: action.url } ) ) }
				>
					{ notice.message }
				</Notice>
			) }
			<Screen data={ data } busy={ busy } attempt={ attempt } onStart={ onStart } onRetry={ onRetry } />
			{ /* Says the step once it changes; the bar's text says it too. */ }
			<div className="screen-reader-text" aria-live="polite" aria-atomic="true">
				{ announced }
			</div>
		</div>
	);
}

/**
 * Moves focus to the page's heading, or else to the screen, once the
 * element that had it is gone.
 *
 * @param screen The screen's element.
 */
function focusHeading( screen: HTMLElement | null ) {
	const target = screen?.closest( '.wpcom-migration-content' )?.querySelector< HTMLElement >( 'h1' ) ?? screen;
	if ( ! target ) {
		return;
	}
	if ( ! target.hasAttribute( 'tabindex' ) ) {
		target.setAttribute( 'tabindex', '-1' );
	}
	target.focus();
}

/**
 * Posts the Migrate form the server renders, as a fallback.
 *
 * @param form Its fields, or null when the screen has none.
 * @return Whether it was posted.
 */
function postForm( form: ScreenData[ 'start_form' ] ): boolean {
	if ( ! form ) {
		return false;
	}

	const element = document.createElement( 'form' );
	element.method = 'post';
	element.action = form.url;
	element.hidden = true;
	for ( const [ name, value ] of [
		[ 'action', form.action ],
		[ '_wpnonce', form.nonce ],
		[ 'kind', form.kind ],
	] ) {
		const input = document.createElement( 'input' );
		input.type = 'hidden';
		input.name = name;
		input.value = value;
		element.appendChild( input );
	}
	document.body.appendChild( element );
	browser.submit( element );
	return true;
}
