/**
 * The started and progress screens: the bar, the steps and the message.
 */
import { useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import type { ScreenData } from './status';
import { ExternalLink, QuietKeyLink, Sentence } from './parts';

/**
 * The current step's text, such as "Step 2 of 4: Checking your site", or ''
 * when the steps don't hold it.
 *
 * @param data The screen's data.
 */
export function stepText( data: Pick< ScreenData, 'steps' | 'step' > ): string {
	const { steps, step } = data;
	if ( ! Array.isArray( steps ) || ! Number.isInteger( step ) || step < 1 || step > steps.length ) {
		return '';
	}
	return sprintf(
		/* translators: 1: the current step's number, 2: how many steps there are, 3: the current step, such as "Copying your site". */
		__( 'Step %1$d of %2$d: %3$s', 'wpcom-migration' ),
		step,
		steps.length,
		steps[ step - 1 ]
	);
}

/**
 * The value, or the highest seen while the key stays the same.
 *
 * @param value The value now.
 * @param key   What the value counts within.
 */
function useHighest( value: number, key: string ): number {
	const seen = useRef< { key: string; highest: number } | null >( null );
	if ( seen.current === null || seen.current.key !== key ) {
		seen.current = { key, highest: value };
	} else {
		seen.current.highest = Math.max( seen.current.highest, value );
	}
	return seen.current.highest;
}

export function Progress( { data, attempt }: { data: ScreenData; attempt: number } ) {
	const steps = Array.isArray( data.steps ) ? data.steps : [];
	const step = Math.min( Math.max( 1, data.step ), Math.max( 1, steps.length ) );
	const percent = typeof data.percent === 'number' ? Math.min( 100, Math.max( 0, data.percent ) ) : null;
	const estimated = percent === null;
	const text = stepText( data );

	// Without a percent, the middle of the current step. Never backwards
	// within one screen, state and start.
	const target = percent ?? Math.round( ( ( step - 0.5 ) / Math.max( 1, steps.length ) ) * 100 );
	const fill = useHighest( target, `${ data.screen }|${ data.state }|${ estimated }|${ attempt }` );

	return (
		<>
			<Sentence>{ __( "Your migration is under way. This site will stay online while it's copied.", 'wpcom-migration' ) }</Sentence>
			<div className="wpcom-migration-progress-panel">
				<div
					className={ 'wpcom-migration-progress-bar' + ( estimated ? ' is-estimated' : '' ) }
					role="progressbar"
					aria-label={ __( 'Migration progress', 'wpcom-migration' ) }
					aria-valuemin={ 0 }
					aria-valuemax={ 100 }
					aria-valuenow={ estimated ? undefined : fill }
					aria-valuetext={
						estimated
							? text
							: sprintf(
									/* translators: 1: how far along the migration is, as a percent, 2: the current step, such as "Step 2 of 4: Checking your site". */
									__( '%1$d%% · %2$s', 'wpcom-migration' ),
									fill,
									text
							  )
					}
				>
					<div className="wpcom-migration-progress-bar__fill" style={ { width: `${ fill }%` } } />
				</div>
				<ol className="wpcom-migration-steps">
					{ steps.map( ( label, index ) => {
						const number = index + 1;
						if ( number < step ) {
							return (
								<li key={ index } className="wpcom-migration-steps__step is-done">
									{ label }
								</li>
							);
						}
						if ( number === step ) {
							return (
								<li key={ index } className="wpcom-migration-steps__step is-current" aria-current="step">
									{ label }
								</li>
							);
						}
						return (
							<li key={ index } className="wpcom-migration-steps__step">
								{ label }
							</li>
						);
					} ) }
				</ol>
				{ /* Always there, as the server renders it, so the live region is in place before a message arrives. */ }
				<p className="wpcom-migration-progress" aria-live="polite" hidden={ ! data.message }>
					{ data.message }
				</p>
			</div>
			<Sentence>
				{ data.into_preview
					? __( "Keep this plugin active until the migration is done. We'll email you when your site is ready to preview.", 'wpcom-migration' )
					: __( "Keep this plugin active until the migration is done. We'll email you when it's finished.", 'wpcom-migration' ) }
			</Sentence>
			<ExternalLink url={ data.links.follow } label={ __( 'Follow on WordPress.com', 'wpcom-migration' ) } />
			{ data.key.link && <QuietKeyLink url={ data.key.url } /> }
		</>
	);
}
