<?php
/**
 * E2E steps for WordPress.com switching its start off: a 503 with
 * migration_plugin_routes_disabled on the status or the start. The plugin
 * then shows the screens it shows with the start off, for a while, and asks
 * nothing more until then. One step per runPHP call. Reuses the start,
 * browser-drawn screen and "Connect and migrate" steps' helpers.
 *
 * @package wpcom-migration
 */

use Automattic\WPCOM_Migration\Connect_Page;
use Automattic\WPCOM_Migration\Connection;
use Automattic\WPCOM_Migration\Continue_Url;
use Automattic\WPCOM_Migration\Migration_Screen;
use Automattic\WPCOM_Migration\Migration_Start;
use Automattic\WPCOM_Migration\Migration_Status;
use Automattic\WPCOM_Migration\Start_After_Connect;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use Automattic\WPCOM_Migration\Reprint\Screen_State;

require_once __DIR__ . '/connect-start-steps.php';

// The set_up screen's sentence, and the Migrate form's action field.
const WPCOM_MIGRATION_E2E_KS_SET_UP  = 'set up your new site on WordPress.com first';
const WPCOM_MIGRATION_E2E_KS_MIGRATE = 'value="' . Migration_Start::START_ACTION . '"';
const WPCOM_MIGRATION_E2E_KS_NOTICE  = 'Starting a migration from here isn\'t available right now. You can still migrate on WordPress.com.';

/**
 * Runs one step.
 *
 * @param string $step Step name.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_kill_switch_step( $step ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';

	wp_set_current_user( 1 );
	wpcom_migration_e2e_ks_start_on();

	switch ( $step ) {
		case 'equivalent':
			wpcom_migration_e2e_ks_expect_equivalent( $step );
			break;

		case 'status-off':
			// The 503 on the status: the start-off screen, drawn by the
			// server, and the answer recorded for the site.
			wpcom_migration_e2e_ks_forget();
			wpcom_migration_e2e_ks_status_off();
			$page = wpcom_migration_e2e_ks_load();
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );
			wpcom_migration_e2e_ks_expect_start_off( $page, $step );
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_offered_by_wpcom(), $step );
			$age = time() - Migration_Start::routes_disabled_at();
			if ( $age < 0 || $age > 10 ) {
				throw new RuntimeException( "Step '$step': the record should be from now, is $age seconds old." );
			}

			// The status route answers the same screen, known, so a script
			// still open reloads into it.
			$view = wpcom_migration_e2e_status_route( true )->get_data();
			wpcom_migration_e2e_expect_equals( array( 'set_up', true, false, false ), array( $view['screen'], $view['known'], $view['poll'], $view['can_start'] ), $step );
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );
			break;

		case 'status-off-held':
			// Within the period: no status request, from this user, the
			// status route, a start or another administrator.
			wpcom_migration_e2e_status( null );
			$page = wpcom_migration_e2e_ks_load();
			wpcom_migration_e2e_ks_expect_start_off( $page, $step );
			wpcom_migration_e2e_expect_equals( 'set_up', wpcom_migration_e2e_status_route( true )->get_data()['screen'], $step );
			wpcom_migration_e2e_expect_equals(
				array(
					'result' => Migration_Start::UNAVAILABLE_RESULT,
					'code'   => '',
				),
				Migration_Start::attempt( 'start' ),
				$step
			);
			wpcom_migration_e2e_second_admin();
			wpcom_migration_e2e_ks_expect_start_off( wpcom_migration_e2e_ks_load(), $step );
			wp_set_current_user( 1 );
			wpcom_migration_e2e_expect_requests( 'status', 0, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );

			// Connecting doesn't clear it: the switch is WordPress.com's.
			do_action( 'jetpack_user_authorized' );
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_offered_by_wpcom(), $step );
			break;

		case 'status-off-expired':
			// Once the record runs out, the next load asks again.
			wpcom_migration_e2e_ks_expire();
			wpcom_migration_e2e_status( null );
			$page = wpcom_migration_e2e_ks_load();
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );
			wpcom_migration_e2e_expect_equals( true, Migration_Start::is_offered_by_wpcom(), $step );
			wpcom_migration_e2e_expect_equals( 'start', $page['view']['screen'], $step );
			wpcom_migration_e2e_expect_contains( $page['html'], WPCOM_MIGRATION_E2E_KS_MIGRATE, $step );
			wpcom_migration_e2e_expect_equals( true, wp_script_is( Migration_Screen::SCRIPT_HANDLE, 'enqueued' ), $step );
			break;

		case 'other-admin-page':
			// Another admin page asks WordPress.com nothing, record or not.
			wpcom_migration_e2e_ks_forget();
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_reset_requests();
			$GLOBALS['hook_suffix'] = 'index.php';
			$_GET                   = array();
			do_action( 'admin_menu' );
			do_action( 'admin_init' );
			do_action( 'admin_enqueue_scripts', 'index.php' );
			ob_start();
			do_action( 'admin_notices' );
			ob_end_clean();
			wpcom_migration_e2e_expect_equals( true, is_admin(), $step );
			foreach ( array( 'status', 'destination', 'start' ) as $endpoint ) {
				wpcom_migration_e2e_expect_requests( $endpoint, 0, $step );
			}
			break;

		case 'missing-route':
			// A route WordPress.com doesn't have yet is its start switched
			// off too: a 404 with rest_no_route, or with no body.
			foreach ( array( wpcom_migration_e2e_ks_error( Migration_Start::NO_ROUTE_CODE, 404 ), '' ) as $body ) {
				wpcom_migration_e2e_ks_forget();
				wpcom_migration_e2e_status( $body, 404 );
				$page = wpcom_migration_e2e_ks_load();
				wpcom_migration_e2e_expect_requests( 'status', 1, $step );
				wpcom_migration_e2e_ks_expect_start_off( $page, $step );
				wpcom_migration_e2e_expect_equals( false, Migration_Start::is_offered_by_wpcom(), $step );
			}

			// The same on the start, with no notice.
			foreach ( array( wpcom_migration_e2e_ks_error( Migration_Start::NO_ROUTE_CODE, 404 ), null ) as $body ) {
				wpcom_migration_e2e_ks_forget();
				wpcom_migration_e2e_status( null );
				wpcom_migration_e2e_destination( null );
				update_option( 'wpcom_migration_e2e_start_status', 404 );
				update_option( 'wpcom_migration_e2e_start_response', null === $body ? '' : wp_json_encode( $body ) );
				$data = wpcom_migration_e2e_expect_start_answer( Migration_Start::UNAVAILABLE_RESULT, '', $step );
				wpcom_migration_e2e_expect_equals( array( WPCOM_MIGRATION_E2E_KS_NOTICE, 'set_up' ), array( $data['message'], $data['status']['screen'] ), $step );
				wpcom_migration_e2e_expect_requests( 'start', 1, $step );
				wpcom_migration_e2e_expect_equals( false, Migration_Start::is_offered_by_wpcom(), $step );
			}
			delete_option( 'wpcom_migration_e2e_start_status' );
			delete_option( 'wpcom_migration_e2e_start_response' );
			break;

		case 'not-the-switch':
			// Only a 503 with the code, or a 404 for a missing route, is the
			// switch: not a timeout, another 503, the code with another
			// status, another 404, or a 401 for a bad signature.
			$answers = array(
				array( 'fail', 200 ),
				array( wpcom_migration_e2e_ks_error( 'internal_server_error', 503 ), 503 ),
				array( wpcom_migration_e2e_ks_error( Migration_Start::ROUTES_DISABLED_CODE, 500 ), 500 ),
				array( wpcom_migration_e2e_ks_error( 'rest_post_invalid_id', 404 ), 404 ),
				array( wpcom_migration_e2e_ks_error( 'rest_forbidden', 401 ), 401 ),
				array( '', 401 ),
			);
			foreach ( $answers as $answer ) {
				wpcom_migration_e2e_ks_forget();
				wpcom_migration_e2e_status( $answer[0], $answer[1] );
				wpcom_migration_e2e_ks_load();
				wpcom_migration_e2e_expect_requests( 'status', 1, $step );
				wpcom_migration_e2e_expect_equals( true, Migration_Start::is_offered_by_wpcom(), $step );
			}

			// A timed-out start isn't the switch either.
			wpcom_migration_e2e_status( null );
			delete_option( 'wpcom_migration_e2e_start_status' );
			update_option( 'wpcom_migration_e2e_start_response', 'fail' );
			wpcom_migration_e2e_expect_equals( 'failed', Migration_Start::attempt( 'start' )['result'], $step );
			delete_option( 'wpcom_migration_e2e_start_response' );
			wpcom_migration_e2e_expect_equals( true, Migration_Start::is_offered_by_wpcom(), $step );

			// Nor a start refused with a 401 or another 404.
			foreach ( array( array( 401, 'rest_forbidden' ), array( 404, 'rest_post_invalid_id' ) ) as $answer ) {
				wpcom_migration_e2e_status( null );
				wpcom_migration_e2e_answer( $answer[0], wpcom_migration_e2e_ks_error( $answer[1], $answer[0] ) );
				wpcom_migration_e2e_expect_equals( $answer[1], Migration_Start::attempt( 'start' )['code'], $step );
				wpcom_migration_e2e_expect_equals( true, Migration_Start::is_offered_by_wpcom(), $step );
			}
			delete_option( 'wpcom_migration_e2e_start_status' );
			delete_option( 'wpcom_migration_e2e_start_response' );
			break;

		case 'start-off-route':
			// The 503 on the start, through the route: no notice, the
			// start-off screen, and the switch recorded.
			wpcom_migration_e2e_ks_forget();
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_ks_start_off();
			$data = wpcom_migration_e2e_expect_start_answer( Migration_Start::UNAVAILABLE_RESULT, '', $step );
			wpcom_migration_e2e_expect_equals( array( WPCOM_MIGRATION_E2E_KS_NOTICE, 'info', array() ), array( $data['message'], $data['type'], $data['actions'] ), $step );
			wpcom_migration_e2e_expect_equals( array( 'set_up', true, false ), array( $data['status']['screen'], $data['status']['known'], $data['status']['can_start'] ), $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_offered_by_wpcom(), $step );
			wpcom_migration_e2e_expect_not_started( $step );

			// Pressed again, from a page loaded before: nothing is asked.
			wpcom_migration_e2e_expect_start_answer( Migration_Start::UNAVAILABLE_RESULT, '', $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_requests( 'status', 0, $step );
			break;

		case 'start-off-form':
			wpcom_migration_e2e_ks_forget();
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_ks_start_off();
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'start-off-form-check':
			// Back to the start-off screen, saying why in one neutral notice.
			wpcom_migration_e2e_expect_redirect( Migration_Start::UNAVAILABLE_RESULT, '', $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_offered_by_wpcom(), $step );
			wpcom_migration_e2e_expect_not_started( $step );
			$_GET = array( Migration_Start::NOTICE_QUERY_ARG => Migration_Start::UNAVAILABLE_RESULT );
			$page = wpcom_migration_e2e_ks_load();
			wpcom_migration_e2e_ks_expect_start_off( $page, $step );
			wpcom_migration_e2e_expect_contains( $page['html'], '<div class="notice notice-info inline is-dismissible"><p>' . wp_kses_post( esc_html( WPCOM_MIGRATION_E2E_KS_NOTICE ) ) . '</p></div>', $step );
			wpcom_migration_e2e_expect_equals( 1, substr_count( $page['html'], 'class="notice' ), $step );
			break;

		case 'timeouts-unknown':
			// Before WordPress.com has answered a status, its requests keep
			// to short waits, and a failed status is kept for the site.
			wpcom_migration_e2e_ks_reset();
			wpcom_migration_e2e_status( 'fail' );
			wpcom_migration_e2e_destination( 'fail' );
			$page = wpcom_migration_e2e_ks_load_next();
			wpcom_migration_e2e_expect_equals( array( 1, 1 ), array( $page['requests']['status'], $page['requests']['destination'] ), $step );
			wpcom_migration_e2e_ks_expect_timeouts( Migration_Status::SHORT_TIMEOUT, Continue_Url::TIMEOUT, $step );
			wpcom_migration_e2e_ks_expect_ttl( Continue_Url::transient(), Continue_Url::RETRY_AFTER, $step );
			wpcom_migration_e2e_ks_expect_ttl( Migration_Status::FAILED_TRANSIENT, Migration_Status::FAILED_TTL, $step );
			wpcom_migration_e2e_expect_equals( true, Migration_Start::is_offered_by_wpcom(), $step );

			// The next loads, by this user or another, ask nothing.
			update_option( 'wpcom_migration_e2e_status_response', '{"state":"none","poll_after":null}' );
			wpcom_migration_e2e_expect_equals( 0, wpcom_migration_e2e_ks_load_next()['requests']['status'], $step );
			wpcom_migration_e2e_second_admin();
			wpcom_migration_e2e_expect_equals( 0, wpcom_migration_e2e_ks_load_next()['requests']['status'], $step );
			wp_set_current_user( 1 );

			// Once it runs out, the next load asks again.
			update_option( '_transient_timeout_' . Migration_Status::FAILED_TRANSIENT, time() - 1, false );
			wpcom_migration_e2e_expect_equals( 1, wpcom_migration_e2e_ks_load_next()['requests']['status'], $step );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_destination( null );
			break;

		case 'timeouts-confirmed':
			// Once WordPress.com answers a status, it's worth waiting longer.
			wpcom_migration_e2e_ks_reset();
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_destination( 'fail' );
			wpcom_migration_e2e_ks_load_next();
			wpcom_migration_e2e_ks_expect_ttl( Migration_Start::OFFERED_TRANSIENT, Migration_Start::OFFERED_TTL, $step );
			wpcom_migration_e2e_ks_expect_timeouts( Migration_Status::SHORT_TIMEOUT, Continue_Url::START_TIMEOUT, $step );
			wpcom_migration_e2e_ks_expect_ttl( Continue_Url::transient(), Continue_Url::START_RETRY_AFTER, $step );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_ks_load_next();
			wpcom_migration_e2e_ks_expect_timeouts( Migration_Status::TIMEOUT, Continue_Url::START_TIMEOUT, $step );
			wpcom_migration_e2e_destination( null );
			break;

		case 'timeouts-off':
			// With the switch recorded: no status, and the start-off waits.
			wpcom_migration_e2e_ks_reset();
			Migration_Start::note_offered();
			wpcom_migration_e2e_ks_record();
			wpcom_migration_e2e_destination( 'fail' );
			$page = wpcom_migration_e2e_ks_load_next();
			wpcom_migration_e2e_expect_equals( array( 0, 1 ), array( $page['requests']['status'], $page['requests']['destination'] ), $step );
			wpcom_migration_e2e_expect_equals( false, get_transient( Migration_Start::OFFERED_TRANSIENT ), $step );
			wpcom_migration_e2e_expect_equals( Continue_Url::TIMEOUT, get_option( 'wpcom_migration_e2e_destination_last' )['timeout'], $step );
			wpcom_migration_e2e_ks_expect_ttl( Continue_Url::transient(), Continue_Url::RETRY_AFTER, $step );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_ks_reset();
			break;

		case 'stale-status':
			// A status stored before the switch was recorded isn't trusted
			// once the record runs out; one stored after it is.
			$cases = array(
				'before' => array( time() - Migration_Start::ROUTES_DISABLED_TTL - 100, 1 ),
				'after'  => array( time() - 10, 0 ),
			);
			foreach ( $cases as $name => $case ) {
				wpcom_migration_e2e_ks_reset();
				wpcom_migration_e2e_status( null );
				set_transient(
					Migration_Status::transient(),
					array(
						'status'     => wpcom_migration_e2e_ks_none_status(),
						'fetched_at' => $case[0],
					),
					HOUR_IN_SECONDS
				);
				update_option( Migration_Start::ROUTES_DISABLED_OPTION, time() - Migration_Start::ROUTES_DISABLED_TTL - 20, false );
				wpcom_migration_e2e_expect_equals( true, Migration_Start::is_offered_by_wpcom(), "$step: $name" );
				wpcom_migration_e2e_expect_equals( $case[1], wpcom_migration_e2e_ks_load_next()['requests']['status'], "$step: $name" );
			}
			wpcom_migration_e2e_ks_reset();
			break;

		case 'started-then-off':
			// WordPress.com switched its start off after this user started:
			// the screen leads on to the migration, never to set up another.
			wpcom_migration_e2e_ks_reset();
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_ks_record();
			$page = wpcom_migration_e2e_ks_load();
			wpcom_migration_e2e_expect_equals( array( 'continue', false ), array( $page['view']['screen'], $page['view']['started'] ), $step );
			wpcom_migration_e2e_expect_contains( $page['html'], 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $page['html'], 'href="' . Connect_Page::SITES_URL . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $page['html'], WPCOM_MIGRATION_E2E_KS_SET_UP, $step );
			wpcom_migration_e2e_expect_not_contains( $page['html'], WPCOM_MIGRATION_E2E_KS_MIGRATE, $step );
			Migration_Start::forget();
			wpcom_migration_e2e_ks_reset();
			break;

		case 'connect-start-hidden':
			// An administrator who isn't connected gets "Connect and
			// migrate" until any user's request records the switch.
			wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
			wpcom_migration_e2e_ks_forget();
			wpcom_migration_e2e_reset_requests();
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_ks_load()['html'], WPCOM_MIGRATION_E2E_CONNECT_START_FORM, $step );
			wpcom_migration_e2e_ks_record();
			$page = wpcom_migration_e2e_ks_load();
			wpcom_migration_e2e_expect_plain_connect( $page['html'], $step );
			wpcom_migration_e2e_expect_contains( $page['html'], 'then start the migration on WordPress.com', $step );
			wpcom_migration_e2e_expect_equals( false, $page['view']['connect_start'], $step );
			foreach ( array( 'status', 'destination', 'start' ) as $endpoint ) {
				wpcom_migration_e2e_expect_requests( $endpoint, 0, $step );
			}
			break;

		case 'connect-start-press-off':
			// A "Connect and migrate" form from a page loaded before the
			// switch was recorded asks for no start.
			$user_id = wpcom_migration_e2e_unconnected_admin();
			wp_set_current_user( $user_id );
			wpcom_migration_e2e_unplug( $user_id );
			wpcom_migration_e2e_ks_record();
			update_user_option( $user_id, Start_After_Connect::USER_OPTION, time() );
			wpcom_migration_e2e_press(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'connect-start-press-off-check':
			wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
			wpcom_migration_e2e_expect_no_request( $step );
			break;

		case 'connect-then-off':
			// Pressed "Connect and migrate" while the switch was unknown, and
			// back connected to a 503 on the status: the request is spent, and
			// the start-off screen shows, with no error and no start.
			$user_id = wpcom_migration_e2e_unconnected_admin();
			wp_set_current_user( $user_id );
			wpcom_migration_e2e_ks_forget();
			wpcom_migration_e2e_ks_status_off();
			wpcom_migration_e2e_back_connected( $user_id, time() );
			wpcom_migration_e2e_expect_equals( false, get_option( 'wpcom_migration_e2e_last_redirect' ), $step );
			// Before any status is known, the return keeps to the short wait.
			wpcom_migration_e2e_expect_equals( Continue_Url::TIMEOUT, get_option( 'wpcom_migration_e2e_destination_last' )['timeout'], $step );
			wpcom_migration_e2e_expect_no_request( $step );
			$page = wpcom_migration_e2e_ks_load();
			wpcom_migration_e2e_ks_expect_start_off( $page, $step );
			wpcom_migration_e2e_expect_equals( false, $page['view']['start_after_connect'], $step );
			wpcom_migration_e2e_expect_not_contains( $page['html'], 'class="notice', $step );
			wpcom_migration_e2e_expect_not_contains( $page['html'], 'Connect and migrate', $step );
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_offered_by_wpcom(), $step );
			wpcom_migration_e2e_unplug( $user_id );
			break;

		case 'disconnect-keeps':
			// Disconnecting doesn't clear it either. Last: it disconnects.
			wpcom_migration_e2e_ks_record();
			add_filter( 'jetpack_connection_disconnect_site_wpcom', '__return_false' );
			Connection::disconnect();
			wpcom_migration_e2e_expect_equals( false, Connection::is_site_connected(), $step );
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_offered_by_wpcom(), $step );
			break;

		default:
			throw new RuntimeException( "Unknown step: $step" );
	}
}

/**
 * Leaves the start on as a site owner gets it: by default.
 *
 * @throws RuntimeException When it isn't on by default.
 */
function wpcom_migration_e2e_ks_start_on() {
	if ( ! Migration_Start::is_enabled() ) {
		throw new RuntimeException( 'The start should be on by default.' );
	}
}

/**
 * Deletes the record of WordPress.com's switch.
 */
function wpcom_migration_e2e_ks_forget() {
	delete_option( Migration_Start::ROUTES_DISABLED_OPTION );
}

/**
 * Deletes every record of what WordPress.com answered: the switch, the
 * start offered, a failed status, and the current user's answers.
 */
function wpcom_migration_e2e_ks_reset() {
	wpcom_migration_e2e_ks_forget();
	delete_transient( Migration_Start::OFFERED_TRANSIENT );
	delete_transient( Migration_Status::FAILED_TRANSIENT );
	delete_transient( Migration_Status::transient() );
	Continue_Url::forget();
}

/**
 * Records WordPress.com's switch, as a 503 would.
 */
function wpcom_migration_e2e_ks_record() {
	Migration_Start::note_routes_disabled( 503, Migration_Start::ROUTES_DISABLED_CODE );
}

/**
 * Makes the record run out, as it would after ROUTES_DISABLED_TTL.
 */
function wpcom_migration_e2e_ks_expire() {
	update_option( Migration_Start::ROUTES_DISABLED_OPTION, time() - Migration_Start::ROUTES_DISABLED_TTL - 1, false );
}

/**
 * Loads the screen as the next request would: what this request looked up
 * is gone, and what the plugin stored stays.
 *
 * @return array As wpcom_migration_e2e_ks_load() returns it.
 */
function wpcom_migration_e2e_ks_load_next() {
	$memos = array(
		array( Migration_Status::class, 'statuses', array() ),
		array( Migration_Status::class, 'mismatches', array() ),
		array( Continue_Url::class, 'destination', false ),
		array( Continue_Url::class, 'unmatched', false ),
	);
	foreach ( $memos as $memo ) {
		$property = new ReflectionProperty( $memo[0], $memo[1] );
		$property->setAccessible( true );
		$property->setValue( null, $memo[2] );
	}
	return wpcom_migration_e2e_ks_load( false );
}

/**
 * Fails unless the last status and destination requests had these timeouts.
 *
 * @param int    $status      The status's timeout.
 * @param int    $destination The destination's timeout.
 * @param string $step        Step name, for the message.
 */
function wpcom_migration_e2e_ks_expect_timeouts( $status, $destination, $step ) {
	wpcom_migration_e2e_expect_equals(
		array( $status, $destination ),
		array( get_option( 'wpcom_migration_e2e_status_last' )['timeout'], get_option( 'wpcom_migration_e2e_destination_last' )['timeout'] ),
		"$step: timeouts"
	);
}

/**
 * Fails unless a transient was just set to last about a number of seconds.
 *
 * @param string $name The transient.
 * @param int    $ttl  The seconds.
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_ks_expect_ttl( $name, $ttl, $step ) {
	$left = (int) get_option( '_transient_timeout_' . $name ) - time();
	if ( $left > $ttl || $left < $ttl - 10 ) {
		throw new RuntimeException( "Step '$step': $name should last $ttl seconds, has $left left." );
	}
}

/**
 * A stored status reporting no migration.
 *
 * @return array
 */
function wpcom_migration_e2e_ks_none_status() {
	return array(
		'state'             => 'none',
		'assisted'          => false,
		'progress'          => null,
		'error_code'        => null,
		'finding_codes'     => array(),
		'connection_failed' => false,
		'started_at'        => null,
		'manage_url'        => '',
		'blog_id'           => null,
		'preview'           => null,
		'domain'            => null,
		'poll_after'        => null,
	);
}

/**
 * A WordPress REST error body.
 *
 * @param string $code The error code.
 * @param int    $http The HTTP status.
 * @return array
 */
function wpcom_migration_e2e_ks_error( $code, $http ) {
	return array(
		'code'    => $code,
		'message' => 'Faked error.',
		'data'    => array( 'status' => $http ),
	);
}

/**
 * Sets the status endpoint to answer that WordPress.com's start is off.
 */
function wpcom_migration_e2e_ks_status_off() {
	wpcom_migration_e2e_status( wpcom_migration_e2e_ks_error( Migration_Start::ROUTES_DISABLED_CODE, 503 ), 503 );
}

/**
 * Sets the start endpoint to answer that WordPress.com's start is off.
 */
function wpcom_migration_e2e_ks_start_off() {
	wpcom_migration_e2e_answer( 503, wpcom_migration_e2e_ks_error( Migration_Start::ROUTES_DISABLED_CODE, 503 ) );
}

/**
 * Loads the screen as wp-admin does in one request: enqueues, then renders.
 * Resets the request counts, and by default asks WordPress.com afresh.
 *
 * @param bool $afresh Whether to forget the stored answers first.
 * @return array { html, view, scripts, styles, preload, requests }.
 */
function wpcom_migration_e2e_ks_load( $afresh = true ) {
	if ( $afresh ) {
		Migration_Status::forget();
		Continue_Url::forget();
	}
	wpcom_migration_e2e_reset_requests();
	wpcom_migration_e2e_reset_scripts();
	wpcom_migration_e2e_enqueue_screen();
	$html = wpcom_migration_e2e_render_connect_page();

	return array(
		'html'     => $html,
		'view'     => Screen_State::current(),
		'scripts'  => array_values( wp_scripts()->queue ),
		'styles'   => array_values( wp_styles()->queue ),
		'preload'  => implode( "\n", (array) wp_scripts()->get_data( 'wp-api-fetch', 'after' ) ),
		'requests' => array(
			'status'      => (int) get_option( 'wpcom_migration_e2e_status_requests' ),
			'destination' => (int) get_option( 'wpcom_migration_e2e_destination_requests' ),
			'start'       => (int) get_option( 'wpcom_migration_e2e_start_requests' ),
		),
	);
}

/**
 * Fails unless a load is the set_up screen as the start-off one: drawn by
 * the server, with no script, Migrate or line to reload.
 *
 * @param array  $page A load, from wpcom_migration_e2e_ks_load().
 * @param string $step Step name, for the message.
 */
function wpcom_migration_e2e_ks_expect_start_off( array $page, $step ) {
	wpcom_migration_e2e_expect_equals( array( 'set_up', false, false ), array( $page['view']['screen'], $page['view']['poll'], $page['view']['can_start'] ), $step );
	wpcom_migration_e2e_expect_contains( $page['html'], WPCOM_MIGRATION_E2E_KS_SET_UP, $step );
	wpcom_migration_e2e_expect_not_contains( $page['html'], WPCOM_MIGRATION_E2E_KS_MIGRATE, $step );
	wpcom_migration_e2e_expect_not_contains( $page['html'], WPCOM_MIGRATION_E2E_CONTAINER, $step );
	wpcom_migration_e2e_expect_not_contains( $page['html'], WPCOM_MIGRATION_E2E_RELOAD, $step );
	wpcom_migration_e2e_expect_equals( array(), $page['scripts'], $step );
	wpcom_migration_e2e_expect_not_contains( $page['preload'], 'createPreloadingMiddleware', $step );
}

/**
 * Fails unless, for each screen before a migration, the page with the start
 * on and WordPress.com's start switched off is the page with the start off:
 * the same markup, scripts, styles and requests, apart from the one status
 * request that learns of the switch.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When they differ.
 */
function wpcom_migration_e2e_ks_expect_equivalent( $step ) {
	$cases = array(
		'set_up'           => '__return_null',
		'continue-matched' => static function () {
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_MATCHED );
		},
		'continue-key'     => static function () {
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
		},
		'connect'          => static function () {
			wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
		},
		'key_added'        => static function () {
			wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
		},
	);

	foreach ( $cases as $name => $setup ) {
		$pages = array();
		foreach ( array( 'off', 'switched-off', 'held' ) as $mode ) {
			wp_set_current_user( 1 );
			Exporter::discard_credentials();
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_ks_status_off();
			remove_all_filters( 'wpcom_migration_start_enabled' );
			if ( 'off' === $mode ) {
				add_filter( 'wpcom_migration_start_enabled', '__return_false' );
				wpcom_migration_e2e_ks_forget();
			} else {
				wpcom_migration_e2e_ks_start_on();
				if ( 'switched-off' === $mode ) {
					wpcom_migration_e2e_ks_forget();
				}
				// A user who isn't connected can't learn of the switch, so
				// these cases need another user's request to have recorded
				// it. Unknown, they get "Connect and migrate", by design.
				if ( in_array( $name, array( 'connect', 'key_added' ), true ) ) {
					wpcom_migration_e2e_ks_record();
				}
			}
			call_user_func( $setup );
			$pages[ $mode ] = wpcom_migration_e2e_ks_load();
		}

		$connected = ! in_array( $name, array( 'connect', 'key_added' ), true );
		wpcom_migration_e2e_expect_equals( 0, $pages['off']['requests']['status'], "$step: $name off" );
		wpcom_migration_e2e_expect_equals( $connected ? 1 : 0, $pages['switched-off']['requests']['status'], "$step: $name switched off" );
		wpcom_migration_e2e_expect_equals( 0, $pages['held']['requests']['status'], "$step: $name held" );
		foreach ( array( 'switched-off', 'held' ) as $mode ) {
			$pages[ $mode ]['requests']['status'] = 0;
			foreach ( array( 'html', 'scripts', 'styles', 'preload', 'requests' ) as $part ) {
				if ( $pages['off'][ $part ] !== $pages[ $mode ][ $part ] ) {
					throw new RuntimeException( "Step '$step': $name, $mode: the $part should be as with the start off.\nOff: " . wp_json_encode( $pages['off'][ $part ] ) . "\n$mode: " . wp_json_encode( $pages[ $mode ][ $part ] ) );
				}
			}
		}
	}

	wp_set_current_user( 1 );
	Exporter::discard_credentials();
	wpcom_migration_e2e_destination( null );
	wpcom_migration_e2e_status( null );
	wpcom_migration_e2e_ks_forget();
	remove_all_filters( 'wpcom_migration_start_enabled' );
	wpcom_migration_e2e_ks_start_on();
}
