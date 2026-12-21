<?php
/**
 * E2E steps for what the server's screen offers around a start: the connect
 * screen's words, the start's buttons and what they say once pressed, Try
 * again and Start migration on a migration already set up, how long a start
 * holds, and which screens reload themselves. One step per runPHP call.
 * Reuses the start steps' helpers.
 *
 * Order matters: a start that succeeds holds off every start after it, so
 * each step cleans up its own.
 *
 * @package wpcom-migration
 */

use Automattic\WPCOM_Migration\Connect_Page;
use Automattic\WPCOM_Migration\Migration_Start;
use Automattic\WPCOM_Migration\Migration_Status;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use Automattic\WPCOM_Migration\Reprint\Key_Page;
use Automattic\WPCOM_Migration\Reprint\Screen_State;
use Automattic\WPCOM_Migration\Reprint\Settings_Page;
use WordPress\Reprint\Server\Utils;

require_once __DIR__ . '/start-steps.php';

// The connect screen's form action, and the start form's submit handler.
const WPCOM_MIGRATION_E2E_PLAIN_CONNECT_FORM = 'value="' . Connect_Page::CONNECT_ACTION . '"';
const WPCOM_MIGRATION_E2E_START_ONSUBMIT     = 'onsubmit="var button = this.querySelector( \'button\' ); button.disabled = true; button.textContent = button.getAttribute( \'data-busy-label\' );"';

/**
 * Runs one step.
 *
 * @param string $step Step name.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_start_screens_step( $step ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';

	wp_set_current_user( 1 );

	switch ( $step ) {
		case 'connect-copy-off':
			// With the start off, the connect screen sends the user on to
			// WordPress.com to start.
			wpcom_migration_e2e_as_unconnected_admin();
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_plain_connect( $html, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect this site to your WordPress.com account, then start the migration on WordPress.com.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'into a free preview site', $step );
			wpcom_migration_e2e_expect_equals( false, Screen_State::current()['connect_start'], $step );
			break;

		case 'connect-copy-on':
			// With the start on, it says connecting sets up the migration.
			// The button only connects: back here, the user presses Migrate.
			wpcom_migration_e2e_as_unconnected_admin();
			wpcom_migration_e2e_reset_requests();
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_plain_connect( $html, $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect this site to your WordPress.com account to set up your migration.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'then start the migration on WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Use Migration Key Instead', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_equals( true, Screen_State::current()['connect_start'], $step );
			// Nothing is asked of WordPress.com before the user connects.
			foreach ( array( 'destination', 'status', 'start' ) as $endpoint ) {
				wpcom_migration_e2e_expect_requests( $endpoint, 0, $step );
			}

			// Where no start could follow, the words are as with the start off.
			$cases = array(
				'no openssl'            => static function ( $undo ) {
					Utils::override_key_auth_required_for_tests( $undo ? null : false );
				},
				'no certificate checks' => static function ( $undo ) {
					Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', $undo ? 0 : 1 );
				},
			);
			foreach ( $cases as $case => $toggle ) {
				$toggle( false );
				$html = wpcom_migration_e2e_render_start_screen();
				$toggle( true );
				wpcom_migration_e2e_expect_plain_connect( $html, "$step ($case)" );
				wpcom_migration_e2e_expect_contains( $html, 'then start the migration on WordPress.com', "$step ($case)" );
			}

			// A pasted key keeps its screen, with the plain connect button.
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			$html = wpcom_migration_e2e_render_start_screen();
			Exporter::discard_public_key();
			wpcom_migration_e2e_expect_contains( $html, 'Migration key added.', "$step (key stored)" );
			wpcom_migration_e2e_expect_plain_connect( $html, "$step (key stored)" );
			break;

		case 'busy-labels':
			// Once pressed, each start button disables itself and says what is
			// happening while WordPress.com answers. Without JavaScript the
			// form posts as it is.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_destination( null );
			$cases = array(
				'start'     => array( null, 'Migrate to WordPress.com', 'Creating your preview site…' ),
				'ready'     => array( wpcom_migration_e2e_ready( 801 ), 'Start migration', 'Starting your migration…' ),
				'try again' => array( wpcom_migration_e2e_failed( 802 ), 'Try again', 'Trying your migration again…' ),
			);
			foreach ( $cases as $case => $expected ) {
				wpcom_migration_e2e_status( $expected[0] );
				$html = wpcom_migration_e2e_render_start_screen();
				wpcom_migration_e2e_expect_equals( 1, substr_count( $html, WPCOM_MIGRATION_E2E_START_ONSUBMIT ), "$step ($case)" );
				if ( ! preg_match( '#data-busy-label="' . preg_quote( $expected[2], '#' ) . '">\s*' . preg_quote( $expected[1], '#' ) . '\s*</button>#u', $html ) ) {
					throw new RuntimeException( "Step '$step' ($case): the button should read \"{$expected[1]}\" and say \"{$expected[2]}\" once pressed." );
				}
			}

			// Screens with no start have no such button.
			$cases = array(
				'progress' => array( 'state' => 'running' ),
				'preview'  => wpcom_migration_e2e_completed(),
			);
			foreach ( $cases as $case => $status ) {
				wpcom_migration_e2e_status( $status );
				$html = wpcom_migration_e2e_render_start_screen();
				wpcom_migration_e2e_expect_not_contains( $html, 'data-busy-label', "$step ($case)" );
				wpcom_migration_e2e_expect_not_contains( $html, 'onsubmit', "$step ($case)" );
			}
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_as_unconnected_admin();
			wpcom_migration_e2e_expect_not_contains( wpcom_migration_e2e_render_start_screen(), 'data-busy-label', "$step (connect)" );
			break;

		case 'refresh':
			// A screen waiting for WordPress.com reloads itself after the
			// status's poll_after, kept between MIN_REFRESH and MAX_REFRESH.
			// One waiting for nothing, or for the user to press a start,
			// doesn't.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_destination( null );
			$cases = array(
				'started'           => array( null, true, 'started', Migration_Status::SETTLED_TTL ),
				'progress'          => array(
					array(
						'state'      => 'running',
						'poll_after' => 30,
					),
					false,
					'progress',
					30,
				),
				'progress, fast'    => array(
					array(
						'state'      => 'running',
						'poll_after' => 5,
					),
					false,
					'progress',
					Screen_State::MIN_REFRESH,
				),
				'assisted, slow'    => array(
					array(
						'state'      => 'running',
						'assisted'   => true,
						'poll_after' => HOUR_IN_SECONDS,
					),
					false,
					'assisted',
					Screen_State::MAX_REFRESH,
				),
				'ready elsewhere'   => array( wpcom_migration_e2e_ready( 803, array( 'preview' => null ) ), false, 'ready', Migration_Status::SETTLED_TTL ),
				'paused'            => array( array( 'state' => 'paused' ) + wpcom_migration_e2e_failed( 804 ), false, 'attention', Migration_Status::SETTLED_TTL ),
				'ready, start here' => array( wpcom_migration_e2e_ready( 805 ), false, 'ready', 0 ),
				'failed, try again' => array( wpcom_migration_e2e_failed( 806 ), false, 'attention', 0 ),
				'start'             => array( null, false, 'start', 0 ),
				'preview'           => array( wpcom_migration_e2e_completed(), false, 'preview', 0 ),
			);
			foreach ( $cases as $case => $expected ) {
				wpcom_migration_e2e_status( $expected[0] );
				if ( $expected[1] ) {
					wpcom_migration_e2e_mark_started();
				}
				$view = Screen_State::current();
				$head = wpcom_migration_e2e_print_refresh();
				$html = wpcom_migration_e2e_render_start_screen();
				Migration_Start::forget();
				// Only a polling screen that can't reload itself says to.
				$says = in_array( $case, array( 'ready, start here', 'failed, try again' ), true );
				wpcom_migration_e2e_expect_equals( $says, is_int( strpos( $html, 'Reload this page to see the latest on your migration.' ) ), "$step ($case): reload line" );
				wpcom_migration_e2e_expect_equals( array( $expected[2], $expected[3] ), array( $view['screen'], $view['refresh'] ), "$step ($case)" );
				if ( 0 === $expected[3] ) {
					wpcom_migration_e2e_expect_equals( '', $head, "$step ($case)" );
				} else {
					// The plain screen, without a form's notice.
					wpcom_migration_e2e_expect_equals( '<meta http-equiv="refresh" content="' . esc_attr( $expected[3] . ';url=' . Settings_Page::page_url() ) . '" />' . "\n", $head, "$step ($case)" );
				}
			}

			// A failed fetch leaves the screen unsure, whatever it showed: it
			// asks again after RETRY_AFTER, and once WordPress.com answers,
			// the screen follows the migration again.
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			wpcom_migration_e2e_expect_equals( array( 'progress', true ), array( Screen_State::current()['screen'], Screen_State::current()['known'] ), "$step (running)" );
			wpcom_migration_e2e_status( 'fail' );
			$view = Screen_State::current();
			wpcom_migration_e2e_expect_equals( array( false, Migration_Status::RETRY_AFTER ), array( $view['known'], $view['refresh'] ), "$step (no answer)" );
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_print_refresh(), 'content="' . Migration_Status::RETRY_AFTER . ';url=', "$step (no answer)" );
			wpcom_migration_e2e_expect_not_contains( wpcom_migration_e2e_render_start_screen(), 'Reload this page to see the latest', "$step (no answer)" );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			$view = Screen_State::current();
			wpcom_migration_e2e_expect_equals( array( 'progress', true ), array( $view['screen'], $view['known'] ), "$step (answered again)" );

			// Only on the screen itself.
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			wpcom_migration_e2e_expect_equals( '', wpcom_migration_e2e_print_refresh( 'index.php' ), "$step (other page)" );

			// Not before connecting, or with the start off.
			wpcom_migration_e2e_as_unconnected_admin();
			wpcom_migration_e2e_expect_equals( '', wpcom_migration_e2e_print_refresh(), "$step (connect)" );
			wp_set_current_user( 1 );
			remove_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_expect_equals( '', wpcom_migration_e2e_print_refresh(), "$step (start off)" );
			wpcom_migration_e2e_status( null );
			break;

		case 'retry':
			wpcom_migration_e2e_expect_retry( $step );
			break;

		case 'start-holds':
			wpcom_migration_e2e_expect_start_holds( $step );
			break;

		case 'retry-form-stale':
			// A Migrate form with no kind, posted over a failure.
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 779 ) );
			wpcom_migration_e2e_post_start(); // Redirects and exits.
			break;

		case 'retry-form-stale-check':
			wpcom_migration_e2e_expect_turned_away( $step );
			break;

		case 'retry-form':
			wpcom_migration_e2e_answer(
				200,
				array(
					'state' => 'running',
					'site'  => array( 'blog_id' => 779 ),
				)
			);
			wpcom_migration_e2e_post_start( 'POST', array( Migration_Start::KIND_FIELD => 'retry' ) ); // Redirects and exits.
			break;

		case 'retry-form-check':
			wpcom_migration_e2e_expect_redirect( 'started', '', $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			Migration_Start::forget_all();
			wpcom_migration_e2e_status( null );
			break;

		case 'start-ready':
			wpcom_migration_e2e_expect_start_ready( $step );
			break;

		case 'start-ready-form-stale':
			// A start form posted once the migration was set up another way.
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status( wpcom_migration_e2e_ready( 780, array( 'preview' => null ) ) );
			wpcom_migration_e2e_post_start( 'POST', array( Migration_Start::KIND_FIELD => 'start' ) ); // Redirects and exits.
			break;

		case 'start-ready-form-stale-check':
			wpcom_migration_e2e_expect_turned_away( $step );
			break;

		case 'start-ready-form':
			wpcom_migration_e2e_status( wpcom_migration_e2e_ready( 780 ) );
			wpcom_migration_e2e_answer(
				200,
				array(
					'state' => 'ready',
					'site'  => array( 'blog_id' => 780 ),
				)
			);
			wpcom_migration_e2e_post_start( 'POST', array( Migration_Start::KIND_FIELD => 'start' ) ); // Redirects and exits.
			break;

		case 'start-ready-form-check':
			wpcom_migration_e2e_expect_redirect( 'started', '', $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			Migration_Start::forget_all();
			wpcom_migration_e2e_status( null );
			break;

		default:
			throw new RuntimeException( "Unknown step: $step" );
	}
}

/**
 * Gets or creates an administrator not connected to WordPress.com.
 *
 * @return int
 */
function wpcom_migration_e2e_unconnected_admin() {
	$user = get_user_by( 'login', 'e2e-unconnected-admin' );
	return $user ? $user->ID : wp_insert_user(
		array(
			'user_login' => 'e2e-unconnected-admin',
			'user_pass'  => wp_generate_password(),
			'role'       => 'administrator',
		)
	);
}

/**
 * A failed migration into a live preview, as WordPress.com reports it.
 *
 * @param int   $blog_id The site on WordPress.com.
 * @param array $extra   Fields to add or replace.
 * @return array
 */
function wpcom_migration_e2e_failed( $blog_id, array $extra = array() ) {
	return array_merge(
		array(
			'state'   => 'failed',
			'error'   => array( 'message' => 'The copy stopped.' ),
			'site'    => array(
				'blog_id'    => $blog_id,
				'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL,
			),
			'preview' => array(
				'share_url'  => 'https://preview-e2e.wordpress.com/?share=abc',
				'expires_at' => gmdate( 'c', time() + DAY_IN_SECONDS ),
			),
		),
		$extra
	);
}

/**
 * A migration set up into a live preview but not yet copying, as
 * WordPress.com reports it after a start it couldn't queue.
 *
 * @param int   $blog_id The site on WordPress.com.
 * @param array $extra   Fields to add or replace.
 * @return array
 */
function wpcom_migration_e2e_ready( $blog_id, array $extra = array() ) {
	return array_merge(
		array(
			'state'   => 'ready',
			'site'    => array(
				'blog_id'    => $blog_id,
				'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL,
			),
			'preview' => array(
				'share_url'  => 'https://preview-e2e.wordpress.com/?share=abc',
				'expires_at' => gmdate( 'c', time() + DAY_IN_SECONDS ),
			),
		),
		$extra
	);
}

/**
 * Checks Try again: offered on a failed migration into a live preview, not
 * with the team, and no longer once a start was answered with the failure.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_expect_retry( $step ) {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );
	wpcom_migration_e2e_destination( null );

	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 777 ) );
	$view = Screen_State::current();
	if ( 'attention' !== $view['screen'] || true !== $view['can_retry'] || true !== $view['key']['link'] ) {
		throw new RuntimeException( "Step '$step': a failed migration should offer Try again: " . wp_json_encode( $view ) );
	}
	wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), 'name="' . Migration_Start::KIND_FIELD . '" value="retry"', $step );

	// Paused, or with the team: no Try again.
	wpcom_migration_e2e_status( array( 'state' => 'paused' ) + wpcom_migration_e2e_failed( 777 ) );
	wpcom_migration_e2e_expect_equals( false, Screen_State::current()['can_retry'], $step );
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 777, array( 'assisted' => true ) ) );
	wpcom_migration_e2e_expect_equals( false, Screen_State::current()['can_retry'], $step );

	// No preview, as for a migration set up with a pasted key, or an expired
	// one: a start would create a new preview site, so none is offered or sent.
	$expired = array(
		'preview' => array(
			'share_url'  => 'https://preview-e2e.wordpress.com/?share=abc',
			'expires_at' => gmdate( 'c', time() - HOUR_IN_SECONDS ),
		),
	);
	foreach ( array( array( 'preview' => null ), $expired ) as $extra ) {
		wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 777, $extra ) );
		wpcom_migration_e2e_expect_equals( false, Screen_State::current()['can_retry'], $step );
		wpcom_migration_e2e_expect_start_answer( 'not_offered', '', $step, 'retry' );
		wpcom_migration_e2e_expect_requests( 'start', 0, $step );
	}

	// A Migrate post from an older page doesn't try a failure again.
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 777 ) );
	wpcom_migration_e2e_expect_start_answer( 'not_offered', '', $step );
	wpcom_migration_e2e_expect_requests( 'start', 0, $step );

	// WordPress.com answers with the failure: no try left, and the key link.
	wpcom_migration_e2e_answer(
		200,
		array(
			'state' => 'failed',
			'site'  => array( 'blog_id' => 777 ),
		)
	);
	$data = wpcom_migration_e2e_expect_start_answer( 'refused', Migration_Start::RETRY_UNAVAILABLE_CODE, $step, 'retry' );
	wpcom_migration_e2e_expect_contains( $data['notice']['message'], 'WordPress.com couldn&#039;t try your migration again.', $step );
	wpcom_migration_e2e_expect_contains( $data['notice']['message'], wpcom_migration_e2e_key_link(), $step );
	wpcom_migration_e2e_expect_equals( 'error', $data['notice']['type'], $step );
	wpcom_migration_e2e_expect_requests( 'start', 1, $step );
	wpcom_migration_e2e_expect_equals( 777, get_option( Migration_Start::RETRY_SPENT_OPTION ), $step );
	wpcom_migration_e2e_expect_not_started( $step );
	if ( 'attention' !== $data['status']['screen'] || false !== $data['status']['can_retry'] || true !== $data['status']['key']['link'] ) {
		throw new RuntimeException( "Step '$step': with no try left, the screen should offer the key: " . wp_json_encode( $data['status'] ) );
	}

	// Pressed again from an older page: not sent.
	wpcom_migration_e2e_expect_start_answer( 'not_offered', '', $step, 'retry' );
	wpcom_migration_e2e_expect_requests( 'start', 0, $step );

	// Once that site runs again, a later failure may be tried.
	wpcom_migration_e2e_status( array( 'state' => 'running' ) + wpcom_migration_e2e_failed( 777 ) );
	Screen_State::current();
	wpcom_migration_e2e_expect_equals( false, get_option( Migration_Start::RETRY_SPENT_OPTION ), $step );
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 777 ) );
	wpcom_migration_e2e_expect_equals( true, Screen_State::current()['can_retry'], $step );

	// Another site's failure may be tried, with the key WordPress.com
	// installed for the run that failed still stored.
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 778 ) );
	$key = wpcom_migration_e2e_public_key();
	Exporter::enroll_public_key( $key );
	wpcom_migration_e2e_expect_equals( true, Screen_State::current()['can_retry'], $step );

	// WordPress.com tries again: started, though that key is still stored.
	wpcom_migration_e2e_answer(
		200,
		array(
			'state' => 'running',
			'site'  => array( 'blog_id' => 778 ),
		)
	);
	wpcom_migration_e2e_expect_start_answer( 'started', '', $step, 'retry' );
	wpcom_migration_e2e_expect_requests( 'start', 1, $step );
	if ( ! Migration_Start::is_started() || Migration_Start::can_retry() ) {
		throw new RuntimeException( "Step '$step': a try should be under way, and not offered again." );
	}

	// Until the try runs, the status still says failed: the started screen,
	// with no Try again, and a second press isn't sent.
	$view = Screen_State::current();
	if ( 'started' !== $view['screen'] || false !== $view['can_retry'] ) {
		throw new RuntimeException( "Step '$step': a try not yet running should show the started screen: " . wp_json_encode( $view ) );
	}
	wpcom_migration_e2e_expect_start_answer( 'not_offered', '', $step, 'retry' );
	wpcom_migration_e2e_expect_requests( 'start', 0, $step );
	wpcom_migration_e2e_expect_equals( false, get_option( Migration_Start::RETRY_SPENT_OPTION ), $step );

	// WordPress.com may install the same key again: the try still holds.
	Exporter::discard_credentials();
	Exporter::enroll_public_key( $key );
	wpcom_migration_e2e_expect_equals( true, Migration_Start::is_started(), $step );

	// Once the try runs, the start ends, and a later failure shows as one.
	wpcom_migration_e2e_status( array( 'state' => 'running' ) + wpcom_migration_e2e_failed( 778 ) );
	wpcom_migration_e2e_expect_equals( 'progress', Screen_State::current()['screen'], $step );
	wpcom_migration_e2e_expect_equals( false, Migration_Start::is_started(), $step );
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 778 ) );
	wpcom_migration_e2e_expect_equals( 'attention', Screen_State::current()['screen'], $step );
	Exporter::discard_credentials();

	// Deactivation forgets the spent try with the start.
	update_option( Migration_Start::RETRY_SPENT_OPTION, 778, false );
	update_option( Migration_Start::STARTED_OPTION, array( 'started_at' => time() ), false );
	Migration_Start::forget_all();
	if ( false !== get_option( Migration_Start::RETRY_SPENT_OPTION ) || false !== get_option( Migration_Start::STARTED_OPTION ) ) {
		throw new RuntimeException( "Step '$step': forget_all() should delete the start and the spent try." );
	}

	wpcom_migration_e2e_status( null );
}

/**
 * Checks how long a start holds: a failed or timed-out start asks
 * WordPress.com nothing more in its request, a start whose run failed or
 * finished ends, and one the status can't tell from one that went nowhere
 * ends after NOT_RUN_TTL.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_expect_start_holds( $step ) {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );
	Migration_Start::forget_all();
	Exporter::discard_credentials();

	// Timed out, or unreachable: no second status or destination request
	// after the start, and the answer is the screen this request saw.
	foreach ( array(
		'fail'     => 'wpcom_timeout',
		'fail-tls' => 'wpcom_unreachable',
	) as $response => $code ) {
		wpcom_migration_e2e_destination( null );
		wpcom_migration_e2e_status( null );
		delete_option( 'wpcom_migration_e2e_start_status' );
		update_option( 'wpcom_migration_e2e_start_response', $response );
		$data = wpcom_migration_e2e_expect_start_answer( 'failed', $code, "$step ($code)" );
		wpcom_migration_e2e_expect_requests( 'start', 1, "$step ($code)" );
		wpcom_migration_e2e_expect_requests( 'status', 1, "$step ($code)" );
		wpcom_migration_e2e_expect_requests( 'destination', 1, "$step ($code)" );
		wpcom_migration_e2e_expect_equals( 'start', $data['status']['screen'], "$step ($code)" );
		// The next request asks again.
		wpcom_migration_e2e_expect_equals( false, get_transient( Migration_Status::transient() ), "$step ($code)" );
		wpcom_migration_e2e_expect_not_started( "$step ($code)" );
	}
	delete_option( 'wpcom_migration_e2e_start_response' );

	// The same on a failed migration's screen and a ready one's, where the
	// status names no site to link to: the link isn't asked for either.
	$no_link = array( 'site' => array( 'blog_id' => 794 ) );
	foreach ( array(
		'retry' => array( wpcom_migration_e2e_failed( 794, $no_link ), 'attention' ),
		'start' => array( wpcom_migration_e2e_ready( 794, $no_link ), 'ready' ),
	) as $kind => $case ) {
		wpcom_migration_e2e_destination( null );
		wpcom_migration_e2e_status( $case[0] );
		update_option( 'wpcom_migration_e2e_start_response', 'fail' );
		$data = wpcom_migration_e2e_expect_start_answer( 'failed', 'wpcom_timeout', "$step ($kind)", $kind );
		wpcom_migration_e2e_expect_requests( 'start', 1, "$step ($kind)" );
		wpcom_migration_e2e_expect_requests( 'status', 1, "$step ($kind)" );
		wpcom_migration_e2e_expect_requests( 'destination', 0, "$step ($kind)" );
		wpcom_migration_e2e_expect_equals( $case[1], $data['status']['screen'], "$step ($kind)" );
		wpcom_migration_e2e_expect_equals( Connect_Page::SITES_URL, $data['status']['links']['continue'], "$step ($kind)" );
	}
	delete_option( 'wpcom_migration_e2e_start_response' );

	$record = static function ( $blog_id, $age, $retry = false, $failed_started_at = null ) {
		update_option(
			Migration_Start::STARTED_OPTION,
			array(
				'user_id'           => 1,
				'started_at'        => time() - $age,
				'blog_id'           => $blog_id,
				'retry'             => $retry,
				'failed_started_at' => $failed_started_at,
			),
			false
		);
	};
	$view   = static function () {
		$data = Screen_State::current();
		return array( $data['screen'], $data['poll'], $data['can_start'], $data['can_retry'] );
	};
	$queued = gmdate( 'c', time() - HOUR_IN_SECONDS );
	$again  = gmdate( 'c', time() - 30 );

	// A plain start holds while its site is set up but not copying, for up
	// to NOT_RUN_TTL, and then Start migration shows.
	wpcom_migration_e2e_status( wpcom_migration_e2e_ready( 790 ) );
	$record( 790, Migration_Start::NOT_RUN_TTL - 60 );
	wpcom_migration_e2e_expect_equals( array( 'started', true, false, false ), $view(), "$step (ready)" );
	$record( 790, Migration_Start::NOT_RUN_TTL + 1 );
	wpcom_migration_e2e_expect_equals( array( 'ready', true, true, false ), $view(), "$step (ready, held long)" );
	wpcom_migration_e2e_expect_not_started( $step );

	// It ends as soon as its site is reported otherwise: running, finished,
	// called off, or failed, which offers Try again at once.
	foreach ( array(
		'running'   => array( array( 'state' => 'running' ), 'progress' ),
		'completed' => array( array( 'state' => 'completed' ), 'preview' ),
		'cancelled' => array( array( 'state' => 'cancelled' ), 'start' ),
		'failed'    => array( array(), 'attention' ),
	) as $case => $expected ) {
		wpcom_migration_e2e_status( $expected[0] + wpcom_migration_e2e_failed( 790 ) );
		$record( 790, 60 );
		$data = Screen_State::current();
		wpcom_migration_e2e_expect_equals( $expected[1], $data['screen'], "$step ($case)" );
		wpcom_migration_e2e_expect_not_started( "$step ($case)" );
	}
	wpcom_migration_e2e_expect_equals( true, Screen_State::current()['can_retry'], "$step (failed)" );

	// A retry holds while its site still reports the run that failed, by
	// started_at, for up to NOT_RUN_TTL, and then Try again shows.
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 791, array( 'started_at' => $queued ) ) );
	$record( 791, Migration_Start::NOT_RUN_TTL - 60, true, strtotime( $queued ) );
	wpcom_migration_e2e_expect_equals( array( 'started', true, false, false ), $view(), "$step (retry not run)" );
	$record( 791, Migration_Start::NOT_RUN_TTL + 1, true, strtotime( $queued ) );
	wpcom_migration_e2e_expect_equals( array( 'attention', true, false, true ), $view(), "$step (retry held long)" );
	wpcom_migration_e2e_expect_not_started( $step );

	// A failure with a newer started_at is the retry's own: it shows at once.
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 791, array( 'started_at' => $again ) ) );
	$record( 791, 60, true, strtotime( $queued ) );
	wpcom_migration_e2e_expect_equals( array( 'attention', true, false, true ), $view(), "$step (retry failed again)" );
	wpcom_migration_e2e_expect_not_started( $step );

	// WordPress.com hasn't caught up: no status, or none. The start holds,
	// whatever key is stored, up to STARTED_TTL, and the screen keeps
	// following it.
	Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
	foreach ( array(
		'no status' => array( array( 'code' => 'internal_server_error' ), 500 ),
		'none'      => array( null, 200 ),
	) as $case => $answer ) {
		wpcom_migration_e2e_status( $answer[0], $answer[1] );
		$record( 790, Migration_Start::NOT_RUN_TTL + 60 );
		$data = Screen_State::current();
		wpcom_migration_e2e_expect_equals( array( 'started', true ), array( $data['screen'], $data['poll'] ), "$step ($case)" );
		wpcom_migration_e2e_expect_equals( true, Migration_Start::is_started(), "$step ($case)" );
	}

	// Another site's call-off or failure holds it for up to NOT_RUN_TTL, the
	// key notwithstanding, then the status shows as it is.
	foreach ( array(
		'older call-off' => array(
			array(
				'state' => 'cancelled',
				'site'  => array( 'blog_id' => 1 ),
			),
			'started',
			'continue',
		),
		'older failure'  => array( wpcom_migration_e2e_failed( 1 ), 'attention', 'attention' ),
	) as $case => $answer ) {
		wpcom_migration_e2e_status( $answer[0] );
		$record( 790, 60 );
		$data = Screen_State::current();
		wpcom_migration_e2e_expect_equals( array( $answer[1], true ), array( $data['screen'], $data['poll'] ), "$step ($case)" );
		wpcom_migration_e2e_expect_equals( true, Migration_Start::is_started(), "$step ($case)" );
		$record( 790, Migration_Start::NOT_RUN_TTL + 1 );
		wpcom_migration_e2e_expect_equals( $answer[2], Screen_State::current()['screen'], "$step ($case, held long)" );
		wpcom_migration_e2e_expect_not_started( "$step ($case, held long)" );
	}

	// For anyone else, a stored key ends a plain start, and leaves the record.
	wpcom_migration_e2e_status( null );
	$record( 790, 60 );
	wpcom_migration_e2e_second_admin();
	wpcom_migration_e2e_expect_equals( false, Migration_Start::is_started(), "$step (other admin, key)" );
	wpcom_migration_e2e_expect_equals( true, is_array( get_option( Migration_Start::STARTED_OPTION ) ), "$step (other admin, key)" );
	Exporter::discard_credentials();
	$record( 790, 60 );
	wpcom_migration_e2e_expect_equals( true, Migration_Start::is_started(), "$step (other admin, no key)" );

	// Another administrator's retry holds for them up to NOT_RUN_TTL, with
	// the key stored, then they see the failure with Try again; the record
	// stays for the user who retried.
	Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 791 ) );
	$record( 791, 60, true );
	wpcom_migration_e2e_expect_equals( true, Migration_Start::is_started(), "$step (other admin, retry)" );
	wpcom_migration_e2e_expect_equals( 'started', Screen_State::current()['screen'], "$step (other admin, retry)" );
	Exporter::discard_credentials();
	$record( 791, Migration_Start::NOT_RUN_TTL + 1, true );
	$data = Screen_State::current();
	wpcom_migration_e2e_expect_equals( array( 'attention', true ), array( $data['screen'], $data['can_retry'] ), "$step (other admin, retry held long)" );
	wpcom_migration_e2e_expect_equals( true, is_array( get_option( Migration_Start::STARTED_OPTION ) ), "$step (other admin, retry held long)" );
	wp_set_current_user( 1 );

	// Whatever the status, no longer than STARTED_TTL.
	wpcom_migration_e2e_status( null );
	$record( 790, Migration_Start::STARTED_TTL + 1 );
	wpcom_migration_e2e_expect_equals( false, Migration_Start::is_started(), "$step (lapsed)" );

	Migration_Start::forget_all();
	wpcom_migration_e2e_status( null );
}

/**
 * Checks Start migration on the ready screen: offered for a migration set up
 * into a live preview, not with the team, with no key stored and no start
 * under way, and sent to WordPress.com only then.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_expect_start_ready( $step ) {
	add_filter( 'wpcom_migration_start_enabled', '__return_true' );
	wpcom_migration_e2e_destination( null );

	// Offered in the view and on the screen: Start migration leads,
	// Continue follows, and the key is a quiet link.
	wpcom_migration_e2e_status( wpcom_migration_e2e_ready( 780 ) );
	$view = Screen_State::current();
	if ( 'ready' !== $view['screen'] || true !== $view['can_start'] || '' !== $view['key']['button'] || true !== $view['key']['link'] ) {
		throw new RuntimeException( "Step '$step': a ready migration into a live preview should offer a start: " . wp_json_encode( $view ) );
	}
	$html = wpcom_migration_e2e_render_start_screen();
	wpcom_migration_e2e_expect_contains( $html, 'Your site is set up on WordPress.com but hasn&#8217;t started copying yet. Start the migration here, or manage it on WordPress.com.', $step );
	wpcom_migration_e2e_expect_not_contains( $html, 'Head over to WordPress.com to start', $step );
	wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
	wpcom_migration_e2e_expect_contains( $html, 'name="' . Migration_Start::KIND_FIELD . '" value="start"', $step );
	if ( ! preg_match( '#<button type="submit" class="wpcom-migration-button" data-busy-label="Starting your migration…">\s*Start migration\s*</button>#', $html ) ) {
		throw new RuntimeException( "Step '$step': Start migration should be the primary button." );
	}
	wpcom_migration_e2e_expect_contains( $html, '<a class="wpcom-migration-button wpcom-migration-button--secondary" target="_top" href="' . WPCOM_MIGRATION_E2E_MANAGE_URL . '">', $step );
	if ( strpos( $html, 'Start migration' ) > strpos( $html, 'Continue on WordPress.com' ) ) {
		throw new RuntimeException( "Step '$step': Start migration should come before Continue on WordPress.com." );
	}
	wpcom_migration_e2e_expect_contains( $html, wpcom_migration_e2e_key_link(), $step );
	wpcom_migration_e2e_expect_not_contains( $html, 'wpcom-migration-button--secondary" href="' . esc_url( Key_Page::page_url() ) . '"', $step );
	wpcom_migration_e2e_expect_primary_count( $html, 1, $step );

	// The destination isn't asked: a site waiting there is this one.
	wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_MATCHED );
	update_option( 'wpcom_migration_e2e_destination_requests', 0 );
	wpcom_migration_e2e_expect_equals( true, Screen_State::current()['can_start'], $step );
	wpcom_migration_e2e_expect_requests( 'destination', 0, $step );
	wpcom_migration_e2e_destination( null );

	// A preview with no end date is live.
	wpcom_migration_e2e_status(
		wpcom_migration_e2e_ready(
			780,
			array(
				'preview' => array(
					'share_url'  => 'https://preview-e2e.wordpress.com/?share=abc',
					'expires_at' => null,
				),
			)
		)
	);
	wpcom_migration_e2e_expect_equals( true, Screen_State::current()['can_start'], $step );

	// Not offered or sent: no preview (set up another way, so a start would
	// create a new one), an expired one, with the team, or a key stored.
	$cases = array(
		'no preview' => array( wpcom_migration_e2e_ready( 780, array( 'preview' => null ) ), 'ready' ),
		'expired'    => array(
			wpcom_migration_e2e_ready(
				780,
				array(
					'preview' => array(
						'share_url'  => 'https://preview-e2e.wordpress.com/?share=abc',
						'expires_at' => gmdate( 'c', time() - HOUR_IN_SECONDS ),
					),
				)
			),
			'ready',
		),
		'assisted'   => array( wpcom_migration_e2e_ready( 780, array( 'assisted' => true ) ), 'assisted' ),
		'key stored' => array( wpcom_migration_e2e_ready( 780 ), 'ready' ),
	);
	foreach ( $cases as $case => $expected ) {
		if ( 'key stored' === $case ) {
			Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
		}
		wpcom_migration_e2e_status( $expected[0] );
		$view = Screen_State::current();
		if ( $expected[1] !== $view['screen'] || false !== $view['can_start'] ) {
			throw new RuntimeException( "Step '$step' ($case): no start should be offered: " . wp_json_encode( $view ) );
		}
		$html = wpcom_migration_e2e_render_start_screen();
		wpcom_migration_e2e_expect_not_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', "$step ($case)" );
		wpcom_migration_e2e_expect_not_contains( $html, 'Start migration', "$step ($case)" );
		wpcom_migration_e2e_expect_not_contains( $html, 'hasn&#8217;t started copying yet', "$step ($case)" );
		if ( 'ready' === $expected[1] ) {
			// The ready screen as it always was: Continue leads, with the key
			// button.
			wpcom_migration_e2e_expect_contains( $html, 'Your site is ready to migrate. Head over to WordPress.com to start', "$step ($case)" );
			wpcom_migration_e2e_expect_contains( $html, '<a class="wpcom-migration-button" target="_top" href="' . WPCOM_MIGRATION_E2E_MANAGE_URL . '">', "$step ($case)" );
			wpcom_migration_e2e_expect_contains( $html, 'wpcom-migration-button--secondary" href="' . esc_url( Key_Page::page_url() ) . '"', "$step ($case)" );
			wpcom_migration_e2e_expect_not_contains( $html, wpcom_migration_e2e_key_link(), "$step ($case)" );
		}
		wpcom_migration_e2e_expect_start_answer( 'not_offered', '', "$step ($case)", 'start' );
		wpcom_migration_e2e_expect_requests( 'start', 0, "$step ($case)" );
	}
	Exporter::discard_credentials();

	// A start under way holds off another: the started screen, no start.
	wpcom_migration_e2e_status( wpcom_migration_e2e_ready( 780 ) );
	wpcom_migration_e2e_mark_started( 780 );
	$view = Screen_State::current();
	if ( 'started' !== $view['screen'] || false !== $view['can_start'] ) {
		throw new RuntimeException( "Step '$step': a start under way should hold off another: " . wp_json_encode( $view ) );
	}
	wpcom_migration_e2e_expect_start_answer( 'not_offered', '', $step, 'start' );
	wpcom_migration_e2e_expect_requests( 'start', 0, $step );
	Migration_Start::forget();

	// Pressed: sent to WordPress.com, which queues it, and the started screen.
	wpcom_migration_e2e_status( wpcom_migration_e2e_ready( 780 ) );
	wpcom_migration_e2e_answer(
		200,
		array(
			'state' => 'ready',
			'site'  => array( 'blog_id' => 780 ),
		)
	);
	$data = wpcom_migration_e2e_expect_start_answer( 'started', '', $step, 'start' );
	wpcom_migration_e2e_expect_requests( 'start', 1, $step );
	if ( ! Migration_Start::is_started() || 'started' !== $data['status']['screen'] || false !== $data['status']['can_start'] ) {
		throw new RuntimeException( "Step '$step': the start should be under way: " . wp_json_encode( $data['status'] ) );
	}

	// Pressed again from an older page: not sent.
	wpcom_migration_e2e_expect_start_answer( 'not_offered', '', $step, 'start' );
	wpcom_migration_e2e_expect_requests( 'start', 0, $step );

	Migration_Start::forget_all();
	wpcom_migration_e2e_status( null );
}

/**
 * A completed migration into a live preview, as WordPress.com reports it.
 *
 * @return array
 */
function wpcom_migration_e2e_completed() {
	return array(
		'state'   => 'completed',
		'preview' => array(
			'share_url'  => 'https://preview-e2e.wordpress.com/?share=abc',
			'expires_at' => gmdate( 'c', time() + DAY_IN_SECONDS ),
		),
	);
}

/**
 * Switches to an administrator not connected to WordPress.com.
 */
function wpcom_migration_e2e_as_unconnected_admin() {
	$user_id = wpcom_migration_e2e_unconnected_admin();
	wpcom_migration_e2e_unplug( $user_id );
	wp_set_current_user( $user_id );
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
 * Fails unless the markup is the connect screen's plain button.
 *
 * @param string $html The screen.
 * @param string $step Step name, for the message.
 */
function wpcom_migration_e2e_expect_plain_connect( $html, $step ) {
	wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PLAIN_CONNECT_FORM, $step );
	wpcom_migration_e2e_expect_contains( $html, 'Connect to WordPress.com', $step );
	wpcom_migration_e2e_expect_not_contains( $html, 'Connect and migrate', $step );
}

/**
 * Runs the Migrate form's start as the current user, as its handler does
 * before it redirects, after resetting the mocked endpoints' request counts
 * and what they last saw. Fails unless it gives the result and code.
 *
 * @param string      $result The expected result.
 * @param string      $code   The expected error code, or ''.
 * @param string      $step   Step name, for the message.
 * @param string|null $kind   The form's kind, or null for none.
 * @return array { result, code, notice, status }: attempt()'s answer, the
 *               notice Migration_Start::notice() gives it, and
 *               Screen_State::current() after.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_expect_start_answer( $result, $code, $step, $kind = null ) {
	wpcom_migration_e2e_reset_requests();
	foreach ( array( 'start', 'active_plugins', 'status', 'destination' ) as $endpoint ) {
		update_option( 'wpcom_migration_e2e_' . $endpoint . '_requests', 0 );
		delete_option( 'wpcom_migration_e2e_' . $endpoint . '_last' );
	}
	$outcome = Migration_Start::attempt( (string) $kind );
	if ( $result !== $outcome['result'] || $code !== $outcome['code'] ) {
		throw new RuntimeException( "Step '$step': expected $result" . ( '' !== $code ? " and $code" : '' ) . ', got: ' . wp_json_encode( $outcome ) );
	}

	return $outcome + array(
		'notice' => Migration_Start::notice( $outcome['result'], $outcome['code'] ),
		'status' => Screen_State::current(),
	);
}

/**
 * Runs the screen's enqueue as wp-admin does.
 */
function wpcom_migration_e2e_enqueue_screen() {
	$page = new Settings_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' );
	$page->add_admin_menu();
	$page->enqueue_assets( get_plugin_page_hookname( Settings_Page::PAGE_SLUG, '' ) );
}

/**
 * Starts the script and style queues afresh.
 */
function wpcom_migration_e2e_reset_scripts() {
	$GLOBALS['wp_scripts'] = null;
	$GLOBALS['wp_styles']  = null;
}

/**
 * What the screen prints in the page's head for its reload, on a page.
 *
 * @param string|null $hook_suffix The admin page, or null for the screen.
 * @return string
 */
function wpcom_migration_e2e_print_refresh( $hook_suffix = null ) {
	$plugin_file = WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php';
	$page        = new Settings_Page( $plugin_file );
	$page->set_connection_section( new Connect_Page( $plugin_file ) );
	$page->add_admin_menu();

	$GLOBALS['hook_suffix'] = null === $hook_suffix ? get_plugin_page_hookname( Settings_Page::PAGE_SLUG, '' ) : $hook_suffix;
	ob_start();
	$page->print_refresh();
	return (string) ob_get_clean();
}
