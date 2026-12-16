/**
 * Runs plugin/connection/migration-status.js against a fake window, with
 * timers, fetch and reload recorded instead of run.
 *
 * Usage: composer test:js, or node --test tests/js/*.test.js
 */
'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const test = require( 'node:test' );
const vm = require( 'node:vm' );

const SOURCE = fs.readFileSync(
	path.join( __dirname, '../../plugin/connection/migration-status.js' ),
	'utf8'
);

/**
 * Loads the script in a fresh fake window.
 *
 * @param {Object}   options           What the page holds.
 * @param {Object}   options.config    window.wpcomMigrationStatus, or null.
 * @param {Function} options.respond   Answers a fetch: returns a Promise.
 * @param {boolean}  options.hidden    Whether the tab starts hidden.
 * @param {boolean}  options.progress  Whether the page has a progress line.
 * @param {boolean}  options.bar       Whether the page has a progress bar.
 * @return {Object} The fake page, to inspect and drive.
 */
function load( { config, respond, hidden = false, progress = true, bar = false } ) {
	const page = {
		timers: [],
		fetches: [],
		reloads: 0,
		listeners: {},
		progress: progress ? { textContent: '', hidden: true } : null,
		bar: bar ? fakeBar() : null,
		list: bar ? { children: [], replaceChildren( ...nodes ) { this.children = nodes; } } : null,
	};

	const sandbox = {
		wpcomMigrationStatus: config,
		fetch( url, init ) {
			page.fetches.push( { url, init } );
			return respond( page.fetches.length );
		},
		setTimeout( callback, delay ) {
			page.timers.push( { callback, delay } );
		},
		location: {
			reload() {
				page.reloads++;
			},
		},
		document: {
			hidden,
			querySelector( selector ) {
				if ( selector === '.wpcom-migration-progress' ) {
					return page.progress;
				}
				if ( selector === '.wpcom-migration-steps' ) {
					return page.list;
				}
				return selector === '.wpcom-migration-progress-bar' ? page.bar : null;
			},
			createElement( tag ) {
				return {
					tag,
					className: '',
					textContent: '',
					attributes: {},
					setAttribute( name, value ) {
						this.attributes[ name ] = value;
					},
				};
			},
			addEventListener( type, callback ) {
				page.listeners[ type ] = callback;
			},
		},
	};
	sandbox.window = sandbox;
	page.document = sandbox.document;

	vm.runInNewContext( SOURCE, sandbox );

	// Runs the next timer, and lets the fetch's promises settle.
	page.tick = async () => {
		const timer = page.timers.shift();
		assert.ok( timer, 'expected a timer' );
		timer.callback();
		await settle();
	};

	return page;
}

// A progress bar without a percent, at step 3 of 3.
function fakeBar() {
	const classes = new Set( [ 'wpcom-migration-progress-bar', 'is-estimated' ] );
	const fill = { style: { width: '83%' } };
	return {
		fill,
		attributes: {},
		classList: {
			add: ( name ) => classes.add( name ),
			remove: ( name ) => classes.delete( name ),
			contains: ( name ) => classes.has( name ),
		},
		setAttribute( name, value ) {
			this.attributes[ name ] = value;
		},
		removeAttribute( name ) {
			delete this.attributes[ name ];
		},
		querySelector( selector ) {
			return selector === '.wpcom-migration-progress-bar__fill' ? fill : null;
		},
	};
}

function settle() {
	return new Promise( ( resolve ) => setImmediate( resolve ) );
}

function answer( body, status = 200 ) {
	return () =>
		Promise.resolve( {
			status,
			ok: status >= 200 && status < 300,
			json: () => Promise.resolve( body ),
		} );
}

const CONFIG = {
	url: 'https://e2e.example/wp-json/wpcom-migration/v1/migration/status',
	nonce: 'e2e-nonce',
	state: 'running',
	formats: { step: 'Step %1$d of %2$d: %3$s', percent: '%1$d%% · %2$s' },
	pollAfter: 5,
};

const STEPS = [ 'Creating your site', 'Copying files', 'Finishing up' ];

test( 'does nothing without its config', () => {
	const page = load( { config: undefined, respond: answer( {} ) } );
	assert.equal( page.timers.length, 0 );
} );

test( 'waits pollAfter, at least five seconds, before asking', () => {
	const page = load( { config: { ...CONFIG, pollAfter: 1 }, respond: answer( {} ) } );
	assert.equal( page.timers.length, 1 );
	assert.equal( page.timers[ 0 ].delay, 5000 );
	assert.equal( page.fetches.length, 0 );

	const slower = load( { config: { ...CONFIG, pollAfter: 30 }, respond: answer( {} ) } );
	assert.equal( slower.timers[ 0 ].delay, 30000 );
} );

test( 'asks the route with the REST nonce and the cookie', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( { state: 'running', message: '', poll_after: 5 } ),
	} );
	await page.tick();
	assert.equal( page.fetches[ 0 ].url, CONFIG.url );
	assert.equal( page.fetches[ 0 ].init.credentials, 'same-origin' );
	assert.equal( page.fetches[ 0 ].init.headers[ 'X-WP-Nonce' ], 'e2e-nonce' );
} );

test( 'updates the progress line in place while the state holds', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( { state: 'running', message: '<b>Copying</b> media', poll_after: 12 } ),
	} );
	await page.tick();
	assert.equal( page.reloads, 0 );
	assert.equal( page.progress.textContent, '<b>Copying</b> media' );
	assert.equal( page.progress.hidden, false );
	assert.equal( page.timers[ 0 ].delay, 12000 );

	const emptied = load( {
		config: CONFIG,
		respond: answer( { state: 'running', message: '', poll_after: 5 } ),
	} );
	emptied.progress.hidden = false;
	await emptied.tick();
	assert.equal( emptied.progress.hidden, true );
} );

test( 'copes with a page without a progress line', async () => {
	const page = load( {
		config: { ...CONFIG, state: 'none' },
		respond: answer( { state: 'none', message: '', poll_after: 60 } ),
		progress: false,
	} );
	await page.tick();
	assert.equal( page.reloads, 0 );
	assert.equal( page.timers.length, 1 );
} );

test( 'reloads once the state changes', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( { state: 'completed', message: '', poll_after: 60 } ),
	} );
	await page.tick();
	assert.equal( page.reloads, 1 );
	assert.equal( page.timers.length, 0 );
} );

test( 'an unknown state changes nothing and asks again when the answer says', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( { state: null, message: '', poll_after: 120 } ),
	} );
	await page.tick();
	assert.equal( page.reloads, 0 );
	assert.equal( page.timers.length, 1 );
	assert.equal( page.timers[ 0 ].delay, 120000 );

	const silent = load( { config: CONFIG, respond: answer( { state: null } ) } );
	await silent.tick();
	assert.equal( silent.timers[ 0 ].delay, 5000 );
} );

test( 'on the started screen, reloads once the start is no longer under way', async () => {
	const started = { ...CONFIG, state: 'none', started: true };

	const holding = load( {
		config: started,
		respond: answer( { state: 'none', message: '', started: true, poll_after: 60 } ),
	} );
	await holding.tick();
	assert.equal( holding.reloads, 0 );
	assert.equal( holding.timers.length, 1 );

	// Even while the state is unknown.
	const ended = load( {
		config: started,
		respond: answer( { state: null, message: '', started: false, poll_after: 120 } ),
	} );
	await ended.tick();
	assert.equal( ended.reloads, 1 );
	assert.equal( ended.timers.length, 0 );
} );

test( 'elsewhere, ignores whether a start is under way', async () => {
	const page = load( {
		config: { ...CONFIG, started: null },
		respond: answer( { state: 'running', message: '', started: true, poll_after: 5 } ),
	} );
	await page.tick();
	assert.equal( page.reloads, 0 );
	assert.equal( page.timers.length, 1 );
} );

test( 'a failed ask asks again later', async () => {
	const failing = load( { config: CONFIG, respond: () => Promise.reject( new Error( 'offline' ) ) } );
	await failing.tick();
	assert.equal( failing.reloads, 0 );
	assert.equal( failing.timers.length, 1 );

	const erroring = load( { config: CONFIG, respond: answer( null, 500 ) } );
	await erroring.tick();
	assert.equal( erroring.reloads, 0 );
	assert.equal( erroring.timers.length, 1 );
} );

test( 'a refusal, or a missing route, stops it', async () => {
	for ( const status of [ 401, 403, 404 ] ) {
		const page = load( { config: CONFIG, respond: answer( { code: 'rest_forbidden' }, status ) } );
		await page.tick();
		assert.equal( page.reloads, 0 );
		assert.equal( page.timers.length, 0, `after a ${ status }` );
	}
} );

test( 'a hidden tab asks once it is seen again', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( { state: 'completed', message: '', poll_after: 60 } ),
		hidden: true,
	} );
	await page.tick();
	assert.equal( page.fetches.length, 0 );
	assert.equal( typeof page.listeners.visibilitychange, 'function' );

	page.document.hidden = false;
	page.listeners.visibilitychange();
	await settle();
	assert.equal( page.fetches.length, 1 );
	assert.equal( page.reloads, 1 );
} );

test( 'redraws the steps and the bar in place as the step and percent change', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( { state: 'running', message: '', steps: STEPS, step: 2, percent: 42, poll_after: 5 } ),
		bar: true,
	} );
	await page.tick();
	assert.equal( page.reloads, 0 );
	assert.deepEqual(
		page.list.children.map( ( item ) => [ item.tag, item.className, item.textContent, item.attributes[ 'aria-current' ] ] ),
		[
			[ 'li', 'wpcom-migration-steps__step is-done', 'Creating your site', undefined ],
			[ 'li', 'wpcom-migration-steps__step is-current', 'Copying files', 'step' ],
			[ 'li', 'wpcom-migration-steps__step', 'Finishing up', undefined ],
		]
	);
	assert.equal( page.bar.fill.style.width, '42%' );
	assert.equal( page.bar.classList.contains( 'is-estimated' ), false );
	assert.equal( page.bar.attributes[ 'aria-valuenow' ], '42' );
	assert.equal( page.bar.attributes[ 'aria-valuetext' ], '42% · Step 2 of 3: Copying files' );
	assert.equal( page.timers.length, 1 );
} );

test( 'without a percent, fills to the middle of the step and pulses', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( { state: 'running', message: '', steps: STEPS, step: 3, percent: null, poll_after: 5 } ),
		bar: true,
	} );
	page.bar.classList.remove( 'is-estimated' );
	page.bar.attributes[ 'aria-valuenow' ] = '90';
	await page.tick();
	assert.equal( page.bar.fill.style.width, '83%' );
	assert.equal( page.bar.classList.contains( 'is-estimated' ), true );
	assert.equal( page.bar.attributes[ 'aria-valuenow' ], undefined );
	assert.equal( page.bar.attributes[ 'aria-valuetext' ], 'Step 3 of 3: Finishing up' );
} );

test( 'puts labels in as text, not as placeholders or markup', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( { state: 'running', message: '', steps: [ '<b>%1$d</b> & %%' ], step: 1, percent: 5, poll_after: 5 } ),
		bar: true,
	} );
	await page.tick();
	assert.equal( page.list.children[ 0 ].textContent, '<b>%1$d</b> & %%' );
	assert.equal( page.bar.attributes[ 'aria-valuetext' ], '5% · Step 1 of 1: <b>%1$d</b> & %%' );
} );

test( 'a step outside the steps changes nothing', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( { state: 'running', message: '', steps: STEPS, step: 4, percent: 99, poll_after: 5 } ),
		bar: true,
	} );
	await page.tick();
	assert.equal( page.list.children.length, 0 );
	assert.equal( page.bar.fill.style.width, '83%' );
} );

test( 'on a screen without a progress bar, an answer with steps changes nothing', async () => {
	// The route answers steps in every state; only the progress screen has a bar.
	const page = load( {
		config: { ...CONFIG, state: 'ready' },
		respond: answer( { state: 'ready', message: '', steps: STEPS, step: 1, percent: null, poll_after: 60 } ),
	} );
	await page.tick();
	assert.equal( page.reloads, 0 );
	assert.equal( page.timers.length, 1 );
} );

test( 'a translation with a placeholder it has no value for leaves it as it is', async () => {
	const page = load( {
		config: { ...CONFIG, formats: { step: '%4$s %3$s %0$d', percent: '%1$d%% %9$s · %2$s' } },
		respond: answer( { state: 'running', message: '', steps: STEPS, step: 2, percent: 42, poll_after: 5 } ),
		bar: true,
	} );
	await page.tick();
	assert.equal( page.bar.attributes[ 'aria-valuetext' ], '42% %9$s · %4$s Copying files %0$d' );
	assert.equal( page.timers.length, 1 );
} );

test( 'shows text with < and & as written', async () => {
	const page = load( {
		config: CONFIG,
		respond: answer( {
			state: 'running',
			message: 'Copying 1 < 2 & <b>media</b>',
			steps: [ 'Tom & Jerry <3' ],
			step: 1,
			percent: null,
			poll_after: 5,
		} ),
		bar: true,
	} );
	await page.tick();
	assert.equal( page.progress.textContent, 'Copying 1 < 2 & <b>media</b>' );
	assert.equal( page.list.children[ 0 ].textContent, 'Tom & Jerry <3' );
	assert.equal( page.bar.attributes[ 'aria-valuetext' ], 'Step 1 of 1: Tom & Jerry <3' );
} );

test( 'reloads once whether WordPress.com\'s team has the migration changes', async () => {
	// Handed to the team while the progress screen shows.
	const handed = load( {
		config: { ...CONFIG, assisted: false },
		respond: answer( { state: 'running', message: '', assisted: true, poll_after: 5 } ),
	} );
	await handed.tick();
	assert.equal( handed.reloads, 1 );
	assert.equal( handed.timers.length, 0 );

	// Done with by the team, in the same state.
	const done = load( {
		config: { ...CONFIG, state: 'failed', assisted: true },
		respond: answer( { state: 'failed', message: '', assisted: false, poll_after: 60 } ),
	} );
	await done.tick();
	assert.equal( done.reloads, 1 );
	assert.equal( done.timers.length, 0 );
} );

test( 'on the assisted screen, keeps asking while the team has it', async () => {
	const page = load( {
		config: { ...CONFIG, state: 'ready', assisted: true, pollAfter: 60 },
		respond: answer( { state: 'ready', message: '', assisted: true, poll_after: 60 } ),
		progress: false,
	} );
	await page.tick();
	assert.equal( page.reloads, 0 );
	assert.equal( page.timers.length, 1 );
	assert.equal( page.timers[ 0 ].delay, 60000 );
} );

test( 'an unknown assisted, or a screen that doesn\'t say, changes nothing', async () => {
	const unknown = load( {
		config: { ...CONFIG, assisted: true },
		respond: answer( { state: null, message: '', assisted: null, poll_after: 120 } ),
	} );
	await unknown.tick();
	assert.equal( unknown.reloads, 0 );
	assert.equal( unknown.timers.length, 1 );

	const unsaid = load( {
		config: CONFIG,
		respond: answer( { state: 'running', message: '', assisted: true, poll_after: 5 } ),
	} );
	await unsaid.tick();
	assert.equal( unsaid.reloads, 0 );
	assert.equal( unsaid.timers.length, 1 );
} );

test( 'when WordPress.com has another address for the site, reloads once and stops asking', async () => {
	for ( const config of [ CONFIG, { ...CONFIG, state: 'none', started: true }, { ...CONFIG, assisted: true } ] ) {
		const page = load( {
			config,
			respond: answer( {
				state: null,
				message: '',
				started: config.started,
				assisted: null,
				source_mismatch: true,
				poll_after: 120,
			} ),
		} );
		await page.tick();
		assert.equal( page.reloads, 1 );
		assert.equal( page.timers.length, 0 );
		assert.equal( page.fetches.length, 1 );
	}

	// Only a true bool counts.
	const page = load( {
		config: CONFIG,
		respond: answer( { state: 'running', message: '', source_mismatch: 'yes', poll_after: 5 } ),
	} );
	await page.tick();
	assert.equal( page.reloads, 0 );
	assert.equal( page.timers.length, 1 );
} );
