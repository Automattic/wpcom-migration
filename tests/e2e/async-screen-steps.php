<?php
/**
 * E2E steps for the browser-drawn screen (the wpcom_migration_async_screen
 * filter) and the start route, one step per runPHP call. Reuses the start
 * steps' helpers.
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

use Automattic\WPCOM_Migration\Migration_Screen;
use Automattic\WPCOM_Migration\Migration_Start;
use Automattic\WPCOM_Migration\Migration_Status;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use Automattic\WPCOM_Migration\Reprint\Settings_Page;

require_once __DIR__ . '/start-steps.php';

// Opening tag of the script's container.
const WPCOM_MIGRATION_E2E_CONTAINER = '<div id="wpcom-migration-screen">';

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
			// Filter off by default: no container, script, preload or styles.
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_enqueue_screen();
			wpcom_migration_e2e_expect_not_drawn_in_browser( $step );

			// With the filter on, the container holds the identical screen.
			add_filter( 'wpcom_migration_async_screen', '__return_true' );
			$wrapped = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_contains( $wrapped, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			$unwrapped = preg_replace( '#</div>(\s*</main>)#', '$1', str_replace( WPCOM_MIGRATION_E2E_CONTAINER, '', $wrapped ), 1 );
			if ( $html !== $unwrapped ) {
				throw new RuntimeException( "Step '$step': the container should hold the server's screen as it is." );
			}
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

		case 'off-not-loadable':
			// Simulates WordPress before 6.6, which lacks react-jsx-runtime.
			add_filter( 'wpcom_migration_async_screen', '__return_true' );
			wp_deregister_script( 'react-jsx-runtime' );
			wpcom_migration_e2e_status( array( 'state' => 'running' ) );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			wpcom_migration_e2e_expect_contains( $html, WPCOM_MIGRATION_E2E_PROGRESS, $step );
			wpcom_migration_e2e_enqueue_screen();
			wpcom_migration_e2e_expect_not_drawn_in_browser( $step );
			// Registered, but a dependency is missing.
			if ( ! wp_script_is( Migration_Screen::SCRIPT_HANDLE, 'registered' ) || Migration_Screen::can_load() ) {
				throw new RuntimeException( "Step '$step': the script should be registered, and refused for want of react-jsx-runtime." );
			}
			break;

		case 'off-not-connected':
			// Unconnected users keep the server's connect screen.
			add_filter( 'wpcom_migration_async_screen', '__return_true' );
			wp_set_current_user( wpcom_migration_e2e_unconnected_admin() );
			$html = wpcom_migration_e2e_render_start_screen();
			wpcom_migration_e2e_expect_not_contains( $html, WPCOM_MIGRATION_E2E_CONTAINER, $step );
			wpcom_migration_e2e_enqueue_screen();
			wpcom_migration_e2e_expect_not_drawn_in_browser( $step );
			break;

		case 'off-editor':
			// Users who may not migrate get no script or status.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			add_filter( 'wpcom_migration_async_screen', '__return_true' );
			wp_set_current_user( wpcom_migration_e2e_user( 'e2e-editor', 'editor' ) );
			if ( Migration_Screen::is_active() ) {
				throw new RuntimeException( "Step '$step': an editor should not get the screen's script." );
			}
			break;

		case 'on':
			// Filter on: container, translations and preloaded status.
			add_filter( 'wpcom_migration_async_screen', '__return_true' );
			wpcom_migration_e2e_status(
				array(
					'state'    => 'running',
					'progress' => array(
						'message' => 'Copying uploads/2024 & more',
						'percent' => 42,
					),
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
			// < > & and slashes are escaped, so the message can't break out
			// of the script tag.
			wpcom_migration_e2e_expect_contains( $preload, 'uploads\\/2024 \\u0026 more', $step );
			wpcom_migration_e2e_expect_not_contains( $preload, '</', $step );
			wpcom_migration_e2e_expect_not_contains( $preload, '& more', $step );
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
			wpcom_migration_e2e_expect_unlocked( $step );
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
			// Released after a failure.
			wpcom_migration_e2e_expect_unlocked( $step );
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
			wpcom_migration_e2e_expect_unlocked( $step );
			break;

		case 'lock-held':
			// Another start holds the lock: answer already_starting, call
			// nothing, and leave the lock alone.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			$held = wpcom_migration_e2e_plant_lock( 5 );
			$data = wpcom_migration_e2e_expect_start_answer( 'already_starting', '', $step );
			wpcom_migration_e2e_expect_equals( 'A migration is already being started from this site. Reload this page in a moment.', $data['message'], $step );
			// Only the status is fetched.
			foreach ( array( 'start', 'destination' ) as $endpoint ) {
				wpcom_migration_e2e_expect_requests( $endpoint, 0, $step );
			}
			wpcom_migration_e2e_expect_equals( $held, wpcom_migration_e2e_lock(), $step );
			wpcom_migration_e2e_expect_not_started( $step );
			delete_option( Migration_Start::LOCK_OPTION );
			break;

		case 'lock-held-form':
			// The form handler uses the same lock. It exits, so the next step
			// checks the redirect.
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_plant_lock( 5 );
			wpcom_migration_e2e_post_start();
			break;

		case 'lock-held-form-check':
			wpcom_migration_e2e_expect_redirect( 'already_starting', '', $step );
			wpcom_migration_e2e_expect_requests( 'start', 0, $step );
			wpcom_migration_e2e_expect_not_started( $step );
			if ( null === wpcom_migration_e2e_lock() ) {
				throw new RuntimeException( "Step '$step': the start turned away should leave the other's lock." );
			}
			$_GET[ Migration_Start::NOTICE_QUERY_ARG ] = 'already_starting';
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_start_screen(), 'A migration is already being started from this site. Reload this page in a moment.', $step );
			delete_option( Migration_Start::LOCK_OPTION );
			break;

		case 'lock-stale':
			// A stale lock is taken over, then released after the failure.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_plant_lock( Migration_Start::LOCK_TTL + 5 );
			wpcom_migration_e2e_answer(
				503,
				array(
					'code'    => 'e2e_unavailable',
					'message' => 'Later.',
					'data'    => array( 'status' => 503 ),
				)
			);
			wpcom_migration_e2e_expect_start_answer( 'failed', 'e2e_unavailable', $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_unlocked( $step );
			break;

		case 'lock-released-between':
			// The lock is released between the failed insert and the read:
			// the insert is retried and the start proceeds.
			add_filter( 'wpcom_migration_start_enabled', '__return_true' );
			wpcom_migration_e2e_status( null );
			wpcom_migration_e2e_plant_lock( 5 );
			$released = false;
			add_filter(
				'query',
				function ( $query ) use ( &$released ) {
					if ( ! $released && 0 === strpos( $query, 'SELECT option_value' ) && false !== strpos( $query, Migration_Start::LOCK_OPTION ) ) {
						$released = true;
						delete_option( Migration_Start::LOCK_OPTION );
					}
					return $query;
				}
			);
			wpcom_migration_e2e_answer(
				503,
				array(
					'code'    => 'e2e_unavailable',
					'message' => 'Later.',
					'data'    => array( 'status' => 503 ),
				)
			);
			wpcom_migration_e2e_expect_start_answer( 'failed', 'e2e_unavailable', $step );
			wpcom_migration_e2e_expect_equals( true, $released, $step );
			wpcom_migration_e2e_expect_requests( 'start', 1, $step );
			wpcom_migration_e2e_expect_unlocked( $step );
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
			// The lock is held while WordPress.com is asked.
			$locked_during_start = null;
			add_filter(
				'pre_http_request',
				function ( $response, $args, $url ) use ( &$locked_during_start ) {
					if ( false !== strpos( $url, '/migration-plugin/start' ) ) {
						$locked_during_start = null !== wpcom_migration_e2e_lock();
					}
					return $response;
				},
				1,
				3
			);
			$data = wpcom_migration_e2e_expect_start_answer( 'started', '', $step );
			wpcom_migration_e2e_expect_equals( true, $locked_during_start, $step );
			// Released after a success.
			wpcom_migration_e2e_expect_unlocked( $step );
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

		case 'lock-forgotten-on-deactivation':
			// Deactivation deletes a leftover lock and the started marker.
			wpcom_migration_e2e_plant_lock( 5 );
			add_filter( 'jetpack_connection_disconnect_site_wpcom', '__return_false' );
			deactivate_plugins( 'wpcom-migration/wpcom_migration.php' );
			wpcom_migration_e2e_expect_unlocked( $step );
			if ( false !== get_option( Migration_Start::STARTED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': deactivating should forget the start." );
			}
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
 * @return WP_REST_Response
 */
function wpcom_migration_e2e_start_route( $nonce, $method = 'POST', $cookie = true ) {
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

	return rest_do_request( new WP_REST_Request( $method, '/wpcom-migration/v1/migration/start' ) );
}

/**
 * Calls the start route with the nonce and fails unless it returns a 200
 * with exactly result, code, plain-text message and status.
 *
 * @param string $result The expected result.
 * @param string $code   The expected error code, or ''.
 * @param string $step   Step name, for the message.
 * @return array The answer.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_expect_start_answer( $result, $code, $step ) {
	$response = wpcom_migration_e2e_start_route( true );
	wpcom_migration_e2e_expect_rest_status( $response, 200, $step );
	$data = $response->get_data();

	if ( array( 'result', 'code', 'message', 'status' ) !== array_keys( $data ) || $result !== $data['result'] || $code !== $data['code'] ) {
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
 * Plants a start lock taken $age seconds ago and returns its value.
 *
 * @param int $age Seconds since it was taken.
 * @return string
 */
function wpcom_migration_e2e_plant_lock( $age ) {
	$value = ( time() - $age ) . ':e2e';
	update_option( Migration_Start::LOCK_OPTION, $value, false );
	return $value;
}

/**
 * Reads the start lock straight from the table, or null for none.
 *
 * @return string|null
 */
function wpcom_migration_e2e_lock() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the table itself, as the lock does.
	return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Migration_Start::LOCK_OPTION ) );
}

/**
 * Fails if the start lock is held.
 *
 * @param string $step Step name, for the message.
 * @throws RuntimeException When it is.
 */
function wpcom_migration_e2e_expect_unlocked( $step ) {
	$held = wpcom_migration_e2e_lock();
	if ( null !== $held ) {
		throw new RuntimeException( "Step '$step': the start's lock should be released, found: $held" );
	}
}
