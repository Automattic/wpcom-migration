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
 * Loads the registration @wordpress/build generates into build/, and, where
 * is_active() says so, enqueues the script that draws the screen, with the
 * status route's answer preloaded.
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
	 * Loads the generated registration, in a plugin built with it. Runs as
	 * the plugin loads, so its wp_default_scripts callback registers the
	 * script along with WordPress's own; if something already set up the
	 * scripts, registers it now.
	 */
	public static function init() {
		$build = dirname( __DIR__ ) . '/build/build.php';
		if ( ! file_exists( $build ) ) {
			return;
		}

		require_once $build;

		if ( did_action( 'wp_default_scripts' ) && function_exists( self::REGISTER_FUNCTION ) ) {
			call_user_func( self::REGISTER_FUNCTION, wp_scripts() );
		}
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
	 * Whether the script is registered, and so is every script it needs.
	 * WordPress prints no script with a dependency it doesn't have: before
	 * 6.6, which registers react-jsx-runtime, the screen would stay as the
	 * server drew it, so the server keeps drawing it alone.
	 *
	 * @return bool
	 */
	public static function can_load() {
		$script = wp_scripts()->query( self::SCRIPT_HANDLE, 'registered' );
		if ( ! $script ) {
			return false;
		}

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
			sprintf( 'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( %s ) );', wp_json_encode( $preload ) ),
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
