<?php
/**
 * Drives starting the migration from the screen inside Playground, one step
 * per runPHP call. http-mock.php answers WordPress.com's destination and
 * start endpoints with what each step stores.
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

use Automattic\WPCOM_Migration\Continue_Url;
use Automattic\WPCOM_Migration\Migration_Start;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use WordPress\Reprint\Server\PublicKeyServer;
use WordPress\Reprint\Server\Utils;

// The connection steps plant the tokens, and bring the shared helpers.
require_once __DIR__ . '/connection-steps.php';

// A site the user set up on WordPress.com before coming here.
const WPCOM_MIGRATION_E2E_MATCHED = '{"matched":true,"url":"https://my.wordpress.com/sites/example.wordpress.com","ttl":3600}';
// The preview site WordPress.com makes, once it names it.
const WPCOM_MIGRATION_E2E_PREVIEW = '{"matched":true,"url":"https://my.wordpress.com/sites/preview-e2e.wordpress.com","ttl":300}';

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
				throw new RuntimeException( "Step '$step': expected a stored answer of no site waiting." );
			}
			update_option( 'wpcom_migration_e2e_destination_response', WPCOM_MIGRATION_E2E_MATCHED );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-stale-answer':
			wpcom_migration_e2e_expect_turned_away( $step );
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

		case 'start-source-not-ready':
			wpcom_migration_e2e_answer(
				409,
				array(
					'code'    => 'source_not_ready',
					'message' => 'Not yet.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-source-not-ready':
			wpcom_migration_e2e_expect_redirect( 'failed', 'source_not_ready', $step );
			// The plugin told WordPress.com again which plugins use the connection.
			wpcom_migration_e2e_expect_requests( 'active_plugins', 1, $step );
			$active = get_option( 'jetpack_connection_active_plugins' );
			if ( ! is_array( $active ) || ! isset( $active[ WPCOM_MIGRATION_SLUG ] ) ) {
				throw new RuntimeException( "Step '$step': the active plugins option should list the plugin: " . wp_json_encode( $active ) );
			}
			wpcom_migration_e2e_expect_not_started( $step );

			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'source_not_ready';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'The migration could not start.', $step );
			wpcom_migration_e2e_expect_contains( $html, '<code>source_not_ready</code>', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Try again in a moment.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Not yet.', $step );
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
			wpcom_migration_e2e_expect_redirect( 'failed', 'wpcom_unreachable', $step );
			wpcom_migration_e2e_expect_not_started( $step );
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
			if ( true !== $started ) {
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
			wpcom_migration_e2e_answer( 201, array( 'state' => 'creating_site' ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-start':
			// The start is now under way for the steps after this one.
			wpcom_migration_e2e_expect_redirect( 'started', '', $step );
			$last = get_option( 'wpcom_migration_e2e_start_last' );
			$body = json_decode( (string) $last['body'], true );
			if ( 'POST' !== $last['method'] || true !== $last['sslverify'] || 30 !== $last['timeout'] || 0 !== $last['redirection'] ) {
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
			if ( false !== get_transient( Continue_Url::transient() ) ) {
				throw new RuntimeException( "Step '$step': a start should forget the stored answer, so the button finds the new site." );
			}
			$started = get_option( Migration_Start::STARTED_OPTION );
			if ( ! Migration_Start::is_started() || 1 !== $started['user_id'] ) {
				throw new RuntimeException( "Step '$step': the start should be recorded: " . wp_json_encode( $started ) );
			}
			break;

		case 'render-started-destination-behind':
			// WordPress.com hasn't named the new site yet: the screen says the
			// migration has started, and offers no second start.
			wpcom_migration_e2e_destination( null );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'started';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Your migration has started. We&#39;ll email you when your site is ready to preview.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Your migration has started. Follow it on WordPress.com.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			break;

		case 'render-started':
			// Once WordPress.com names it, the button leads to the new site.
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_PREVIEW );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Your migration has started. Follow it on WordPress.com.', $step );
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
			wpcom_migration_e2e_expect_contains( $html, 'Your migration has started.', $step );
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
			// WordPress.com installs the key through the REST route: the start
			// is over, and the screen is the one for an installed key.
			Exporter::store_public_key( PublicKeyServer::assert_valid_public_key( wpcom_migration_e2e_public_key() ), 'api' );
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_PREVIEW );
			$html = wpcom_migration_e2e_render_start_screen();
			if ( false !== get_option( Migration_Start::STARTED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': the start should be forgotten once the key is in place." );
			}
			wpcom_migration_e2e_expect_not_contains( $html, 'Your migration has started.', $step );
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
			wpcom_migration_e2e_expect_not_contains( $html, 'Your migration has started.', $step );
			if ( false !== get_option( Migration_Start::STARTED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': a lapsed start should be forgotten." );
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
 * Sets what the destination lookup answers, and forgets the stored answer so
 * the next check asks.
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
 */
function wpcom_migration_e2e_post_start( $method = 'POST' ) {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );

	delete_option( 'wpcom_migration_e2e_last_redirect' );
	delete_option( 'wpcom_migration_e2e_died' );
	foreach ( array( 'start', 'active_plugins' ) as $endpoint ) {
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

	wpcom_migration_e2e_post( Migration_Start::START_ACTION, array() );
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
 * @param string $endpoint destination, start or active_plugins.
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
