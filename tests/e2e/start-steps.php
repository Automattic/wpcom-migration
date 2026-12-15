<?php
/**
 * Drives starting the migration from the screen inside Playground, one step
 * per runPHP call. http-mock.php answers WordPress.com's destination, start
 * and run endpoints with what each step stores.
 *
 * The form handler redirects and exits, so a step that posts to it is
 * followed by one that checks where it went and what it stored. Steps run in
 * the blueprint's order: a later one starts from the key and record an
 * earlier one left, as its comment says.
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
use Automattic\WPCOM_Migration\Reprint\Exporter;
use WordPress\Reprint\Server\PublicKeyServer;
use WordPress\Reprint\Server\Utils;

// The connection steps plant the tokens, and bring the shared helpers.
require_once __DIR__ . '/connection-steps.php';

// The preview site WordPress.com makes, and where the screen's button leads for it.
const WPCOM_MIGRATION_E2E_PREVIEW_URL = 'https://my.wordpress.com/sites/preview-e2e.wordpress.com';
// A site the user set up on WordPress.com before coming here.
const WPCOM_MIGRATION_E2E_MATCHED = '{"matched":true,"site_slug":"example.wordpress.com","url":"https://my.wordpress.com/sites/example.wordpress.com","ttl":3600}';
const WPCOM_MIGRATION_E2E_SECRET  = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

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

		case 'render-enabled-key-pasted':
			// A key pasted from WordPress.com belongs to a site set up there,
			// even where WordPress.com names none.
			wpcom_migration_e2e_destination( null );
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			// The key stays for the next step.
			break;

		case 'start-key-pasted':
			update_option( 'wpcom_migration_e2e_pasted_key', Exporter::stored_public_key() );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-key-pasted':
			wpcom_migration_e2e_expect_turned_away( $step );
			if ( Exporter::stored_public_key() !== get_option( 'wpcom_migration_e2e_pasted_key' ) ) {
				throw new RuntimeException( "Step '$step': the pasted key must stay." );
			}
			Exporter::discard_public_key();
			break;

		case 'start-destination-waiting':
			wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_MATCHED );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-destination-waiting':
			wpcom_migration_e2e_expect_turned_away( $step );
			if ( '' !== Exporter::stored_public_key() ) {
				throw new RuntimeException( "Step '$step': nothing should be stored." );
			}
			break;

		case 'start-no-answer':
			wpcom_migration_e2e_destination( 'fail' );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-no-answer':
			wpcom_migration_e2e_expect_turned_away( $step );
			break;

		case 'start-not-connected':
			update_option( 'wpcom_migration_e2e_user_tokens', Jetpack_Options::get_option( 'user_tokens' ) );
			Jetpack_Options::delete_option( 'user_tokens' );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-not-connected':
			Jetpack_Options::update_option( 'user_tokens', get_option( 'wpcom_migration_e2e_user_tokens' ) );
			wpcom_migration_e2e_expect_redirect( 'not_connected', '', $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'start-locked':
			// Another start of this site's is under way.
			add_option( Migration_Start::LOCK_OPTION, time(), '', false );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-locked':
			wpcom_migration_e2e_expect_redirect( 'failed', 'start_in_progress', $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			// A lock left behind by a request that died lapses.
			update_option( Migration_Start::LOCK_OPTION, time() - Migration_Start::LOCK_TTL - 1 );
			break;

		case 'start-public-key':
			// Takes the lapsed lock the previous step left.
			update_option( 'blogname', 'Tom &amp; Jerry' );
			$public_key = PublicKeyServer::assert_valid_public_key( wpcom_migration_e2e_public_key() );
			update_option( 'wpcom_migration_e2e_public_key', $public_key );
			wpcom_migration_e2e_answer( 'start', 201, wpcom_migration_e2e_status( 'ready', wpcom_migration_e2e_export_key( 'public_key', $public_key ) ) );
			wpcom_migration_e2e_answer( 'run', 202, wpcom_migration_e2e_status( 'creating_site' ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-public-key':
			$public_key = get_option( 'wpcom_migration_e2e_public_key' );
			wpcom_migration_e2e_expect_redirect( 'started', '', $step );
			if ( Exporter::stored_public_key() !== $public_key || 'start' !== Exporter::public_key_source() ) {
				throw new RuntimeException( "Step '$step': the handed-over key should be stored, from 'start'; source: " . Exporter::public_key_source() );
			}
			if ( false !== get_option( Migration_Start::LOCK_OPTION ) ) {
				throw new RuntimeException( "Step '$step': the lock should be released." );
			}

			$start = wpcom_migration_e2e_last_request( 'start', $step );
			if ( 'POST' !== $start['method'] || 30 !== $start['timeout'] || 0 !== $start['redirection']
				|| home_url() !== $start['body']['source_url'] || 'public_key' !== $start['body']['credential']
				|| 'Tom & Jerry' !== $start['body']['site_title'] || wp_timezone_string() !== $start['body']['timezone_string'] ) {
				throw new RuntimeException( "Step '$step': unexpected start request: " . wp_json_encode( $start ) );
			}

			$run = wpcom_migration_e2e_last_request( 'run', $step );
			if ( 15 !== $run['timeout'] || Utils::public_key_fingerprint( $public_key ) !== $run['body']['key_id'] || home_url() !== $run['body']['source_url'] ) {
				throw new RuntimeException( "Step '$step': run should carry the stored key's id: " . wp_json_encode( $run ) );
			}

			$record = Migration_Start::record();
			if ( 1 !== $record['user_id'] || WPCOM_MIGRATION_E2E_PREVIEW_URL !== $record['site_url'] || true !== $record['run_requested'] || 'creating_site' !== $record['state'] ) {
				throw new RuntimeException( "Step '$step': unexpected record: " . wp_json_encode( $record ) );
			}
			if ( false !== get_transient( Continue_Url::transient() ) ) {
				throw new RuntimeException( "Step '$step': a start should forget the stored answer, so the button finds the new site." );
			}
			break;

		case 'render-started':
			// WordPress.com now names the preview site as theirs.
			wpcom_migration_e2e_destination( wpcom_migration_e2e_preview_answer() );
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'started';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'Your migration has started. We&#39;ll email you when your site is ready to preview.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Your migration has started. Follow it on WordPress.com.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="' . WPCOM_MIGRATION_E2E_PREVIEW_URL . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			break;

		case 'render-other-user':
			// Another administrator, connected with their own account and with
			// no site waiting, can't start over the first user's migration.
			wpcom_migration_e2e_second_admin();
			wpcom_migration_e2e_destination( null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			break;

		case 'start-other-user':
			wpcom_migration_e2e_second_admin();
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-other-user':
			wpcom_migration_e2e_expect_turned_away( $step );
			if ( Exporter::stored_public_key() !== get_option( 'wpcom_migration_e2e_public_key' ) ) {
				throw new RuntimeException( "Step '$step': the first user's key must stay." );
			}
			break;

		case 'start-run-refused':
			// Asking again while the migration is under way answers with it
			// and its key, though WordPress.com names a site: this start's own.
			wpcom_migration_e2e_answer( 'start', 200, wpcom_migration_e2e_status( 'running', wpcom_migration_e2e_export_key( 'public_key', get_option( 'wpcom_migration_e2e_public_key' ) ) ) );
			wpcom_migration_e2e_answer(
				'run',
				409,
				array(
					'code'    => 'key_mismatch',
					'message' => 'The stored key is not the one configured.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_destination( wpcom_migration_e2e_preview_answer() );
			// A start whose run was asked for is offered no start; make it one
			// whose run was not.
			$record                  = Migration_Start::record();
			$record['run_requested'] = false;
			update_option( Migration_Start::RECORD_OPTION, $record );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-run-refused':
			wpcom_migration_e2e_expect_redirect( 'failed', 'key_mismatch', $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_requests( 'run', 1, $step );
			if ( false !== Migration_Start::record()['run_requested'] ) {
				throw new RuntimeException( "Step '$step': a refused run leaves the start not run." );
			}
			// The screen offers to try again, not the key screen's "head over".
			wpcom_migration_e2e_destination( wpcom_migration_e2e_preview_answer() );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Migration key added', $step );
			break;

		case 'render-finished':
			// Once the migration is done, WordPress.com names no site: the
			// record no longer counts, and the key in place is this user's own.
			wpcom_migration_e2e_destination( null );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Your migration has started', $step );
			break;

		case 'start-source-not-ready':
			wpcom_migration_e2e_answer(
				'start',
				409,
				array(
					'code'    => 'source_not_ready',
					'message' => 'WordPress.com does not see the plugin yet.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-source-not-ready':
			wpcom_migration_e2e_expect_redirect( 'failed', 'source_not_ready', $step );
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			// The plugin told WordPress.com again which plugins use the connection.
			wpcom_migration_e2e_expect_requests( 'active_plugins', 1, $step );
			$active = get_option( 'jetpack_connection_active_plugins' );
			if ( ! is_array( $active ) || ! isset( $active[ WPCOM_MIGRATION_SLUG ] ) ) {
				throw new RuntimeException( "Step '$step': the active plugins option should list the plugin: " . wp_json_encode( $active ) );
			}

			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'source_not_ready';
			$html                                      = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, 'The migration could not start.', $step );
			wpcom_migration_e2e_expect_contains( $html, '<code>source_not_ready</code>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'does not see the plugin yet', $step );
			break;

		case 'start-unreachable':
			update_option( 'wpcom_migration_e2e_start_response', 'fail' );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-unreachable':
			wpcom_migration_e2e_expect_redirect( 'failed', 'wpcom_unreachable', $step );
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			break;

		case 'start-not-json':
			update_option( 'wpcom_migration_e2e_start_status', 200 );
			update_option( 'wpcom_migration_e2e_start_response', '<html>Bad gateway</html>' );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-not-json':
			wpcom_migration_e2e_expect_redirect( 'failed', 'unexpected_response', $step );
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			break;

		case 'start-server-error':
			update_option( 'wpcom_migration_e2e_start_status', 502 );
			update_option( 'wpcom_migration_e2e_start_response', '<html>Bad gateway</html>' );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-server-error':
			wpcom_migration_e2e_expect_redirect( 'failed', 'wpcom_http_502', $step );
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			break;

		case 'start-no-key':
			// Only a finished migration may come back without a key.
			wpcom_migration_e2e_answer( 'start', 200, wpcom_migration_e2e_status( 'failed', null ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-no-key':
			wpcom_migration_e2e_expect_redirect( 'failed', 'unexpected_response', $step );
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			break;

		case 'start-invalid-key':
			wpcom_migration_e2e_answer( 'start', 201, wpcom_migration_e2e_status( 'ready', wpcom_migration_e2e_export_key( 'public_key', 'not-a-key' ) ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-invalid-key':
			wpcom_migration_e2e_expect_redirect( 'failed', 'invalid_export_key', $step );
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			if ( Exporter::stored_public_key() !== get_option( 'wpcom_migration_e2e_public_key' ) ) {
				throw new RuntimeException( "Step '$step': a bad key must leave the stored one in place." );
			}
			break;

		case 'start-type-mismatch':
			wpcom_migration_e2e_answer( 'start', 201, wpcom_migration_e2e_status( 'ready', wpcom_migration_e2e_export_key( 'secret', WPCOM_MIGRATION_E2E_SECRET ) ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-type-mismatch':
			wpcom_migration_e2e_expect_redirect( 'failed', 'export_key_type_mismatch', $step );
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			if ( '' !== Exporter::stored_secret() ) {
				throw new RuntimeException( "Step '$step': a host that verifies keys must not store a secret." );
			}
			break;

		case 'start-run-odd-state':
			wpcom_migration_e2e_answer( 'start', 200, wpcom_migration_e2e_status( 'ready', wpcom_migration_e2e_export_key( 'public_key', get_option( 'wpcom_migration_e2e_public_key' ) ) ) );
			wpcom_migration_e2e_answer( 'run', 202, wpcom_migration_e2e_status( 'ready' ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-run-odd-state':
			wpcom_migration_e2e_expect_redirect( 'failed', 'unexpected_response', $step );
			if ( false !== Migration_Start::record()['run_requested'] ) {
				throw new RuntimeException( "Step '$step': a run answered with a state it shouldn't have isn't counted as asked for." );
			}
			break;

		case 'start-completed':
			// A finished migration comes back without a key, and nothing runs.
			wpcom_migration_e2e_answer( 'start', 200, wpcom_migration_e2e_status( 'completed', null ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-completed':
			wpcom_migration_e2e_expect_redirect( 'started', '', $step );
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			if ( 'completed' !== Migration_Start::record()['state'] ) {
				throw new RuntimeException( "Step '$step': the finished migration should be recorded." );
			}
			break;

		case 'start-secret':
			// A host without OpenSSL, where the key from the steps before
			// counts for nothing.
			Utils::override_key_auth_required_for_tests( false );
			wpcom_migration_e2e_answer( 'start', 201, wpcom_migration_e2e_status( 'ready', wpcom_migration_e2e_export_key( 'secret', WPCOM_MIGRATION_E2E_SECRET ) ) );
			wpcom_migration_e2e_answer( 'run', 202, wpcom_migration_e2e_status( 'creating_site' ) );
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-secret':
			Utils::override_key_auth_required_for_tests( false );
			wpcom_migration_e2e_expect_redirect( 'started', '', $step );
			if ( WPCOM_MIGRATION_E2E_SECRET !== Exporter::stored_secret() ) {
				throw new RuntimeException( "Step '$step': the handed-over secret should be stored." );
			}
			if ( 'secret' !== wpcom_migration_e2e_last_request( 'start', $step )['body']['credential'] ) {
				throw new RuntimeException( "Step '$step': a host without OpenSSL should ask for a secret." );
			}
			$run = wpcom_migration_e2e_last_request( 'run', $step );
			if ( ! array_key_exists( 'key_id', $run['body'] ) || null !== $run['body']['key_id'] ) {
				throw new RuntimeException( "Step '$step': a secret has no key id: " . wp_json_encode( $run ) );
			}
			if ( false !== strpos( (string) wp_json_encode( Migration_Start::record() ), WPCOM_MIGRATION_E2E_SECRET ) ) {
				throw new RuntimeException( "Step '$step': the record must not hold the secret." );
			}
			break;

		case 'start-secret-foreign':
			// With no record of a start, the secret is another setup's, such
			// as one WordPress.com installed: a start must not replace it.
			Utils::override_key_auth_required_for_tests( false );
			Migration_Start::forget();
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-secret-foreign':
			Utils::override_key_auth_required_for_tests( false );
			wpcom_migration_e2e_expect_turned_away( $step );
			if ( WPCOM_MIGRATION_E2E_SECRET !== Exporter::stored_secret() ) {
				throw new RuntimeException( "Step '$step': the secret must stay." );
			}
			break;

		case 'disconnect-forgets':
			wpcom_migration_e2e_answer( 'start', 200, wpcom_migration_e2e_status( 'completed', null ) );
			Migration_Start::start();
			if ( null === Migration_Start::record() ) {
				throw new RuntimeException( "Step '$step': expected a record to forget." );
			}
			Connection::disconnect();
			if ( null !== Migration_Start::record() ) {
				throw new RuntimeException( "Step '$step': disconnecting should forget the start." );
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
 * The destination lookup's answer once WordPress.com names the preview site.
 *
 * @return string
 */
function wpcom_migration_e2e_preview_answer() {
	return wp_json_encode(
		array(
			'matched'   => true,
			'site_slug' => 'preview-e2e.wordpress.com',
			'url'       => WPCOM_MIGRATION_E2E_PREVIEW_URL,
			'ttl'       => 300,
		)
	);
}

/**
 * Makes user 2 a connected administrator and the current user.
 */
function wpcom_migration_e2e_second_admin() {
	if ( ! get_userdata( 2 ) ) {
		wp_insert_user(
			array(
				'user_login' => 'second-admin',
				'user_pass'  => wp_generate_password(),
				'role'       => 'administrator',
			)
		);
	}
	$tokens    = Jetpack_Options::get_option( 'user_tokens' );
	$tokens[2] = 'e2esecondkey.e2esecondsecret.2';
	Jetpack_Options::update_option( 'user_tokens', $tokens );
	wp_set_current_user( 2 );
}

/**
 * Posts to the start handler, keeping where it redirected in an option for
 * the next step, with every mocked endpoint's request count reset. The
 * handler exits.
 */
function wpcom_migration_e2e_post_start() {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );

	delete_option( 'wpcom_migration_e2e_last_redirect' );
	foreach ( array( 'start', 'run', 'active_plugins' ) as $endpoint ) {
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

	wpcom_migration_e2e_post( Migration_Start::START_ACTION, array() );
	( new Migration_Start() )->handle_start();
}

/**
 * Sets what a mocked endpoint answers.
 *
 * @param string $endpoint start or run.
 * @param int    $status   HTTP status.
 * @param array  $body     JSON body.
 */
function wpcom_migration_e2e_answer( $endpoint, $status, array $body ) {
	update_option( 'wpcom_migration_e2e_' . $endpoint . '_status', $status );
	update_option( 'wpcom_migration_e2e_' . $endpoint . '_response', wp_json_encode( $body ) );
}

/**
 * An answer with only the fields the plugin reads.
 *
 * @param string           $state      The state.
 * @param array|null|false $export_key The key, null for none, or false to leave it out.
 * @return array
 */
function wpcom_migration_e2e_status( $state, $export_key = false ) {
	$status = array(
		'state' => $state,
		'site'  => array( 'manage_url' => WPCOM_MIGRATION_E2E_PREVIEW_URL ),
	);
	if ( false !== $export_key ) {
		$status['export_key'] = $export_key;
	}
	return $status;
}

/**
 * An export_key as the start answers with it.
 *
 * @param string $type  public_key or secret.
 * @param string $value The key or secret.
 * @return array
 */
function wpcom_migration_e2e_export_key( $type, $value ) {
	return array(
		'type'  => $type,
		'value' => $value,
	);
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
 * Fails unless the handler only went back to the screen, asking nothing.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it did more.
 */
function wpcom_migration_e2e_expect_turned_away( $step ) {
	if ( Connect_Page::page_url() !== get_option( 'wpcom_migration_e2e_last_redirect' ) ) {
		throw new RuntimeException( "Step '$step': the handler should only go back to the screen, got: " . get_option( 'wpcom_migration_e2e_last_redirect' ) );
	}
	wpcom_migration_e2e_expect_requests( 'start', 0, $step );
}

/**
 * Fails unless a mocked endpoint got the expected number of requests.
 *
 * @param string $endpoint destination, start, run or active_plugins.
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
 * The last request a mocked endpoint got, with its JSON body decoded.
 *
 * @param string $endpoint start or run.
 * @param string $step     Step name, for the message.
 * @return array
 * @throws RuntimeException When there was none.
 */
function wpcom_migration_e2e_last_request( $endpoint, $step ) {
	$last = get_option( 'wpcom_migration_e2e_' . $endpoint . '_last' );
	if ( ! is_array( $last ) ) {
		throw new RuntimeException( "Step '$step': expected a $endpoint request." );
	}

	$last['body'] = json_decode( (string) $last['body'], true );
	return $last;
}
