<?php
/**
 * Drives starting the migration from the screen inside Playground, one step
 * per runPHP call. http-mock.php answers WordPress.com's start and run
 * endpoints with what each step stores.
 *
 * The form handler redirects and exits, so a step that posts to it is
 * followed by one that checks where it went and what it stored.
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
			wpcom_migration_e2e_enable_start();
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_requests', 0 );
			$html = wpcom_migration_e2e_render_connect_page();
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
			wpcom_migration_e2e_enable_start();
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', WPCOM_MIGRATION_E2E_MATCHED );
			$html = wpcom_migration_e2e_render_connect_page();
			delete_option( 'wpcom_migration_e2e_destination_response' );
			Continue_Url::forget();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Your site is ready to migrate. Head over to WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://my.wordpress.com/sites/example.wordpress.com"', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			break;

		case 'render-enabled-no-answer':
			// No answer from WordPress.com isn't a missing site: the screen
			// sends the user there as before.
			wpcom_migration_e2e_enable_start();
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', 'fail' );
			$html = wpcom_migration_e2e_render_connect_page();
			delete_option( 'wpcom_migration_e2e_destination_response' );
			Continue_Url::forget();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			break;

		case 'render-enabled-key-pasted':
			// A key pasted from WordPress.com belongs to a site set up there.
			wpcom_migration_e2e_enable_start();
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			$html = wpcom_migration_e2e_render_connect_page();
			Exporter::discard_public_key();
			wpcom_migration_e2e_expect_not_contains( $html, Migration_Start::START_ACTION, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			break;

		case 'start-destination-waiting':
			update_option( 'wpcom_migration_e2e_destination_response', WPCOM_MIGRATION_E2E_MATCHED );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-destination-waiting':
			delete_option( 'wpcom_migration_e2e_destination_response' );
			Continue_Url::forget();
			if ( Connect_Page::page_url() !== get_option( 'wpcom_migration_e2e_last_redirect' ) ) {
				throw new RuntimeException( "Step '$step': with a site waiting, the handler should only go back to the screen, got: " . get_option( 'wpcom_migration_e2e_last_redirect' ) );
			}
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			if ( '' !== Exporter::stored_public_key() ) {
				throw new RuntimeException( "Step '$step': nothing should be stored." );
			}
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

		case 'start-public-key':
			// What the exporter stores: the key in its canonical one-line form.
			$public_key = PublicKeyServer::assert_valid_public_key( wpcom_migration_e2e_public_key() );
			update_option( 'wpcom_migration_e2e_public_key', $public_key );
			wpcom_migration_e2e_answer( 'start', 201, wpcom_migration_e2e_status( 'ready', array( 'export_key' => wpcom_migration_e2e_export_key( 'public_key', $public_key ) ) ) );
			wpcom_migration_e2e_answer( 'run', 202, wpcom_migration_e2e_status( 'creating_site' ) );
			wpcom_migration_e2e_post_start( 'jetpack-cta' ); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-public-key':
			$public_key = get_option( 'wpcom_migration_e2e_public_key' );
			wpcom_migration_e2e_expect_redirect( 'started', '', $step );
			if ( false !== get_transient( Continue_Url::transient() ) ) {
				throw new RuntimeException( "Step '$step': a start should forget the stored answer, so the button finds the new site." );
			}
			if ( Exporter::stored_public_key() !== $public_key || 'start' !== Exporter::public_key_source() ) {
				throw new RuntimeException( "Step '$step': the handed-over key should be stored, from 'start'; source: " . Exporter::public_key_source() );
			}

			$start = wpcom_migration_e2e_last_request( 'start', $step );
			if ( 'POST' !== $start['method'] || home_url() !== $start['body']['source_url'] || 'public_key' !== $start['body']['credential'] || 'jetpack-cta' !== $start['body']['ref'] || get_bloginfo( 'name' ) !== $start['body']['site_title'] ) {
				throw new RuntimeException( "Step '$step': unexpected start request: " . wp_json_encode( $start ) );
			}

			$run = wpcom_migration_e2e_last_request( 'run', $step );
			if ( Utils::public_key_fingerprint( $public_key ) !== $run['body']['key_id'] || home_url() !== $run['body']['source_url'] ) {
				throw new RuntimeException( "Step '$step': run should carry the stored key's id: " . wp_json_encode( $run ) );
			}

			$status = Migration_Start::stored_status();
			if ( ! isset( $status['state'] ) || 'creating_site' !== $status['state'] ) {
				throw new RuntimeException( "Step '$step': run's answer should be stored: " . wp_json_encode( $status ) );
			}
			if ( 'https://my.wordpress.com/sites/preview-e2e.wordpress.com' !== Migration_Start::manage_url() ) {
				throw new RuntimeException( "Step '$step': unexpected manage URL: " . var_export( Migration_Start::manage_url(), true ) );
			}

			wpcom_migration_e2e_enable_start();
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'started';
			$html                                      = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Your migration has started.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Your migration has started. Follow it on WordPress.com.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			break;

		case 'start-again':
			// Asking again while the migration is under way answers with it and
			// its key, though WordPress.com now has a site waiting: this one.
			update_option( 'wpcom_migration_e2e_destination_response', WPCOM_MIGRATION_E2E_MATCHED );
			wpcom_migration_e2e_answer( 'start', 200, wpcom_migration_e2e_status( 'running', array( 'export_key' => wpcom_migration_e2e_export_key( 'public_key', get_option( 'wpcom_migration_e2e_public_key' ) ) ) ) );
			wpcom_migration_e2e_answer( 'run', 200, wpcom_migration_e2e_status( 'running' ) );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-again':
			delete_option( 'wpcom_migration_e2e_destination_response' );
			wpcom_migration_e2e_expect_redirect( 'started', '', $step );
			if ( Exporter::stored_public_key() !== get_option( 'wpcom_migration_e2e_public_key' ) ) {
				throw new RuntimeException( "Step '$step': the same key should still be stored." );
			}
			if ( 'plugin' !== wpcom_migration_e2e_last_request( 'start', $step )['body']['ref'] ) {
				throw new RuntimeException( "Step '$step': a start with no ref should say it came from the plugin." );
			}
			if ( 'running' !== Migration_Start::stored_status()['state'] ) {
				throw new RuntimeException( "Step '$step': the newer answer should be stored." );
			}
			break;

		case 'start-source-not-ready':
			Migration_Start::forget();
			wpcom_migration_e2e_answer(
				'start',
				409,
				array(
					'code'    => 'source_not_ready',
					'message' => 'WordPress.com does not see the plugin yet.',
					'data'    => array(
						'status'      => 409,
						'retry_after' => 10,
					),
				)
			);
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
			if ( null !== Migration_Start::stored_status() ) {
				throw new RuntimeException( "Step '$step': a refused start stores no status." );
			}

			wpcom_migration_e2e_enable_start();
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'failed';
			$_GET[ Migration_Start::CODE_QUERY_ARG ]   = 'source_not_ready';
			$html                                      = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'The migration could not start.', $step );
			wpcom_migration_e2e_expect_contains( $html, '<code>source_not_ready</code>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'does not see the plugin yet', $step );
			break;

		case 'start-invalid-key':
			wpcom_migration_e2e_answer( 'start', 201, wpcom_migration_e2e_status( 'ready', array( 'export_key' => wpcom_migration_e2e_export_key( 'public_key', 'not-a-key' ) ) ) );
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
			wpcom_migration_e2e_answer( 'start', 201, wpcom_migration_e2e_status( 'ready', array( 'export_key' => wpcom_migration_e2e_export_key( 'secret', WPCOM_MIGRATION_E2E_SECRET ) ) ) );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-type-mismatch':
			wpcom_migration_e2e_expect_redirect( 'failed', 'export_key_type_mismatch', $step );
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			if ( '' !== Exporter::stored_secret() ) {
				throw new RuntimeException( "Step '$step': a host that verifies keys must not store a secret." );
			}
			break;

		case 'start-run-refused':
			wpcom_migration_e2e_answer( 'start', 200, wpcom_migration_e2e_status( 'ready', array( 'export_key' => wpcom_migration_e2e_export_key( 'public_key', get_option( 'wpcom_migration_e2e_public_key' ) ) ) ) );
			wpcom_migration_e2e_answer(
				'run',
				409,
				array(
					'code'    => 'key_mismatch',
					'message' => 'The stored key is not the one configured.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-run-refused':
			wpcom_migration_e2e_expect_redirect( 'failed', 'key_mismatch', $step );
			wpcom_migration_e2e_expect_requests( 'run', 1, $step );
			if ( null !== Migration_Start::stored_status() ) {
				throw new RuntimeException( "Step '$step': a refused run stores no status." );
			}
			break;

		case 'start-completed':
			// A finished migration comes back without a key, and nothing runs.
			wpcom_migration_e2e_answer( 'start', 200, wpcom_migration_e2e_status( 'completed', array( 'export_key' => null ) ) );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': the handler should redirect." );

		case 'assert-completed':
			wpcom_migration_e2e_expect_requests( 'run', 0, $step );
			if ( 'completed' !== Migration_Start::stored_status()['state'] ) {
				throw new RuntimeException( "Step '$step': the finished migration's status should be stored." );
			}
			break;

		case 'start-secret':
			Utils::override_key_auth_required_for_tests( false );
			wpcom_migration_e2e_answer( 'start', 201, wpcom_migration_e2e_status( 'ready', array( 'export_key' => wpcom_migration_e2e_export_key( 'secret', WPCOM_MIGRATION_E2E_SECRET ) ) ) );
			wpcom_migration_e2e_answer( 'run', 202, wpcom_migration_e2e_status( 'creating_site' ) );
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
			break;

		case 'leave-forgets':
			if ( null === Migration_Start::stored_status() ) {
				throw new RuntimeException( "Step '$step': expected a stored status to forget." );
			}
			Connection::leave_site();
			if ( null !== Migration_Start::stored_status() ) {
				throw new RuntimeException( "Step '$step': leaving WordPress.com should forget the migration's status." );
			}
			break;

		default:
			throw new RuntimeException( 'Unknown start step: ' . $step );
	}
}

/**
 * Turns the start on for this request.
 */
function wpcom_migration_e2e_enable_start() {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );
}

/**
 * Posts to the start handler, keeping where it redirected in an option for
 * the next step, with every mocked endpoint's request count reset. The
 * handler exits.
 *
 * @param string $ref The ref field, or '' for none.
 */
function wpcom_migration_e2e_post_start( $ref = '' ) {
	wpcom_migration_e2e_enable_start();

	Continue_Url::forget();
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

	wpcom_migration_e2e_post( Migration_Start::START_ACTION, '' !== $ref ? array( 'ref' => $ref ) : array() );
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
 * A status body, as GET /migration-plugin/status answers.
 *
 * @param string $state The state.
 * @param array  $extra Fields to add, such as export_key.
 * @return array
 */
function wpcom_migration_e2e_status( $state, array $extra = array() ) {
	return array_merge(
		array(
			'state'      => $state,
			'phase'      => null,
			'progress'   => null,
			'findings'   => array(),
			'error'      => null,
			'site'       => array(
				'blog_id'    => 777,
				'slug'       => 'preview-e2e.wordpress.com',
				'manage_url' => 'https://my.wordpress.com/sites/preview-e2e.wordpress.com',
			),
			'preview'    => null,
			'domain'     => null,
			'poll_after' => 5,
		),
		$extra
	);
}

/**
 * An export_key as /migration-plugin/start answers with it.
 *
 * @param string $type  public_key or secret.
 * @param string $value The key or secret.
 * @return array
 */
function wpcom_migration_e2e_export_key( $type, $value ) {
	return array(
		'type'   => $type,
		'value'  => $value,
		'key_id' => null,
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
