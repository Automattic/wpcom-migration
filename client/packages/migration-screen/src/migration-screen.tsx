/**
 * The screen's shell: the state of the migration, from one status. The
 * screens themselves, asking again, and starting from here come later.
 */
import { Notice, ProgressBar, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { screenFor, type MigrationStatus } from './status';

export interface MigrationScreenProps {
	status: MigrationStatus;
}

export function MigrationScreen( { status }: MigrationScreenProps ) {
	const screen = screenFor( status );

	return (
		<div className="wpcom-migration-screen" data-screen={ screen }>
			<ScreenBody status={ status } screen={ screen } />
		</div>
	);
}

function ScreenBody( { status, screen }: { status: MigrationStatus; screen: ReturnType< typeof screenFor > } ) {
	if ( screen === 'progress' ) {
		const label = status.steps[ status.step - 1 ] ?? '';
		return (
			<>
				<ProgressBar value={ status.percent ?? undefined } />
				{ label && (
					<p>
						{ sprintf(
							/* translators: 1: the current step's number, 2: how many steps there are, 3: the current step, such as "Copying your site". */
							__( 'Step %1$d of %2$d: %3$s', 'wpcom-migration' ),
							status.step,
							status.steps.length,
							label
						) }
					</p>
				) }
				{ status.message && <p>{ status.message }</p> }
			</>
		);
	}

	if ( screen === 'attention' ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ __( 'Your migration has stopped and needs your attention.', 'wpcom-migration' ) }
			</Notice>
		);
	}

	if ( screen === 'completed' ) {
		return (
			<Notice status="success" isDismissible={ false }>
				{ __( 'Your migration is complete. Your site is on WordPress.com.', 'wpcom-migration' ) }
			</Notice>
		);
	}

	if ( screen === 'start' ) {
		return (
			<p>
				{ __(
					'WordPress.com copies your posts, pages, media, themes, plugins, and settings into a free preview site. This site will stay online while we copy it.',
					'wpcom-migration'
				) }
			</p>
		);
	}

	return (
		<p>
			<Spinner />
			{ __( 'Checking on your migration…', 'wpcom-migration' ) }
		</p>
	);
}
