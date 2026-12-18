<?php
/**
 * E2E steps for the browser-drawn screen (on by default while the start is,
 * with the wpcom_migration_async_screen filter to turn it off) and the start
 * route, one step per runPHP call. Reuses the start steps' helpers.
 *
 * Order matters: failures run first, then the successful start, which
 * blocks every start after it. Lock steps clean up their lock, except the
 * last, which deactivates the plugin.
 *
 * Each step throws on a failed expectation, which fails the blueprint, and
 * run.sh prints the log.
 *
 * @package wpcom-migration
 */

use Automattic\WPCOM_Migration\Connect_Page;
use Automattic\WPCOM_Migration\Migration_Screen;
use Automattic\WPCOM_Migration\Migration_Start;
use Automattic\WPCOM_Migration\Migration_Status;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use Automattic\WPCOM_Migration\Reprint\Key_Page;
use Automattic\WPCOM_Migration\Reprint\Screen_State;
use Automattic\WPCOM_Migration\Reprint\Settings_Page;

require_once __DIR__ . '/start-steps.php';

// Opening tag of the script's container.
const WPCOM_MIGRATION_E2E_CONTAINER = '<div id="wpcom-migration-screen">';

// The server's screen's line where the script would ask again, and its
// opening tag, by whose class the line hides while the script loads.
const WPCOM_MIGRATION_E2E_RELOAD     = 'Reload this page to see the latest on your migration.';
const WPCOM_MIGRATION_E2E_RELOAD_TAG = '<p class="wpcom-migration-guidance wpcom-migration-reload-hint">';

/**
 * Runs one step.
 *
 * @param string $step Step name.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_async_screen_step( $step ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	require_once ABSPATH . 'wp-admin/includes/screen.php';

	wp_set_current_user( 1 );

	switch ( $step ) {
		case 'registered':
			// With the start on, can_load() registers the built script with
			// WordPress's own React and components as dependencies.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			if ( ! Migration_Screen::can_load() ) {
				throw new RuntimeException( "Step '$step': this WordPress should load the script." );
			}
			$script = wp_scripts()->query( Migration_Screen::SCRIPT_HANDLE, 'registered' );
			if ( ! $script ) {
				throw new RuntimeException( "Step '$step': the script is not registered." );
			}
			wpcom_migration_e2e_expect_contains( $script->src, '/wpcom-migration/build/scripts/migration-screen/index.min.js', $step );
			foreach ( array( 'react-jsx-runtime', 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ) as $dependency ) {
				if ( ! in_array( $dependency, $script->deps, true ) ) {
					throw new RuntimeException( "Step '$step': the script doesn't depend on $dependency." );
				}
			}
			// index.js ships for `wp i18n make-pot`; source maps don't.
			$built = WP_PLUGIN_DIR . '/wpcom-migration/build/scripts/migration-screen/';
			if ( ! file_exists( $built . 'index.js' ) || file_exists( $built . 'index.min.js.map' ) ) {
				throw new RuntimeException( "Step '$step': the build should ship index.js and no source maps." );
			}
			break;

		case 'off':
			// Turned off by the filter: no container, script, preload or
			// styles, and the server's screen asks nothing again by itself.
			add_filter( 'wpcom_migration_async_screen', '__return_false' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_RELOAD_TAG . WPCOM_MIGRATION_E2E_RELOAD . '</p>', $step );
			wpcom_migration_e2e_enqueue_screen();
			wpcom_migration_e2e_expect_not_drawn_in_browser( $step );
			wpcom_migration_e2e_expect_no_scripts( $step );
			// In the container, the line hides while the script loads and
			// shows again where the script keeps the server's screen.
			$css = (string) file_get_contents( WP_PLUGIN_DIR . '/wpcom-migration/reprint/settings-page.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
			wpcom_migration_e2e_expect_contains( $css, ".js #wpcom-migration-screen .wpcom-migration-reload-hint {\n\tdisplay: none;", $step );
			wpcom_migration_e2e_expect_contains( $css, "#wpcom-migration-screen[data-fallback] .wpcom-migration-reload-hint {\n\tdisplay: block;", $step );

			// By default, the container holds the identical screen, and the
			// account stays outside it.
			remove_all_filters( 'wpcom_migration_async_screen' );
			$wrapped = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $wrapped, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			$unwrapped = preg_replace( '#</div>(\s*<div class="wpcom-migration-account">)#', '$1', str_replace( WPCOM_MIGRATION_E2E_CONTAINER, '', $wrapped ), 1, $closed );
			if ( 1 !== $closed || $html !== $unwrapped ) {
				throw new RuntimeException( "Step '$step': the container should hold the server's screen as it is, before the account." );
			}
			break;

		case 'screens':
			// The route's screen is the one the server renders, for each.
			wpcom_migration_e2e_expect_screens( $step );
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

		case 'off-start-disabled':
			// With the start off, the filter does nothing and the generated
			// registration never loads.
			add_filter( 'wpcom_migration_async_screen', '__return_true' );
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			wpcom_migration_e2e_enqueue_screen();
			wpcom_migration_e2e_expect_not_drawn_in_browser( $step );
			if ( Migration_Screen::can_load() ) {
				throw new RuntimeException( "Step '$step': the script should not load while the start is off." );
			}
			if ( wp_script_is( Migration_Screen::SCRIPT_HANDLE, 'registered' ) || function_exists( Migration_Screen::REGISTER_FUNCTION ) ) {
				throw new RuntimeException( "Step '$step': the build's registration should not be loaded while the start is off." );
			}
			break;

		case 'off-start-screens':
			wpcom_migration_e2e_expect_start_off_screens( $step );
			break;

		case 'off-not-loadable':
			// Simulates WordPress before 6.6, which lacks react-jsx-runtime.
			wp_deregister_script( 'react-jsx-runtime' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_enqueue_screen();
			wpcom_migration_e2e_expect_not_drawn_in_browser( $step );
			wpcom_migration_e2e_expect_no_scripts( $step );
			// Registered, but a dependency is missing.
			if ( ! wp_script_is( Migration_Screen::SCRIPT_HANDLE, 'registered' ) || Migration_Screen::can_load() ) {
				throw new RuntimeException( "Step '$step': the script should be registered, and refused for want of react-jsx-runtime." );
			}
			break;

		case 'off-not-connected':
			// Unconnected users keep the server's connect screen.
			wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			wpcom_migration_e2e_enqueue_screen();
			wpcom_migration_e2e_expect_not_drawn_in_browser( $step );
			break;

		case 'off-editor':
			// Users who may not migrate get no script or status.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wp_set_current_user( wpcom_migration_e2e_user( 'e2e-editor', 'editor' ) );
			if ( Migration_Screen::is_active() ) {
				throw new RuntimeException( "Step '$step': an editor should not get the screen's script." );
			}
			break;

		case 'on':
			// By default, with the start on and the user connected: the
			// container, translations and preloaded status.
			wpcom_migration_e2e_status(
				array(
					'state'    => 'running',
					'progress' => array( 'percent' => 42 ),
					'site'     => array( 'manage_url' => 'https://my.wordpress.com/sites/e2e?a=1&b=2' ),
				)
			);
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			if ( strpos( $html, WPCOM_MIGRATION_E2E_PROGRESS ) < strpos( $html, WPCOM_MIGRATION_E2E_CONTAINER ) ) {
				throw new RuntimeException( "Step '$step': the server's screen should be inside the container." );
			}

			wpcom_migration_e2e_enqueue_screen();
			if ( ! wp_script_is( Migration_Screen::SCRIPT_HANDLE, 'enqueued' ) || ! wp_style_is( 'wp-components', 'enqueued' ) ) {
				throw new RuntimeException( "Step '$step': the script and the components' styles should be enqueued." );
			}
			if ( 'wpcom-migration' !== wp_scripts()->query( Migration_Screen::SCRIPT_HANDLE, 'registered' )->textdomain ) {
				throw new RuntimeException( "Step '$step': the script's translations should be the plugin's." );
			}
			$preload = implode( "\n", (array) wp_scripts()->get_data( 'wp-api-fetch', 'after' ) );
			wpcom_migration_e2e_expect_contains( $preload, 'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( ', $step );
			// < > & and slashes are escaped, so nothing in it can break out of
			// the script tag.
			wpcom_migration_e2e_expect_contains( $preload, 'sites\\/e2e?a=1\\u0026b=2', $step );
			wpcom_migration_e2e_expect_not_contains( $preload, '</', $step );
			wpcom_migration_e2e_expect_not_contains( $preload, '&b=2', $step );
			$expected = wp_json_encode(
				array(
					Migration_Screen::STATUS_PATH => array(
						'body'    => Migration_Status::rest_status()->get_data(),
						'headers' => array(),
					),
				),
				JSON_HEX_TAG | JSON_HEX_AMP
			);
			wpcom_migration_e2e_expect_contains( $preload, $expected, $step );
			wpcom_migration_e2e_expect_contains( $preload, '"state":"running"', $step );
			wpcom_migration_e2e_expect_contains( $preload, '"percent":42', $step );
			wpcom_migration_e2e_expect_contains( $preload, '"screen":"progress"', $step );
			wpcom_migration_e2e_expect_equals( array( Migration_Screen::SCRIPT_HANDLE ), wpcom_migration_e2e_plugin_scripts(), $step );
			break;

		case 'route-disabled':
			// With the start off, the route isn't registered.
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_start_route( true ), 404, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'route-no-nonce':
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_start_route( false ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'route-bad-nonce':
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_start_route( 'not-a-nonce' ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'route-get':
			// Only a POST starts.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_start_route( true, 'GET' ), 404, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'route-editor':
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wp_set_current_user( wpcom_migration_e2e_user( 'e2e-editor', 'editor' ) );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_start_route( true ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'route-app-password':
			// An application password is refused, with or without the nonce.
			// The valid cookie is sent too, so only the app password can be
			// what refuses it.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_authenticate_with_app_password();
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_start_route( false ), 403, $step );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_start_route( true ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'route-no-cookie':
			// No logged-in cookie: refused, even with the user's nonce.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_start_route( true, 'POST', false ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'route-other-cookie':
			// A cookie for a different user: refused.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wp_set_current_user( wpcom_migration_e2e_user( 'e2e-second-admin', 'administrator' ) );
			$_COOKIE[ LOGGED_IN_COOKIE ] = wpcom_migration_e2e_logged_in_cookie( 1 );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_start_route( true, 'POST', null ), 403, $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'route-not-connected':
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
			$data = wpcom_migration_e2e_expect_start_answer( 'not_connected', '', $step );
			wpcom_migration_e2e_expect_equals( 'Connect this site to WordPress.com before you migrate it.', $data['message'], $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		case 'route-not-offered':
			// WordPress.com reports a migration under way: nothing to start.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			$data = wpcom_migration_e2e_expect_start_answer( 'not_offered', '', $step );
			wpcom_migration_e2e_expect_equals( 'The migration can\'t be started from here right now. Follow the steps below instead.', $data['message'], $step );
			wpcom_migration_e2e_expect_equals( 'running', $data['status']['state'], $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'route-retryable':
			// A retryable error: another preview site is being created.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				409,
				array(
					'code'    => 'preview_site_busy',
					'message' => 'Busy.',
					'data'    => array( 'status' => 409 ),
				)
			);
			$data = wpcom_migration_e2e_expect_start_answer( 'failed', 'preview_site_busy', $step );
			wpcom_migration_e2e_expect_contains( $data['message'], 'Another preview site is being created for your account.', $step );
			wpcom_migration_e2e_expect_not_contains( $data['message'], 'Busy.', $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'route-not-queued':
			// Set up but not queued: a warning, and trying again may help.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				503,
				array(
					'code'    => Migration_Start::NOT_QUEUED_CODE,
					'message' => 'Not queued.',
					'data'    => array( 'status' => 503 ),
				)
			);
			$data = wpcom_migration_e2e_expect_start_answer( 'failed', Migration_Start::NOT_QUEUED_CODE, $step );
			wpcom_migration_e2e_expect_equals( 'WordPress.com has set up your site but couldn\'t start copying it yet. Wait a moment, then press Start migration.', $data['message'], $step );
			wpcom_migration_e2e_expect_equals( 'warning', $data['type'], $step );
			wpcom_migration_e2e_expect_equals( array(), $data['actions'], $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			// Retryable whatever the HTTP status.
			wpcom_migration_e2e_answer(
				409,
				array(
					'code'    => Migration_Start::NOT_QUEUED_CODE,
					'message' => 'Not queued.',
					'data'    => array( 'status' => 409 ),
				)
			);
			wpcom_migration_e2e_expect_start_answer( 'failed', Migration_Start::NOT_QUEUED_CODE, $step );
			break;

		case 'route-refused':
			// A permanent refusal reports its code.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				403,
				array(
					'code'    => 'e2e_refusal',
					'message' => 'No.',
					'data'    => array( 'status' => 403 ),
				)
			);
			$data = wpcom_migration_e2e_expect_start_answer( 'refused', 'e2e_refusal', $step );
			wpcom_migration_e2e_expect_equals( 'WordPress.com could not start the migration. Error code: e2e_refusal. If it happens again, contact WordPress.com support with this code.', $data['message'], $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			break;

		case 'route-explained':
			// The form's notices, links and codes included, as plain text.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				403,
				array(
					'code'    => 'preview_site_limit_reached',
					'message' => 'No.',
					'data'    => array( 'status' => 403 ),
				)
			);
			$data = wpcom_migration_e2e_expect_start_answer( 'refused', 'preview_site_limit_reached', $step );
			wpcom_migration_e2e_expect_equals( 'WordPress.com can\'t create another preview site for your account. Confirm your email address, or keep or delete one of your preview sites on WordPress.com, then try again.', $data['message'], $step );
			wpcom_migration_e2e_expect_equals( 'error', $data['type'], $step );
			wpcom_migration_e2e_expect_equals( array(), $data['actions'], $step );

			wpcom_migration_e2e_answer(
				403,
				array(
					'code'    => 'preview_site_unavailable',
					'message' => 'No.',
					'data'    => array( 'status' => 403 ),
				)
			);
			$data = wpcom_migration_e2e_expect_start_answer( 'refused', 'preview_site_unavailable', $step );
			wpcom_migration_e2e_expect_equals( 'WordPress.com can\'t create a preview site for this account. You can still migrate by copying over the migration key: Add Migration Key. For help, contact WordPress.com support with this code: preview_site_unavailable.', $data['message'], $step );
			// The key link the plain text loses comes as an action.
			wpcom_migration_e2e_expect_equals( wpcom_migration_e2e_key_actions(), $data['actions'], $step );

			update_option( 'wpcom_migration_e2e_start_response', 'fail' );
			$data = wpcom_migration_e2e_expect_start_answer( 'failed', 'wpcom_timeout', $step );
			wpcom_migration_e2e_expect_equals( 'WordPress.com didn\'t answer in time, so your migration may still be starting. Reload this page in a moment to see. If it hasn\'t started, it\'s safe to try again. Error code: wpcom_timeout.', $data['message'], $step );
			wpcom_migration_e2e_expect_equals( 'warning', $data['type'], $step );
			wpcom_migration_e2e_expect_not_started( $step );

			foreach ( array( 'wpcom_timeout', 'migration_plugin_start_in_progress', 'site_migration_already_in_progress' ) as $code ) {
				wpcom_migration_e2e_expect_equals( 'warning', Migration_Start::notice( 'failed', $code )['type'], $step );
			}
			wpcom_migration_e2e_expect_equals( 'error', Migration_Start::notice( 'refused', 'preview_site_limit_reached' )['type'], $step );
			break;

		case 'route-unauthorized':
			// A 401 is a failure worth trying again, in the plugin's words.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_unauthorized( 'start', 'invalid_token', 'Bad token.', 0 );
			$data = wpcom_migration_e2e_expect_start_answer( 'failed', 'invalid_token', $step );
			wpcom_migration_e2e_expect_equals( array( 'The migration could not start. Error code: invalid_token. Try again in a moment.', 'error' ), array( $data['message'], $data['type'] ), $step );

			// With this site's clock wrong, it says so.
			wpcom_migration_e2e_unauthorized( 'start', 'invalid_signature', 'The timestamp is too old.', HOUR_IN_SECONDS );
			$data = wpcom_migration_e2e_expect_start_answer( 'failed', Migration_Start::CLOCK_CODE, $step );
			wpcom_migration_e2e_expect_equals( 'This site\'s clock is wrong, so WordPress.com can\'t accept its requests. Check the time on your site\'s server, or ask your web host to correct it, then try again.', $data['message'], $step );
			wpcom_migration_e2e_expect_equals( 'start', $data['status']['screen'], $step );
			wpcom_migration_e2e_expect_equals( true, Migration_Start::is_offered_by_wpcom(), $step );
			wpcom_migration_e2e_expect_not_started( $step );
			wpcom_migration_e2e_answer_default( 'start' );
			delete_transient( Migration_Start::CLOCK_TRANSIENT );
			break;

		case 'route-completed':
			// Answered with a migration that already completed: the status
			// then reports it, and the screen shows it, not a start.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				200,
				array(
					'state' => 'completed',
					'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
				)
			);
			add_filter(
				'pre_option_wpcom_migration_e2e_status_response',
				static function ( $value ) {
					return (int) get_option( 'wpcom_migration_e2e_start_requests' ) > 0 ? wp_json_encode( array( 'state' => 'completed' ) ) : $value;
				}
			);
			$data = wpcom_migration_e2e_expect_start_answer( Migration_Start::COMPLETED_RESULT, '', $step );
			wpcom_migration_e2e_expect_equals( array( 'Your migration had already finished, so nothing new was started.', 'info' ), array( $data['message'], $data['type'] ), $step );
			wpcom_migration_e2e_expect_equals( array( 'completed', false ), array( $data['status']['screen'], $data['status']['started'] ), $step );
			wpcom_migration_e2e_expect_not_started( $step );
			wpcom_migration_e2e_answer_default( 'start' );
			break;

		case 'route-started':
			// Leaves the start under way for the steps after this one.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_answer(
				201,
				array(
					'state' => 'creating_site',
					'site'  => array( 'blog_id' => WPCOM_MIGRATION_E2E_BLOG_ID_STARTED ),
				)
			);
			$data = wpcom_migration_e2e_expect_start_answer( 'started', '', $step );
			wpcom_migration_e2e_expect_equals( 'Your migration has started. We\'ll email you when your site is ready to preview.', $data['message'], $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			$started = get_option( Migration_Start::STARTED_OPTION );
			if ( ! Migration_Start::is_started() || 1 !== $started['user_id'] || WPCOM_MIGRATION_E2E_BLOG_ID_STARTED !== $started['blog_id'] ) {
				throw new RuntimeException( "Step '$step': the start should be recorded: " . wp_json_encode( $started ) );
			}
			if ( true !== $data['status']['started'] ) {
				throw new RuntimeException( "Step '$step': the status should say the start is under way: " . wp_json_encode( $data['status'] ) );
			}
			// No credentials: WordPress.com installs the key separately.
			if ( '' !== Exporter::stored_public_key() || '' !== Exporter::stored_secret() ) {
				throw new RuntimeException( "Step '$step': starting must store no credential." );
			}
			$json = (string) wp_json_encode( $data );
			foreach ( array( 'secret', 'public_key', 'BEGIN', 'token' ) as $needle ) {
				wpcom_migration_e2e_expect_not_contains( $json, $needle, $step );
			}
			break;

		case 'route-again':
			// A second press is turned away.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_expect_start_answer( 'not_offered', '', $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			break;

		default:
			throw new RuntimeException( "Unknown step: $step" );
	}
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
 * Fails if the script, its preload or the components' styles are enqueued.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When one is.
 */
function wpcom_migration_e2e_expect_not_drawn_in_browser( $step ) {
	if ( wp_script_is( Migration_Screen::SCRIPT_HANDLE, 'enqueued' ) || wp_style_is( 'wp-components', 'enqueued' ) ) {
		throw new RuntimeException( "Step '$step': the screen's script should not be enqueued." );
	}
	$after = implode( "\n", (array) wp_scripts()->get_data( 'wp-api-fetch', 'after' ) );
	wpcom_migration_e2e_expect_not_contains( $after, 'createPreloadingMiddleware', $step );
}

/**
 * The plugin's enqueued scripts: those with the plugin's handle prefix or
 * served from the plugin.
 *
 * @return string[] Handles.
 */
function wpcom_migration_e2e_plugin_scripts() {
	$handles = array();
	foreach ( wp_scripts()->queue as $handle ) {
		$script = wp_scripts()->query( $handle, 'registered' );
		if ( 0 === strpos( $handle, 'wpcom-migration' ) || ( $script && false !== strpos( (string) $script->src, '/wpcom-migration/' ) ) ) {
			$handles[] = $handle;
		}
	}
	return array_values( $handles );
}

/**
 * Fails if the plugin enqueued any script: the server's screen asks nothing
 * again by itself.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it did.
 */
function wpcom_migration_e2e_expect_no_scripts( $step ) {
	$handles = wpcom_migration_e2e_plugin_scripts();
	if ( array() !== $handles ) {
		throw new RuntimeException( "Step '$step': the server's screen should enqueue no script, got " . implode( ', ', $handles ) );
	}
}

/**
 * Starts the script and style queues afresh.
 */
function wpcom_migration_e2e_reset_scripts() {
	$GLOBALS['wp_scripts'] = null;
	$GLOBALS['wp_styles']  = null;
}

/**
 * Checks the screens shown while the start is off: the server's, with its
 * styles and no script, the same whether or not the filter is set, and with
 * no line to reload.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When one differs.
 */
function wpcom_migration_e2e_expect_start_off_screens( $step ) {
	$cases = array(
		'set_up'    => array( '__return_null', 'set up your new site on WordPress.com first' ),
		'continue'  => array(
			static function () {
				Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			},
			'Your site is ready to migrate.',
		),
		// No status is asked for while the start is off.
		'running'   => array(
			static function () {
				wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			},
			'set up your new site on WordPress.com first',
		),
		'connect'   => array(
			static function () {
				wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
			},
			'Connect this site to your WordPress.com account',
		),
		'key_added' => array(
			static function () {
				wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
				Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			},
			'Migration key added.',
		),
	);
	$styles = array( 'wpcom-migration-variables', 'wpcom-migration-fonts', Settings_Page::STYLE_HANDLE );

	foreach ( $cases as $name => $case ) {
		$pages = array();
		foreach ( array( null, '__return_true', '__return_false' ) as $filter ) {
			wp_set_current_user( 1 );
			Exporter::discard_credentials();
			wpcom_migration_e2e_destination( null );
			wpcom_migration_e2e_status( null );
			remove_all_filters( 'wpcom_migration_async_screen' );
			if ( null !== $filter ) {
				add_filter( 'wpcom_migration_async_screen', $filter );
			}
			call_user_func( $case[0] );
			wpcom_migration_e2e_reset_scripts();

			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, $case[1], "$step: $name" );
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, "$step: $name" );
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_RELOAD, "$step: $name" );
			wpcom_migration_e2e_enqueue_screen();
			wpcom_migration_e2e_expect_equals( array(), array_values( wp_scripts()->queue ), "$step: $name" );
			wpcom_migration_e2e_expect_equals( $styles, array_values( wp_styles()->queue ), "$step: $name" );
			$pages[] = $html;
		}
		if ( 1 !== count( array_unique( $pages ) ) ) {
			throw new RuntimeException( "Step '$step': $name should render the same whatever the filter says." );
		}
	}

	remove_all_filters( 'wpcom_migration_async_screen' );
	wp_set_current_user( 1 );
	Exporter::discard_credentials();
	wpcom_migration_e2e_destination( null );
	wpcom_migration_e2e_status( null );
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
 * Calls the start route as the current user, after resetting the mocked
 * endpoints' request counts.
 *
 * @param bool|string $nonce  True for a valid REST nonce, false for none, or
 *                            the nonce to send.
 * @param string      $method The HTTP method.
 * @param bool|null   $cookie True for the current user's logged-in cookie,
 *                            false for none, null to keep the one set.
 * @param string|null $kind   The kind to send, or null for none.
 * @return WP_REST_Response
 */
function wpcom_migration_e2e_start_route( $nonce, $method = 'POST', $cookie = true, $kind = null ) {
	if ( true === $cookie ) {
		$_COOKIE[ LOGGED_IN_COOKIE ] = wpcom_migration_e2e_logged_in_cookie( get_current_user_id() );
	} elseif ( false === $cookie ) {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	}

	foreach ( array( 'start', 'active_plugins', 'status', 'destination' ) as $endpoint ) {
		update_option( 'wpcom_migration_e2e_' . $endpoint . '_requests', 0 );
		delete_option( 'wpcom_migration_e2e_' . $endpoint . '_last' );
	}

	unset( $_SERVER['HTTP_X_WP_NONCE'], $_REQUEST['_wpnonce'] );
	if ( false !== $nonce ) {
		$_SERVER['HTTP_X_WP_NONCE'] = true === $nonce ? wp_create_nonce( 'wp_rest' ) : $nonce;
	}

	$request = new WP_REST_Request( $method, '/wpcom-migration/v1/migration/start' );
	if ( null !== $kind ) {
		$request->set_param( Migration_Start::KIND_FIELD, $kind );
	}
	return rest_do_request( $request );
}

/**
 * Calls the start route with the nonce and fails unless it returns a 200
 * with exactly result, code, plain-text message and status.
 *
 * @param string      $result The expected result.
 * @param string      $code   The expected error code, or ''.
 * @param string      $step   Step name, for the message.
 * @param string|null $kind   The kind to send, or null for none.
 * @return array The answer.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_expect_start_answer( $result, $code, $step, $kind = null ) {
	$response = wpcom_migration_e2e_start_route( true, 'POST', true, $kind );
	wpcom_migration_e2e_expect_rest_status( $response, 200, $step );
	$data = $response->get_data();

	if ( array( 'result', 'code', 'message', 'type', 'actions', 'status' ) !== array_keys( $data ) || $result !== $data['result'] || $code !== $data['code'] ) {
		throw new RuntimeException( "Step '$step': expected $result" . ( '' !== $code ? " and $code" : '' ) . ', got: ' . wp_json_encode( $data ) );
	}
	if ( array_keys( Migration_Status::rest_status()->get_data() ) !== array_keys( $data['status'] ) ) {
		throw new RuntimeException( "Step '$step': the status should be the status route's answer: " . wp_json_encode( $data['status'] ) );
	}
	if ( wp_strip_all_tags( $data['message'] ) !== $data['message'] || false !== strpos( $data['message'], '&' ) ) {
		throw new RuntimeException( "Step '$step': the message should be plain text: " . $data['message'] );
	}

	return $data;
}

/**
 * The start route's actions for a notice with the key link.
 *
 * @return array
 */
function wpcom_migration_e2e_key_actions() {
	return array(
		array(
			'label' => 'Add Migration Key',
			'url'   => Key_Page::page_url(),
		),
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
 * For each screen the server renders, checks that the status route (and so
 * the preload) names the same screen, that its links lead to WordPress.com,
 * and that the old script loads only for the server's own screen.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When one differs.
 */
function wpcom_migration_e2e_expect_screens( $step ) {
	$site    = array( 'manage_url' => WPCOM_MIGRATION_E2E_MANAGE_URL );
	$preview = array(
		'share_url'  => 'https://preview-e2e.wordpress.com/?share=abc',
		'expires_at' => gmdate( 'c', time() + 30 * DAY_IN_SECONDS ),
	);
	$status  = static function ( $body ) {
		return static function () use ( $body ) {
			wpcom_migration_e2e_status( $body );
		};
	};

	// Each: what sets it up, and words only that screen renders.
	$cases = array(
		'start'           => array( $status( null ), 'value="' . Migration_Start::START_ACTION . '"' ),
		'set_up'          => array(
			static function () {
				// Where certificate checks are skipped, no start is offered.
				Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 1 );
			},
			'set up your new site on WordPress.com first',
		),
		'continue'        => array(
			static function () {
				wpcom_migration_e2e_destination( WPCOM_MIGRATION_E2E_MATCHED );
			},
			'Your site is ready to migrate. Head over',
		),
		'started'         => array(
			static function () {
				wpcom_migration_e2e_mark_started();
			},
			'when your site is ready to preview',
		),
		'progress'        => array( $status( array( 'state' => 'running' ) + array( 'site' => $site ) ), WPCOM_MIGRATION_E2E_PROGRESS ),
		'ready'           => array( $status( array( 'state' => 'ready' ) + array( 'site' => $site ) ), 'Your site is ready to migrate. Head over' ),
		'ready_start'     => array( $status( wpcom_migration_e2e_ready( 780 ) ), 'hasn&#8217;t started copying yet' ),
		// No preview to try again into.
		'attention'       => array( $status( wpcom_migration_e2e_failed( 777, array( 'preview' => null ) ) ), 'needs your attention' ),
		'attention_retry' => array( $status( wpcom_migration_e2e_failed( 777 ) ), 'name="' . Migration_Start::KIND_FIELD . '" value="retry"' ),
		'preview'         => array(
			$status(
				array(
					'state'   => 'completed',
					'site'    => $site,
					'preview' => $preview,
				)
			),
			'Preview your site',
		),
		'expired'         => array(
			$status(
				array(
					'state'   => 'completed',
					'preview' => array( 'expires_at' => gmdate( 'c', time() - DAY_IN_SECONDS ) ) + $preview,
				)
			),
			'has expired',
		),
		'kept'            => array(
			$status(
				array(
					'state'  => 'completed',
					'site'   => $site,
					'domain' => array(
						'source_domain' => 'example.com',
						'connect_url'   => 'https://wordpress.com/setup/domain/use-my-domain?initialQuery=example.com',
					),
				)
			),
			'Connect example.com',
		),
		'completed'       => array( $status( array( 'state' => 'completed' ) ), 'Your migration is complete.' ),
		'assisted'        => array(
			$status(
				array(
					'state'    => 'running',
					'assisted' => true,
					'site'     => $site,
				)
			),
			'migration team is taking care',
		),
		'source_mismatch' => array( 'wpcom_migration_e2e_status_mismatch', 'old address for this site' ),
		'connect'         => array(
			static function () {
				wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
			},
			'Connect this site to your WordPress.com account',
		),
		'key_added'       => array(
			static function () {
				wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
				Exporter::enroll_public_key( wpcom_migration_e2e_public_key() );
			},
			'Migration key added.',
		),
	);

	$strings = wpcom_migration_e2e_screen_strings();
	foreach ( $cases as $name => $case ) {
		$screen = $strings[ $name ]['screen'] ?? $name;
		wp_set_current_user( 1 );
		Migration_Start::forget();
		Exporter::discard_credentials();
		Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 0 );
		wpcom_migration_e2e_destination( null );
		wpcom_migration_e2e_status( null );
		call_user_func( $case[0] );
		// The server's screen, as without the script.
		remove_all_filters( 'wpcom_migration_async_screen' );
		add_filter( 'wpcom_migration_async_screen', '__return_false' );
		wpcom_migration_e2e_reset_scripts();

		$html = wpcom_migration_e2e_render_start_screen();
		wpcom_migration_e2e_expect_contains( $html, $case[1], "$step: $name" );
		wpcom_migration_e2e_enqueue_screen();
		wpcom_migration_e2e_expect_no_scripts( "$step: $name" );

		$view = Migration_Status::rest_status()->get_data();
		wpcom_migration_e2e_expect_equals( $screen, $view['screen'], "$step: $name" );
		wpcom_migration_e2e_expect_equals( in_array( $screen, Screen_State::POLLING, true ), $view['poll'], "$step: $name" );
		// It says to reload exactly where the script would ask again.
		$reload = false !== strpos( $html, WPCOM_MIGRATION_E2E_RELOAD_TAG . WPCOM_MIGRATION_E2E_RELOAD );
		wpcom_migration_e2e_expect_equals( $view['poll'], $reload, "$step: $name" );
		wpcom_migration_e2e_expect_equals( true, $view['known'], "$step: $name" );
		foreach ( $view['links'] as $url ) {
			if ( '' !== $url && ! Migration_Status::is_wordpress_com_url( $url ) ) {
				throw new RuntimeException( "Step '$step': $screen links off WordPress.com: $url" );
			}
		}

		if ( ! in_array( $screen, Screen_State::DRAWN_IN_BROWSER, true ) ) {
			continue;
		}

		// The words the script's tests expect of the same screen.
		wpcom_migration_e2e_expect_screen_strings( $name, $html, $view, "$step: $name" );

		// By default the script draws it: the container, and only its script.
		remove_all_filters( 'wpcom_migration_async_screen' );
		wpcom_migration_e2e_reset_scripts();
		$html = wpcom_migration_e2e_render_start_screen();
		wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, "$step: $name" );
		wpcom_migration_e2e_expect_contains( $html, $case[1], "$step: $name" );
		wpcom_migration_e2e_enqueue_screen();
		wpcom_migration_e2e_expect_equals( array( Migration_Screen::SCRIPT_HANDLE ), wpcom_migration_e2e_plugin_scripts(), "$step: $name" );
	}
	remove_all_filters( 'wpcom_migration_async_screen' );

	// Every screen the script draws has its words listed, and only those,
	// and each case listed was checked here.
	$listed = array_values(
		array_unique(
			array_map(
				static function ( $name ) use ( $strings ) {
					return $strings[ $name ]['screen'] ?? $name;
				},
				array_keys( $strings )
			)
		)
	);
	$drawn  = Screen_State::DRAWN_IN_BROWSER;
	sort( $listed );
	sort( $drawn );
	wpcom_migration_e2e_expect_equals( $drawn, $listed, "$step: screen-strings.json" );
	wpcom_migration_e2e_expect_equals( array(), array_diff( array_keys( $strings ), array_keys( $cases ) ), "$step: screen-strings.json" );

	wp_set_current_user( 1 );
	Migration_Start::forget();
	Exporter::discard_credentials();
	wpcom_migration_e2e_destination( null );
	wpcom_migration_e2e_status( null );
}

/**
 * Each case of a screen the script draws: its screen when the name isn't
 * one, a sentence and an action label it shows, other words it shows (also)
 * or doesn't (absent), and fields its view has (view). The script's tests
 * draw each from the same file.
 *
 * @return array<string, array>
 */
function wpcom_migration_e2e_screen_strings() {
	return json_decode( (string) file_get_contents( __DIR__ . '/screen-strings.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
}

/**
 * Fails unless the server's screen and view match a case's entry, the
 * screen read as text, with curly apostrophes as straight ones.
 *
 * @param string $name The case.
 * @param string $html The server's screen.
 * @param array  $view The status route's view.
 * @param string $step Step name, for the message.
 * @throws RuntimeException When one differs.
 */
function wpcom_migration_e2e_expect_screen_strings( $name, $html, array $view, $step ) {
	$text = static function ( $fragment ) {
		$plain = html_entity_decode( wp_strip_all_tags( $fragment ), ENT_QUOTES, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/', ' ', str_replace( "\u{2019}", "'", $plain ) ) );
	};

	$expected = wpcom_migration_e2e_screen_strings()[ $name ];
	$shown    = $text( $html );
	foreach ( array_merge( array( $expected['sentence'] ), $expected['also'] ?? array() ) as $words ) {
		wpcom_migration_e2e_expect_contains( $shown, $words, $step );
	}
	foreach ( $expected['absent'] ?? array() as $words ) {
		wpcom_migration_e2e_expect_not_contains( $shown, $words, $step );
	}
	foreach ( $expected['view'] ?? array() as $field => $value ) {
		$actual = $view[ $field ];
		if ( is_array( $value ) ) {
			$actual = array_intersect_key( $actual, $value );
			ksort( $actual );
			ksort( $value );
		}
		wpcom_migration_e2e_expect_equals( $value, $actual, "$step: view $field" );
	}

	preg_match_all( '#<(a|button)\b[^>]*>(.*?)</\1>#s', $html, $matches );
	foreach ( $matches[2] as $label ) {
		if ( 0 === strpos( $text( $label ), $expected['action'] ) ) {
			return;
		}
	}
	throw new RuntimeException( "Step '$step': no link or button reads " . $expected['action'] );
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
	$view = Migration_Status::rest_status()->get_data();
	if ( 'attention' !== $view['screen'] || true !== $view['can_retry'] || Migration_Start::START_ACTION !== $view['start_form']['action'] || 'retry' !== $view['start_form']['kind'] || true !== $view['key']['link'] ) {
		throw new RuntimeException( "Step '$step': a failed migration should offer Try again: " . wp_json_encode( $view ) );
	}

	// Paused, or with the team: no Try again.
	wpcom_migration_e2e_status( array( 'state' => 'paused' ) + wpcom_migration_e2e_failed( 777 ) );
	wpcom_migration_e2e_expect_equals( false, Migration_Status::rest_status()->get_data()['can_retry'], $step );
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 777, array( 'assisted' => true ) ) );
	wpcom_migration_e2e_expect_equals( false, Migration_Status::rest_status()->get_data()['can_retry'], $step );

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
		wpcom_migration_e2e_expect_equals( false, Migration_Status::rest_status()->get_data()['can_retry'], $step );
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
	wpcom_migration_e2e_expect_equals( 'WordPress.com couldn\'t try your migration again. You can still migrate by copying over the migration key: Add Migration Key.', $data['message'], $step );
	wpcom_migration_e2e_expect_equals( 'error', $data['type'], $step );
	wpcom_migration_e2e_expect_equals( wpcom_migration_e2e_key_actions(), $data['actions'], $step );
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
	Migration_Status::rest_status();
	wpcom_migration_e2e_expect_equals( false, get_option( Migration_Start::RETRY_SPENT_OPTION ), $step );
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 777 ) );
	wpcom_migration_e2e_expect_equals( true, Migration_Status::rest_status()->get_data()['can_retry'], $step );

	// Another site's failure may be tried, with the key WordPress.com
	// installed for the run that failed still stored.
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 778 ) );
	$key = wpcom_migration_e2e_public_key();
	Exporter::enroll_public_key( $key );
	wpcom_migration_e2e_expect_equals( true, Migration_Status::rest_status()->get_data()['can_retry'], $step );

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
	$view = Migration_Status::rest_status()->get_data();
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
	wpcom_migration_e2e_expect_equals( 'progress', Migration_Status::rest_status()->get_data()['screen'], $step );
	wpcom_migration_e2e_expect_equals( false, Migration_Start::is_started(), $step );
	wpcom_migration_e2e_status( wpcom_migration_e2e_failed( 778 ) );
	wpcom_migration_e2e_expect_equals( 'attention', Migration_Status::rest_status()->get_data()['screen'], $step );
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
		$data = Migration_Status::rest_status()->get_data();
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
		$data = Migration_Status::rest_status()->get_data();
		wpcom_migration_e2e_expect_equals( $expected[1], $data['screen'], "$step ($case)" );
		wpcom_migration_e2e_expect_not_started( "$step ($case)" );
	}
	wpcom_migration_e2e_expect_equals( true, Migration_Status::rest_status()->get_data()['can_retry'], "$step (failed)" );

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
		$data = Migration_Status::rest_status()->get_data();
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
		$data = Migration_Status::rest_status()->get_data();
		wpcom_migration_e2e_expect_equals( array( $answer[1], true ), array( $data['screen'], $data['poll'] ), "$step ($case)" );
		wpcom_migration_e2e_expect_equals( true, Migration_Start::is_started(), "$step ($case)" );
		$record( 790, Migration_Start::NOT_RUN_TTL + 1 );
		wpcom_migration_e2e_expect_equals( $answer[2], Migration_Status::rest_status()->get_data()['screen'], "$step ($case, held long)" );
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
	wpcom_migration_e2e_expect_equals( 'started', Migration_Status::rest_status()->get_data()['screen'], "$step (other admin, retry)" );
	Exporter::discard_credentials();
	$record( 791, Migration_Start::NOT_RUN_TTL + 1, true );
	$data = Migration_Status::rest_status()->get_data();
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

	// Offered in the view and on the server's screen: Start migration leads,
	// Continue follows, and the key is a quiet link.
	wpcom_migration_e2e_status( wpcom_migration_e2e_ready( 780 ) );
	$view = Migration_Status::rest_status()->get_data();
	if ( 'ready' !== $view['screen'] || true !== $view['can_start'] || Migration_Start::START_ACTION !== $view['start_form']['action'] || 'start' !== $view['start_form']['kind']
		|| '' !== $view['key']['button'] || true !== $view['key']['link'] ) {
		throw new RuntimeException( "Step '$step': a ready migration into a live preview should offer a start: " . wp_json_encode( $view ) );
	}
	$html = wpcom_migration_e2e_render_start_screen();
	wpcom_migration_e2e_expect_contains( $html, 'Your site is set up on WordPress.com but hasn&#8217;t started copying yet. Start the migration here, or manage it on WordPress.com.', $step );
	wpcom_migration_e2e_expect_not_contains( $html, 'Head over to WordPress.com to start', $step );
	wpcom_migration_e2e_expect_contains( $html, 'value="' . Migration_Start::START_ACTION . '"', $step );
	wpcom_migration_e2e_expect_contains( $html, 'name="' . Migration_Start::KIND_FIELD . '" value="start"', $step );
	if ( ! preg_match( '#<button type="submit" class="wpcom-migration-button">\s*Start migration\s*</button>#', $html ) ) {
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
	wpcom_migration_e2e_expect_equals( true, Migration_Status::rest_status()->get_data()['can_start'], $step );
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
	wpcom_migration_e2e_expect_equals( true, Migration_Status::rest_status()->get_data()['can_start'], $step );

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
		$view = Migration_Status::rest_status()->get_data();
		if ( $expected[1] !== $view['screen'] || false !== $view['can_start'] || null !== $view['start_form'] ) {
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
	$view = Migration_Status::rest_status()->get_data();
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
