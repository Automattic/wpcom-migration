<?php
/**
 * E2E smoke test of the manual-testing tool in tests/manual: loaded as a
 * must-use plugin over http-mock.php, it answers the migration requests for
 * the chosen scenario, and the screen follows. One step per runPHP call.
 *
 * @package wpcom-migration
 */

use Automattic\WPCOM_Migration\Migration_Start;
use Automattic\WPCOM_Migration\Migration_Status;

require_once __DIR__ . '/async-screen-steps.php';

/**
 * Runs one step.
 *
 * @param string $step Step name.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_fake_wpcom_step( $step ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';

	wp_set_current_user( 1 );
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );

	if ( ! function_exists( 'wpcom_migration_fake_scenario' ) ) {
		throw new RuntimeException( "Step '$step': the tool isn't loaded." );
	}

	switch ( $step ) {
		case 'none':
			// The tool's answer wins over http-mock.php's.
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			wpcom_migration_e2e_fake_switch( 'none' );
			wpcom_migration_e2e_fake_expect_screen( 'start', $step );

			// Other requests to WordPress.com pass through to http-mock.php.
			update_option( 'wpcom_migration_e2e_active_plugins_response', '{"from":"mock"}' );
			$response = wp_remote_post( 'https://public-api.wordpress.com/wpcom/v2/sites/1/jetpack-active-connected-plugins' );
			wpcom_migration_e2e_expect_equals( '{"from":"mock"}', wp_remote_retrieve_body( $response ), $step );
			delete_option( 'wpcom_migration_e2e_active_plugins_response' );

			// The label on the screen, after the screen drops other notices.
			$_GET['page'] = 'wpcom-migration-status';
			ob_start();
			do_action( 'admin_head' );
			ob_end_clean();
			ob_start();
			do_action( 'admin_notices' );
			wpcom_migration_e2e_expect_contains( (string) ob_get_clean(), 'Fake WordPress.com answers: none', $step );
			break;

		case 'screens':
			// Every scenario's first screen, as the README lists it.
			$expected = array(
				'none'                               => 'start',
				'destination_waiting'                => 'continue',
				'destination_failed'                 => 'continue',
				'cancelled'                          => 'start',
				'flow'                               => 'start',
				'ready_live_preview'                 => 'ready',
				'ready_no_preview'                   => 'ready',
				'not_queued'                         => 'ready',
				'failed_live_preview'                => 'attention',
				'failed_retry_spent'                 => 'attention',
				'failed_retry_refails'               => 'attention',
				'assisted_failed'                    => 'assisted',
				'assisted_ready'                     => 'assisted',
				'assisted_completed'                 => 'preview',
				'preview_expired'                    => 'expired',
				'kept'                               => 'kept',
				'start_completed'                    => 'start',
				'preview_site_limit_reached'         => 'start',
				'preview_site_unavailable'           => 'start',
				'preview_site_blocked'               => 'start',
				'preview_site_rate_limited'          => 'start',
				'preview_site_busy'                  => 'start',
				'migration_plugin_start_in_progress' => 'start',
				'start_timeout'                      => 'start',
				'start_unauthorized'                 => 'start',
				'start_clock_wrong'                  => 'start',
				'source_mismatch'                    => 'source_mismatch',
				'routes_disabled'                    => 'set_up',
				'routes_missing'                     => 'set_up',
				'status_error'                       => 'set_up',
				'clock_wrong'                        => 'continue',
			);
			wpcom_migration_e2e_expect_equals( array_keys( wpcom_migration_fake_scenarios() ), array_keys( $expected ), $step );
			foreach ( $expected as $scenario => $screen ) {
				wpcom_migration_e2e_fake_switch( $scenario );
				wpcom_migration_e2e_fake_expect_screen( $screen, "$step: $scenario" );
			}
			break;

		case 'routes-disabled':
			// The plugin remembers the switch until the scenario changes.
			foreach ( array( 'routes_disabled', 'routes_missing' ) as $scenario ) {
				wpcom_migration_e2e_fake_switch( $scenario );
				wpcom_migration_e2e_fake_expect_screen( 'set_up', "$step: $scenario" );
				wpcom_migration_e2e_expect_equals( false, Migration_Start::is_offered_by_wpcom(), "$step: $scenario" );
				wpcom_migration_e2e_fake_switch( 'none' );
				wpcom_migration_e2e_expect_equals( true, Migration_Start::is_offered_by_wpcom(), "$step: $scenario" );
				wpcom_migration_e2e_fake_expect_screen( 'start', "$step: $scenario" );
			}
			break;

		case 'refused':
			wpcom_migration_e2e_fake_switch( 'preview_site_limit_reached' );
			wpcom_migration_e2e_fake_expect_screen( 'start', $step );
			wpcom_migration_e2e_expect_equals(
				array(
					'result' => 'refused',
					'code'   => 'preview_site_limit_reached',
				),
				Migration_Start::attempt( 'start' ),
				$step
			);
			break;

		case 'retry-spent':
			wpcom_migration_e2e_fake_switch( 'failed_retry_spent' );
			wpcom_migration_e2e_fake_expect_screen( 'attention', $step );
			wpcom_migration_e2e_expect_equals( true, Migration_Start::can_retry(), $step );
			wpcom_migration_e2e_expect_equals(
				array(
					'result' => 'refused',
					'code'   => Migration_Start::RETRY_UNAVAILABLE_CODE,
				),
				Migration_Start::attempt( 'retry' ),
				$step
			);
			wpcom_migration_e2e_expect_equals( false, Migration_Start::can_retry(), $step );
			break;

		case 'retry-refails':
			// The failure in the plugin's own words, never WordPress.com's.
			wpcom_migration_e2e_fake_switch( 'failed_retry_refails' );
			$view = wpcom_migration_e2e_fake_expect_screen( 'attention', $step );
			wpcom_migration_e2e_expect_equals( 'WordPress.com couldn\'t finish the migration. Error code: fake_copy_failed.', $view['error'], $step );
			wpcom_migration_e2e_expect_equals( array( 'WordPress.com found a problem. Code: fake_large_table.' ), $view['findings'], $step );
			wpcom_migration_e2e_expect_equals( true, $view['can_retry'], $step );

			// Try again runs, and the status then reports a newer failure: it
			// shows at once, not the started screen.
			wpcom_migration_e2e_expect_equals( 'started', Migration_Start::attempt( 'retry' )['result'], $step );
			wpcom_migration_e2e_fake_expect_screen( 'attention', $step );
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_started(), $step );
			break;

		case 'flow':
			wpcom_migration_e2e_fake_switch( 'flow' );
			wpcom_migration_e2e_fake_expect_screen( 'start', $step );
			wpcom_migration_e2e_expect_equals( 'started', Migration_Start::attempt( 'start' )['result'], $step );
			$view = wpcom_migration_e2e_fake_expect_screen( 'progress', $step );
			wpcom_migration_e2e_expect_equals( 'creating_site', $view['state'], $step );

			// Later in the run: copying, then completed with a live preview.
			update_option( WPCOM_MIGRATION_FAKE_STARTED_OPTION, time() - 40, false );
			Migration_Status::forget();
			$status = Migration_Status::current();
			wpcom_migration_e2e_expect_equals( array( 'running', 3 ), array( $status['state'], $status['progress']['step'] ), $step );
			// The plugin's own step, and not WordPress.com's message.
			$view = wpcom_migration_e2e_fake_expect_screen( 'progress', $step );
			wpcom_migration_e2e_expect_equals( array( 3, 'Copying your site' ), array( $view['step'], $view['steps'][2] ), $step );
			wpcom_migration_e2e_expect_not_contains( wpcom_migration_e2e_render_start_screen(), 'Copying your files and database', $step );
			update_option( WPCOM_MIGRATION_FAKE_STARTED_OPTION, time() - 100, false );
			Migration_Status::forget();
			wpcom_migration_e2e_fake_expect_screen( 'preview', $step );

			// Switching scenario forgets the start.
			wpcom_migration_e2e_fake_switch( 'none' );
			wpcom_migration_e2e_expect_equals( false, get_option( Migration_Start::STARTED_OPTION ), $step );
			wpcom_migration_e2e_expect_equals( false, get_option( WPCOM_MIGRATION_FAKE_STARTED_OPTION ), $step );
			wpcom_migration_e2e_expect_equals( false, get_transient( Migration_Status::transient() ), $step );
			wpcom_migration_e2e_fake_expect_screen( 'start', $step );
			break;

		case 'completed-and-clock':
			// Migrate answered with a completed migration shows it, never a start.
			wpcom_migration_e2e_fake_switch( 'start_completed' );
			wpcom_migration_e2e_expect_equals( Migration_Start::COMPLETED_RESULT, Migration_Start::attempt( 'start' )['result'], $step );
			wpcom_migration_e2e_fake_expect_screen( 'preview', $step );
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_started(), $step );

			// A wrong clock, on Migrate and on every request.
			wpcom_migration_e2e_fake_switch( 'start_clock_wrong' );
			wpcom_migration_e2e_expect_equals( Migration_Start::CLOCK_CODE, Migration_Start::attempt( 'start' )['code'], $step );
			wpcom_migration_e2e_fake_switch( 'clock_wrong' );
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), 'This site&#39;s clock is wrong', $step );
			wpcom_migration_e2e_fake_switch( 'none' );
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_clock_wrong(), $step );
			break;

		default:
			throw new RuntimeException( "Unknown step '$step'." );
	}
}

/**
 * Switches scenario as WP-CLI would, through the option.
 *
 * @param string $scenario The scenario.
 */
function wpcom_migration_e2e_fake_switch( $scenario ) {
	update_option( WPCOM_MIGRATION_FAKE_OPTION, $scenario, false );
	wpcom_migration_e2e_expect_equals( $scenario, wpcom_migration_fake_scenario(), "switch to $scenario" );
}

/**
 * Fails unless the screen and the status route show a screen.
 *
 * @param string $screen The screen.
 * @param string $step   Step name, for the message.
 * @return array The route's view.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_fake_expect_screen( $screen, $step ) {
	wpcom_migration_e2e_reset_scripts();
	wpcom_migration_e2e_render_start_screen();
	$view = Migration_Status::rest_status()->get_data();
	wpcom_migration_e2e_expect_equals( $screen, $view['screen'], $step );
	return $view;
}
