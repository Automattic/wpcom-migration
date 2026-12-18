<?php
/**
 * The migration screen drawn in the browser by the script built from client/.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\WPCOM_Migration\Reprint\Access;

/**
 * Registers and enqueues the screen's script, with the status route's answer
 * preloaded, while the start is available. The wpcom_migration_async_screen
 * filter, on by default, can turn it off.
 *
 * The server still renders the screen inside the script's container, so
 * anyone whose browser can't run the script keeps a working screen.
 */
class Migration_Screen {

	/**
	 * Handle wp-build gives the script: wpPlugin.handlePrefix plus the
	 * package's directory name.
	 *
	 * @var string
	 */
	const SCRIPT_HANDLE = 'wpcom-migration-migration-screen';

	/**
	 * Id of the element the script draws into. Mirrored in mount.tsx.
	 *
	 * @var string
	 */
	const CONTAINER_ID = 'wpcom-migration-screen';

	/**
	 * The status route's apiFetch path, the preload's key. Mirrored in status.ts.
	 *
	 * @var string
	 */
	const STATUS_PATH = '/wpcom-migration/v1/migration/status';

	/**
	 * Function the generated build/scripts.php registers the scripts with:
	 * wpPlugin.name plus _register_package_scripts.
	 *
	 * @var string
	 */
	const REGISTER_FUNCTION = 'wpcom_migration_register_package_scripts';

	/**
	 * Loads the generated registration and registers the script, when the
	 * start is on and the build exists.
	 *
	 * Lazy rather than at plugin load: the start's filter may be added later
	 * by a theme or another plugin, and other requests shouldn't pay for it.
	 *
	 * @return bool Whether the script is registered.
	 */
	private static function register() {
		if ( ! Migration_Start::is_enabled() ) {
			return false;
		}

		$build = dirname( __DIR__ ) . '/build/build.php';
		if ( ! file_exists( $build ) ) {
			return false;
		}

		// The generated file hooks wp_default_scripts, which has usually run
		// by now, so register the script directly too.
		require_once $build;

		$scripts = wp_scripts();
		if ( ! $scripts->query( self::SCRIPT_HANDLE, 'registered' ) && function_exists( self::REGISTER_FUNCTION ) ) {
			call_user_func( self::REGISTER_FUNCTION, $scripts );
		}

		return (bool) $scripts->query( self::SCRIPT_HANDLE, 'registered' );
	}

	/**
	 * Whether the script draws the screen: the start is available, the filter
	 * hasn't turned it off, WordPress can load the script, and the user may
	 * migrate and is connected. Unconnected users get the server's screen,
	 * which has the connect screens.
	 *
	 * @return bool
	 */
	public static function is_active() {
		if ( ! Migration_Start::is_available() || ! Access::can_migrate() || ! Connection::is_user_connected() ) {
			return false;
		}

		/**
		 * Filters whether the browser draws the migration screen while the
		 * start is on. Return false to keep the server's screen. Where the
		 * script can't load, the server draws it.
		 *
		 * @param bool $active Default true.
		 */
		if ( ! apply_filters( 'wpcom_migration_async_screen', true ) || ! self::can_load() ) {
			return false;
		}

		// The screen needs the status anyway, and it may say WordPress.com's
		// start is switched off: the server then draws the screen.
		Migration_Status::current();
		return Migration_Start::is_offered_by_wpcom();
	}

	/**
	 * Whether the script and all its dependencies are registered. WordPress
	 * won't print a script with a missing dependency.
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
	 * Enqueues the script, its translations and styles, and preloads the
	 * status route's answer so the first render needs no request.
	 *
	 * The preload comes from the route callback, not rest_preload_api_request():
	 * the route checks the REST nonce, which a page load doesn't carry.
	 * is_active() already limits this to users the route would answer.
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
			// Escape < > & and slashes so WordPress.com's message can't
			// close the script tag or read as markup.
			sprintf( 'wp.apiFetch.use( wp.apiFetch.createPreloadingMiddleware( %s ) );', wp_json_encode( $preload, JSON_HEX_TAG | JSON_HEX_AMP ) ),
			'after'
		);
	}

	/**
	 * Opens the script's container, which wraps the server-rendered screen.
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
