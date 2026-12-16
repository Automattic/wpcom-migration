<?php
/**
 * The migration screen drawn in the browser, by the script built from
 * client/, behind a filter.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\WPCOM_Migration\Reprint\Access;

/**
 * Loads the registration @wordpress/build generates into build/ when the
 * screen may use it, and, where is_active() says so, enqueues the script
 * that draws the screen, with the status route's answer preloaded.
 *
 * The server still renders the screen, inside the container the script
 * draws into: the script replaces it once it has the status, and anyone
 * without JavaScript, or whose browser can't run the script, keeps it.
 */
class Migration_Screen {

	/**
	 * Script handle wp-build gives the migration-screen package:
	 * wpPlugin.handlePrefix, then the package's directory name.
	 *
	 * @var string
	 */
	const SCRIPT_HANDLE = 'wpcom-migration-migration-screen';

	/**
	 * Id of the element the script draws into. The script has its own copy.
	 *
	 * @var string
	 */
	const CONTAINER_ID = 'wpcom-migration-screen';

	/**
	 * The status route, as apiFetch asks it. The script has its own copy.
	 *
	 * @var string
	 */
	const STATUS_PATH = '/wpcom-migration/v1/migration/status';

	/**
	 * The function the generated build/scripts.php registers the scripts
	 * with: wpPlugin.name, then register_package_scripts.
	 *
	 * @var string
	 */
	const REGISTER_FUNCTION = 'wpcom_migration_register_package_scripts';

	/**
	 * The oldest WordPress the generated registration runs on: the first to
	 * register react-jsx-runtime, which the script needs. Older ones never
	 * load the generated code, which calls APIs they may not have.
	 *
	 * @var string
	 */
	const MIN_WP_VERSION = '6.6';

	/**
	 * Loads the generated registration and registers the script, once, when
	 * the screen may use it: in a plugin built with it, on WordPress
	 * MIN_WP_VERSION or newer, with the start switched on. Not as the plugin
	 * loads: then every request would run it, on any WordPress, and the
	 * start's filter may not be added yet; a theme or a later plugin adds
	 * it. By the time the screen asks, they have.
	 *
	 * @return bool Whether the script is registered.
	 */
	private static function register() {
		if ( ! Migration_Start::is_enabled() || ! self::is_wp_supported() ) {
			return false;
		}

		$build = dirname( __DIR__ ) . '/build/build.php';
		if ( ! file_exists( $build ) ) {
			return false;
		}

		// Adds the generated wp_default_scripts callback, which registers
		// the script when the scripts are set up. They usually are by now,
		// so this registers it itself.
		require_once $build;

		$scripts = wp_scripts();
		if ( ! $scripts->query( self::SCRIPT_HANDLE, 'registered' ) && function_exists( self::REGISTER_FUNCTION ) ) {
			call_user_func( self::REGISTER_FUNCTION, $scripts );
		}

		return (bool) $scripts->query( self::SCRIPT_HANDLE, 'registered' );
	}

	/**
	 * Whether this WordPress is MIN_WP_VERSION or newer.
	 * is_wp_version_compatible() came in 5.2, long before it.
	 *
	 * @return bool
	 */
	private static function is_wp_supported() {
		return function_exists( 'is_wp_version_compatible' ) && is_wp_version_compatible( self::MIN_WP_VERSION );
	}

	/**
	 * Whether the script draws the screen: the start is switched on, the
	 * wpcom_migration_async_screen filter turns the script on, WordPress can
	 * load it, and the current user may migrate the site and is connected.
	 * Anyone else gets the server's refusal, and no status. Until the script
	 * draws the screens for connecting, a user who isn't connected keeps the
	 * server's.
	 *
	 * @return bool
	 */
	public static function is_active() {
		if ( ! Migration_Start::is_enabled() || ! Access::can_migrate() || ! Connection::is_user_connected() ) {
			return false;
		}

		/**
		 * Filters whether the migration screen is drawn in the browser, by
		 * the script built from client/, while the start is switched on.
		 * Without the script, or where WordPress can't load it, the server
		 * draws the screen as before.
		 *
		 * @param bool $active Default false.
		 */
		return (bool) apply_filters( 'wpcom_migration_async_screen', false ) && self::can_load();
	}

	/**
	 * Whether the script is registered, which register() sees to, and so is
	 * every script it needs. WordPress prints no script with a dependency it
	 * doesn't have, and the screen would stay as the server drew it, so the
	 * server keeps drawing it alone.
	 *
	 * @return bool
	 */
	public static function can_load() {
		if ( ! self::register() ) {
			return false;
		}

		$script = wp_scripts()->query( self::SCRIPT_HANDLE, 'registered' );

		foreach ( $script->deps as $dependency ) {
			if ( ! wp_script_is( $dependency, 'registered' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Enqueues the script, its translations, the components' styles, and
	 * the status route's answer as an apiFetch preload, so the script draws
	 * the screen without a request.
	 *
	 * The answer is the route's own, from its callback. Not through
	 * rest_preload_api_request(): the route asks for the REST nonce on the
	 * request, which a page load doesn't carry. is_active() lets only
	 * whoever the route answers have it; see Access.
	 */
	public static function enqueue() {
		wp_enqueue_script( self::SCRIPT_HANDLE );
		// The generated registration asks for the default text domain.
		wp_set_script_translations( self::SCRIPT_HANDLE, 'wpcom-migration' );
		wp_enqueue_style( 'wp-components' );

		$preload = array(
			self::STATUS_PATH => array(
				'body'    => Migration_Status::rest_status()->get_data(),
				'headers' => array(),
			),
		);
		wp_add_inline_script(
			'wp-api-fetch',
			// < > and & as \u escapes, and slashes escaped: nothing in
			// WordPress.com's message can close the script tag, open a
			// comment or read as markup.
			sprintf( 'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( %s ) );', wp_json_encode( $preload, JSON_HEX_TAG | JSON_HEX_AMP ) ),
			'after'
		);
	}

	/**
	 * Opens the element the script draws into. The server-rendered screen
	 * goes inside, until the script replaces it.
	 */
	public static function open_container() {
		echo '<div id="' . esc_attr( self::CONTAINER_ID ) . '">';
	}

	/**
	 * Closes the element open_container() opened.
	 */
	public static function close_container() {
		echo '</div>';
	}
}
