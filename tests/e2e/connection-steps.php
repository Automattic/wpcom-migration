<?php
/**
 * Drives the WordPress.com connection glue inside Playground, one step per
 * runPHP call. WordPress.com is unreachable here, so a connection is planted
 * as Jetpack's own tests do: tokens written straight to Jetpack_Options.
 *
 * Each step throws on a failed expectation; a non-zero PHP exit fails the
 * blueprint step, which fails the boot, and run.sh prints the log.
 *
 * @package wpcom-migration
 */

use Automattic\Jetpack\Connection\Manager;
use Automattic\Jetpack\Connection\Plugin_Storage;
use Automattic\Jetpack\Connection\Rest_Authentication;
use Automattic\WPCOM_Migration\Connect_Page;
use Automattic\WPCOM_Migration\Connection;
use Automattic\WPCOM_Migration\Continue_Url;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use Automattic\WPCOM_Migration\Reprint\Manual_Page;
use Automattic\WPCOM_Migration\Reprint\Settings_Page;

// WordPress's fatal handler would swallow the message into a generic error
// page; print it where run.sh shows the log instead.
set_exception_handler(
	function ( $exception ) {
		file_put_contents( 'php://stderr', get_class( $exception ) . ': ' . $exception->getMessage() . "\n" );
		exit( 1 );
	}
);

const WPCOM_MIGRATION_E2E_BLOG_ID    = 424242;
const WPCOM_MIGRATION_E2E_BLOG_TOKEN = 'e2eblogkey.e2eblogsecret';
const WPCOM_MIGRATION_E2E_USER_TOKEN = 'e2euserkey.e2eusersecret.1';

/**
 * Runs one connection step.
 *
 * @param string $step Step name.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_connection_step( $step ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';

	wp_set_current_user( 1 );
	if ( ! current_user_can( 'manage_options' ) ) {
		throw new RuntimeException( 'User 1 cannot manage_options.' );
	}

	switch ( $step ) {
		case 'assert-registered-not-connected':
			$plugins = Plugin_Storage::get_all();
			if ( ! is_array( $plugins ) || ! isset( $plugins[ WPCOM_MIGRATION_SLUG ] ) ) {
				throw new RuntimeException( 'The plugin is not registered with the connection package: ' . wp_json_encode( $plugins ) );
			}
			if ( Connection::is_site_connected() || Connection::is_user_connected() ) {
				throw new RuntimeException( 'A fresh site must not read as connected.' );
			}
			if ( null !== Connection::blog_id() || null !== Connection::connected_wpcom_user() ) {
				throw new RuntimeException( 'A fresh site must have no blog ID or user data.' );
			}
			break;

		case 'assert-single-menu-entry':
			// The Reprint screen owns the plugin's one sidebar entry (a
			// top-level row, not a submenu of the old BlogVault screen); see
			// menu-steps.php for the full menu assertions.
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$plugin_file = WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php';
			$page        = new Settings_Page( $plugin_file );
			$page->set_connection_section( new Connect_Page( $plugin_file ) );
			do_action( 'admin_menu' );
			$top_level_items = isset( $GLOBALS['menu'] ) ? $GLOBALS['menu'] : array();
			$slugs           = array_map(
				function ( $entry ) {
					return $entry[2];
				},
				$top_level_items
			);
			if ( array( Settings_Page::PAGE_SLUG ) !== $slugs || in_array( 'wpcom-migration-connect', $slugs, true ) ) {
				throw new RuntimeException( "Step '$step': expected one Reprint migration entry and no account entry, got: " . wp_json_encode( $slugs ) );
			}
			break;

		case 'plant-tokens':
			Jetpack_Options::update_option( 'id', WPCOM_MIGRATION_E2E_BLOG_ID );
			Jetpack_Options::update_option( 'blog_token', WPCOM_MIGRATION_E2E_BLOG_TOKEN );
			Jetpack_Options::update_option( 'master_user', 1 );
			Jetpack_Options::update_option( 'user_tokens', array( 1 => WPCOM_MIGRATION_E2E_USER_TOKEN ) );
			// The package would otherwise ask WordPress.com for this.
			set_transient(
				'jetpack_connected_user_data_1',
				array(
					'login' => 'e2e-tester',
					'email' => 'e2e@example.com',
				),
				DAY_IN_SECONDS
			);
			break;

		case 'assert-connected':
			if ( ! Connection::is_site_connected() ) {
				throw new RuntimeException( 'Planted blog token and ID should read as site-connected.' );
			}
			if ( ! Connection::is_user_connected() ) {
				throw new RuntimeException( 'Planted user token should read as user-connected for user 1.' );
			}
			if ( WPCOM_MIGRATION_E2E_BLOG_ID !== Connection::blog_id() ) {
				throw new RuntimeException( 'blog_id() should return the planted ID, got: ' . var_export( Connection::blog_id(), true ) );
			}
			$user = Connection::connected_wpcom_user();
			if ( ! is_array( $user ) || 'e2e-tester' !== $user['login'] ) {
				throw new RuntimeException( 'connected_wpcom_user() should return the cached login: ' . wp_json_encode( $user ) );
			}
			break;

		case 'calypso-retry-unregistered':
			// Nothing to retry on a site never registered; the retry must not
			// register it either.
			if ( Connection::is_site_connected() ) {
				throw new RuntimeException( "Step '$step': expected the site not to be registered." );
			}
			wpcom_migration_e2e_calypso_retry(); // Redirects and exits.
			break;

		case 'assert-calypso-retry-unregistered':
			$location = (string) get_option( 'wpcom_migration_e2e_last_redirect' );
			if ( Settings_Page::page_url() !== $location ) {
				throw new RuntimeException( "Step '$step': expected a redirect to the screen, got: " . var_export( $location, true ) );
			}
			if ( null !== Connection::blog_id() || Connection::is_site_connected() ) {
				throw new RuntimeException( "Step '$step': the retry must not register the site." );
			}
			delete_option( 'wpcom_migration_e2e_last_redirect' );
			break;

		case 'calypso-retry-without-user-token':
			// Calypso re-enters the flow through a URL it hardcodes
			// (admin.php?page=jetpack&connect_url_redirect=true) when an
			// authorization attempt fails. Site connected, user not.
			Jetpack_Options::delete_option( 'user_tokens' );
			Jetpack_Options::delete_option( 'master_user' );
			if ( ! Connection::is_site_connected() || Connection::is_user_connected() ) {
				throw new RuntimeException( "Step '$step': expected site-connected and not user-connected." );
			}
			wpcom_migration_e2e_calypso_retry(); // Redirects and exits.
			break;

		case 'assert-calypso-retry-authorize-url':
			$location = (string) get_option( 'wpcom_migration_e2e_last_redirect' );
			$query    = array();
			wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
			if ( 0 !== strpos( $location, 'https://jetpack.wordpress.com/jetpack.authorize/' ) ) {
				throw new RuntimeException( "Step '$step': expected a redirect to the authorize URL, got: " . var_export( $location, true ) );
			}
			if ( ! isset( $query['redirect_after_auth'], $query['skip_pricing'] ) || Connect_Page::return_url() !== $query['redirect_after_auth'] || '1' !== $query['skip_pricing'] ) {
				throw new RuntimeException( "Step '$step': the authorize URL should return to the screen: " . $location );
			}
			if ( ! isset( $query['from'] ) || Connection::OAUTH_ENTRY_POINT !== $query['from'] ) {
				throw new RuntimeException( "Step '$step': from should be " . Connection::OAUTH_ENTRY_POINT . ': ' . $location );
			}
			delete_option( 'wpcom_migration_e2e_last_redirect' );
			break;

		case 'calypso-retry-with-user-token':
			// Planted again by the previous step; nothing to authorize.
			if ( ! Connection::is_user_connected() ) {
				throw new RuntimeException( "Step '$step': expected user-connected." );
			}
			wpcom_migration_e2e_calypso_retry(); // Redirects and exits.
			break;

		case 'assert-calypso-retry-screen':
			$location = (string) get_option( 'wpcom_migration_e2e_last_redirect' );
			if ( Connect_Page::page_url() !== $location ) {
				throw new RuntimeException( "Step '$step': expected a redirect to the screen, got: " . var_export( $location, true ) );
			}
			delete_option( 'wpcom_migration_e2e_last_redirect' );
			break;

		case 'rest-install-public-key-user-set-without-authentication':
			// A user that exists but was authenticated by neither core nor
			// Jetpack — a plugin forcing a login on every request, say — is
			// refused; core answers 403 because a user is set.
			wp_set_current_user( 1 );
			$request = new WP_REST_Request( 'POST', '/wpcom-migration/v1/reprint/install-public-key' );
			$request->set_param( 'public_key', wpcom_migration_e2e_public_key() );
			wpcom_migration_e2e_expect_rest_status( rest_do_request( $request ), 403, $step );
			if ( get_option( Exporter::PUBLIC_KEY_OPTION ) ) {
				throw new RuntimeException( "Step '$step': a refused request must not store a key." );
			}
			break;

		case 'rest-install-public-key-cookie-nonce':
			// A logged-in administrator with a valid REST nonce: core's
			// cookie lane.
			wp_set_current_user( 1 );
			$_REQUEST['_wpnonce'] = wp_create_nonce( 'wp_rest' );
			$request              = new WP_REST_Request( 'POST', '/wpcom-migration/v1/reprint/install-public-key' );
			$request->set_param( 'public_key', wpcom_migration_e2e_public_key() );
			$response = rest_do_request( $request );
			unset( $_REQUEST['_wpnonce'] );
			wpcom_migration_e2e_expect_rest_status( $response, 200, $step );
			if ( ! get_option( Exporter::PUBLIC_KEY_OPTION ) ) {
				throw new RuntimeException( "Step '$step': a cookie-and-nonce install should store a key." );
			}
			break;

		case 'rest-install-public-key-cookie-bad-nonce':
			wp_set_current_user( 1 );
			$_REQUEST['_wpnonce'] = 'not-a-nonce';
			$request              = new WP_REST_Request( 'POST', '/wpcom-migration/v1/reprint/install-public-key' );
			$request->set_param( 'public_key', wpcom_migration_e2e_public_key() );
			$response = rest_do_request( $request );
			unset( $_REQUEST['_wpnonce'] );
			wpcom_migration_e2e_expect_rest_status( $response, 403, $step );
			break;

		case 'rest-install-public-key-user-token':
			$public_key = wpcom_migration_e2e_public_key();
			$response   = wpcom_migration_e2e_signed_rest_request( '/wpcom-migration/v1/reprint/install-public-key', WPCOM_MIGRATION_E2E_USER_TOKEN, 1, array( 'public_key' => $public_key ) );
			wpcom_migration_e2e_expect_rest_status( $response, 200, $step );
			$data = $response->get_data();
			if ( ! isset( $data['key_id'] ) || \WordPress\Reprint\Server\Utils::public_key_fingerprint( $public_key ) !== $data['key_id'] ) {
				throw new RuntimeException( "Step '$step': unexpected key_id: " . wp_json_encode( $data ) );
			}
			if ( ! isset( $data['export_url'] ) || home_url( '/?' . Exporter::QUERY_VAR ) !== $data['export_url'] ) {
				throw new RuntimeException( "Step '$step': unexpected export_url: " . wp_json_encode( $data ) );
			}
			$state = Exporter::get_state();
			if ( ! $state['has_public_key'] ) {
				throw new RuntimeException( "Step '$step': installing should store a valid key: " . wp_json_encode( $state ) );
			}
			if ( 'api' !== Exporter::public_key_source() ) {
				throw new RuntimeException( "Step '$step': a key installed through the route should be marked api." );
			}
			break;

		case 'render-connected-and-ready':
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', '{"matched":true,"site_slug":"example.wordpress.com","url":"https://my.wordpress.com/sites/example.wordpress.com","ttl":3600}' );
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Your site is ready to migrate.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Connect_Page::DISCONNECT_ACTION . '"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Manage Migration Key</a>', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Connect to WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connected as e2e-tester', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Connected with a migration key.', $step );
			break;

		case 'rest-install-public-key-blog-token':
			// A blog token sets no user, so WordPress answers 401, not 403.
			$key_before = get_option( Exporter::PUBLIC_KEY_OPTION );
			if ( ! $key_before ) {
				throw new RuntimeException( "Step '$step': the earlier user-token install should have left a key." );
			}
			$response = wpcom_migration_e2e_signed_rest_request( '/wpcom-migration/v1/reprint/install-public-key', WPCOM_MIGRATION_E2E_BLOG_TOKEN, 0, array( 'public_key' => wpcom_migration_e2e_public_key() ) );
			wpcom_migration_e2e_expect_rest_status( $response, 401, $step );
			if ( get_option( Exporter::PUBLIC_KEY_OPTION ) !== $key_before ) {
				throw new RuntimeException( "Step '$step': a refused request must not replace the key." );
			}
			break;

		case 'rest-remove-public-key-signed':
			// Signed as WordPress.com signs it: a blog token is refused, the
			// user's token removes the key installed for that site.
			$route      = '/wpcom-migration/v1/reprint/remove-public-key';
			$public_key = wpcom_migration_e2e_public_key();
			$body       = array(
				'public_key' => $public_key,
				'blog_id'    => 123456,
			);
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_signed_rest_request( '/wpcom-migration/v1/reprint/install-public-key', WPCOM_MIGRATION_E2E_USER_TOKEN, 1, $body ), 200, $step );
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_signed_rest_request( $route, WPCOM_MIGRATION_E2E_BLOG_TOKEN, 0, $body ), 401, $step );
			if ( get_option( Exporter::PUBLIC_KEY_OPTION ) !== $public_key ) {
				throw new RuntimeException( "Step '$step': a refused remove must leave the key." );
			}
			$response = wpcom_migration_e2e_signed_rest_request( $route, WPCOM_MIGRATION_E2E_USER_TOKEN, 1, array_merge( $body, array( 'blog_id' => 999 ) ) );
			wpcom_migration_e2e_expect_rest_status( $response, 200, $step );
			if ( array(
				'removed' => false,
				'reason'  => 'blog_mismatch',
			) !== $response->get_data() ) {
				throw new RuntimeException( "Step '$step': another site's remove should answer blog_mismatch: " . wp_json_encode( $response->get_data() ) );
			}
			$response = wpcom_migration_e2e_signed_rest_request( $route, WPCOM_MIGRATION_E2E_USER_TOKEN, 1, $body );
			wpcom_migration_e2e_expect_rest_status( $response, 200, $step );
			if ( array( 'removed' => true ) !== $response->get_data() || Exporter::get_state()['has_public_key'] ) {
				throw new RuntimeException( "Step '$step': the user's remove should remove the key: " . wp_json_encode( $response->get_data() ) );
			}

			// Leave a key for the steps after, as before.
			wpcom_migration_e2e_expect_rest_status( wpcom_migration_e2e_signed_rest_request( '/wpcom-migration/v1/reprint/install-public-key', WPCOM_MIGRATION_E2E_USER_TOKEN, 1, array( 'public_key' => wpcom_migration_e2e_public_key() ) ), 200, $step );
			break;

		case 'disconnect-shared-connection':
			// Jetpack also uses the connection, which disconnecting would
			// leave, so the account line says it's shared and offers no
			// disconnect.
			Plugin_Storage::upsert( 'jetpack', array( 'name' => 'Jetpack' ) );
			if ( array( 'Jetpack' ) !== Connection::other_connected_plugins() ) {
				throw new RuntimeException( "Step '$step': expected Jetpack as the other plugin, got: " . wp_json_encode( Connection::other_connected_plugins() ) );
			}
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Connected as e2e-tester', $step );
			wpcom_migration_e2e_expect_contains( $html, 'e2e@example.com · Shared with Jetpack', $step );
			wpcom_migration_e2e_expect_not_contains( $html, Connect_Page::DISCONNECT_ACTION, $step );

			// More than one: a list, as the locale joins one.
			Plugin_Storage::upsert( 'jetpack-boost', array( 'name' => 'Jetpack Boost' ) );
			Plugin_Storage::upsert( 'akismet', array( 'name' => 'Akismet Anti-spam' ) );
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_connect_page(), 'Shared with Jetpack, Jetpack Boost, and Akismet Anti-spam', $step );

			// A disconnect posted from a page rendered before Jetpack joined
			// keeps the connection and claims nothing.
			$location = wpcom_migration_e2e_disconnect();
			if ( Connect_Page::page_url() !== $location || ! Connection::is_site_connected() ) {
				throw new RuntimeException( "Step '$step': expected a plain redirect and the connection kept, got a redirect to $location." );
			}
			break;

		case 'deactivation-cleans-up':
			// Deactivating, which removing the plugin always comes after,
			// deletes the per-user destinations and the legacy site-wide
			// option.
			set_transient( Continue_Url::TRANSIENT_PREFIX . '1', array( 'destination' => null ), HOUR_IN_SECONDS );
			set_transient( Continue_Url::TRANSIENT_PREFIX . '2', array( 'destination' => null ), HOUR_IN_SECONDS );
			update_option(
				Continue_Url::LEGACY_OPTION,
				array(
					'destination' => null,
					'expires_at'  => time(),
				),
				false
			);
			$hook = 'deactivate_' . plugin_basename( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' );
			if ( ! has_action( $hook, array( Connection::class, 'leave' ) ) ) {
				throw new RuntimeException( "Step '$step': Connection::leave() should run on deactivation." );
			}
			Continue_Url::forget_all();
			wp_cache_flush();
			foreach ( array( '_transient_' . Continue_Url::TRANSIENT_PREFIX . '1', '_transient_timeout_' . Continue_Url::TRANSIENT_PREFIX . '2', Continue_Url::LEGACY_OPTION ) as $option ) {
				if ( false !== get_option( $option ) ) {
					throw new RuntimeException( "Step '$step': deactivating should delete $option." );
				}
			}
			break;

		case 'disconnect-from-jetpack':
			// Jetpack's own disconnect removes the tokens but leaves the key,
			// and the screen says the site is connected by its key alone.
			if ( ! Exporter::store_public_key( wpcom_migration_e2e_public_key() ) ) {
				throw new RuntimeException( "Step '$step': could not store a key." );
			}
			( new Manager( 'jetpack' ) )->disconnect_site( false );
			$state = Exporter::get_state();
			if ( ! $state['has_credential'] || Connection::is_site_connected() ) {
				throw new RuntimeException( "Step '$step': expected the key kept and no connection: " . wp_json_encode( $state ) );
			}
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Manage Migration Key</a>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Connected as', $step );
			// The key sends the user on; connecting is still offered, as a secondary button.
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect to WordPress.com', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_not_contains( $html, Connect_Page::DISCONNECT_ACTION, $step );
			break;

		case 'disconnect-only-connection':
			// With the connection to itself, the plugin's disconnect removes it.
			if ( ! Exporter::store_public_key( wpcom_migration_e2e_public_key() ) ) {
				throw new RuntimeException( "Step '$step': could not store a key." );
			}
			$events = array();
			add_action(
				Connection::EVENT_ACTION,
				static function ( $event ) use ( &$events ) {
					$events[] = $event;
				}
			);
			$location = wpcom_migration_e2e_disconnect();
			if ( add_query_arg( Connect_Page::NOTICE_QUERY_ARG, 'disconnected', Connect_Page::page_url() ) !== $location ) {
				throw new RuntimeException( "Step '$step': expected the disconnected notice, got a redirect to $location." );
			}
			// The key stays: only deactivating the plugin discards it.
			if ( ! Exporter::get_state()['has_credential'] || Connection::is_site_connected() ) {
				throw new RuntimeException( "Step '$step': expected the key kept and no connection." );
			}
			if ( array( 'disconnected' ) !== $events ) {
				throw new RuntimeException( "Step '$step': expected one disconnected event, got: " . wp_json_encode( $events ) );
			}
			break;

		case 'render-not-connected':
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Migrate your site to WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect this site to your WordPress.com account', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connect to WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Connect_Page::CONNECT_ACTION . '"', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_not_contains( $html, Connect_Page::DISCONNECT_ACTION, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Connected to WordPress.com', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'WordPress.com connection</h2>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'wpcom-migration-status', $step );
			break;

		case 'connect-registration-fails':
			// WordPress.com is unreachable; make registration fail before the
			// network, the way a site with a blocked outbound connection would.
			add_filter(
				'jetpack_pre_register',
				function () {
					return new WP_Error( 'e2e_blocked', 'Blocked by the e2e scenario.' );
				}
			);
			// The handler redirects and exits; keep the destination for the next step.
			add_filter(
				'wp_redirect',
				function ( $location ) {
					update_option( 'wpcom_migration_e2e_last_redirect', $location );
					return $location;
				}
			);
			wpcom_migration_e2e_post( Connect_Page::CONNECT_ACTION, array() );
			( new Connect_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' ) )->handle_connect(); // Redirects and exits.
			break;

		case 'assert-registration-failure-reported':
			$location = get_option( 'wpcom_migration_e2e_last_redirect' );
			$query    = array();
			wp_parse_str( (string) wp_parse_url( (string) $location, PHP_URL_QUERY ), $query );
			if ( ! isset( $query[ Connect_Page::NOTICE_QUERY_ARG ], $query[ Connect_Page::CODE_QUERY_ARG ] )
				|| 'register_failed' !== $query[ Connect_Page::NOTICE_QUERY_ARG ]
				|| 'e2e_blocked' !== $query[ Connect_Page::CODE_QUERY_ARG ] ) {
				throw new RuntimeException( "Step '$step': expected a register_failed redirect with the error code, got: " . var_export( $location, true ) );
			}
			if ( Connection::is_site_connected() ) {
				throw new RuntimeException( "Step '$step': a failed registration must write no tokens." );
			}
			$_GET[ Connect_Page::NOTICE_QUERY_ARG ] = 'register_failed';
			$_GET[ Connect_Page::CODE_QUERY_ARG ]   = 'e2e_blocked';
			$html                                   = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'could not register', $step );
			if ( strpos( $html, 'could not register' ) > strpos( $html, 'class="wpcom-migration-container"' ) ) {
				throw new RuntimeException( "Step '$step': the notice should sit above the screen's column, where wp-admin puts notices." );
			}
			wpcom_migration_e2e_expect_contains( $html, 'e2e_blocked', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Blocked by the e2e scenario', $step );
			delete_option( 'wpcom_migration_e2e_last_redirect' );
			break;

		case 'authorization-url-returns-to-screen':
			// Calypso's authorize page, not the site's webhook, decides where the
			// browser lands afterwards. It reads redirect_after_auth from the
			// authorize URL and, for a standard entry-point name in `from`, goes
			// straight there.
			$authorization_url = Connection::authorization_url( Connect_Page::return_url() );
			if ( is_wp_error( $authorization_url ) ) {
				throw new RuntimeException( "Step '$step': authorization_url() failed: " . $authorization_url->get_error_code() );
			}
			$query = array();
			wp_parse_str( (string) wp_parse_url( $authorization_url, PHP_URL_QUERY ), $query );
			if ( ! isset( $query['redirect_after_auth'] ) || Connect_Page::return_url() !== $query['redirect_after_auth'] ) {
				throw new RuntimeException( "Step '$step': redirect_after_auth should be the screen's return URL, got: " . $authorization_url );
			}
			if ( ! isset( $query['skip_pricing'] ) || '1' !== $query['skip_pricing'] ) {
				throw new RuntimeException( "Step '$step': skip_pricing=1 is missing: " . $authorization_url );
			}
			if ( ! isset( $query['from'] ) || Connection::OAUTH_ENTRY_POINT !== $query['from'] ) {
				throw new RuntimeException( "Step '$step': from should be " . Connection::OAUTH_ENTRY_POINT . ': ' . $authorization_url );
			}
			// The site's webhook, which WordPress.com calls, reads its own copy.
			$redirect_uri_query = array();
			wp_parse_str( (string) wp_parse_url( (string) ( $query['redirect_uri'] ?? '' ), PHP_URL_QUERY ), $redirect_uri_query );
			if ( ! isset( $redirect_uri_query['redirect'] ) || Connect_Page::return_url() !== $redirect_uri_query['redirect'] ) {
				throw new RuntimeException( "Step '$step': redirect_uri should carry the screen's return URL as redirect, got: " . $authorization_url );
			}
			break;

		case 'render-connected':
			// No answer from WordPress.com isn't a missing site: the screen stays as it is.
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', 'fail' );
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Your site is ready to migrate. Head over to WordPress.com to start and manage the migration. This site will stay online while it&#8217;s copied.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Keep this plugin active until the migration is done. We&#8217;ll email you when it&#8217;s finished.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'e2e@example.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://my.wordpress.com/sites"', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_contains( $html, 'value="' . Connect_Page::DISCONNECT_ACTION . '"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connected as e2e-tester', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Add Migration Key</a>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, (string) WPCOM_MIGRATION_E2E_BLOG_ID, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Connect to WordPress.com', $step );

			// The blog ID lives on the by-hand screen now.
			$manual_html = wpcom_migration_e2e_render_manual_page();
			wpcom_migration_e2e_expect_contains( $manual_html, (string) WPCOM_MIGRATION_E2E_BLOG_ID, $step );
			break;

		case 'continue-url-not-connected':
			// No connection, no signed request.
			if ( 'https://my.wordpress.com/sites' !== Connect_Page::continue_url() ) {
				throw new RuntimeException( "Step '$step': expected the default URL, got: " . Connect_Page::continue_url() );
			}
			wpcom_migration_e2e_expect_destination_requests( 0, $step );
			break;

		case 'render-connected-unmatched':
			// No site is waiting on WordPress.com: send the user to begin there.
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', '{"matched":false,"site_slug":null,"url":"https://my.wordpress.com/sites","ttl":3600}' );
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Your site is connected. To migrate it, set up your new site on WordPress.com first.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Start on WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://wordpress.com/move/"', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Connected as e2e-tester', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Add Migration Key</a>', $step );
			wpcom_migration_e2e_expect_primary_count( $html, 1, $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Your site is ready to migrate', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'Continue on WordPress.com', $step );
			// Kept briefly, whatever the answer's ttl, so setting up a site
			// shows soon.
			wpcom_migration_e2e_expect_stored_for( Continue_Url::UNMATCHED_TTL, $step );
			break;

		case 'render-connected-unmatched-asks-again':
			// A later request within the ttl keeps the answer; once it runs
			// out, it asks again, and sees the site the user has set up on
			// WordPress.com since.
			update_option( 'wpcom_migration_e2e_destination_response', '{"matched":true,"site_slug":"example.wordpress.com","url":"https://my.wordpress.com/sites/example.wordpress.com","ttl":3600}' );
			$before = (int) get_option( 'wpcom_migration_e2e_destination_requests', 0 );
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_connect_page(), 'set up your new site on WordPress.com first', $step );
			wpcom_migration_e2e_expect_destination_requests( $before, $step );

			wpcom_migration_e2e_expire_destination();
			wpcom_migration_e2e_reset_destination_memo();
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Your site is ready to migrate.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'href="https://my.wordpress.com/sites/example.wordpress.com"', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'https://wordpress.com/move/', $step );
			wpcom_migration_e2e_expect_destination_requests( $before + 1, $step );
			break;

		case 'render-connected-with-key-unmatched':
			// A stored key means a site is set up, whatever WordPress.com matched.
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', '{"matched":false,"site_slug":null,"url":"https://my.wordpress.com/sites","ttl":60}' );
			$html = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'Your site is ready to migrate.', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Continue on WordPress.com', $step );
			wpcom_migration_e2e_expect_contains( $html, 'Manage Migration Key</a>', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'set up your new site', $step );
			wpcom_migration_e2e_expect_not_contains( $html, 'https://wordpress.com/move/', $step );
			break;

		case 'continue-url-matched':
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', '{"matched":true,"site_slug":"example.wordpress.com","url":"https://my.wordpress.com/sites/example.wordpress.com","ttl":3600}' );
			$before = (int) get_option( 'wpcom_migration_e2e_destination_requests', 0 );
			$html   = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'href="https://my.wordpress.com/sites/example.wordpress.com"', $step );
			// One request asks once, however often the screen checks.
			wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_destination_requests( $before + 1, $step );

			$last = get_option( 'wpcom_migration_e2e_destination_last' );
			wpcom_migration_e2e_expect_contains( $last['url'], '?source_url=' . rawurlencode( home_url() ) . '&', $step );
			wpcom_migration_e2e_expect_contains( $last['url'], '&signature=', $step );
			// The start is off: a short wait, as before the start.
			if ( 2 !== $last['timeout'] || 0 !== $last['redirection'] ) {
				throw new RuntimeException( "Step '$step': expected a 2s timeout and no redirects: " . wp_json_encode( $last ) );
			}
			// The connected user asks.
			wpcom_migration_e2e_expect_contains( $last['url'], '&token=e2euserkey%3A1%3A1&', $step );
			// Kept for a minute, whatever the answer's ttl.
			wpcom_migration_e2e_expect_stored_for( Continue_Url::MATCHED_TTL, $step );
			break;

		case 'continue-url-cached':
			// A later page load within the ttl uses the stored answer.
			$before = (int) get_option( 'wpcom_migration_e2e_destination_requests', 0 );
			$html   = wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_contains( $html, 'href="https://my.wordpress.com/sites/example.wordpress.com"', $step );
			wpcom_migration_e2e_expect_destination_requests( $before, $step );

			// forget() makes the next load ask again.
			Continue_Url::forget();
			wpcom_migration_e2e_render_connect_page();
			wpcom_migration_e2e_expect_destination_requests( $before + 1, $step );
			break;

		case 'continue-url-skipped-certificate-checks':
			// Where the connection skips certificate checks, the request
			// follows it, and a WordPress.com URL still leads the button.
			Continue_Url::forget();
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 1 );
			$url = Connect_Page::continue_url();
			Jetpack_Options::update_option( 'fallback_no_verify_ssl_certs', 0 );
			if ( 'https://my.wordpress.com/sites/example.wordpress.com' !== $url ) {
				throw new RuntimeException( "Step '$step': a WordPress.com URL should be used, got: " . $url );
			}
			$last = get_option( 'wpcom_migration_e2e_destination_last' );
			if ( false !== $last['sslverify'] ) {
				throw new RuntimeException( "Step '$step': the request should follow the connection's setting: " . wp_json_encode( $last ) );
			}
			Continue_Url::forget();
			break;

		case 'continue-url-not-wordpress-com':
			// A URL that isn't WordPress.com over https counts as no answer:
			// the default link, no redirect, and no start over.
			foreach ( array( 'https://evil.example/sites/x', 'http://wordpress.com/sites/x', 'https://wordpress.com.evil.example/', 'https://user@wordpress.com/' ) as $url ) {
				Continue_Url::forget();
				update_option( 'wpcom_migration_e2e_destination_response', '{"matched":true,"url":' . wp_json_encode( $url ) . '}' );
				if ( null !== Continue_Url::destination() || Continue_Url::is_unmatched() ) {
					throw new RuntimeException( "Step '$step': $url should count as no answer." );
				}
				if ( 'https://my.wordpress.com/sites' !== Connect_Page::continue_url() ) {
					throw new RuntimeException( "Step '$step': $url should leave the default link, got: " . Connect_Page::continue_url() );
				}
			}
			// Nor is a stored one used.
			set_transient( Continue_Url::transient(), array( 'destination' => 'https://evil.example/' ), MINUTE_IN_SECONDS );
			wpcom_migration_e2e_reset_destination_memo();
			if ( null !== Continue_Url::destination() ) {
				throw new RuntimeException( "Step '$step': a stored URL off WordPress.com should be ignored." );
			}
			Continue_Url::forget();
			break;

		case 'continue-url-failure-falls-back':
			// A failed fetch leaves the default link, and is kept a little
			// longer, so a WordPress.com that can't answer doesn't hold up
			// every load.
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', 'fail' );
			$before = (int) get_option( 'wpcom_migration_e2e_destination_requests', 0 );
			if ( 'https://my.wordpress.com/sites' !== Connect_Page::continue_url() ) {
				throw new RuntimeException( "Step '$step': a failed fetch should leave the default URL, got: " . Connect_Page::continue_url() );
			}
			if ( Continue_Url::is_unmatched() ) {
				throw new RuntimeException( "Step '$step': a failed fetch is not an answer of no match." );
			}
			wpcom_migration_e2e_expect_destination_requests( $before + 1, $step );
			// The start is off: kept five minutes, as before the start.
			wpcom_migration_e2e_expect_stored_for( 5 * MINUTE_IN_SECONDS, $step );
			break;

		case 'continue-url-failure-recovers':
			// Within its ttl the failure is reused; once it runs out, the
			// next load asks again and the button leads to the site.
			update_option( 'wpcom_migration_e2e_destination_response', '{"matched":true,"site_slug":"example.wordpress.com","url":"https://my.wordpress.com/sites/example.wordpress.com","ttl":3600}' );
			$before = (int) get_option( 'wpcom_migration_e2e_destination_requests', 0 );
			if ( 'https://my.wordpress.com/sites' !== Connect_Page::continue_url() || Continue_Url::is_unmatched() ) {
				throw new RuntimeException( "Step '$step': the stored failure should be reused, got: " . Connect_Page::continue_url() );
			}
			wpcom_migration_e2e_expect_destination_requests( $before, $step );

			wpcom_migration_e2e_expire_destination();
			wpcom_migration_e2e_reset_destination_memo();
			if ( 'https://my.wordpress.com/sites/example.wordpress.com' !== Connect_Page::continue_url() ) {
				throw new RuntimeException( "Step '$step': the load after the failure ran out should ask again, got: " . Connect_Page::continue_url() );
			}
			wpcom_migration_e2e_expect_destination_requests( $before + 1, $step );
			break;

		case 'continue-url-authorized-forgets':
			// Every connect fires jetpack_user_authorized: the normal one, where
			// WordPress.com calls remote_authorize, and the webhook fallback.
			// It deletes the user's stored answer.
			set_transient( Continue_Url::transient(), array( 'destination' => null ), MINUTE_IN_SECONDS );
			do_action( 'jetpack_user_authorized' );
			if ( false !== get_transient( Continue_Url::transient() ) ) {
				throw new RuntimeException( "Step '$step': authorizing should delete the stored answer." );
			}
			break;

		case 'continue-url-site-only':
			// Only the site is connected: nothing asks, since the screen links
			// to WordPress.com only for a connected user.
			Continue_Url::forget();
			delete_option( 'wpcom_migration_e2e_destination_last' );
			$user_tokens = Jetpack_Options::get_option( 'user_tokens' );
			Jetpack_Options::delete_option( 'user_tokens' );
			if ( Connection::is_user_connected() || ! Connection::is_site_connected() ) {
				throw new RuntimeException( "Step '$step': expected site-connected and not user-connected." );
			}
			$url = Connect_Page::continue_url();
			Jetpack_Options::update_option( 'user_tokens', $user_tokens );
			if ( 'https://my.wordpress.com/sites' !== $url || false !== get_option( 'wpcom_migration_e2e_destination_last' ) ) {
				throw new RuntimeException( "Step '$step': expected the default link and no request, got: " . $url );
			}
			break;

		case 'return-unmatched':
			// No match: the screen renders as usual.
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', '{"matched":false,"site_slug":null,"url":"https://my.wordpress.com/sites","ttl":60}' );
			wpcom_migration_e2e_return(); // Returns: no redirect.
			if ( false !== get_option( 'wpcom_migration_e2e_last_redirect' ) ) {
				throw new RuntimeException( "Step '$step': an unmatched answer must not redirect, got: " . get_option( 'wpcom_migration_e2e_last_redirect' ) );
			}
			wpcom_migration_e2e_expect_destination_requests( 1, $step );
			if ( 'https://example.test/' !== Continue_Url::filter( 'https://example.test/' ) ) {
				throw new RuntimeException( "Step '$step': without a match the filter should pass the URL through." );
			}
			if ( ! in_array( Connect_Page::CONNECTED_QUERY_ARG, wp_removable_query_args(), true ) ) {
				throw new RuntimeException( "Step '$step': the return marker should be removed from the address bar." );
			}
			break;

		case 'return-not-user-connected':
			// Only the site is connected, as after a failed authorization: stay
			// on the screen, which offers to connect again.
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', '{"matched":true,"site_slug":"example.wordpress.com","url":"https://my.wordpress.com/sites/example.wordpress.com","ttl":3600}' );
			$user_tokens = Jetpack_Options::get_option( 'user_tokens' );
			Jetpack_Options::delete_option( 'user_tokens' );
			wpcom_migration_e2e_return(); // Returns: no redirect.
			Jetpack_Options::update_option( 'user_tokens', $user_tokens );
			if ( false !== get_option( 'wpcom_migration_e2e_last_redirect' ) ) {
				throw new RuntimeException( "Step '$step': a user who is not connected must not be redirected." );
			}
			wpcom_migration_e2e_expect_destination_requests( 0, $step );
			break;

		case 'return-matched':
			Continue_Url::forget();
			update_option( 'wpcom_migration_e2e_destination_response', '{"matched":true,"site_slug":"example.wordpress.com","url":"https://my.wordpress.com/sites/example.wordpress.com","ttl":3600}' );
			wpcom_migration_e2e_return(); // Redirects and exits.
			throw new RuntimeException( "Step '$step': a matched answer should redirect." );

		case 'assert-return-matched':
			$location = get_option( 'wpcom_migration_e2e_last_redirect' );
			if ( 'https://my.wordpress.com/sites/example.wordpress.com' !== $location ) {
				throw new RuntimeException( "Step '$step': expected a redirect to the destination, got: " . var_export( $location, true ) );
			}
			wpcom_migration_e2e_expect_destination_requests( 1, $step );
			delete_option( 'wpcom_migration_e2e_last_redirect' );
			delete_option( 'wpcom_migration_e2e_destination_response' );
			break;

		default:
			throw new RuntimeException( 'Unknown connection step: ' . $step );
	}
}

/**
 * Dispatches a REST request signed the way WordPress.com signs them, through
 * the package's real verifier.
 *
 * Fills $_GET and $_SERVER as the signed request would arrive, signs with
 * the package's own Jetpack_Signature, clears the current user so
 * determine_current_user runs Rest_Authentication (nonce, timestamp, token,
 * signature), then dispatches in-process. Only the HTTP hop is skipped.
 *
 * @param string $route        REST route, e.g. /wpcom-migration/v1/reprint/install-public-key.
 * @param string $access_token "key.secret" for a blog token, "key.secret.user_id" for a user token.
 * @param int    $user_id      0 for a blog token.
 * @param array  $params       REST parameters.
 * @return WP_REST_Response
 * @throws RuntimeException When signing fails.
 */
function wpcom_migration_e2e_signed_rest_request( $route, $access_token, $user_id, array $params = array() ) {
	$token_parts = explode( '.', $access_token );
	$token_key   = $token_parts[0];

	$_GET = array(
		'_for'      => 'jetpack',
		'token'     => $token_key . ':1:' . (int) $user_id,
		'timestamp' => (string) time(),
		'nonce'     => substr( md5( uniqid( '', true ) ), 0, 10 ),
		'body-hash' => '',
	);

	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['HTTP_HOST']      = 'e2e.example';
	$_SERVER['SERVER_PORT']    = '80';
	$_SERVER['REQUEST_URI']    = '/wp-json' . $route . '?' . http_build_query( $_GET );

	$signature = ( new Jetpack_Signature( $token_parts[0] . '.' . $token_parts[1], 0 ) )->sign_current_request( array( 'body' => null ) );
	if ( is_wp_error( $signature ) || ! $signature ) {
		throw new RuntimeException( 'Could not sign the request: ' . ( is_wp_error( $signature ) ? $signature->get_error_message() : 'empty signature' ) );
	}
	$_GET['signature'] = $signature;
	$_REQUEST          = $_GET;

	// Force determine_current_user to run again, now that the request is signed.
	$GLOBALS['current_user'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Deliberate: re-run authentication.
	Rest_Authentication::init()->reset_saved_auth_state();
	wp_get_current_user();

	$request = new WP_REST_Request( 'POST', $route );
	foreach ( $params as $name => $value ) {
		$request->set_param( $name, $value );
	}
	return rest_do_request( $request );
}

/**
 * A fresh one-line public key, as WordPress.com would send.
 *
 * @return string
 */
function wpcom_migration_e2e_public_key() {
	list( , $public_key ) = \WordPress\Reprint\Server\PublicKeyClient::generate_keypair();
	return $public_key;
}

/**
 * Fails unless the REST response has the given status.
 *
 * @param WP_REST_Response $response Response from rest_do_request().
 * @param int              $expected Expected status.
 * @param string           $step     Step name, for the message.
 * @throws RuntimeException When the status differs.
 */
function wpcom_migration_e2e_expect_rest_status( $response, $expected, $step ) {
	if ( $expected !== $response->get_status() ) {
		throw new RuntimeException( sprintf( "Step '%s': expected HTTP %d, got %d: %s", $step, $expected, $response->get_status(), wp_json_encode( $response->get_data() ) ) );
	}
}

/**
 * Fails unless the destination endpoint has been asked this many times.
 *
 * @param int    $expected Expected request count.
 * @param string $step     Step name, for the message.
 * @throws RuntimeException When the count differs.
 */
function wpcom_migration_e2e_expect_destination_requests( $expected, $step ) {
	$count = (int) get_option( 'wpcom_migration_e2e_destination_requests', 0 );
	if ( $expected !== $count ) {
		throw new RuntimeException( "Step '$step': expected $expected destination request(s), got $count." );
	}
}

/**
 * Throws unless the current user's destination is stored to run out in
 * $ttl seconds, give or take a few for the step's own time.
 *
 * @param int    $ttl  Expected seconds.
 * @param string $step Step name.
 * @throws RuntimeException When it isn't.
 */
function wpcom_migration_e2e_expect_stored_for( $ttl, $step ) {
	$left = (int) get_option( '_transient_timeout_' . Continue_Url::transient() ) - time();
	if ( false === get_transient( Continue_Url::transient() ) || $left > $ttl || $left < $ttl - 5 ) {
		throw new RuntimeException( "Step '$step': the destination should be stored for {$ttl}s, has {$left}s: " . wp_json_encode( get_transient( Continue_Url::transient() ) ) );
	}
}

/**
 * Runs out the current user's stored destination, as time passing would.
 */
function wpcom_migration_e2e_expire_destination() {
	update_option( '_transient_timeout_' . Continue_Url::transient(), time() - 1, false );
}

/**
 * Drops this request's destination, as a new page load would, and keeps the
 * stored one.
 */
function wpcom_migration_e2e_reset_destination_memo() {
	$memo = new ReflectionProperty( Continue_Url::class, 'destination' );
	$memo->setAccessible( true );
	$memo->setValue( null, false );
}

/**
 * Lands on the screen the way WordPress.com sends the user back after
 * authorizing, and runs the return handler. A redirect lands in an option for
 * the next step, and the handler exits. Resets the destination request count
 * and the last redirect first.
 */
function wpcom_migration_e2e_return() {
	delete_option( 'wpcom_migration_e2e_last_redirect' );
	update_option( 'wpcom_migration_e2e_destination_requests', 0 );

	$_GET     = array(
		'page'                            => Settings_Page::PAGE_SLUG,
		Connect_Page::CONNECTED_QUERY_ARG => '1',
	);
	$_REQUEST = $_GET;

	$_SERVER['REQUEST_METHOD'] = 'GET';

	add_filter(
		'wp_redirect',
		function ( $location ) {
			update_option( 'wpcom_migration_e2e_last_redirect', $location );
			return $location;
		}
	);
	( new Connect_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' ) )->handle_return();
}

/**
 * Runs the handler for Calypso's retry URL, keeping where it redirected in an
 * option for the next step. The handler exits.
 */
function wpcom_migration_e2e_calypso_retry() {
	$_GET     = array(
		'page'                           => 'jetpack',
		'connect_url_redirect'           => 'true',
		'jetpack_connect_login_redirect' => 'true',
		'from'                           => '[unknown]',
		'redirect_after_auth'            => Connect_Page::page_url(),
	);
	$_REQUEST = $_GET;

	$_SERVER['REQUEST_METHOD'] = 'GET';

	add_filter(
		'wp_redirect',
		function ( $location ) {
			update_option( 'wpcom_migration_e2e_last_redirect', $location );
			return $location;
		}
	);
	( new Connect_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' ) )->handle_calypso_retry();
}

/**
 * Posts the disconnect form and returns where the handler redirects.
 * WordPress.com is unreachable, so the deregister call is skipped.
 *
 * @return string|null
 * @throws RuntimeException When the handler fails other than by redirecting.
 */
function wpcom_migration_e2e_disconnect() {
	$location = null;
	$filter   = static function ( $url ) use ( &$location ) {
		$location = $url;
		throw new RuntimeException( 'disconnect redirect' );
	};
	add_filter( 'jetpack_connection_disconnect_site_wpcom', '__return_false' );
	add_filter( 'wp_redirect', $filter );
	wpcom_migration_e2e_post( Connect_Page::DISCONNECT_ACTION, array() );
	try {
		( new Connect_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' ) )->handle_disconnect();
	} catch ( RuntimeException $exception ) {
		if ( 'disconnect redirect' !== $exception->getMessage() ) {
			throw $exception;
		}
	} finally {
		remove_filter( 'wp_redirect', $filter );
		remove_filter( 'jetpack_connection_disconnect_site_wpcom', '__return_false' );
	}

	return $location;
}

/**
 * Renders the Reprint migration screen with the connection section, as the
 * bootstraps wire it.
 *
 * @return string
 */
function wpcom_migration_e2e_render_connect_page() {
	$plugin_file = WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php';
	$page        = new Settings_Page( $plugin_file );
	$page->set_connection_section( new Connect_Page( $plugin_file ) );

	ob_start();
	$page->render_page();
	return ob_get_clean();
}

/**
 * Renders the by-hand screen and returns the markup.
 *
 * @return string
 */
function wpcom_migration_e2e_render_manual_page() {
	$page = new Manual_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' );

	ob_start();
	$page->render_page();
	return ob_get_clean();
}

// screen-steps.php defines the helpers below too. One blueprint loads one
// file, so they never meet; the guards cover a future combined load.
if ( ! function_exists( 'wpcom_migration_e2e_post' ) ) {
	/**
	 * Fills in a nonce-bearing POST request for an admin-post action.
	 *
	 * @param string $action The admin-post action.
	 * @param array  $fields Extra form fields.
	 */
	function wpcom_migration_e2e_post( $action, array $fields ) {
		$_POST    = array_merge(
			array(
				'action'   => $action,
				'_wpnonce' => wp_create_nonce( $action ),
			),
			$fields
		);
		$_REQUEST = $_POST;

		$_SERVER['REQUEST_METHOD'] = 'POST';
	}
}

if ( ! function_exists( 'wpcom_migration_e2e_expect_contains' ) ) {
	/**
	 * Fails unless the markup contains a needle.
	 *
	 * @param string $html   Rendered markup.
	 * @param string $needle Text expected to appear.
	 * @param string $step   Step name, for the message.
	 * @throws RuntimeException When the needle is absent.
	 */
	function wpcom_migration_e2e_expect_contains( $html, $needle, $step ) {
		if ( false === strpos( $html, $needle ) ) {
			throw new RuntimeException( "Step '$step': expected to find '$needle' in: " . substr( $html, 0, 400 ) );
		}
	}
}

if ( ! function_exists( 'wpcom_migration_e2e_expect_not_contains' ) ) {
	/**
	 * Fails unless the markup does not contain a needle.
	 *
	 * @param string $html   Rendered markup.
	 * @param string $needle Text expected to be absent.
	 * @param string $step   Step name, for the message.
	 * @throws RuntimeException When the needle is present.
	 */
	function wpcom_migration_e2e_expect_not_contains( $html, $needle, $step ) {
		if ( false !== strpos( $html, $needle ) ) {
			throw new RuntimeException( "Step '$step': expected not to find '$needle' in: " . substr( $html, 0, 400 ) );
		}
	}
}

if ( ! function_exists( 'wpcom_migration_e2e_expect_primary_count' ) ) {
	/**
	 * Fails unless the markup holds exactly the expected number of primary
	 * buttons. The screen's primary is the branded button, not wp-admin's.
	 *
	 * @param string $html     Rendered markup.
	 * @param int    $expected Expected count of class="wpcom-migration-button".
	 * @param string $step     Name of the step, for the error message.
	 * @throws RuntimeException When the count differs.
	 */
	function wpcom_migration_e2e_expect_primary_count( $html, $expected, $step ) {
		$count = substr_count( $html, 'class="wpcom-migration-button"' );
		if ( $expected !== $count ) {
			throw new RuntimeException( "Step '$step': expected $expected primary button(s), found $count." );
		}
	}
}
