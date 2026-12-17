/**
 * The screens, in the markup and words the server renders them with.
 */
import { __, sprintf } from '@wordpress/i18n';
import type { ReactNode } from 'react';
import type { DrawnScreen, ScreenData } from './status';
import { ExternalLink, KeyButton, QuietKeyLink, Sentence, withValue, WpcomButton } from './parts';
import { Progress } from './progress';

/**
 * What a button that starts the migration is doing: nothing, starting, or
 * trying a failed migration again.
 */
export type Busy = null | 'start' | 'retry';

export interface ScreenProps {
	data: ScreenData & { screen: DrawnScreen };
	busy: Busy;
	/** Bumped by each start, so the progress bar may begin again. */
	attempt: number;
	onStart: () => void;
	onRetry: () => void;
}

export function Screen( props: ScreenProps ) {
	const { data } = props;

	switch ( data.screen ) {
		case 'start':
			return <StartScreen { ...props } />;
		case 'started':
		case 'progress':
			return <Progress data={ data } attempt={ props.attempt } />;
		case 'assisted':
			return <AssistedScreen data={ data } />;
		case 'source_mismatch':
			return <SourceMismatchScreen data={ data } />;
		case 'attention':
			return <AttentionScreen { ...props } />;
		default:
			return <ReportedScreen { ...props } />;
	}
}

function StartScreen( { data, busy, onStart }: ScreenProps ) {
	return (
		<>
			<Sentence>
				{ __(
					'WordPress.com copies your posts, pages, media, themes, plugins, and settings into a free preview site. This site will stay online while we copy it.',
					'wpcom-migration'
				) }
			</Sentence>
			<Sentence>{ __( 'Look over the preview, then choose a plan to keep it.', 'wpcom-migration' ) }</Sentence>
			<div className="wpcom-migration-actions">
				<button type="button" className="wpcom-migration-button" onClick={ onStart } disabled={ busy !== null } aria-busy={ busy === 'start' }>
					{ busy === 'start'
						? __( 'Creating your preview site…', 'wpcom-migration' )
						: __( 'Migrate to WordPress.com', 'wpcom-migration' ) }
				</button>
				<KeyButton data={ data } />
			</div>
		</>
	);
}

function AssistedScreen( { data }: { data: ScreenData } ) {
	return (
		<>
			<Sentence>
				{ __(
					"WordPress.com's migration team is taking care of moving your site. There's nothing you need to do here; they'll email you with any news.",
					'wpcom-migration'
				) }
			</Sentence>
			<Sentence>{ __( 'Keep this plugin active until the migration is done.', 'wpcom-migration' ) }</Sentence>
			{ data.links.site && <ExternalLink url={ data.links.site } label={ __( 'Open your site on WordPress.com', 'wpcom-migration' ) } /> }
		</>
	);
}

function SourceMismatchScreen( { data }: { data: ScreenData } ) {
	return (
		<>
			<Sentence>
				{ __( "WordPress.com has an old address for this site, so it can't start or show your migration from here.", 'wpcom-migration' ) }
			</Sentence>
			<Sentence>
				{ __(
					"You can still migrate by copying over the migration key. If you changed this site's address recently, WordPress.com may catch up on its own later.",
					'wpcom-migration'
				) }
			</Sentence>
			<div className="wpcom-migration-actions">
				<a className="wpcom-migration-button" href={ data.key.url }>
					{ __( 'Add Migration Key', 'wpcom-migration' ) }
				</a>
			</div>
		</>
	);
}

function AttentionScreen( { data, busy, onRetry }: ScreenProps ) {
	return (
		<>
			<Sentence>
				{ __(
					'Your migration has stopped and needs your attention. Head over to WordPress.com to see what happened and carry on.',
					'wpcom-migration'
				) }
			</Sentence>
			{ data.error && <p className="wpcom-migration-guidance">{ data.error }</p> }
			{ data.findings.length > 0 && (
				<ul className="wpcom-migration-findings">
					{ data.findings.map( ( finding, index ) => (
						<li key={ index }>{ finding }</li>
					) ) }
				</ul>
			) }
			{ data.connection_failed && (
				<Sentence>
					{ data.key.stored
						? __(
								"WordPress.com couldn't connect to this site to copy it. Copy the current migration key from WordPress.com and replace the one stored here, then continue on WordPress.com.",
								'wpcom-migration'
						  )
						: __(
								"WordPress.com couldn't connect to this site to copy it. Copy over the migration key instead, then continue on WordPress.com.",
								'wpcom-migration'
						  ) }
				</Sentence>
			) }
			<div className="wpcom-migration-actions">
				<WpcomButton url={ data.links.continue } label={ __( 'Continue on WordPress.com', 'wpcom-migration' ) } />
				{ data.can_retry && (
					<button
						type="button"
						className="wpcom-migration-button wpcom-migration-button--secondary"
						onClick={ onRetry }
						disabled={ busy !== null }
						aria-busy={ busy === 'retry' }
					>
						{ busy === 'retry' ? __( 'Trying again…', 'wpcom-migration' ) : __( 'Try again', 'wpcom-migration' ) }
					</button>
				) }
				<KeyButton data={ data } />
			</div>
			{ /* With no try left, the key is the way on. */ }
			{ data.key.link && ! data.can_retry && <QuietKeyLink url={ data.key.url } /> }
		</>
	);
}

/**
 * ready, preview, expired, kept and completed.
 */
function ReportedScreen( { data, busy, onStart }: ScreenProps ) {
	const buttons: Array< [ string, string ] > = [];
	let sentences: ReactNode;
	// Set up into a live preview but not copying: starting here queues it.
	const startHere = data.screen === 'ready' && data.can_start;

	if ( startHere ) {
		sentences = (
			<>
				<Sentence>
					{ __(
						"Your site is set up on WordPress.com but hasn't started copying yet. Start the migration here, or manage it on WordPress.com.",
						'wpcom-migration'
					) }
				</Sentence>
				<Sentence>
					{ __( "Keep this plugin active until the migration is done. We'll email you when it's finished.", 'wpcom-migration' ) }
				</Sentence>
			</>
		);
		buttons.push( [ data.links.continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) ] );
	} else if ( data.screen === 'ready' ) {
		sentences = (
			<>
				<Sentence>
					{ __(
						"Your site is ready to migrate. Head over to WordPress.com to start and manage the migration. This site will stay online while it's copied.",
						'wpcom-migration'
					) }
				</Sentence>
				<Sentence>
					{ __( "Keep this plugin active until the migration is done. We'll email you when it's finished.", 'wpcom-migration' ) }
				</Sentence>
			</>
		);
		buttons.push( [ data.links.continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) ] );
	} else if ( data.screen === 'expired' ) {
		sentences = (
			<>
				<Sentence>{ __( 'Your free preview site on WordPress.com has expired.', 'wpcom-migration' ) }</Sentence>
				<Sentence>{ __( 'Head over to WordPress.com to see your options.', 'wpcom-migration' ) }</Sentence>
			</>
		);
		buttons.push( [ data.links.continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) ] );
	} else if ( data.screen === 'preview' ) {
		sentences = (
			<>
				<Sentence>{ __( 'Your site has been copied into a free preview site on WordPress.com.', 'wpcom-migration' ) }</Sentence>
				<Sentence>
					{ data.expires
						? withValue(
								/* translators: %s: a date, such as January 31, 2027. */
								__(
									'Look it over, then keep it by choosing a plan on the preview site. The preview is available until %s.',
									'wpcom-migration'
								),
								<strong>{ data.expires }</strong>
						  )
						: __( 'Look it over, then keep it by choosing a plan on the preview site.', 'wpcom-migration' ) }
				</Sentence>
			</>
		);
		buttons.push( [ data.links.preview, __( 'Preview your site', 'wpcom-migration' ) ] );
	} else if ( data.screen === 'kept' ) {
		sentences = (
			<>
				<Sentence>{ __( 'Your site is on WordPress.com.', 'wpcom-migration' ) }</Sentence>
				<Sentence>
					{ withValue(
						/* translators: %s: the site's domain, such as example.com. */
						__(
							'Connect %s to it, so visitors reach your new site. Keep this plugin active until your domain points to WordPress.com.',
							'wpcom-migration'
						),
						<strong>{ data.domain }</strong>
					) }
				</Sentence>
			</>
		);
		/* translators: %s: the site's domain, such as example.com. */
		buttons.push( [ data.links.connect, sprintf( __( 'Connect %s', 'wpcom-migration' ), data.domain ) ] );
		buttons.push( [ data.links.continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) ] );
	} else {
		sentences = <Sentence>{ __( 'Your migration is complete. Your site is on WordPress.com.', 'wpcom-migration' ) }</Sentence>;
		buttons.push( [ data.links.continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) ] );
	}

	return (
		<>
			{ sentences }
			<div className="wpcom-migration-actions">
				{ startHere && (
					<button type="button" className="wpcom-migration-button" onClick={ onStart } disabled={ busy !== null } aria-busy={ busy === 'start' }>
						{ busy === 'start' ? __( 'Starting your migration…', 'wpcom-migration' ) : __( 'Start migration', 'wpcom-migration' ) }
					</button>
				) }
				{ buttons.map( ( [ url, label ], index ) => (
					<WpcomButton key={ index } url={ url } label={ label } secondary={ startHere || index > 0 } />
				) ) }
				<KeyButton data={ data } />
			</div>
			{ data.key.link && <QuietKeyLink url={ data.key.url } /> }
		</>
	);
}
