<?php
/**
 * Starts the migration from the screen's script, without a page load.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\Jetpack\Connection\Rest_Authentication;
use Automattic\WPCOM_Migration\Reprint\REST_Controller;
use WP_REST_Response;
use WP_REST_Server;

/**
 * POST wpcom-migration/v1/migration/start: the Migrate button's form handler
 * as a REST route, for the screen drawn in the browser. What it does is the
 * form handler's: Migration_Start::attempt() does the work, and the route
 * answers with the result instead of redirecting. Who may call it matches
 * the form handler too: someone who may migrate the site, in a browser
 * logged in to this site, with the REST nonce. See permission_check().
 */
class Migration_Start_Route {

	/**
	 * Registers the route's registration.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the route while the start is switched on, as the status
	 * route is.
	 */
	public static function register_routes() {
		if ( ! Migration_Start::is_enabled() ) {
			return;
		}

		register_rest_route(
			'wpcom-migration/v1',
			'/migration/start',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'rest_start' ),
					'permission_callback' => array( __CLASS__, 'permission_check' ),
				),
			)
		);
	}

	/**
	 * Whether the request may start the migration: someone who may migrate
	 * the site, with the REST nonce (REST_Controller::permission_check()),
	 * whom this site's logged-in cookie authenticated. The screen is the
	 * only caller. Any other way in is refused: an application password,
	 * a request WordPress.com signed, or anything else that sets the user
	 * without the cookie, such as a plugin's Basic or token authentication.
	 *
	 * The cookie check reads the cookie itself, as core does to log the
	 * user in, and asks that it names the current user. The nonce, which
	 * REST_Controller::permission_check() verified for a request that was
	 * neither signed nor sent an application password, is the current
	 * user's: together they are core's cookie authentication, as the form
	 * handler's check_admin_referer() relies on.
	 *
	 * @return bool
	 */
	public static function permission_check() {
		if ( ! ( new REST_Controller() )->permission_check() ) {
			return false;
		}

		if ( Rest_Authentication::is_signed_with_user_token() || Rest_Authentication::is_signed_with_blog_token() ) {
			return false;
		}

		if ( null !== rest_get_authenticated_app_password() ) {
			return false;
		}

		$user_id = get_current_user_id();
		return 0 !== $user_id && wp_validate_auth_cookie( '', 'logged_in' ) === $user_id;
	}

	/**
	 * Starts the migration and answers, with a 200 whatever the result:
	 *
	 * - result: started, not_connected, not_offered, already_starting
	 *   (another start from this site is under way: trying again shortly
	 *   may help), failed (trying again may help) or refused, as
	 *   Migration_Start::attempt() gives it.
	 * - code: WordPress.com's error code for a failure, else ''.
	 * - message: the notice the form handler's redirect shows, as plain
	 *   text, never WordPress.com's message. Text, not markup: whatever
	 *   shows it escapes it.
	 * - status: what the status route answers now, so the screen needs no
	 *   second request to show what the start changed.
	 *
	 * Nothing in it is a credential: WordPress.com installs the export key
	 * afterwards, through its own route.
	 *
	 * @return WP_REST_Response
	 */
	public static function rest_start() {
		$outcome = Migration_Start::attempt();
		$notice  = Migration_Start::notice( $outcome['result'], $outcome['code'] );

		return new WP_REST_Response(
			array(
				'result'  => $outcome['result'],
				'code'    => $outcome['code'],
				'message' => null === $notice ? '' : self::plain_text( $notice['message'] ),
				'status'  => Migration_Status::rest_status()->get_data(),
			)
		);
	}

	/**
	 * Escaped HTML as the text it shows, on one line.
	 *
	 * @param string $html Escaped HTML.
	 * @return string
	 */
	private static function plain_text( $html ) {
		return html_entity_decode( wp_strip_all_tags( $html, true ), ENT_QUOTES, 'UTF-8' );
	}
}
