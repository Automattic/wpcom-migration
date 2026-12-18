<?php
/**
 * Drives starting the migration from the screen, and showing how it goes,
 * inside Playground, one step per runPHP call. http-mock.php answers
 * WordPress.com's destination, start and status endpoints with what each step
 * stores.
 *
 * The form handler redirects and exits, so a step that posts to it is
 * followed by one that checks where it went. Each step sets the answers it
 * relies on. What a step leaves for the next, a stored key or a start under
 * way, its comment says; the failures come before the start that succeeds,
 * which holds off every start after it.
 *
 * Each step throws on a failed expectation; a non-zero PHP exit fails the
 * blueprint step, which fails the boot, and run.sh prints the log.
 *
 * @package wpcom-migration
 */

use Automattic\WPCOM_Migration\Connect_Page;
use Automattic\WPCOM_Migration\Connection;
use Automattic\WPCOM_Migration\Continue_Url;
use Automattic\WPCOM_Migration\Migration_Start;
use Automattic\WPCOM_Migration\Migration_Status;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use Automattic\WPCOM_Migration\Reprint\Key_Page;
use Automattic\WPCOM_Migration\Reprint\Settings_Page;
use WordPress\Reprint\Server\PublicKeyServer;
use WordPress\Reprint\Server\Utils;

// The connection steps plant the tokens, and bring the shared helpers.
require_once __DIR__ . '/connection-steps.php';

// A site the user set up on WordPress.com before coming here.
const WPCOM_MIGRATION_E2E_MATCHED = '{"matched":true,"url":"https://my.wordpress.com/sites/example.wordpress.com","ttl":3600}';
// The preview site WordPress.com makes, once it names it.
const WPCOM_MIGRATION_E2E_PREVIEW = '{"matched":true,"url":"https://my.wordpress.com/sites/preview-e2e.wordpress.com","ttl":300}';
// The site on WordPress.com a start names.
const WPCOM_MIGRATION_E2E_BLOG_ID_STARTED = 4242;
// The progress panel, on every screen for a migration on its way.
const WPCOM_MIGRATION_E2E_PROGRESS = 'class="wpcom-migration-progress-panel"';
// Where WordPress.com's status sends the user to follow the migration.
const WPCOM_MIGRATION_E2E_MANAGE_URL = 'https://my.wordpress.com/sites/preview-e2e.wordpress.com';
// The wrong-clock notice's first sentence, as the screen prints it.
const WPCOM_MIGRATION_E2E_CLOCK_WRONG = '<strong>This site&#39;s clock is wrong, so WordPress.com can&#39;t accept its requests.</strong>';

/**
 * Runs one step.
 *
 * @param string $step Step name.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_start_step( $step ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';

	wp_set_current_user( 1 );

	switch ( $step ) {
		case 'render-disabled':
			// Off by default: the screen sends the user to WordPress.com as
			// before, where no site of theirs is waiting yet.
			wpcom_migration_e2e_destination( null );
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'set up your new site on WordPress.com first', $step );

			// Nor does a start's notice show from the address bar.
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'started';
			$html                                      = wpcom_migration_e2e_render_connect_page();
			unset( $_GET[ Migration_Start::NOTICE_QUERY_ARG ] );
			wpcom_migration_e2e_expect_not_contains( $html, 'Your migration has started.', $step );
			break;

		case 'render-enabled':
			wpcom_migration_e2e_destination( null );
			update_option( 'wpcom_migration_e2e_destination_requests', 0 );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'into a free preview site', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Migrate to WordPress.com', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'set up your new site on WordPress.com first', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			// Offered only once WordPress.com answers that no site is waiting.
			wpcom_migration_e2e_expect_requests( 'destination', 1, $step );
			break;

		case 'render-enabled-destination-waiting':
			// Set up on WordPress.com first, as before: the screen sends the
			// user on to that site, and offers no start of its own.
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_MATCHED );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Your site is ready to migrate. Head over to WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://my.wordpress.com/sites/example.wordpress.com"', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			break;

		case 'render-enabled-no-answer':
			// No answer from WordPress.com isn't a missing site: the screen
			// sends the user there as before.
			wpcom_migration_e2e_destination( 'fail' );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );

			// With the start on, the request may take longer, and a failure is
			// kept only briefly, so one doesn't hide the start for long.
			if ( 10 !== get_option( 'wpcom_migration_e2e_destination_last' )['timeout'] ) {
				throw new RuntimeException( "Step '$step': expected a 10s timeout with the start on." );
			}
			wpcom_migration_e2e_expect_stored_for( 30, $step );

			// A match and an answer of none are kept as with the start off.
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_MATCHED );
			wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_stored_for( MINUTE_IN_SECONDS, $step );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_stored_for( 15, $step );
			break;

		case 'render-enabled-no-openssl':
			// A host without OpenSSL gets its credential by pasting, as before.
			Utils::override_key_auth_required_for_tests( false );
			wpcom_migration_e2e_destination( null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'set up your new site on WordPress.com first', $step );
			break;

		case 'render-enabled-no-certificate-checks':
			// Where the connection skips certificate checks, the start, which
			// insists on them, would always fail: the screen is as before.
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 1 );
			wpcom_migration_e2e_destination( null );
			$html = wpcom_migration_e2e_render_start_screen();
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 0 );
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'set up your new site on WordPress.com first', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Start on WordPress.com', $step );
			break;

		case 'render-enabled-key-pasted':
			// A key pasted from WordPress.com belongs to a site set up there,
			// even where WordPress.com names none. The key stays for the next
			// two steps.
			wpcom_migration_e2e_destination( null );
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			break;

		case 'start-key-pasted':
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-key-pasted':
			wpcom_migration_e2e_expect_turned_away( $step );
			Exporter::discard_public_key();
			break;

		case 'start-destination-waiting':
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_MATCHED );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-destination-waiting':
			wpcom_migration_e2e_expect_turned_away( $step );
			break;

		case 'start-no-answer':
			wpcom_migration_e2e_destination( 'fail' );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-no-answer':
			wpcom_migration_e2e_expect_turned_away( $step );
			// It says why it went back, rather than nothing.
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'not_offered';
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), 'can&#39;t be started from here right now', $step );
			break;

		case 'start-stale-answer':
			// The screen saw no site waiting; the user then set one up on
			// WordPress.com in another tab. The handler asks again.
			wpcom_migration_e2e_destination( null );
			if ( ! Continue_Url::is_unmatched() ) {
				throw new RuntimeException( "Step '$step': expected an answer of no site waiting." );
			}
			if ( false === get_transient( Continue_Url::transient() ) ) {
				throw new RuntimeException( "Step '$step': the answer should be stored." );
			}
			update_option( 'wpcom_migration_e2e_destination_response', WPCOM_MIGRATION_E2E_MATCHED );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-stale-answer':
			wpcom_migration_e2e_expect_turned_away( $step );
			// Past the stored answer.
			wpcom_migration_e2e_expect_requests( 'destination', 1, $step );
			break;

		case 'start-no-openssl':
			Utils::override_key_auth_required_for_tests( false );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-no-openssl':
			wpcom_migration_e2e_expect_turned_away( $step );
			break;

		case 'start-no-certificate-checks':
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 1 );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-no-certificate-checks':
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 0 );
			wpcom_migration_e2e_expect_turned_away( $step );
			break;

		case 'start-not-connected':
			update_option( 'wpcom_migration_e2e_user_tokens', Jetpack_Options::get_option( 'user_tokens' ) );
			Jetpack_Options::delete_option( 'user_tokens' );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-not-connected':
			Jetpack_Options::update_option( 'user_tokens', get_option( 'wpcom_migration_e2e_user_tokens' ) );
			wpcom_migration_e2e_expect_redirect( 'not_connected', '', $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'start-not-administrator':
			// An editor, here with the connection's tokens of their own, may
			// not migrate the site.
			$editor_id = wpcom_migration_e2e_user( 'e2e-editor', 'editor' );
			wp_set_current_user( $editor_id );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Dies and exits.
			throw new RuntimeException( "Step '$step': the handler should die." );

		case 'assert-not-administrator':
			wpcom_migration_e2e_expect_died( $step );
			break;

		case 'start-get-refused':
			// Only a form post starts: a link can't.
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start( 'GET' ); // Dies and exits.
			throw new RuntimeException( "Step '$step': the handler should die." );

		case 'assert-get-refused':
			wpcom_migration_e2e_expect_died( $step );
			break;

		case 'start-refused':
			wpcom_migration_e2e_answer(
				403,
				array(
					'code'    => 'e2e_refusal',
					'message' => 'No.',
					'data'    => array( 'status' => 403 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-refused':
			// A refusal that trying again won't change says so.
			wpcom_migration_e2e_expect_redirect( 'refused', 'e2e_refusal', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'refused';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'e2e_refusal';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'WordPress.com could not start the migration.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'contact WordPress.com support', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Try again in a moment.', $step );
			break;

		case 'start-unreachable':
			update_option( 'wpcom_migration_e2e_start_response', 'fail' );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-unreachable':
			// A timeout may still have started it, so the notice doesn't say it
			// couldn't.
			wpcom_migration_e2e_expect_redirect( 'failed', 'wpcom_timeout', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			// Nothing more was asked after the start, in that request.
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );
			wpcom_migration_e2e_expect_requests( 'destination', 1, $step );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'wpcom_timeout';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'notice-warning', $step );
			wpcom_migration_e2e_expect_contains( $html, 'your migration may still be starting.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Reload this page in a moment to see. If it hasn&#39;t started, it&#39;s safe to try again. Error code: <code>wpcom_timeout</code>.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'could not start', $step );

			// Timeouts as each transport words them, and lasting failures.
			$messages = array(
				'cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received' => true,
				'cURL error 28: Connection timed out after 20000 milliseconds' => true,
				'cURL error 28: Resolving timed out after 20000 milliseconds' => true,
				'fsocket timed out'             => true,
				'fsockopen(): Unable to connect to ssl://public-api.wordpress.com:443 (Connection timed out)' => true,
				'cURL error 60: SSL certificate problem: unable to get local issuer certificate' => false,
				'cURL error 6: Could not resolve host: public-api.wordpress.com' => false,
				'cURL error 7: Failed to connect to public-api.wordpress.com port 443: Connection refused' => false,
				'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL' => false,
				'A valid URL was not provided.' => false,
			);
			foreach ( $messages as $message => $timed_out ) {
				if ( Migration_Start::timed_out( new WP_Error( 'http_request_failed', $message ) ) !== $timed_out ) {
					throw new RuntimeException( "Step '$step': $message " . ( $timed_out ? 'timed out.' : 'did not time out.' ) );
				}
			}
			break;

		case 'start-unreachable-tls':
			update_option( 'wpcom_migration_e2e_start_response', 'fail-tls' );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-unreachable-tls':
			// A lasting failure, such as a bad certificate: an error with its code.
			wpcom_migration_e2e_expect_redirect( 'failed', 'wpcom_unreachable', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'wpcom_unreachable';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'notice-error', $step );
			wpcom_migration_e2e_expect_contains( $html, 'The migration could not start.</strong> Error code: <code>wpcom_unreachable</code>. Try again in a moment.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'may still be starting', $step );
			break;

		case 'start-not-json':
			update_option( 'wpcom_migration_e2e_start_status', 200 );
			update_option( 'wpcom_migration_e2e_start_response', '<html>Bad gateway</html>' );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-not-json':
			wpcom_migration_e2e_expect_redirect( 'failed', 'unexpected_response', $step );
			break;

		case 'start-no-state':
			wpcom_migration_e2e_answer( 200, array( 'site' => array() ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-no-state':
			wpcom_migration_e2e_expect_redirect( 'failed', 'unexpected_response', $step );
			break;

		case 'start-redirected':
			// The endpoint never redirects; an answer that does isn't a start.
			wpcom_migration_e2e_answer( 302, array( 'state' => 'creating_site' ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-redirected':
			wpcom_migration_e2e_expect_redirect( 'failed', 'unexpected_response', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'start-server-error':
			update_option( 'wpcom_migration_e2e_start_status', 502 );
			update_option( 'wpcom_migration_e2e_start_response', '<html>Bad gateway</html>' );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-server-error':
			wpcom_migration_e2e_expect_redirect( 'failed', 'wpcom_http_502', $step );
			// WordPress.com answered: the start failed.
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'wpcom_http_502';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'The migration could not start.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Error code: <code>wpcom_http_502</code>. Try again in a moment.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'may still be starting', $step );
			break;

		case 'start-clock-wrong':
			// WordPress.com turns the signature down, its Date an hour off.
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_unauthorized( 'start', 'invalid_signature', 'The timestamp is too old.', -HOUR_IN_SECONDS );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-clock-wrong':
			// The plugin's own words, once, and trying again stays open: a 401
			// is never the switch.
			wpcom_migration_e2e_expect_redirect( 'failed', Migration_Start::CLOCK_CODE, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			wpcom_migration_e2e_expect_equals( array( true, true ), array( Migration_Start::is_offered_by_wpcom(), Migration_Start::is_clock_wrong() ), $step );
			// The status and destination fail the same way, so the screen's own
			// notice shows too, but not twice.
			wpcom_migration_e2e_unauthorized( 'status', 'invalid_signature', 'The timestamp is too old.', -HOUR_IN_SECONDS );
			wpcom_migration_e2e_unauthorized( 'destination', 'invalid_signature', 'The timestamp is too old.', -HOUR_IN_SECONDS );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = Migration_Start::CLOCK_CODE;
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, '<div class="notice notice-error inline is-dismissible"><p>' . WPCOM_MIGRATION_E2E_CLOCK_WRONG, $step );
			wpcom_migration_e2e_expect_equals( 1, substr_count( $html, WPCOM_MIGRATION_E2E_CLOCK_WRONG ), $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'The timestamp is too old.', $step );
			unset( $_GET[ Migration_Start::NOTICE_QUERY_ARG ], $_GET[ Migration_Start::CODE_QUERY_ARG ] );
			wpcom_migration_e2e_expect_equals( 1, substr_count( wpcom_migration_e2e_render_start_screen(), WPCOM_MIGRATION_E2E_CLOCK_WRONG ), $step );
			wpcom_migration_e2e_answer_default( 'status' );
			wpcom_migration_e2e_answer_default( 'destination' );

			// Any other 401 is a failure worth trying again, with its code.
			wpcom_migration_e2e_unauthorized( 'start', 'invalid_token', 'Bad token.', 30 );
			wpcom_migration_e2e_expect_equals(
				array(
					'result' => 'failed',
					'code'   => 'invalid_token',
				),
				Migration_Start::attempt( 'start' ),
				$step
			);
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_clock_wrong(), $step );
			wpcom_migration_e2e_expect_contains( Migration_Start::notice( 'failed', 'invalid_token' )['message'], 'Try again in a moment.', $step );

			// Without a Date header, only the too-old refusal is the clock.
			wpcom_migration_e2e_unauthorized( 'start', 'invalid_signature', 'The signature is invalid.', null );
			wpcom_migration_e2e_expect_equals( 'invalid_signature', Migration_Start::attempt( 'start' )['code'], $step );
			wpcom_migration_e2e_unauthorized( 'start', 'invalid_signature', 'The timestamp is too old.', null );
			wpcom_migration_e2e_expect_equals( Migration_Start::CLOCK_CODE, Migration_Start::attempt( 'start' )['code'], $step );
			wpcom_migration_e2e_expect_not_started( $step );
			wpcom_migration_e2e_answer_default( 'start' );
			delete_transient( Migration_Start::CLOCK_TRANSIENT );
			break;

		case 'clock-wrong-status':
			// A 401 on the status or the destination is no answer: no start
			// is offered, and the switch stays on. A wrong clock shows.
			wpcom_migration_e2e_unauthorized( 'status', 'invalid_signature', 'Bad.', 10 * MINUTE_IN_SECONDS );
			wpcom_migration_e2e_unauthorized( 'destination', 'invalid_signature', 'Bad.', 10 * MINUTE_IN_SECONDS );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );
			wpcom_migration_e2e_expect_requests( 'destination', 1, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_contains( $html, '<div class="notice notice-error inline"><p>' . WPCOM_MIGRATION_E2E_CLOCK_WRONG, $step );
			wpcom_migration_e2e_expect_equals( true, Migration_Start::is_offered_by_wpcom(), $step );

			// Within five minutes, a 401 isn't the clock, and clears the record.
			wpcom_migration_e2e_unauthorized( 'status', 'invalid_signature', 'Bad.', 4 * MINUTE_IN_SECONDS );
			wpcom_migration_e2e_unauthorized( 'destination', 'invalid_signature', 'Bad.', 4 * MINUTE_IN_SECONDS );
			wpcom_migration_e2e_expect_not_contains( wpcom_migration_e2e_render_start_screen(), WPCOM_MIGRATION_E2E_CLOCK_WRONG, $step );

			// Without a Date header, a refusal as too old.
			wpcom_migration_e2e_unauthorized( 'status', 'invalid_signature', 'Bad.', null );
			wpcom_migration_e2e_unauthorized( 'destination', 'invalid_signature', 'The timestamp is too old.', null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_CLOCK_WRONG, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'The timestamp is too old.', $step );

			// An answer clears it.
			wpcom_migration_e2e_answer_default( 'status' );
			wpcom_migration_e2e_answer_default( 'destination' );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_CLOCK_WRONG, $step );
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );

			// A Date header wins over the message; only a 401 counts.
			$response = static function ( $http, $date, $message ) {
				return array(
					'headers'  => null === $date ? array() : array( 'date' => $date ),
					'body'     => wp_json_encode(
						array(
							'code'    => 'invalid_signature',
							'message' => $message,
						)
					),
					'response' => array( 'code' => $http ),
				);
			};
			$skewed   = gmdate( 'D, d M Y H:i:s', time() + HOUR_IN_SECONDS ) . ' GMT';
			$cases    = array(
				array( $response( 401, 'not a date', 'The timestamp is too old.' ), true ),
				array( $response( 401, gmdate( 'D, d M Y H:i:s' ) . ' GMT', 'The timestamp is too old.' ), false ),
				array( $response( 401, $skewed, 'The signature is invalid.' ), true ),
				array( $response( 403, $skewed, 'The timestamp is too old.' ), false ),
			);
			foreach ( $cases as $i => $case ) {
				wpcom_migration_e2e_expect_equals( $case[1], Migration_Start::note_clock( $case[0] ), "$step: case $i" );
			}
			delete_transient( Migration_Start::CLOCK_TRANSIENT );
			break;

		case 'start-completed':
			// WordPress.com answers with a migration that already completed,
			// and creates nothing.
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_answer(
				200,
				array(
					'state' => 'completed',
					'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
				)
			);
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-completed':
			// The completed screen, saying why, never that it started.
			wpcom_migration_e2e_expect_redirect( Migration_Start::COMPLETED_RESULT, '', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			wpcom_migration_e2e_status(
				array(
					'state' => 'completed',
					'site'  => array(
						'blog_id'    => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED,
						'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL,
					),
				)
			);
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = Migration_Start::COMPLETED_RESULT;
			$html                                      = wpcom_migration_e2e_render_start_screen();
			unset( $_GET[ Migration_Start::NOTICE_QUERY_ARG ] );
			wpcom_migration_e2e_expect_contains( $html, '<div class="notice notice-info inline is-dismissible"><p>Your migration had already finished, so nothing new was started.</p></div>', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Your migration is complete.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Your migration has started.', $step );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer_default( 'start' );
			break;

		case 'request-verifies-certificates':
			// Where registration once failed certificate checks, the
			// connection package skips them; this request must not. The
			// site's own filter, if it has one, stays in place.
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 1 );
			add_filter( 'jetpack_client_verify_ssl_certs', '__return_true' );
			add_filter( 'jetpack_client_verify_ssl_certs', '__return_false', 20 );
			wpcom_migration_e2e_answer( 201, array( 'state' => 'creating_site' ) );
			$started = Migration_Start::start();
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 0 );
			if ( ! is_array( $started ) || null !== $started['blog_id'] ) {
				throw new RuntimeException( "Step '$step': the start should succeed." );
			}
			if ( true !== get_option( 'wpcom_migration_e2e_start_last' )['sslverify'] ) {
				throw new RuntimeException( "Step '$step': the request skipped certificate checks." );
			}
			if ( false !== has_filter( 'jetpack_client_verify_ssl_certs', array( Migration_Start::class, 'verify_ssl_certs' ) ) ) {
				throw new RuntimeException( "Step '$step': the start's filter should be removed after its request." );
			}
			if ( 10 !== has_filter( 'jetpack_client_verify_ssl_certs', '__return_true' ) ) {
				throw new RuntimeException( "Step '$step': the site's own filter should stay." );
			}
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'start':
			update_option( 'blogname', 'Tom &amp; Jerry' );
			wpcom_migration_e2e_answer(
				201,
				array(
					'state' => 'creating_site',
					'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-start':
			// The start is now under way for the steps after this one.
			wpcom_migration_e2e_expect_redirect( 'started', '', $step );
			$last = get_option( 'wpcom_migration_e2e_start_last' );
			$body = json_decode( (string) $last['body'], true );
			if ( 'POST' !== $last['method'] || true !== $last['sslverify'] || 20 !== $last['timeout'] || 0 !== $last['redirection'] ) {
				throw new RuntimeException( "Step '$step': unexpected request: " . wp_json_encode( $last ) );
			}
			$expected = array(
				'source_url'      => home_url(),
				'site_title'      => 'Tom & Jerry',
				'timezone_string' => wp_timezone_string(),
			);
			if ( $expected !== $body ) {
				throw new RuntimeException( "Step '$step': the request should carry the site's address, title and timezone, and nothing else: " . wp_json_encode( $body ) );
			}
			// No credential changes hands here: WordPress.com installs the key
			// afterwards, through the REST route.
			if ( '' !== Exporter::stored_public_key() || '' !== Exporter::stored_secret() ) {
				throw new RuntimeException( "Step '$step': starting must store no credential." );
			}
			// The start forgets the destination, so the next load finds the new site.
			if ( false !== get_transient( Continue_Url::transient() ) ) {
				throw new RuntimeException( "Step '$step': the destination should not be stored." );
			}
			$started = get_option( Migration_Start::STARTED_OPTION );
			if ( ! Migration_Start::is_started() || 1 !== $started['user_id'] || WPCOM_MIGRATION_E2E_BLOG_ID_STARTED !== $started['blog_id'] ) {
				throw new RuntimeException( "Step '$step': the start should be recorded: " . wp_json_encode( $started ) );
			}
			break;

		case 'render-started-destination-behind':
			// WordPress.com hasn't named the new site yet: the screen shows the
			// start's progress, at its first step, with nothing to press: no
			// second start, and no button to WordPress.com, only a link.
			wpcom_migration_e2e_destination( null );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'started';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Your migration has started. We&#39;ll email you when your site is ready to preview.', $step );
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_contains( $html, 'aria-valuetext="Step 1 of 4: Creating your site"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'is-current" aria-current="step">Creating your site</li>', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Follow on WordPress.com', $step );
			// Screen readers hear that it opens a new tab, as words, not a label
			// on the arrow.
			wpcom_migration_e2e_expect_contains( $html, 'Follow on WordPress.com</span><span class="screen-reader-text"> (opens in a new tab)</span><span class="wpcom-migration-external-link__icon" aria-hidden="true">', $step );
			wpcom_migration_e2e_expect_contains( $html, 'We&#8217;ll email you when your site is ready to preview.</p>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			// The key is only a quiet link; see status-key-link.
			wpcom_migration_e2e_expect_not_contains( $html, 'wpcom-migration-button--secondary', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 0, $step );
			break;

		case 'render-started':
			// Once WordPress.com names it, the link leads to the new site.
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_PREVIEW );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://my.wordpress.com/sites/preview-e2e.wordpress.com"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			break;

		case 'start-again':
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-again':
			wpcom_migration_e2e_expect_turned_away( $step );
			break;

		case 'render-other-admin':
			// The start holds for the whole site: another administrator,
			// connected with their own account and with no site waiting, sees
			// it under way.
			wpcom_migration_e2e_second_admin();
			wpcom_migration_e2e_destination( null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			break;

		case 'start-other-admin':
			wpcom_migration_e2e_second_admin();
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-other-admin':
			wpcom_migration_e2e_expect_turned_away( $step );
			break;

		case 'render-key-installed':
			// WordPress.com installs the key through the REST route. While the
			// status still reports none, the screen keeps following the start,
			// rather than dropping to Continue and asking nothing more.
			Exporter::store_public_key( PublicKeyServer::assert_valid_public_key( wpcom_migration_e2e_public_key() ), 'api' );
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_PREVIEW );
			wpcom_migration_e2e_status( null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			$view = Migration_Status::rest_status()->get_data();
			wpcom_migration_e2e_expect_equals( array( 'started', true ), array( $view['screen'], $view['poll'] ), $step );

			// Anyone else sees the screen for an installed key, and leaves the
			// start for the user who started.
			wpcom_migration_e2e_second_admin();
			wpcom_migration_e2e_expect_equals( false, Migration_Start::is_started(), $step );
			wpcom_migration_e2e_expect_not_contains( wpcom_migration_e2e_render_start_screen(), WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wp_set_current_user( 1 );
			wpcom_migration_e2e_expect_equals( true, Migration_Start::is_started(), $step );

			// Once the status reports the started site running, the start is
			// over.
			$started = get_option( Migration_Start::STARTED_OPTION );
			wpcom_migration_e2e_status(
				array(
					'state' => 'running',
					'site'  => array( 'blog_id' => $started['blog_id'] ),
				)
			);
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), WPCOM_MIGRATION_E2E_PROGRESS, $step );
			if ( false !== get_option( Migration_Start::STARTED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': the start should be forgotten once the key is in place and the migration reported." );
			}

			// And the screen is the one for an installed key.
			wpcom_migration_e2e_status( null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://my.wordpress.com/sites/preview-e2e.wordpress.com"', $step );
			Exporter::discard_public_key();
			break;

		case 'render-start-lapsed':
			// A start WordPress.com never followed with a key stops holding
			// off others after a while.
			update_option(
				Migration_Start::STARTED_OPTION,
				array(
					'user_id'    => 1,
					'started_at' => time() - Migration_Start::STARTED_TTL - 1,
				)
			);
			wpcom_migration_e2e_destination( null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			if ( false !== get_option( Migration_Start::STARTED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': a lapsed start should be forgotten." );
			}
			break;

		case 'status-started-behind':
			// Started here, and WordPress.com doesn't report it yet: the
			// screen says it started, and to reload for news.
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_status( null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_reload( $html, true, $step );
			break;

		case 'status-under-way':
			// Once WordPress.com reports it, the screen shows its progress in
			// the plugin's own words, never WordPress.com's English message, and
			// leads to the site WordPress.com names.
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_status(
				array(
					'state'      => 'running',
					'progress'   => array( 'message' => '<script>alert(1)</script>Copying Tom & Jerry\'s "media"' ),
					'site'       => array( 'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL ),
					'poll_after' => 5,
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Your migration is under way.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Tom &amp; Jerry', $step );
			wpcom_migration_e2e_expect_contains( $html, 'aria-valuetext="Step 2 of 4: Checking your site"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'is-done">Creating your site</li>', $step );
			wpcom_migration_e2e_expect_contains( $html, 'is-estimated', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'alert(1)', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="' . WPCOM_MIGRATION_E2E_MANAGE_URL . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Add Migration Key', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 0, $step );
			// The status doesn't name the site the start did: the plain
			// wording, for a migration set up on WordPress.com.
			wpcom_migration_e2e_expect_contains( $html, 'We&#8217;ll email you when it&#8217;s finished.</p>', $step );

			// The start's own migration, running into its preview site: the
			// preview wording, though the start is over once it runs.
			wpcom_migration_e2e_status(
				array(
					'state'   => 'running',
					'site'    => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
					'preview' => array( 'share_url' => 'https://preview-e2e.wordpress.com/?share=abc' ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'We&#8217;ll email you when your site is ready to preview.</p>', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			wpcom_migration_e2e_expect_reload( $html, true, $step );
			Migration_Start::forget();
			break;

		case 'status-progress':
			// WordPress.com's percent and step, when it gives them: the bar
			// fills to the percent, clamped, and its step is placed among the
			// plugin's own four labels, never WordPress.com's.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'running',
					'progress' => array(
						'message' => 'Copying uploads',
						'percent' => 42,
						'step'    => 3,
						'steps'   => array(
							array( 'label' => 'Creating your site' ),
							array( 'label' => 'Copying <b>files</b> & "media"' ),
							array( 'label' => 'Finishing up' ),
						),
					),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'aria-valuenow="42"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'style="width: 42%"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'is-estimated', $step );
			wpcom_migration_e2e_expect_contains( $html, 'aria-valuetext="42% · Step 3 of 4: Copying your site"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'aria-current="step">Copying your site</li>', $step );
			wpcom_migration_e2e_expect_contains( $html, 'is-done">Checking your site</li>', $step );
			foreach ( array( 'Copying files', 'Copying uploads' ) as $text ) {
				wpcom_migration_e2e_expect_not_contains( $html, $text, $step );
			}
			wpcom_migration_e2e_expect_reload( $html, true, $step );

			// Step s of n is step 1 + floor( ( s - 1 ) * 4 / n ), and never
			// below the step the state gives.
			$placed = array(
				array( 'running', 1, 1, 2 ),
				array( 'running', 4, 4, 4 ),
				array( 'creating_site', 1, 2, 1 ),
				array( 'creating_site', 2, 2, 3 ),
				array( 'running', 11, 12, 4 ),
				array( 'running', 1, 8, 2 ),
				array( 'running', 5, 8, 3 ),
			);
			foreach ( $placed as $case ) {
				wpcom_migration_e2e_status(
					array(
						'state'    => $case[0],
						'progress' => array(
							'step'  => $case[1],
							'steps' => array_fill( 0, $case[2], array( 'label' => 'Theirs' ) ),
						),
					)
				);
				wpcom_migration_e2e_expect_equals( $case[3], Migration_Status::rest_status()->get_data()['step'], "$step ({$case[0]} {$case[1]} of {$case[2]})" );
			}

			// Out of range: the percent is clamped, and a step that isn't one
			// of the steps gives the steps from the state instead.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'running',
					'progress' => array(
						'percent' => 150,
						'step'    => 4,
						'steps'   => array( array( 'label' => 'Only one' ) ),
					),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'aria-valuenow="100"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Step 2 of 4: Checking your site', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Only one', $step );

			// Past MAX_STEPS, the state alone gives the step.
			$labels = array_fill( 0, Migration_Status::MAX_STEPS + 1, array( 'label' => 'Part' ) );
			wpcom_migration_e2e_status(
				array(
					'state'    => 'running',
					'progress' => array(
						'step'  => 1,
						'steps' => $labels,
					),
				)
			);
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), 'Step 2 of 4: Checking your site', $step );

			// The route answers the same step and percent.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'running',
					'progress' => array(
						'percent' => 42,
						'step'    => 2,
						'steps'   => array( array( 'label' => 'A' ), array( 'label' => 'B' ) ),
					),
				)
			);
			$data = wpcom_migration_e2e_status_route( true )->get_data();
			if ( 3 !== $data['step'] || 42 !== $data['percent'] ) {
				throw new RuntimeException( "Step '$step': the route should answer the bar's step and percent: " . wp_json_encode( $data ) );
			}
			break;

		case 'status-key-link':
			// A start from here not yet running links quietly to the key: the
			// way on if WordPress.com can't install it. Once the new site is
			// prepared or copied, it doesn't.
			$link = '<a class="wpcom-migration-text-link" href="' . esc_url( Key_Page::page_url() ) . '">Add Migration Key</a>';
			wpcom_migration_e2e_mark_started();
			$shown = array(
				'nothing reported' => null,
				'unknown'          => 'fail',
				'set up'           => array(
					'state' => 'ready',
					'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
				),
			);
			foreach ( $shown as $case => $body ) {
				wpcom_migration_e2e_status( $body );
				$html = wpcom_migration_e2e_render_start_screen();
				wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, "$step ($case)" );
				wpcom_migration_e2e_expect_contains( $html, $link, "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'wpcom-migration-button--secondary', "$step ($case)" );
				wpcom_migration_e2e_expect_primary_count( $html, 0, "$step ($case)" );
			}
			foreach ( array( 'creating_site', 'running' ) as $state ) {
				wpcom_migration_e2e_status(
					array(
						'state' => $state,
						'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
					)
				);
				$html = wpcom_migration_e2e_render_start_screen();
				wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, "$step ($state)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'Migration Key', "$step ($state)" );
			}
			Migration_Start::forget();
			wpcom_migration_e2e_status( null );
			break;

		case 'status-plain-text':
			// WordPress.com's progress message and step labels are English
			// only: neither is kept, so neither the screen nor the route shows
			// them.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'running',
					'progress' => array(
						'message' => "Copying 1 < 2 &\n \"Tom & Jerry's\" <script>alert(1)</script><img src=x onerror=alert(2)>media",
						'step'    => 1,
						'steps'   => array(
							array( 'label' => 'Fish & <b>chips</b> < 3' ),
							array( 'label' => 'B' ),
						),
					),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'aria-valuetext="Step 2 of 4: Checking your site"', $step );
			foreach ( array( 'Tom', 'Fish', 'alert(', 'onerror' ) as $text ) {
				wpcom_migration_e2e_expect_not_contains( $html, $text, $step );
			}
			$json = (string) wp_json_encode( wpcom_migration_e2e_status_route( true )->get_data() );
			foreach ( array( 'Tom', 'Fish', '"message"' ) as $text ) {
				wpcom_migration_e2e_expect_not_contains( $json, $text, $step );
			}
			$stored = (string) wp_json_encode( Migration_Status::current() );
			wpcom_migration_e2e_expect_not_contains( $stored, 'Tom', $step );
			wpcom_migration_e2e_expect_not_contains( $stored, 'Fish', $step );
			wpcom_migration_e2e_status( null );
			break;

		case 'status-bad-translation':
			// A translation of the bar's text with placeholders it has no
			// values for gives way to the untranslated text, rather than
			// breaking the screen. A sound one is used.
			$translations = array(
				'Step %1$d of %2$d: %3$s' => 'Schritt %4$s: %3$s',
				'%1$d%% · %2$s'           => '%1$d%% %3$s',
			);
			$translate    = static function ( $translation, $text, $domain ) use ( &$translations ) {
				return 'wpcom-migration' === $domain && isset( $translations[ $text ] ) ? $translations[ $text ] : $translation;
			};
			add_filter( 'gettext', $translate, 10, 3 );
			wpcom_migration_e2e_status(
				array(
					'state'    => 'running',
					'progress' => array( 'percent' => 42 ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'aria-valuetext="42% · Step 2 of 4: Checking your site"', $step );
			wpcom_migration_e2e_expect_reload( $html, true, $step );

			$translations = array(
				'Step %1$d of %2$d: %3$s' => 'Schritt %1$d von %2$d: %3$s',
				'%1$d%% · %2$s'           => '%2$s (%1$d %%)',
			);
			Migration_Status::forget();
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), 'aria-valuetext="Schritt 2 von 4: Checking your site (42 %)"', $step );
			remove_filter( 'gettext', $translate, 10 );
			wpcom_migration_e2e_status( null );
			break;

		case 'status-set-up-elsewhere':
			// A migration set up on WordPress.com, with the key it installed,
			// shows the same way, in place of "head over to WordPress.com".
			Exporter::store_public_key( PublicKeyServer::assert_valid_public_key( wpcom_migration_e2e_public_key() ), 'api' );
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_MATCHED );
			wpcom_migration_e2e_status(
				array(
					'state' => 'creating_site',
					'site'  => array( 'manage_url' => 'https://my.wordpress.com/sites/example.wordpress.com' ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Your migration is under way.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Your site is ready to migrate.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'aria-valuetext="Step 1 of 4: Creating your site"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'We&#8217;ll email you when it&#8217;s finished.</p>', $step );
			// The key isn't for changing while the site is copied.
			wpcom_migration_e2e_expect_not_contains( $html, 'Migration Key', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'class="wpcom-migration-progress"', $step );

			// With the start switched off, the screen is the one it was, and
			// WordPress.com isn't asked.
			remove_filter( 'wpcom_migration_start_enabled', '__return_true' );
			update_option( 'wpcom_migration_e2e_status_requests', 0 );
			Migration_Status::forget();
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Your site is ready to migrate.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Your migration is under way.', $step );
			wpcom_migration_e2e_expect_requests( 'status', 0, $step );
			Exporter::discard_public_key();
			wpcom_migration_e2e_destination( null );
			break;

		case 'status-links':
			// Only https links to WordPress.com are followed: the button
			// falls back to the default one.
			$refused = array(
				'http://my.wordpress.com/sites/x',
				'https://wordpress.com.e2e.example/',
				'https://e2e.example/?https://wordpress.com/',
				'https://user:pass@wordpress.com/',
				'https://wordpress.com:8443/',
				'https://e2e.example\\@wordpress.com/',
				'javascript://wordpress.com/%0Aalert(1)',
				'//wordpress.com/',
				'https://evilwordpress.com/',
			);
			foreach ( $refused as $url ) {
				if ( Migration_Status::is_wordpress_com_url( $url ) ) {
					throw new RuntimeException( "Step '$step': should refuse $url" );
				}
			}
			foreach ( array( 'https://wordpress.com/setup/', 'https://my.wordpress.com/sites/x', 'https://preview-e2e.wpcomstaging.com/?share=a', 'HTTPS://wordpress.com/setup/' ) as $url ) {
				if ( ! Migration_Status::is_wordpress_com_url( $url ) ) {
					throw new RuntimeException( "Step '$step': should allow $url" );
				}
			}
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status(
				array(
					'state' => 'running',
					'site'  => array( 'manage_url' => 'https://e2e.example/phish' ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, 'e2e.example/phish', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://my.wordpress.com/sites"', $step );
			break;

		case 'status-ready':
			// Set up and waiting to start, as on WordPress.com: the screen
			// says so, rather than that the migration is under way, and asks
			// again in case it starts.
			wpcom_migration_e2e_status(
				array(
					'state'      => 'ready',
					'site'       => array( 'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL ),
					'poll_after' => null,
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Your site is ready to migrate. Head over to WordPress.com to start', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Your migration is under way.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="' . WPCOM_MIGRATION_E2E_MANAGE_URL . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_reload( $html, true, $step );
			// The key is how to go on if WordPress.com can't install it.
			wpcom_migration_e2e_expect_contains( $html, 'Add Migration Key', $step );
			break;

		case 'status-ready-after-start':
			// A start from here is set up before it runs: the screen still
			// says it started, rather than to start it on WordPress.com.
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_status(
				array(
					'state' => 'ready',
					'site'  => array(
						'blog_id'    => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED,
						'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL,
					),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Head over to WordPress.com to start', $step );
			wpcom_migration_e2e_expect_reload( $html, true, $step );

			// Another site set up and waiting isn't this start's.
			wpcom_migration_e2e_status(
				array(
					'state' => 'ready',
					'site'  => array( 'blog_id' => 1 ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Head over to WordPress.com to start', $step );
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			Migration_Start::forget();
			break;

		case 'status-needs-attention':
			wpcom_migration_e2e_status(
				array(
					'state'      => 'failed',
					'error'      => array(
						'code'    => 'e2e_failure',
						'message' => 'The copy stopped & "can\'t" go on.',
					),
					'findings'   => array(
						array(
							'code'  => 'e2e_blocked',
							'label' => 'We couldn\'t reach your site',
						),
						array(
							'code'  => '<img src=x>Disk',
							'label' => 'Disk full',
						),
						array( 'label' => 'No code' ),
						array( 'code' => 'e2e_blocked' ),
						'not a finding',
					),
					'site'       => array( 'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL ),
					'poll_after' => 30,
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'needs your attention', $step );
			// The plugin's own words, by code, never WordPress.com's English
			// text; a repeated code shows once.
			wpcom_migration_e2e_expect_contains( $html, '<p class="wpcom-migration-guidance">WordPress.com couldn&#039;t finish the migration. Error code: e2e_failure.</p>', $step );
			wpcom_migration_e2e_expect_contains( $html, '<ul class="wpcom-migration-findings"><li>WordPress.com found a problem. Code: e2e_blocked.</li><li>WordPress.com found a problem. Code: imgsrcxdisk.</li><li>WordPress.com found a problem.</li></ul>', $step );
			foreach ( array( 'The copy stopped', 'reach your site', 'Disk full', 'No code', 'src=x' ) as $text ) {
				wpcom_migration_e2e_expect_not_contains( $html, $text, $step );
			}
			// The script gets the same words.
			$view = Migration_Status::rest_status()->get_data();
			wpcom_migration_e2e_expect_equals( 'WordPress.com couldn\'t finish the migration. Error code: e2e_failure.', $view['error'], $step );
			wpcom_migration_e2e_expect_equals( array( 'WordPress.com found a problem. Code: e2e_blocked.', 'WordPress.com found a problem. Code: imgsrcxdisk.', 'WordPress.com found a problem.' ), $view['findings'], $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="' . WPCOM_MIGRATION_E2E_MANAGE_URL . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			// Failed for another reason, not assisted: a quiet key link.
			wpcom_migration_e2e_expect_contains( $html, wpcom_migration_e2e_key_link(), $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'wpcom-migration-button--secondary', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Copy over the migration key instead', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_reload( $html, true, $step );

			// Paused, it waits for the user on WordPress.com: no key.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'paused',
					'findings' => array(
						array(
							'code'  => 'e2e_other',
							'label' => 'Disk full',
						),
					),
				)
			);
			wpcom_migration_e2e_expect_not_contains( wpcom_migration_e2e_render_start_screen(), 'Migration Key', $step );

			// With a key stored, its button replaces the quiet link.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'failed',
					'findings' => array(
						array(
							'code'  => 'e2e_other',
							'label' => 'Disk full',
						),
					),
				)
			);
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			$html = wpcom_migration_e2e_render_start_screen();
			Exporter::discard_public_key();
			wpcom_migration_e2e_expect_contains( $html, 'Manage Migration Key', $step );
			wpcom_migration_e2e_expect_not_contains( $html, wpcom_migration_e2e_key_link(), $step );

			// When WordPress.com couldn't connect to the site, the key is the
			// way around it, whether or not the finding has a label.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'paused',
					'findings' => array(
						array(
							'code'  => Migration_Status::CONNECTION_FAILED_FINDING,
							'label' => null,
						),
					),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Copy over the migration key instead', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Add Migration Key', $step );
			// The button only, not the quiet link too.
			wpcom_migration_e2e_expect_not_contains( $html, wpcom_migration_e2e_key_link(), $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="' . esc_url( Key_Page::page_url() ) . '"', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			// That sentence explains the finding, so it isn't listed too.
			wpcom_migration_e2e_expect_not_contains( $html, 'wpcom-migration-findings', $step );

			// An error with no code reads the same, without one.
			wpcom_migration_e2e_status(
				array(
					'state' => 'failed',
					'error' => array( 'message' => 'Stopped.' ),
				)
			);
			wpcom_migration_e2e_expect_equals( 'WordPress.com couldn\'t finish the migration.', Migration_Status::rest_status()->get_data()['error'], $step );

			// Paused, it says so instead.
			wpcom_migration_e2e_status(
				array(
					'state' => 'paused',
					'error' => array( 'code' => 'e2e_pause' ),
				)
			);
			wpcom_migration_e2e_expect_equals( 'WordPress.com paused the migration. Error code: e2e_pause.', Migration_Status::rest_status()->get_data()['error'], $step );

			// The connection failure as the error's code: its own sentence,
			// once, and the key.
			wpcom_migration_e2e_status(
				array(
					'state' => 'failed',
					'error' => array( 'code' => Migration_Status::CONNECTION_FAILED_FINDING ),
				)
			);
			$view = Migration_Status::rest_status()->get_data();
			wpcom_migration_e2e_expect_equals( array( '', true ), array( $view['error'], $view['connection_failed'] ), $step );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_equals( 1, substr_count( $html, 'couldn&#8217;t connect to this site' ), $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'couldn&#8217;t finish the migration', $step );

			// With a key stored, the way around is replacing it.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'paused',
					'findings' => array( array( 'code' => Migration_Status::CONNECTION_FAILED_FINDING ) ),
				)
			);
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			$html = wpcom_migration_e2e_render_start_screen();
			Exporter::discard_public_key();
			wpcom_migration_e2e_expect_contains( $html, 'replace the one stored here', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Manage Migration Key', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Copy over the migration key instead', $step );
			break;

		case 'status-preview':
			wpcom_migration_e2e_status(
				array(
					'state'      => 'completed',
					'site'       => array( 'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL ),
					'preview'    => array(
						'share_url'  => 'https://preview-e2e.wordpress.com/?share=abc',
						'keep_url'   => 'https://wordpress.com/setup/plan-upgrade/plans?siteSlug=preview-e2e.wordpress.com&hide_free_plan=1',
						'expires_at' => '2027-01-31T12:00:00+00:00',
					),
					'poll_after' => null,
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'copied into a free preview site', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Preview your site', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://preview-e2e.wordpress.com/?share=abc"', $step );
			// Keeping it is offered on the preview site itself, not here.
			wpcom_migration_e2e_expect_contains( $html, 'keep it by choosing a plan on the preview site', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Keep this site', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'plan-upgrade', $step );
			wpcom_migration_e2e_expect_contains( $html, '<strong>' . wp_date( get_option( 'date_format' ), strtotime( '2027-01-31T12:00:00+00:00' ) ) . '</strong>', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			// Finished: nothing changes on its own, so nothing asks again.
			wpcom_migration_e2e_expect_reload( $html, false, $step );

			// An expired preview isn't offered to look over or keep.
			wpcom_migration_e2e_status(
				array(
					'state'   => 'completed',
					'preview' => array(
						'share_url'  => 'https://preview-e2e.wordpress.com/?share=abc',
						'keep_url'   => 'https://wordpress.com/setup/plan-upgrade/plans',
						'expires_at' => gmdate( 'c', time() - DAY_IN_SECONDS ),
					),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Your free preview site on WordPress.com has expired.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Look it over', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Preview your site', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Keep this site', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			break;

		case 'status-kept':
			wpcom_migration_e2e_status(
				array(
					'state'   => 'completed',
					'site'    => array( 'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL ),
					'preview' => null,
					'domain'  => array(
						'source_domain' => 'example.com',
						'connect_url'   => 'https://wordpress.com/setup/domain/use-my-domain?siteSlug=preview-e2e.wordpress.com&initialQuery=example.com&step=transfer-or-connect',
					),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Your site is on WordPress.com.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect example.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'until your domain points to WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://wordpress.com/setup/domain/use-my-domain?siteSlug=preview-e2e.wordpress.com&#038;initialQuery=example.com&#038;step=transfer-or-connect"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Preview your site', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );

			// The domain is text, escaped wherever it shows.
			wpcom_migration_e2e_status(
				array(
					'state'   => 'completed',
					'preview' => null,
					'domain'  => array(
						'source_domain' => '<b>shop</b> & "co".example',
						'connect_url'   => 'https://wordpress.com/setup/domain/use-my-domain',
					),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, '<strong>shop &amp; &quot;co&quot;.example</strong>', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect shop &amp; &quot;co&quot;.example', $step );
			wpcom_migration_e2e_expect_not_contains( $html, '<b>shop', $step );
			break;

		case 'start-status-reported':
			// A migration WordPress.com reports, even one completed, isn't
			// started again from here.
			wpcom_migration_e2e_status(
				array(
					'state'   => 'completed',
					'preview' => null,
				)
			);
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-status-reported':
			wpcom_migration_e2e_expect_turned_away( $step );
			break;

		case 'status-cancelled':
			// Called off on WordPress.com: the start here is over, and the
			// screen offers another.
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status(
				array(
					'state' => 'cancelled',
					'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'status-cancelled-earlier':
			// A call-off WordPress.com reports for another site is an older
			// migration's: the start still holds, and the screen still says it
			// started.
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status(
				array(
					'state'    => 'cancelled',
					'site'     => array(
						'blog_id'    => 1,
						'manage_url' => 'https://my.wordpress.com/sites/old-cancelled.wordpress.com',
					),
					'progress' => array(
						'message' => 'Migration cancelled',
						'percent' => 63,
						'step'    => 2,
						'steps'   => array( array( 'label' => 'Old one' ), array( 'label' => 'Old two' ) ),
					),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_reload( $html, true, $step );
			// The older migration's progress, message and site aren't this
			// start's: the screen shows the start's first step, on its own.
			wpcom_migration_e2e_expect_contains( $html, 'aria-valuetext="Step 1 of 4: Creating your site"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Old one', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Migration cancelled', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'aria-valuenow', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'old-cancelled', $step );
			$data = wpcom_migration_e2e_status_route( true )->get_data();
			if ( 1 !== $data['step'] || null !== $data['percent'] || 'Creating your site' !== $data['steps'][0] ) {
				throw new RuntimeException( "Step '$step': the route should answer the start's first step, on its own: " . wp_json_encode( $data ) );
			}
			if ( false === get_option( Migration_Start::STARTED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': an older call-off should leave the start in place." );
			}

			// Nor does one when the start named no site, whatever site the
			// call-off names.
			wpcom_migration_e2e_mark_started( null );
			wpcom_migration_e2e_status(
				array(
					'state' => 'cancelled',
					'site'  => array( 'blog_id' => 0 ),
				)
			);
			if ( ! Migration_Start::is_started() ) {
				throw new RuntimeException( "Step '$step': a call-off should leave a start that named no site in place." );
			}
			break;

		case 'status-cancelled-other-admin':
			// Another administrator's status is their own: a call-off it
			// reports, even a recent one, doesn't end a start by someone
			// else, and doesn't offer them another.
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_second_admin();
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status(
				array(
					'state' => 'cancelled',
					'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			if ( false === get_option( Migration_Start::STARTED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': another administrator's status should leave the start in place." );
			}
			Migration_Start::forget();
			break;

		case 'status-per-user':
			// Each user's status is fetched with their own token and kept
			// apart, in the request and across requests.
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			$first = Migration_Status::current();
			wpcom_migration_e2e_second_admin();
			Migration_Status::forget();
			update_option( 'wpcom_migration_e2e_status_response', wp_json_encode( array( 'state' => 'failed' ) ) );
			$second = Migration_Status::current();
			if ( 'running' !== $first['state'] || 'failed' !== $second['state'] ) {
				throw new RuntimeException( "Step '$step': each user should get their own status: " . wp_json_encode( array( $first, $second ) ) );
			}
			wpcom_migration_e2e_expect_requests( 'status', 2, $step );
			$second_transient = Migration_Status::transient();
			wp_set_current_user( 1 );
			if ( 'running' !== Migration_Status::current()['state'] || Migration_Status::transient() === $second_transient ) {
				throw new RuntimeException( "Step '$step': the first user's status should be theirs." );
			}
			wpcom_migration_e2e_expect_requests( 'status', 2, $step );
			break;

		case 'status-cache-ttl':
			// Kept for as long as WordPress.com says to wait, within bounds,
			// or a minute when it doesn't say.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			$cases = array(
				array( 30, 30 ),
				array( 1, Migration_Status::MIN_TTL ),
				array( 99999, Migration_Status::MAX_TTL ),
				array( null, Migration_Status::SETTLED_TTL ),
				array( '5', Migration_Status::SETTLED_TTL ),
			);
			foreach ( $cases as $case ) {
				wpcom_migration_e2e_status(
					array(
						'state'      => 'running',
						'poll_after' => $case[0],
					)
				);
				Migration_Status::current();
				$ttl = (int) get_option( '_transient_timeout_' . Migration_Status::transient() ) - time();
				if ( abs( $ttl - $case[1] ) > 2 ) {
					throw new RuntimeException( "Step '$step': poll_after " . wp_json_encode( $case[0] ) . " should keep the status for {$case[1]}s, not {$ttl}s." );
				}
			}
			// A failed fetch isn't kept: the next request asks again.
			wpcom_migration_e2e_status( 'fail' );
			Migration_Status::current();
			if ( false !== get_transient( Migration_Status::transient() ) ) {
				throw new RuntimeException( "Step '$step': an unknown status should not be kept." );
			}
			break;

		case 'status-unknown':
			// No answer isn't no migration: nothing is shown or offered on
			// the strength of it. No status is kept; the failure is, for the
			// site, so the next requests don't wait on WordPress.com again
			// until it runs out. Then an answer offers the start.
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status( 'fail' );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, 'Your migration is under way.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'set up your new site on WordPress.com first', $step );
			if ( false !== get_transient( Migration_Status::transient() ) ) {
				throw new RuntimeException( "Step '$step': an unknown status should not be kept." );
			}
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );

			// The next request asks nothing while the failure is kept.
			delete_option( 'wpcom_migration_e2e_status_response' );
			$memo = new ReflectionProperty( Migration_Status::class, 'statuses' );
			$memo->setAccessible( true );
			$memo->setValue( null, array() );
			if ( null !== Migration_Status::current() ) {
				throw new RuntimeException( "Step '$step': the kept failure should answer the next request." );
			}
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );

			// Once it runs out, the next request asks again, past a stored
			// entry that holds no status.
			update_option( '_transient_timeout_' . Migration_Status::FAILED_TRANSIENT, time() - 1, false );
			set_transient( Migration_Status::transient(), array( 'status' => null ), MINUTE_IN_SECONDS );
			$memo->setValue( null, array() );
			if ( ! Migration_Status::reports_none() ) {
				throw new RuntimeException( "Step '$step': the next request should ask again and get an answer." );
			}
			wpcom_migration_e2e_expect_requests( 'status', 2, $step );

			foreach ( array( '<html>Bad gateway</html>', '{"state":"exploded"}', '{"progress":{"message":"x"}}' ) as $body ) {
				wpcom_migration_e2e_status( $body );
				if ( null !== Migration_Status::current() ) {
					throw new RuntimeException( "Step '$step': should not understand $body" );
				}
			}
			break;

		case 'start-status-unknown':
			// A completed migration started again would make a second site:
			// without an answer, the handler doesn't start.
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status( 'fail' );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-status-unknown':
			wpcom_migration_e2e_expect_turned_away( $step );
			// The status is asked first; without it, where the migration goes
			// isn't asked, so a slow WordPress.com costs one wait, not two.
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );
			wpcom_migration_e2e_expect_requests( 'destination', 0, $step );
			wpcom_migration_e2e_status( null );
			break;

		case 'status-request':
			// Signed as the user, for this site, with certificates checked
			// even where the connection skips them.
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 1 );
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			$status = Migration_Status::current();
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 0 );
			$last = get_option( 'wpcom_migration_e2e_status_last' );
			if ( 'running' !== $status['state'] || 'GET' !== $last['method'] || true !== $last['sslverify'] || 0 !== $last['redirection'] || 10 !== $last['timeout'] ) {
				throw new RuntimeException( "Step '$step': unexpected request: " . wp_json_encode( $last ) );
			}
			if ( false === strpos( $last['url'], 'source_url=' . rawurlencode( rawurlencode( home_url() ) ) ) && false === strpos( $last['url'], 'source_url=' . rawurlencode( home_url() ) ) ) {
				throw new RuntimeException( "Step '$step': the request should name this site: " . $last['url'] );
			}
			if ( false !== has_filter( 'jetpack_client_verify_ssl_certs', array( Migration_Start::class, 'verify_ssl_certs' ) ) ) {
				throw new RuntimeException( "Step '$step': the filter should be removed after the request." );
			}
			break;

		case 'status-route':
			// The script's route answers whoever may migrate the site, with
			// the REST nonce, and only with what the script needs.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status(
				array(
					'state'      => 'running',
					'progress'   => array( 'message' => 'Copying media' ),
					'site'       => array( 'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL ),
					'poll_after' => 1,
				)
			);
			$response = wpcom_migration_e2e_status_route( true );
			wpcom_migration_e2e_expect_rest_status( $response, 200, $step );
			$expected = array(
				'state'           => 'running',
				'started'         => false,
				'assisted'        => false,
				'source_mismatch' => false,
				'steps'           => array( 'Creating your site', 'Checking your site', 'Copying your site', 'Finishing up' ),
				'step'            => 2,
				'percent'         => null,
				'poll_after'      => Migration_Status::MIN_TTL,
			);
			// The status fields come first; the screen's follow.
			$data   = $response->get_data();
			$leader = array_slice( $data, 0, count( $expected ) );
			$follow = $data['links']['follow'];
			if ( $leader !== $expected || 'progress' !== $data['screen'] || true !== $data['poll'] || WPCOM_MIGRATION_E2E_MANAGE_URL !== $follow ) {
				throw new RuntimeException( "Step '$step': unexpected answer: " . wp_json_encode( $data ) );
			}

			wpcom_migration_e2e_status( 'fail' );
			$response = wpcom_migration_e2e_status_route( true );
			wpcom_migration_e2e_expect_rest_status( $response, 200, $step );
			if ( null !== $response->get_data()['state'] || Migration_Status::RETRY_AFTER !== $response->get_data()['poll_after'] ) {
				throw new RuntimeException( "Step '$step': an unknown status should answer no state, and to wait: " . wp_json_encode( $response->get_data() ) );
			}

			// It says whether a start is under way, for the started screen.
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_status( null );
			if ( true !== wpcom_migration_e2e_status_route( true )->get_data()['started'] ) {
				throw new RuntimeException( "Step '$step': the route should say the start is under way." );
			}
			Migration_Start::forget();
			if ( false !== wpcom_migration_e2e_status_route( true )->get_data()['started'] ) {
				throw new RuntimeException( "Step '$step': the route should say the start is over." );
			}
			break;

		case 'status-route-disabled':
			// With the start switched off, the route isn't there.
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			$response = wpcom_migration_e2e_status_route( true );
			wpcom_migration_e2e_expect_rest_status( $response, 404, $step );
			wpcom_migration_e2e_expect_requests( 'status', 0, $step );
			break;

		case 'status-route-no-nonce':
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			update_option( 'wpcom_migration_e2e_status_requests', 0 );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_status_route( false ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'status', 0, $step );
			break;

		case 'status-route-no-cookie':
			// Only the screen's script asks: without the logged-in cookie,
			// the nonce alone is refused.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			update_option( 'wpcom_migration_e2e_status_requests', 0 );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_status_route( true, false ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'status', 0, $step );
			break;

		case 'status-route-app-password':
			// An application password is refused, with or without the nonce.
			// The valid cookie is sent too, so only the app password can be
			// what refuses it.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			update_option( 'wpcom_migration_e2e_status_requests', 0 );
			wpcom_migration_e2e_authenticate_with_app_password();
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_status_route( false ), 403, $step );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_status_route( true ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'status', 0, $step );
			break;

		case 'status-route-editor':
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			$editor_id = wpcom_migration_e2e_user( 'e2e-editor', 'editor' );
			wp_set_current_user( $editor_id );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			update_option( 'wpcom_migration_e2e_status_requests', 0 );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_status_route( true ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'status', 0, $step );
			break;

		case 'start-limit-reached':
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				409,
				array(
					'code'    => 'preview_site_limit_reached',
					'message' => 'Confirm your email address to create more preview sites.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-limit-reached':
			// A refusal that trying again won't change, explained in the
			// plugin's words, never WordPress.com's message.
			wpcom_migration_e2e_expect_redirect( 'refused', 'preview_site_limit_reached', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'refused';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'preview_site_limit_reached';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'create another preview site for your account', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Confirm your email address to create more preview sites.', $step );
			break;

		case 'start-busy':
			// Another preview being made for the user passes: trying again
			// helps.
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				409,
				array(
					'code'    => 'preview_site_busy',
					'message' => 'Busy.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-busy':
			wpcom_migration_e2e_expect_redirect( 'failed', 'preview_site_busy', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'start-not-queued':
			// The preview and the run are set up, but the copy wasn't queued:
			// trying again queues it.
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				503,
				array(
					'code'    => Migration_Start::NOT_QUEUED_CODE,
					'message' => 'Not queued.',
					'data'    => array( 'status' => 503 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-not-queued':
			// A warning in the plugin's words, not an error.
			wpcom_migration_e2e_expect_redirect( 'failed', Migration_Start::NOT_QUEUED_CODE, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = Migration_Start::NOT_QUEUED_CODE;
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, '<div class="notice notice-warning inline is-dismissible"><p><strong>WordPress.com has set up your site but couldn&#39;t start copying it yet.</strong> Wait a moment, then press Start migration.</p></div>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Not queued.', $step );
			break;

		case 'render-refusals':
			// Refusals WordPress.com explains get plain words; others keep
			// their code.
			$cases = array(
				array( 'refused', 'preview_site_limit_reached', 'create another preview site for your account' ),
				array( 'failed', 'preview_site_rate_limited', 'Too many preview sites were created recently.' ),
				array( 'refused', 'preview_site_blocked', '<code>preview_site_blocked</code>' ),
				array( 'failed', 'preview_site_busy', 'Another preview site is being created for your account.' ),
				array( 'failed', Migration_Start::NOT_QUEUED_CODE, 'set up your site but couldn&#39;t start copying it yet.' ),
				array( 'refused', 'e2e_unknown_code', '<code>e2e_unknown_code</code>' ),
			);
			foreach ( $cases as $case ) {
				$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = $case[0];
				$_GET[ Migration_Start::CODE_QUERY_ARG ]   = $case[1];
				wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), $case[2], $step );
			}
			break;

		case 'status-forgotten-on-authorize':
			// Connecting again, perhaps as another account, asks again.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			Migration_Status::current();
			do_action( 'jetpack_user_authorized', array() );
			if ( false !== get_transient( Migration_Status::transient() ) ) {
				throw new RuntimeException( "Step '$step': authorizing should forget the stored status." );
			}
			break;

		case 'status-forgotten-on-disconnect':
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			Migration_Status::current();
			add_filter( 'jetpack_connection_disconnect_site_wpcom', '__return_false' );
			Connection::disconnect();
			if ( false !== get_transient( Migration_Status::transient() ) ) {
				throw new RuntimeException( "Step '$step': disconnecting should forget the stored status." );
			}
			break;

		case 'status-forgotten-on-deactivation':
			// Every user's stored status goes with the plugin.
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$second = wpcom_migration_e2e_user( 'e2e-second-admin', 'administrator' );
			set_transient( Migration_Status::TRANSIENT_PREFIX . '1', array( 'status' => null ), HOUR_IN_SECONDS );
			set_transient( Migration_Status::TRANSIENT_PREFIX . $second, array( 'status' => null ), HOUR_IN_SECONDS );
			add_filter( 'jetpack_connection_disconnect_site_wpcom', '__return_false' );
			deactivate_plugins( 'wpcom-migration/wpcom_migration.php' );
			// Deleted from the table, which this request's cache doesn't see.
			global $wpdb;
			foreach ( array( 1, $second ) as $user_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the table itself.
				$left = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . Migration_Status::TRANSIENT_PREFIX . $user_id ) );
				if ( '0' !== (string) $left ) {
					throw new RuntimeException( "Step '$step': deactivating should forget user $user_id's status." );
				}
			}
			break;

		case 'status-assisted':
			// Assisted, in any unfinished state: the screen links to the site
			// and offers no start, key or retry, even over a start under way
			// or a failed connection.
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_destination( null );
			$cases = array(
				'failed'                 => array(
					'state'      => 'failed',
					'assisted'   => true,
					'error'      => array( 'message' => 'The copy stopped.' ),
					'findings'   => array( array( 'code' => Migration_Status::CONNECTION_FAILED_FINDING ) ),
					'site'       => array(
						'blog_id'    => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED,
						'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL,
					),
					'poll_after' => 30,
				),
				'ready, with no preview' => array(
					'state'      => 'ready',
					'assisted'   => true,
					'preview'    => null,
					'site'       => array(
						'blog_id'    => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED,
						'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL,
					),
					'poll_after' => null,
				),
			);
			foreach ( $cases as $case => $body ) {
				wpcom_migration_e2e_status( $body );
				$html = wpcom_migration_e2e_render_start_screen();
				wpcom_migration_e2e_expect_contains( $html, 'migration team is taking care of moving your site', "$step ($case)" );
				wpcom_migration_e2e_expect_contains( $html, 'href="' . WPCOM_MIGRATION_E2E_MANAGE_URL . '" target="_blank" rel="noreferrer"><span class="wpcom-migration-external-link__contents">Open your site on WordPress.com</span>', "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'Migration Key', "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, Key_Page::page_url(), "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'Continue on WordPress.com', "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'needs your attention', "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'Head over to WordPress.com to start', "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, "$step ($case)" );
				wpcom_migration_e2e_expect_primary_count( $html, 0, "$step ($case)" );
				wpcom_migration_e2e_expect_reload( $html, true, "$step ($case)" );
				$data = wpcom_migration_e2e_status_route( true )->get_data();
				if ( true !== $data['assisted'] || $body['state'] !== $data['state'] || false !== $data['source_mismatch'] ) {
					throw new RuntimeException( "Step '$step' ($case): the route should say the team has it: " . wp_json_encode( $data ) );
				}
			}
			Migration_Start::forget();

			// Nothing starts while the team has it.
			foreach ( $cases as $case => $body ) {
				wpcom_migration_e2e_status( $body );
				if ( Migration_Start::is_started() || Migration_Start::can_start() ) {
					throw new RuntimeException( "Step '$step' ($case): nothing should start while the team has it." );
				}
				wpcom_migration_e2e_expect_not_contains( wpcom_migration_e2e_render_start_screen(), 'value="' . Migration_Start::START_ACTION . '"', "$step ($case)" );
			}

			// Without a link to the site, the screen has none.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'running',
					'assisted' => true,
					'site'     => array( 'manage_url' => 'https://e2e.example/phish' ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'migration team is taking care of moving your site', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Open your site on WordPress.com', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'e2e.example/phish', $step );

			// Completed shows the usual completed screen, assisted or not.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'completed',
					'assisted' => true,
					'preview'  => array( 'share_url' => 'https://preview-e2e.wpcomstaging.com/?share=e2e' ),
					'site'     => array( 'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Preview your site', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'taking care of moving your site', $step );
			if ( false !== wpcom_migration_e2e_status_route( true )->get_data()['assisted'] ) {
				throw new RuntimeException( "Step '$step': a completed migration should not count as with the team." );
			}

			// None or cancelled: the usual screen, with a start.
			foreach ( array( 'none', 'cancelled' ) as $state ) {
				wpcom_migration_e2e_status(
					array(
						'state'    => $state,
						'assisted' => true,
					)
				);
				$html = wpcom_migration_e2e_render_start_screen();
				wpcom_migration_e2e_expect_not_contains( $html, 'taking care of moving your site', "$step ($state)" );
				wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', "$step ($state)" );
				if ( ! Migration_Status::reports_none() || false !== wpcom_migration_e2e_status_route( true )->get_data()['assisted'] ) {
					throw new RuntimeException( "Step '$step' ($state): with nothing to work on, the team should not have it." );
				}
			}
			wpcom_migration_e2e_status( null );
			break;

		case 'status-not-assisted':
			// Only a true bool counts as assisted.
			wpcom_migration_e2e_destination( null );
			foreach ( array(
				'false'    => false,
				'missing'  => null,
				'a string' => 'true',
				'a number' => 1,
				'a list'   => array( true ),
			) as $case => $assisted ) {
				$body = array(
					'state'    => 'failed',
					'findings' => array( array( 'label' => 'Disk full' ) ),
				);
				if ( null !== $assisted ) {
					$body['assisted'] = $assisted;
				}
				wpcom_migration_e2e_status( $body );
				$html = wpcom_migration_e2e_render_start_screen();
				wpcom_migration_e2e_expect_contains( $html, 'needs your attention', "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'taking care of moving your site', "$step ($case)" );
				wpcom_migration_e2e_expect_reload( $html, true, "$step ($case)" );
				if ( false !== Migration_Status::current()['assisted'] ) {
					throw new RuntimeException( "Step '$step' ($case): assisted should be kept as false." );
				}
				if ( false !== wpcom_migration_e2e_status_route( true )->get_data()['assisted'] ) {
					throw new RuntimeException( "Step '$step' ($case): the route should say the team doesn't have it." );
				}
			}

			// Unknown status: the route answers null.
			wpcom_migration_e2e_status( 'fail' );
			if ( null !== wpcom_migration_e2e_status_route( true )->get_data()['assisted'] ) {
				throw new RuntimeException( "Step '$step': an unknown status should answer no assisted." );
			}
			wpcom_migration_e2e_status( null );
			break;

		case 'status-source-mismatch':
			// Old address: the notice wins even over a start under way, offers
			// the key (not reconnecting), and asks nothing again. Nothing is
			// stored, so the next visit asks again.
			wpcom_migration_e2e_mark_started();
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status_mismatch();
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'WordPress.com has an old address for this site, so it can&#8217;t start or show your migration from here.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'You can still migrate by copying over the migration key.', $step );
			wpcom_migration_e2e_expect_contains( $html, '<a class="wpcom-migration-button" href="' . esc_url( Key_Page::page_url() ) . '">Add Migration Key</a>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Connect_Page::CONNECT_ACTION . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Reconnect', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'The source site does not match.', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_reload( $html, false, $step );
			wpcom_migration_e2e_expect_requests( 'status', 1, $step );
			if ( false !== get_transient( Migration_Status::transient() ) ) {
				throw new RuntimeException( "Step '$step': the refusal should not be kept." );
			}

			// The route reports it too. Nothing is cached, so
			// the next request asks WordPress.com again.
			$data = wpcom_migration_e2e_status_route( true )->get_data();
			if ( true !== $data['source_mismatch'] || null !== $data['state'] || null !== $data['assisted'] ) {
				throw new RuntimeException( "Step '$step': the route should say the address differs: " . wp_json_encode( $data ) );
			}
			Migration_Status::forget();
			wpcom_migration_e2e_status_route( true );
			wpcom_migration_e2e_expect_requests( 'status', 2, $step );
			Migration_Start::forget();

			// With no start under way, the mismatch alone holds off a start.
			wpcom_migration_e2e_status_mismatch();
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'WordPress.com has an old address for this site', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_contains( $html, '>Add Migration Key</a>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			if ( Migration_Start::is_started() || Migration_Start::can_start() ) {
				throw new RuntimeException( "Step '$step': nothing should start while the address differs." );
			}
			if ( true !== wpcom_migration_e2e_status_route( true )->get_data()['source_mismatch'] ) {
				throw new RuntimeException( "Step '$step': the route should say the address differs with no start under way." );
			}

			// Where no start would be offered anyway, the screen and route are
			// unchanged. Here, a key is stored.
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			wpcom_migration_e2e_status_mismatch();
			$html = wpcom_migration_e2e_render_start_screen();
			$data = wpcom_migration_e2e_status_route( true )->get_data();
			Exporter::discard_public_key();
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Manage Migration Key', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'old address', $step );
			if ( false !== $data['source_mismatch'] ) {
				throw new RuntimeException( "Step '$step' (key stored): the route should not say the address differs." );
			}

			// Without OpenSSL or certificate checks: the set-up-on-WordPress.com
			// screen.
			foreach ( array( 'no OpenSSL', 'no certificate checks' ) as $case ) {
				if ( 'no OpenSSL' === $case ) {
					Utils::override_key_auth_required_for_tests( false );
				} else {
					Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 1 );
				}
				wpcom_migration_e2e_status_mismatch();
				$html = wpcom_migration_e2e_render_start_screen();
				$data = wpcom_migration_e2e_status_route( true )->get_data();
				if ( 'no OpenSSL' === $case ) {
					Utils::override_key_auth_required_for_tests( null );
				} else {
					Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 0 );
				}
				wpcom_migration_e2e_expect_contains( $html, 'set up your new site on WordPress.com first', "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'old address', "$step ($case)" );
				if ( false !== $data['source_mismatch'] ) {
					throw new RuntimeException( "Step '$step' ($case): the route should not say the address differs." );
				}
			}

			// Any other refusal, even a 403, is just unknown.
			wpcom_migration_e2e_status(
				array(
					'code' => 'e2e_forbidden',
					'data' => array( 'status' => 403 ),
				),
				403
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, 'old address', $step );
			if ( false !== wpcom_migration_e2e_status_route( true )->get_data()['source_mismatch'] ) {
				throw new RuntimeException( "Step '$step': another refusal should not be a mismatch." );
			}

			// Once WordPress.com answers, the usual screen returns.
			wpcom_migration_e2e_status( null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, 'old address', $step );
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			break;

		case 'status-fallback-steps':
			// Without WordPress.com's steps, the bar shows the same four labels.
			$labels = array( 'Creating your site', 'Checking your site', 'Copying your site', 'Finishing up' );
			$cases  = array(
				'started, nothing reported' => array( null, 1 ),
				'creating the site'         => array( array( 'state' => 'creating_site' ), 1 ),
				'set up and waiting'        => array(
					array(
						'state' => 'ready',
						'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
					),
					1,
				),
				'running'                   => array( array( 'state' => 'running' ), 2 ),
			);
			foreach ( $cases as $case => $expected ) {
				wpcom_migration_e2e_mark_started();
				wpcom_migration_e2e_status( $expected[0] );
				$html = wpcom_migration_e2e_render_start_screen();
				if ( 4 !== substr_count( $html, '<li class="wpcom-migration-steps__step' ) ) {
					throw new RuntimeException( "Step '$step' ($case): expected four steps." );
				}
				foreach ( $labels as $index => $label ) {
					wpcom_migration_e2e_expect_contains( $html, '>' . $label . '</li>', "$step ($case)" );
				}
				wpcom_migration_e2e_expect_contains( $html, 'aria-valuetext="Step ' . $expected[1] . ' of 4: ' . $labels[ $expected[1] - 1 ] . '"', "$step ($case)" );
				$data = wpcom_migration_e2e_status_route( true )->get_data();
				if ( $labels !== $data['steps'] || $expected[1] !== $data['step'] ) {
					throw new RuntimeException( "Step '$step' ($case): the route should answer the four steps: " . wp_json_encode( $data ) );
				}
			}
			Migration_Start::forget();
			wpcom_migration_e2e_status( null );
			break;

		case 'status-bad-translation-sentences':
			// A translation with bad placeholders falls back to the original;
			// a good one is used.
			$sentence     = 'Connect %s to it, so visitors reach your new site. Keep this plugin active until your domain points to WordPress.com.';
			$translations = array(
				$sentence    => 'Verbinde %2$s mit %s.',
				'Connect %s' => '%1$s %2$s verbinden',
			);
			$translate    = static function ( $translation, $text, $domain ) use ( &$translations ) {
				return 'wpcom-migration' === $domain && isset( $translations[ $text ] ) ? $translations[ $text ] : $translation;
			};
			add_filter( 'gettext', $translate, 10, 3 );
			wpcom_migration_e2e_status(
				array(
					'state'   => 'completed',
					'preview' => null,
					'domain'  => array(
						'source_domain' => 'example.com',
						'connect_url'   => 'https://wordpress.com/setup/domain/use-my-domain',
					),
				)
			);
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Turns a warning into a failure.
			set_error_handler(
				static function ( $errno, $errstr ) use ( $step ) {
					throw new RuntimeException( "Step '$step': " . $errstr );
				}
			);
			$html = wpcom_migration_e2e_render_start_screen();
			restore_error_handler();
			wpcom_migration_e2e_expect_contains( $html, 'Connect <strong>example.com</strong> to it', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect example.com', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Verbinde', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'verbinden', $step );

			$translations = array(
				$sentence    => 'Verbinde %1$s mit deiner neuen Website.',
				'Connect %s' => '%s verbinden',
			);
			Migration_Status::forget();
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Verbinde <strong>example.com</strong> mit deiner neuen Website.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'example.com verbinden', $step );
			remove_filter( 'gettext', $translate, 10 );

			// checked_format() itself.
			$checks = array(
				array( '%s', 1, true ),
				array( '%1$s and %1$s', 1, true ),
				array( '100%% %s', 1, true ),
				array( '%s %s', 1, false ),
				array( '%2$s', 1, false ),
				array( '%0$s', 1, false ),
				array( '%1$s 50%', 1, false ),
				array( '%5.2f', 1, false ),
				// Values are strings by default: no %d.
				array( '%d', 1, false ),
				array( '%1$d', 1, false ),
				// Unless the caller allows 'ds'.
				array( '%d', 1, true, 'ds' ),
				array( '%1$d', 1, true, 'ds' ),
				array( '%s', 1, true, 'ds' ),
				array( '%2$d of %1$d', 2, true, 'ds' ),
				array( '%1$s: %2$d', 2, true, 'ds' ),
				array( '%3$d', 2, false, 'ds' ),
				array( '%d %d', 1, false, 'ds' ),
				array( '%5.2f', 1, false, 'ds' ),
				array( '%u', 1, false, 'ds' ),
			);
			foreach ( $checks as $check ) {
				$fits = 'original' !== Settings_Page::checked_format( $check[0], 'original', $check[1], $check[3] ?? 's' );
				if ( $check[2] !== $fits ) {
					throw new RuntimeException( "Step '$step': " . $check[0] . ( $check[2] ? ' should fit.' : ' should not fit.' ) );
				}
			}

			// Falls back to the given original only when placeholders don't fit.
			$translations = array( 'Connected as %s' => 'Verbunden als %d' );
			add_filter( 'gettext', $translate, 10, 3 );
			/* translators: %s: the WordPress.com account's display name. */
			$bad          = Settings_Page::checked_format( __( 'Connected as %s', 'wpcom-migration' ), 'Connected as %s', 1 );
			$translations = array( 'Connected as %s' => 'Verbunden als %s' );
			/* translators: %s: the WordPress.com account's display name. */
			$good = Settings_Page::checked_format( __( 'Connected as %s', 'wpcom-migration' ), 'Connected as %s', 1 );
			remove_filter( 'gettext', $translate, 10 );
			if ( 'Connected as %s' !== $bad || 'Verbunden als %s' !== $good ) {
				throw new RuntimeException( "Step '$step': checked_format() should keep a sound translation and give way to the untranslated text: $bad, $good." );
			}

			// The blog ID is an int, so %d fits, as existing translations use.
			$translations = array( 'WordPress.com blog ID: %d' => 'WordPress.com-Blog-ID: %s (%s)' );
			add_filter( 'gettext', $translate, 10, 3 );
			/* translators: %d: WordPress.com blog ID. */
			$bad          = Settings_Page::checked_format( __( 'WordPress.com blog ID: %d', 'wpcom-migration' ), 'WordPress.com blog ID: %d', 1, 'ds' );
			$translations = array( 'WordPress.com blog ID: %d' => 'WordPress.com-Blog-ID: %d' );
			/* translators: %d: WordPress.com blog ID. */
			$good = Settings_Page::checked_format( __( 'WordPress.com blog ID: %d', 'wpcom-migration' ), 'WordPress.com blog ID: %d', 1, 'ds' );
			remove_filter( 'gettext', $translate, 10 );
			if ( 'WordPress.com blog ID: %d' !== $bad || 'WordPress.com-Blog-ID: %d' !== $good ) {
				throw new RuntimeException( "Step '$step': the blog ID's format should keep a sound translation and give way to the untranslated text: $bad, $good." );
			}

			// Every call's fallback must match its msgid.
			$pairs = wpcom_migration_e2e_untranslated_fallbacks( WP_PLUGIN_DIR . '/wpcom-migration' );
			if ( count( $pairs ) < 20 ) {
				throw new RuntimeException( "Step '$step': expected the checked formats, found " . count( $pairs ) . '.' );
			}
			foreach ( $pairs as $where => $pair ) {
				if ( $pair[0] !== $pair[1] ) {
					throw new RuntimeException( "Step '$step': $where: the untranslated text should be the msgid: " . wp_json_encode( $pair ) );
				}
			}

			// Two calls on one line are both read; a format in a variable
			// outside render_sentence() fails.
			$fixture = trailingslashit( get_temp_dir() ) . 'wpcom-migration-e2e-fallbacks';
			wp_mkdir_p( $fixture . '/connection' );
			wp_mkdir_p( $fixture . '/reprint' );
			$two = "<?php\nSettings_Page::checked_format( __( 'A %s', 'wpcom-migration' ), 'A %s', 1 ) . Settings_Page::checked_format( __( 'B %s', 'wpcom-migration' ), 'B %s', 1 );\n";
			file_put_contents( $fixture . '/connection/two.php', $two ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A test fixture.
			if ( 2 !== count( wpcom_migration_e2e_untranslated_fallbacks( $fixture ) ) ) {
				throw new RuntimeException( "Step '$step': two calls on one line should both be read." );
			}
			$variable = "<?php\nclass Settings_Page {\n\tpublic static function other( \$text, \$original ) {\n\t\treturn self::checked_format( \$text, \$original, 1 );\n\t}\n}\n";
			file_put_contents( $fixture . '/reprint/class-settings-page.php', $variable ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A test fixture.
			$failed = false;
			try {
				wpcom_migration_e2e_untranslated_fallbacks( $fixture );
			} catch ( RuntimeException $e ) {
				$failed = true;
			}
			wp_delete_file( $fixture . '/connection/two.php' );
			wp_delete_file( $fixture . '/reprint/class-settings-page.php' );
			if ( ! $failed ) {
				throw new RuntimeException( "Step '$step': a format in a variable outside render_sentence() should fail." );
			}
			wpcom_migration_e2e_status( null );
			break;

		case 'start-assisted':
			// An assisted answer: nothing starts here.
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				200,
				array(
					'state'    => 'failed',
					'assisted' => true,
					'site'     => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-assisted':
			wpcom_migration_e2e_expect_redirect( 'refused', 'migration_assisted', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'refused';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'migration_assisted';
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), 'team is already taking care of this site&#39;s migration', $step );
			break;

		case 'start-assisted-no-state':
			// Assisted wins whatever the state, even with none.
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer( 200, array( 'assisted' => true ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-assisted-no-state':
			wpcom_migration_e2e_expect_redirect( 'refused', 'migration_assisted', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'start-source-mismatch':
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				409,
				array(
					'code'    => Migration_Status::SOURCE_MISMATCH_CODE,
					'message' => 'The source site does not match.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-source-mismatch':
			// Trying again won't help: the key is the way on.
			wpcom_migration_e2e_expect_redirect( 'refused', Migration_Status::SOURCE_MISMATCH_CODE, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'refused';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = Migration_Status::SOURCE_MISMATCH_CODE;
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'WordPress.com has an old address for this site, so it can&#39;t start your migration from here.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'You can still migrate by copying over the migration key: ' . wpcom_migration_e2e_key_link() . '.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'econnect', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'The source site does not match.', $step );

			// A translation with bad placeholders falls back to the original.
			$translate = static function ( $translation, $text, $domain ) {
				return 'wpcom-migration' === $domain && 0 === strpos( $text, 'You can still migrate' ) ? 'Schlüssel: %2$s %d' : $translation;
			};
			add_filter( 'gettext', $translate, 10, 3 );
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Turns a warning into a failure.
			set_error_handler(
				static function ( $errno, $errstr ) use ( $step ) {
					throw new RuntimeException( "Step '$step': " . $errstr );
				}
			);
			$html = wpcom_migration_e2e_render_start_screen();
			restore_error_handler();
			remove_filter( 'gettext', $translate, 10 );
			wpcom_migration_e2e_expect_contains( $html, 'You can still migrate by copying over the migration key: ' . wpcom_migration_e2e_key_link() . '.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Schlüssel', $step );
			break;

		case 'start-in-progress':
			// Another request is creating the preview: retryable, but nothing
			// retries automatically.
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				409,
				array(
					'code'    => 'migration_plugin_start_in_progress',
					'message' => 'Busy.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-in-progress':
			wpcom_migration_e2e_expect_redirect( 'failed', 'migration_plugin_start_in_progress', $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'migration_plugin_start_in_progress';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'notice-warning', $step );
			wpcom_migration_e2e_expect_contains( $html, 'WordPress.com is already starting this site&#39;s migration.</strong> Reload this page in a moment to follow its progress.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'notice-error', $step );
			break;

		case 'start-already-in-progress':
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				409,
				array(
					'code'    => 'site_migration_already_in_progress',
					'message' => 'Busy.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-already-in-progress':
			wpcom_migration_e2e_expect_redirect( 'failed', 'site_migration_already_in_progress', $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'site_migration_already_in_progress';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'notice-warning', $step );
			wpcom_migration_e2e_expect_contains( $html, 'WordPress.com is already starting this site&#39;s migration.</strong> Reload this page in a moment to follow its progress.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'notice-error', $step );
			break;

		case 'start-preview-unavailable':
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				403,
				array(
					'code'    => 'preview_site_unavailable',
					'message' => 'Not for you yet.',
					'data'    => array( 'status' => 403 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-preview-unavailable':
			// Unavailable or blocked: the same notice, offering the key.
			wpcom_migration_e2e_expect_redirect( 'refused', 'preview_site_unavailable', $step );
			wpcom_migration_e2e_expect_not_started( $step );
			foreach ( array( 'preview_site_unavailable', 'preview_site_blocked' ) as $code ) {
				$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'refused';
				$_GET[ Migration_Start::CODE_QUERY_ARG ]   = $code;
				$html                                      = wpcom_migration_e2e_render_start_screen();
				wpcom_migration_e2e_expect_contains( $html, 'WordPress.com can&#39;t create a preview site for this account.', "$step ($code)" );
				wpcom_migration_e2e_expect_contains( $html, 'You can still migrate by copying over the migration key: ' . wpcom_migration_e2e_key_link(), "$step ($code)" );
				wpcom_migration_e2e_expect_contains( $html, '<code>' . $code . '</code>', "$step ($code)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'Not for you yet.', "$step ($code)" );
			}
			break;

		default:
			throw new RuntimeException( 'Unknown start step: ' . $step );
	}
}

/**
 * Turns the start on for this request and renders the screen.
 *
 * @return string
 */
function wpcom_migration_e2e_render_start_screen() {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );
	return wpcom_migration_e2e_render_connect_page();
}

/**
 * Sets what the destination lookup answers, and resets the per-request memo
 * (and the stored status) so the next check asks.
 *
 * @param string|null $body A raw body, "fail" for no answer, or null for the
 *                          mock's default: no site waiting.
 */
function wpcom_migration_e2e_destination( $body ) {
	if ( null === $body ) {
		delete_option( 'wpcom_migration_e2e_destination_response' );
	} else {
		update_option( 'wpcom_migration_e2e_destination_response', $body );
	}
	Continue_Url::forget();
	Migration_Status::forget();
}

/**
 * Sets what the status endpoint answers, and forgets the stored answer so the
 * next check asks.
 *
 * @param array|string|null $body A body to encode, a raw body, "fail" for no
 *                                answer, or null for the mock's default: no
 *                                migration.
 * @param int               $http The HTTP status it answers with.
 */
function wpcom_migration_e2e_status( $body, $http = 200 ) {
	if ( null === $body ) {
		delete_option( 'wpcom_migration_e2e_status_response' );
	} else {
		update_option( 'wpcom_migration_e2e_status_response', is_array( $body ) ? wp_json_encode( $body ) : $body );
	}
	if ( 200 === $http ) {
		delete_option( 'wpcom_migration_e2e_status_status' );
	} else {
		update_option( 'wpcom_migration_e2e_status_status', $http );
	}
	update_option( 'wpcom_migration_e2e_status_requests', 0 );
	Migration_Status::forget();
}

/**
 * Sets the status endpoint to refuse with the old-address error.
 */
function wpcom_migration_e2e_status_mismatch() {
	wpcom_migration_e2e_status(
		array(
			'code'    => Migration_Status::SOURCE_MISMATCH_CODE,
			'message' => 'The source site does not match.',
			'data'    => array( 'status' => 403 ),
		),
		403
	);
}

/**
 * The quiet link to the migration key screen.
 *
 * @param string $label What it reads.
 * @return string
 */
function wpcom_migration_e2e_key_link( $label = 'Add Migration Key' ) {
	return '<a class="wpcom-migration-text-link" href="' . esc_url( Key_Page::page_url() ) . '">' . $label . '</a>';
}

/**
 * Records a start from this site by user 1, just now.
 *
 * @param int|null $blog_id The site the start named, or null for none.
 */
function wpcom_migration_e2e_mark_started( $blog_id = WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ) {
	update_option(
		Migration_Start::STARTED_OPTION,
		array(
			'user_id'    => 1,
			'started_at' => time(),
			'blog_id'    => $blog_id,
		)
	);
}

/**
 * Fails unless the server's screen says to reload for news exactly when its
 * state can change on its own.
 *
 * @param string $html   The screen.
 * @param bool   $reload Whether it should.
 * @param string $step   Step name, for the message.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_expect_reload( $html, $reload, $step ) {
	$line = 'Reload this page to see the latest on your migration.';
	if ( $reload ) {
		wpcom_migration_e2e_expect_contains( $html, $line, $step );
	} else {
		wpcom_migration_e2e_expect_not_contains( $html, $line, $step );
	}
}

/**
 * Asks the status route as the current user, with or without the REST nonce.
 *
 * @param bool      $with_nonce Whether to send the nonce.
 * @param bool|null $cookie     True for the current user's logged-in cookie,
 *                              false for none, null to keep the one set.
 * @return WP_REST_Response
 */
function wpcom_migration_e2e_status_route( $with_nonce, $cookie = true ) {
	if ( true === $cookie ) {
		$_COOKIE[ LOGGED_IN_COOKIE ] = wpcom_migration_e2e_logged_in_cookie( get_current_user_id() );
	} elseif ( false === $cookie ) {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	}

	unset( $_SERVER['HTTP_X_WP_NONCE'], $_REQUEST['_wpnonce'] );
	if ( $with_nonce ) {
		$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
	}

	return rest_do_request( new WP_REST_Request( 'GET', '/wpcom-migration/v1/migration/status' ) );
}

/**
 * Makes a logged-in cookie with a new session, as logging in does.
 *
 * @param int $user_id The user.
 * @return string
 */
function wpcom_migration_e2e_logged_in_cookie( $user_id ) {
	$expiration = time() + HOUR_IN_SECONDS;
	$token      = WP_Session_Tokens::get_instance( $user_id )->create( $expiration );
	return wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token );
}

/**
 * Authenticates as the administrator with an application password, as core
 * does for Basic auth.
 *
 * @throws RuntimeException When core doesn't take it.
 */
function wpcom_migration_e2e_authenticate_with_app_password() {
	add_filter( 'wp_is_application_passwords_available', '__return_true' );
	add_filter( 'application_password_is_api_request', '__return_true' );

	$created = WP_Application_Passwords::create_new_application_password( 1, array( 'name' => 'e2e-async-screen' ) );
	if ( is_wp_error( $created ) ) {
		throw new RuntimeException( 'Could not create the application password: ' . $created->get_error_message() );
	}

	$_SERVER['PHP_AUTH_USER'] = get_userdata( 1 )->user_login;
	$_SERVER['PHP_AUTH_PW']   = $created[0];
	wp_set_current_user( 0 );
	$user_id = wp_validate_application_password( false );
	if ( 1 !== $user_id || null === rest_get_authenticated_app_password() ) {
		throw new RuntimeException( 'The application password should authenticate the administrator.' );
	}
	wp_set_current_user( $user_id );
}


/**
 * Sets what the start endpoint answers.
 *
 * @param int   $status HTTP status.
 * @param array $body   JSON body.
 */
function wpcom_migration_e2e_answer( $status, array $body ) {
	update_option( 'wpcom_migration_e2e_start_status', $status );
	update_option( 'wpcom_migration_e2e_start_response', wp_json_encode( $body ) );
}

/**
 * Sets an endpoint to answer 401, as WordPress.com does for a signature it
 * doesn't accept, and forgets the stored answers.
 *
 * @param string   $endpoint start, status or destination.
 * @param string   $code     The error code.
 * @param string   $message  The error message.
 * @param int|null $offset   Seconds the Date header is ahead of this site's
 *                           clock, or null for no Date header.
 */
function wpcom_migration_e2e_unauthorized( $endpoint, $code, $message, $offset ) {
	$prefix = 'wpcom_migration_e2e_' . $endpoint;
	update_option( $prefix . '_status', 401 );
	update_option(
		$prefix . '_response',
		wp_json_encode(
			array(
				'code'    => $code,
				'message' => $message,
				'data'    => array( 'status' => 401 ),
			)
		)
	);
	if ( null === $offset ) {
		delete_option( $prefix . '_headers' );
	} else {
		update_option( $prefix . '_headers', array( 'date' => gmdate( 'D, d M Y H:i:s', time() + $offset ) . ' GMT' ) );
	}
	update_option( $prefix . '_requests', 0 );
	Continue_Url::forget();
	Migration_Status::forget();
}

/**
 * Puts an endpoint back to the mock's default answer, and forgets the
 * stored answers.
 *
 * @param string $endpoint start, status or destination.
 */
function wpcom_migration_e2e_answer_default( $endpoint ) {
	foreach ( array( '_status', '_response', '_headers' ) as $suffix ) {
		delete_option( 'wpcom_migration_e2e_' . $endpoint . $suffix );
	}
	Continue_Url::forget();
	Migration_Status::forget();
}

/**
 * Makes a user with a role, connected to WordPress.com, and returns its ID.
 *
 * @param string $login The login.
 * @param string $role  The role.
 * @return int
 */
function wpcom_migration_e2e_user( $login, $role ) {
	$user = get_user_by( 'login', $login );
	$id   = $user ? $user->ID : wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password(),
			'role'       => $role,
		)
	);

	$tokens        = Jetpack_Options::get_option( 'user_tokens' );
	$tokens[ $id ] = 'e2e' . $id . 'key.e2e' . $id . 'secret.' . $id;
	Jetpack_Options::update_option( 'user_tokens', $tokens );

	return $id;
}

/**
 * Makes a second connected administrator the current user.
 */
function wpcom_migration_e2e_second_admin() {
	wp_set_current_user( wpcom_migration_e2e_user( 'e2e-second-admin', 'administrator' ) );
}

/**
 * Sends the start handler a request, keeping where it redirected, or that it
 * died, in an option for the next step, with the mocked endpoints' request
 * counts reset. The handler exits.
 *
 * @param string $method POST, or GET to check it's refused.
 * @param array  $fields Fields to post besides the action and nonce.
 */
function wpcom_migration_e2e_post_start( $method = 'POST', array $fields = array() ) {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );

	delete_option( 'wpcom_migration_e2e_last_redirect' );
	delete_option( 'wpcom_migration_e2e_died' );
	foreach ( array( 'start', 'active_plugins', 'status', 'destination' ) as $endpoint ) {
		update_option( 'wpcom_migration_e2e_' . $endpoint . '_requests', 0 );
		delete_option( 'wpcom_migration_e2e_' . $endpoint . '_last' );
	}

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

	wpcom_migration_e2e_post( Migration_Start::START_ACTION, $fields );
	$_SERVER['REQUEST_METHOD'] = $method;
	( new Migration_Start() )->handle_start();
}

/**
 * Fails unless the start handler redirected to the screen with the result.
 *
 * @param string $result The expected result.
 * @param string $code   The expected error code, or '' for none.
 * @param string $step   Step name, for the message.
 * @throws RuntimeException When the redirect differs.
 */
function wpcom_migration_e2e_expect_redirect( $result, $code, $step ) {
	$location = (string) get_option( 'wpcom_migration_e2e_last_redirect' );
	$query    = array();
	wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );

	if ( 0 !== strpos( $location, admin_url( 'admin.php' ) )
		|| ( $query[ Migration_Start::NOTICE_QUERY_ARG ] ?? '' ) !== $result
		|| ( $query[ Migration_Start::CODE_QUERY_ARG ] ?? '' ) !== $code ) {
		throw new RuntimeException( "Step '$step': expected a redirect to the screen with $result" . ( '' !== $code ? " and $code" : '' ) . ', got: ' . $location );
	}
}

/**
 * Fails unless the handler went back to the screen saying it can't start
 * here, having asked nothing.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it did more.
 */
function wpcom_migration_e2e_expect_turned_away( $step ) {
	wpcom_migration_e2e_expect_redirect( 'not_offered', '', $step );
	wpcom_migration_e2e_expect_requests( 'start', 0, $step );
}

/**
 * Fails unless the handler died before asking anything.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it didn't.
 */
function wpcom_migration_e2e_expect_died( $step ) {
	if ( '1' !== get_option( 'wpcom_migration_e2e_died' ) ) {
		throw new RuntimeException( "Step '$step': the request should be refused." );
	}
	delete_option( 'wpcom_migration_e2e_died' );
	wpcom_migration_e2e_expect_requests( 'start', 0, $step );
}

/**
 * Fails unless two values are the same.
 *
 * @param mixed  $expected The expected value.
 * @param mixed  $actual   The value.
 * @param string $step     Step name, for the message.
 * @throws RuntimeException When they differ.
 */
function wpcom_migration_e2e_expect_equals( $expected, $actual, $step ) {
	if ( $expected !== $actual ) {
		throw new RuntimeException( "Step '$step': expected " . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) );
	}
}

/**
 * Fails if a start is recorded as under way.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When one is.
 */
function wpcom_migration_e2e_expect_not_started( $step ) {
	if ( false !== get_option( Migration_Start::STARTED_OPTION ) ) {
		throw new RuntimeException( "Step '$step': only a start that succeeded is recorded." );
	}
}

/**
 * Fails unless a mocked endpoint got the expected number of requests.
 *
 * @param string $endpoint destination, start, status or active_plugins.
 * @param int    $expected Expected count.
 * @param string $step     Step name, for the message.
 * @throws RuntimeException When the count differs.
 */
function wpcom_migration_e2e_expect_requests( $endpoint, $expected, $step ) {
	$count = (int) get_option( 'wpcom_migration_e2e_' . $endpoint . '_requests', 0 );
	if ( $expected !== $count ) {
		throw new RuntimeException( "Step '$step': expected $expected $endpoint request(s), got $count." );
	}
}

/**
 * The msgid and fallback of each checked_format() call and each
 * render_sentence() call with a link in the plugin's own code, keyed by
 * file, line and token. Fails on a call whose fallback isn't a literal,
 * except render_sentence()'s own pass-through call.
 *
 * @param string $plugin_dir The plugin's root.
 * @return array<string, array{0: string, 1: string}>
 * @throws RuntimeException When a call's fallback can't be read.
 */
function wpcom_migration_e2e_untranslated_fallbacks( $plugin_dir ) {
	$pairs = array();
	$files = array_merge( glob( $plugin_dir . '/connection/*.php' ), glob( $plugin_dir . '/reprint/*.php' ) );
	foreach ( $files as $file ) {
		$tokens = array_values(
			array_filter(
				token_get_all( (string) file_get_contents( $file ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
				static function ( $token ) {
					return ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
				}
			)
		);
		// The enclosing named function; closures count as their parent.
		$function = '';
		foreach ( $tokens as $index => $token ) {
			if ( is_array( $token ) && T_FUNCTION === $token[0] && isset( $tokens[ $index + 1 ] ) && is_array( $tokens[ $index + 1 ] ) && T_STRING === $tokens[ $index + 1 ][0] ) {
				$function = $tokens[ $index + 1 ][1];
				continue;
			}
			$after_colons = isset( $tokens[ $index - 1 ] ) && is_array( $tokens[ $index - 1 ] ) && T_DOUBLE_COLON === $tokens[ $index - 1 ][0];
			if ( ! $after_colons || ! is_array( $token ) || T_STRING !== $token[0] || ! in_array( $token[1], array( 'checked_format', 'render_sentence' ), true ) ) {
				continue;
			}
			// The token index tells two calls on one line apart.
			$where = basename( $file ) . ':' . $token[2] . ':' . $index;
			$args  = wpcom_migration_e2e_call_arguments( $tokens, $index + 1 );
			// A sentence without a link has no format.
			if ( 'render_sentence' === $token[1] && count( $args ) < 2 ) {
				continue;
			}
			// render_sentence() passes its arguments through, so its callers are
			// read instead. No other call may pass variables.
			if ( 'checked_format' === $token[1] && 'class-settings-page.php' === basename( $file ) && 'render_sentence' === $function
				&& wpcom_migration_e2e_is_variable( $args[0], '$text' ) && isset( $args[1] ) && wpcom_migration_e2e_is_variable( $args[1], '$original' ) ) {
				continue;
			}
			$fallback = 'checked_format' === $token[1] ? 1 : 2;
			$msgid    = 6 === count( $args[0] ) && is_array( $args[0][0] ) && '__' === $args[0][0][1] ? wpcom_migration_e2e_literal( $args[0][2] ) : null;
			$text     = isset( $args[ $fallback ] ) && 1 === count( $args[ $fallback ] ) ? wpcom_migration_e2e_literal( $args[ $fallback ][0] ) : null;
			if ( null === $msgid || null === $text ) {
				throw new RuntimeException( "$where: write the format as __( '...', 'wpcom-migration' ) and its untranslated text as a literal." );
			}
			$pairs[ $where ] = array( $msgid, $text );
		}
	}
	return $pairs;
}

/**
 * Whether a call's argument is the one variable named.
 *
 * @param array  $arg  The argument's tokens.
 * @param string $name The variable, with its $.
 * @return bool
 */
function wpcom_migration_e2e_is_variable( array $arg, $name ) {
	return 1 === count( $arg ) && is_array( $arg[0] ) && T_VARIABLE === $arg[0][0] && $name === $arg[0][1];
}

/**
 * A call's arguments, each a list of tokens, from its opening parenthesis.
 *
 * @param array $tokens The file's tokens.
 * @param int   $open   Where the opening parenthesis is.
 * @return array<int, array>
 */
function wpcom_migration_e2e_call_arguments( array $tokens, $open ) {
	$args  = array( array() );
	$depth = 0;
	$total = count( $tokens );
	for ( $i = $open; $i < $total; $i++ ) {
		$token = $tokens[ $i ];
		if ( '(' === $token || '[' === $token ) {
			++$depth;
			if ( 1 === $depth ) {
				continue;
			}
		} elseif ( ')' === $token || ']' === $token ) {
			--$depth;
			if ( 0 === $depth ) {
				break;
			}
		} elseif ( ',' === $token && 1 === $depth ) {
			$args[] = array();
			continue;
		}
		$args[ count( $args ) - 1 ][] = $token;
	}
	return $args;
}

/**
 * A single-quoted string literal's value, or null for any other token.
 *
 * @param mixed $token A token.
 * @return string|null
 */
function wpcom_migration_e2e_literal( $token ) {
	if ( ! is_array( $token ) || T_CONSTANT_ENCAPSED_STRING !== $token[0] || "'" !== $token[1][0] ) {
		return null;
	}
	return strtr(
		substr( $token[1], 1, -1 ),
		array(
			'\\\\' => '\\',
			"\\'"  => "'",
		)
	);
}
