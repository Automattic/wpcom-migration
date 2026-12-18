<?php
/**
 * E2E steps for "Connect and migrate": the button on the connect screen,
 * the request its form post records, and the start on the screen the user
 * comes back to, one step per runPHP call. Reuses the start and
 * browser-drawn screen steps' helpers.
 *
 * The user connecting is an administrator other than user 1, whose user
 * token a step plants or removes, as connecting and failing to would.
 * The browser starts the migration through the start route, so the steps
 * check the preload's start_after_connect and then call the route as the
 * script would.
 *
 * @package wpcom-migration
 */

use Automattic\WPCOM_Migration\Connect_Page;
use Automattic\WPCOM_Migration\Connection;
use Automattic\WPCOM_Migration\Migration_Screen;
use Automattic\WPCOM_Migration\Migration_Start;
use Automattic\WPCOM_Migration\Start_After_Connect;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use Automattic\WPCOM_Migration\Reprint\Screen_State;
use WordPress\Reprint\Server\Utils;

require_once __DIR__ . '/async-screen-steps.php';

// The connect screen's button and form action, with the start on.
const WPCOM_MIGRATION_E2E_CONNECT_START_FORM = 'value="' . Connect_Page::CONNECT_START_ACTION . '"';
const WPCOM_MIGRATION_E2E_PLAIN_CONNECT_FORM = 'value="' . Connect_Page::CONNECT_ACTION . '"';

/**
 * Runs one step.
 *
 * @param string $step Step name.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_connect_start_step( $step ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';

	$user_id = wpcom_migration_e2e_unconnected_admin();
	wp_set_current_user( $user_id );
	wpcom_migration_e2e_unplug( $user_id );

	switch ( $step ) {
		case 'render-off':
			// With the start off, the connect screen is as it was.
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_plain_connect( $html, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect this site to your WordPress.com account, then start the migration on WordPress.com.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'into a free preview site', $step );
			wpcom_migration_e2e_expect_equals( false, Screen_State::current()['connect_start'], $step );
			break;

		case 'render-on':
			wpcom_migration_e2e_reset_requests();
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_CONNECT_START_FORM, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect and migrate', $step );
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_PLAIN_CONNECT_FORM, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Connect to WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect this site to your WordPress.com account to set up your migration.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'then start the migration on WordPress.com', $step );
			// The key stays the quiet way round it.
			wpcom_migration_e2e_expect_contains( $html, 'Copy over the migration key instead.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Use Migration Key Instead', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			// Nothing is asked of WordPress.com before the user connects.
			foreach ( array( 'destination', 'status', 'start' ) as $endpoint ) {
				wpcom_migration_e2e_expect_requests( $endpoint, 0, $step );
			}
			break;

		case 'render-on-no-openssl':
			Utils::override_key_auth_required_for_tests( false );
			wpcom_migration_e2e_expect_plain_connect( wpcom_migration_e2e_render_start_screen(), $step );
			break;

		case 'render-on-no-certificate-checks':
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 1 );
			$html = wpcom_migration_e2e_render_start_screen();
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 0 );
			wpcom_migration_e2e_expect_plain_connect( $html, $step );
			break;

		case 'render-on-key-stored':
			// A pasted key keeps its screen, with the plain connect button.
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			$html = wpcom_migration_e2e_render_start_screen();
			Exporter::discard_public_key();
			wpcom_migration_e2e_expect_contains( $html, 'Migration key added.', $step );
			wpcom_migration_e2e_expect_plain_connect( $html, $step );
			break;

		case 'render-on-editor':
			wp_set_current_user( wpcom_migration_e2e_user( 'e2e-editor', 'editor' ) );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, 'Connect and migrate', $step );
			wpcom_migration_e2e_expect_not_contains( $html, Connect_Page::CONNECT_START_ACTION, $step );
			break;

		case 'press-get':
			// Only a form post records the request.
			wpcom_migration_e2e_press( 'GET' ); // Dies and exits.
			throw new RuntimeException( "Step '$step': the handler should die." );

		case 'press-bad-nonce':
			wpcom_migration_e2e_press( 'POST', 'not-a-nonce' ); // Dies and exits.
			throw new RuntimeException( "Step '$step': the handler should die." );

		case 'press-editor':
			wp_set_current_user( wpcom_migration_e2e_user( 'e2e-editor', 'editor' ) );
			wpcom_migration_e2e_press(); // Dies and exits.
			throw new RuntimeException( "Step '$step': the handler should die." );

		case 'assert-refused':
			if ( '1' !== get_option( 'wpcom_migration_e2e_died' ) ) {
				throw new RuntimeException( "Step '$step': the request should be refused." );
			}
			delete_option( 'wpcom_migration_e2e_died' );
			wpcom_migration_e2e_expect_no_request( $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'press-off':
			// With the start off, the post connects without asking for a start.
			wpcom_migration_e2e_press( 'POST', null, false ); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'press-no-openssl':
			Utils::override_key_auth_required_for_tests( false );
			wpcom_migration_e2e_press(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-connects-without-request':
			wpcom_migration_e2e_expect_sent_to_authorize( $step );
			wpcom_migration_e2e_expect_no_request( $step );
			break;

		case 'press':
			wpcom_migration_e2e_press(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-press':
			// Recorded for this user, and sent to WordPress.com to connect.
			// Nothing starts, nor is asked, yet.
			wpcom_migration_e2e_expect_sent_to_authorize( $step );
			$pressed = (int) get_user_option( Start_After_Connect::USER_OPTION );
			if ( $pressed < time() - 60 || $pressed > time() ) {
				throw new RuntimeException( "Step '$step': the request should be recorded with when it was made, got: $pressed" );
			}
			if ( false !== get_user_option( Start_After_Connect::USER_OPTION, 1 ) ) {
				throw new RuntimeException( "Step '$step': the request is the user's own." );
			}
			foreach ( array( 'destination', 'status', 'start' ) as $endpoint ) {
				wpcom_migration_e2e_expect_requests( $endpoint, 0, $step );
			}
			break;

		case 'plain-connect-forgets':
			// Pressing the plain connect button afterwards asks for no start.
			Start_After_Connect::remember();
			add_filter(
				'wp_redirect',
				function () {
					throw new RuntimeException( 'connect redirect' );
				}
			);
			wpcom_migration_e2e_post( Connect_Page::CONNECT_ACTION, array() );
			try {
				( new Connect_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' ) )->handle_connect();
			} catch ( RuntimeException $exception ) {
				if ( 'connect redirect' !== $exception->getMessage() ) {
					throw $exception;
				}
			}
			wpcom_migration_e2e_expect_no_request( $step );
			break;

		case 'press-connected':
			// Connected since the page loaded: back to the screen at once,
			// which then starts.
			wpcom_migration_e2e_plug( $user_id );
			wpcom_migration_e2e_press(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-press-connected':
			wpcom_migration_e2e_expect_equals( Connect_Page::return_url(), get_option( 'wpcom_migration_e2e_last_redirect' ), $step );
			if ( false === get_user_option( Start_After_Connect::USER_OPTION ) ) {
				throw new RuntimeException( "Step '$step': the request should be recorded." );
			}
			Start_After_Connect::forget();
			break;

		case 'status-route-starts-nothing':
			// Only the return consumes the request: not the status route, nor
			// a load of the screen without the return marker.
			Start_After_Connect::remember();
			wpcom_migration_e2e_plug( $user_id );
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			$data = wpcom_migration_e2e_status_route( true )->get_data();
			wpcom_migration_e2e_expect_equals( array( 'start', false ), array( $data['screen'], $data['start_after_connect'] ), $step );
			$view = wpcom_migration_e2e_load_screen( $step );
			wpcom_migration_e2e_expect_equals( array( 'start', false ), array( $view['screen'], $view['start_after_connect'] ), $step );
			if ( false === get_user_option( Start_After_Connect::USER_OPTION ) ) {
				throw new RuntimeException( "Step '$step': the request should stay for the return." );
			}
			Start_After_Connect::forget();
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'return-no-request':
			wpcom_migration_e2e_back_connected( $user_id, null );
			$view = wpcom_migration_e2e_load_screen( $step );
			wpcom_migration_e2e_expect_equals( array( 'start', false ), array( $view['screen'], $view['start_after_connect'] ), $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'return-expired':
			wpcom_migration_e2e_back_connected( $user_id, time() - Start_After_Connect::TTL - 1 );
			$view = wpcom_migration_e2e_load_screen( $step );
			wpcom_migration_e2e_expect_equals( array( 'start', false ), array( $view['screen'], $view['start_after_connect'] ), $step );
			wpcom_migration_e2e_expect_no_request( $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'return-not-connected':
			// Authorizing failed: the request is spent all the same.
			Start_After_Connect::remember();
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_return();
			wpcom_migration_e2e_expect_no_request( $step );
			$view = wpcom_migration_e2e_load_screen( $step );
			wpcom_migration_e2e_expect_equals( array( 'connect', false ), array( $view['screen'], $view['start_after_connect'] ), $step );
			break;

		case 'return-lookup-failed':
			// No answer from WordPress.com isn't "no site waiting": no start.
			wpcom_migration_e2e_back_connected( $user_id, time(), 'fail' );
			$view = wpcom_migration_e2e_load_screen( $step );
			wpcom_migration_e2e_expect_equals( array( 'continue', false ), array( $view['screen'], $view['start_after_connect'] ), $step );
			wpcom_migration_e2e_expect_no_request( $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'return-migration-exists':
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			wpcom_migration_e2e_back_connected( $user_id, time() );
			$view = wpcom_migration_e2e_load_screen( $step );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_expect_equals( array( 'progress', false ), array( $view['screen'], $view['start_after_connect'] ), $step );
			wpcom_migration_e2e_expect_no_request( $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'return-ready':
			// Set up into a live preview but not copying: its screen, no start.
			wpcom_migration_e2e_expect_return_shows( $user_id, wpcom_migration_e2e_ready( WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ), 'ready', $step );
			break;

		case 'return-failed':
			wpcom_migration_e2e_expect_return_shows( $user_id, wpcom_migration_e2e_failed( WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ), 'attention', $step );
			break;

		case 'return-assisted':
			wpcom_migration_e2e_expect_return_shows( $user_id, wpcom_migration_e2e_ready( WPCOM_MIGRATION_E2E_BLOG_ID_STARTED, array( 'assisted' => true ) ), 'assisted', $step );
			break;

		case 'retry-connected':
			// Connected, then sent back through WordPress.com's retry URL
			// rather than the return URL: no start follows.
			wpcom_migration_e2e_plug( $user_id );
			Start_After_Connect::remember();
			delete_option( 'wpcom_migration_e2e_last_redirect' );
			wpcom_migration_e2e_calypso_retry(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the retry should redirect." );

		case 'assert-retry-connected':
			wpcom_migration_e2e_expect_equals( Connect_Page::page_url(), get_option( 'wpcom_migration_e2e_last_redirect' ), $step );
			wpcom_migration_e2e_expect_no_request( $step );
			break;

		case 'authorize-error-forgets':
			// Authorizing failed on the site's side: the request goes too.
			Start_After_Connect::remember();
			do_action( 'jetpack_client_authorize_error', new WP_Error( 'e2e_denied', 'Denied.' ) );
			wpcom_migration_e2e_expect_no_request( $step );
			break;

		case 'return-destination-waiting':
			// A site set up on WordPress.com: the return goes there, as before.
			wpcom_migration_e2e_back_connected( $user_id, time(), WPCOM_MIGRATION_E2E_MATCHED ); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the return should redirect." );

		case 'assert-destination-waiting':
			wpcom_migration_e2e_expect_equals( 'https://my.wordpress.com/sites/example.wordpress.com', get_option( 'wpcom_migration_e2e_last_redirect' ), $step );
			wpcom_migration_e2e_expect_no_request( $step );
			// Its next load shows Continue, and starts nothing.
			wpcom_migration_e2e_plug( $user_id );
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_MATCHED );
			$view = wpcom_migration_e2e_load_screen( $step );
			wpcom_migration_e2e_expect_equals( array( 'continue', false ), array( $view['screen'], $view['start_after_connect'] ), $step );
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_destination( null );
			break;

		case 'return-start':
			// No site waiting: the screen starts at once, in the browser. The
			// page load itself starts nothing, and without the script the
			// Migrate button waits for a press.
			wpcom_migration_e2e_back_connected( $user_id, time() );
			$view = wpcom_migration_e2e_load_screen( $step );
			wpcom_migration_e2e_expect_equals( array( 'start', true ), array( $view['screen'], $view['start_after_connect'] ), $step );
			wpcom_migration_e2e_expect_no_request( $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			$preload = implode( "\n", (array) wp_scripts()->get_data( 'wp-api-fetch', 'after' ) );
			wpcom_migration_e2e_expect_contains( $preload, '"start_after_connect":true', $step );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );

			// The script calls the start route, which checks everything again.
			wpcom_migration_e2e_answer(
				201,
				array(
					'state' => 'creating_site',
					'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
				)
			);
			wpcom_migration_e2e_status( null );
			$data = wpcom_migration_e2e_expect_start_answer( 'started', '', $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_equals( array( 'started', false ), array( $data['status']['screen'], $data['status']['start_after_connect'] ), $step );
			break;

		case 'load-after-start':
			// The next load, even through the return marker again, starts
			// nothing: the request is spent and the start under way.
			wpcom_migration_e2e_back_connected( $user_id, null );
			$view = wpcom_migration_e2e_load_screen( $step );
			wpcom_migration_e2e_expect_equals( array( 'started', false ), array( $view['screen'], $view['start_after_connect'] ), $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			Migration_Start::forget_all();
			break;

		case 'disconnect-forgets':
			wpcom_migration_e2e_plug( $user_id );
			Start_After_Connect::remember();
			add_filter( 'jetpack_connection_disconnect_site_wpcom', '__return_false' );
			Connection::disconnect();
			wpcom_migration_e2e_expect_no_request( $step );
			break;

		case 'deactivation-forgets':
			// Last: leaving disconnects the site.
			Start_After_Connect::remember();
			wp_set_current_user( 1 );
			Start_After_Connect::remember();
			add_filter( 'jetpack_connection_disconnect_site_wpcom', '__return_false' );
			Connection::leave_site();
			foreach ( array( 1, $user_id ) as $id ) {
				if ( false !== get_user_option( Start_After_Connect::USER_OPTION, $id ) ) {
					throw new RuntimeException( "Step '$step': every user's request should go." );
				}
			}
			break;

		default:
			throw new RuntimeException( "Unknown step: $step" );
	}
}

/**
 * Gives a user the connection's user token, as connecting does.
 *
 * @param int $user_id The user.
 */
function wpcom_migration_e2e_plug( $user_id ) {
	wpcom_migration_e2e_user( get_userdata( $user_id )->user_login, 'administrator' );
}

/**
 * Takes a user's token away, as before they connect.
 *
 * @param int $user_id The user.
 */
function wpcom_migration_e2e_unplug( $user_id ) {
	$tokens = (array) Jetpack_Options::get_option( 'user_tokens' );
	unset( $tokens[ $user_id ] );
	Jetpack_Options::update_option( 'user_tokens', $tokens );
}

/**
 * Resets the mocked endpoints' request counts and the last redirect.
 */
function wpcom_migration_e2e_reset_requests() {
	delete_option( 'wpcom_migration_e2e_last_redirect' );
	delete_option( 'wpcom_migration_e2e_died' );
	foreach ( array( 'start', 'status', 'destination' ) as $endpoint ) {
		update_option( 'wpcom_migration_e2e_' . $endpoint . '_requests', 0 );
	}
}

/**
 * Posts "Connect and migrate" as the current user, keeping where it
 * redirected, or that it died, for the next step. The handler exits.
 *
 * @param string      $method POST, or GET to check it's refused.
 * @param string|null $nonce  The nonce to send, or null for a valid one.
 * @param bool        $on     Whether the start is on.
 */
function wpcom_migration_e2e_press( $method = 'POST', $nonce = null, $on = true ) {
	if ( $on ) {
		add_filter( 'wpcom_migration_start_enabled', '__return_true' );
	}
	wpcom_migration_e2e_reset_requests();

	add_filter(
		'wp_redirect',
		function ( $location ) {
			update_option( 'wpcom_migration_e2e_last_redirect', $location );
			return $location;
		}
	);
	add_filter(
		'wp_die_handler',
		function () {
			return function () {
				update_option( 'wpcom_migration_e2e_died', '1' );
				exit;
			};
		}
	);

	wpcom_migration_e2e_post( Connect_Page::CONNECT_START_ACTION, array() );
	if ( null !== $nonce ) {
		$_POST['_wpnonce']    = $nonce;
		$_REQUEST['_wpnonce'] = $nonce;
	}
	$_SERVER['REQUEST_METHOD'] = $method;
	( new Connect_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' ) )->handle_connect_start();
}

/**
 * Comes back from WordPress.com connected, with the start on, and runs the
 * return handler. A redirect lands in an option and the handler exits.
 *
 * @param int         $user_id     The user, now connected.
 * @param int|null    $pressed     When "Connect and migrate" was pressed, or
 *                                 null for never.
 * @param string|null $destination What the destination lookup answers; see
 *                                 wpcom_migration_e2e_destination().
 */
function wpcom_migration_e2e_back_connected( $user_id, $pressed, $destination = null ) {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );
	wpcom_migration_e2e_plug( $user_id );
	wpcom_migration_e2e_destination( $destination );
	wpcom_migration_e2e_reset_requests();

	Start_After_Connect::forget();
	if ( null !== $pressed ) {
		update_user_option( $user_id, Start_After_Connect::USER_OPTION, $pressed );
	}

	wpcom_migration_e2e_return();
}

/**
 * Enqueues the screen as wp-admin would in the same request, and returns
 * the screen the page shows. The preload is then in wp-api-fetch's data.
 *
 * @param string $step Step name, for the message.
 * @return array Screen_State::current().
 * @throws RuntimeException When the script wouldn't draw a connected screen.
 */
function wpcom_migration_e2e_load_screen( $step ) {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );
	wpcom_migration_e2e_reset_scripts();
	wpcom_migration_e2e_enqueue_screen();
	if ( Connection::is_user_connected() && ! wp_script_is( Migration_Screen::SCRIPT_HANDLE, 'enqueued' ) ) {
		throw new RuntimeException( "Step '$step': the script should draw the screen." );
	}
	return Screen_State::current();
}

/**
 * Comes back connected with a fresh request while WordPress.com reports a
 * migration, and fails unless the request is spent, the status's screen
 * shows, and nothing starts.
 *
 * @param int    $user_id The user.
 * @param array  $status  The status WordPress.com reports.
 * @param string $screen  The screen expected.
 * @param string $step    Step name, for the message.
 */
function wpcom_migration_e2e_expect_return_shows( $user_id, array $status, $screen, $step ) {
	wpcom_migration_e2e_status( $status );
	wpcom_migration_e2e_back_connected( $user_id, time() );
	$view = wpcom_migration_e2e_load_screen( $step );
	$html = wpcom_migration_e2e_render_start_screen();
	wpcom_migration_e2e_status( null );
	wpcom_migration_e2e_expect_equals( array( $screen, false ), array( $view['screen'], $view['start_after_connect'] ), $step );
	$preload = implode( "\n", (array) wp_scripts()->get_data( 'wp-api-fetch', 'after' ) );
	wpcom_migration_e2e_expect_contains( $preload, '"screen":"' . $screen . '"', $step );
	wpcom_migration_e2e_expect_contains( $preload, '"start_after_connect":false', $step );
	wpcom_migration_e2e_expect_not_contains( $html, 'Connect and migrate', $step );
	wpcom_migration_e2e_expect_no_request( $step );
	wpcom_migration_e2e_expect_requests( 'start', 0, $step );
}

/**
 * Fails unless the markup is the connect screen's plain button.
 *
 * @param string $html The screen.
 * @param string $step Step name, for the message.
 */
function wpcom_migration_e2e_expect_plain_connect( $html, $step ) {
	wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PLAIN_CONNECT_FORM, $step );
	wpcom_migration_e2e_expect_contains( $html, 'Connect to WordPress.com', $step );
	wpcom_migration_e2e_expect_not_contains( $html, 'Connect and migrate', $step );
	wpcom_migration_e2e_expect_not_contains( $html, Connect_Page::CONNECT_START_ACTION, $step );
}

/**
 * Fails unless the handler sent the user to WordPress.com to connect.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it didn't.
 */
function wpcom_migration_e2e_expect_sent_to_authorize( $step ) {
	$location = (string) get_option( 'wpcom_migration_e2e_last_redirect' );
	$query    = array();
	wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
	if ( ( $query['redirect_after_auth'] ?? '' ) !== Connect_Page::return_url() ) {
		throw new RuntimeException( "Step '$step': expected the authorize page, returning to the screen, got: $location" );
	}
}

/**
 * Fails if the current user has a "Connect and migrate" request recorded.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When they have.
 */
function wpcom_migration_e2e_expect_no_request( $step ) {
	if ( false !== get_user_option( Start_After_Connect::USER_OPTION ) ) {
		throw new RuntimeException( "Step '$step': no request should be recorded." );
	}
}
