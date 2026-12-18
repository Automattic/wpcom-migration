<?php
/**
 * REST route the screen's script starts the migration through.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\Jetpack\Connection\Rest_Authentication;
use Automattic\WPCOM_Migration\Reprint\REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * POST wpcom-migration/v1/migration/start: the Migrate form handler as a REST
 * route. Both run Migration_Start::attempt() and allow the same callers; the
 * route returns the result instead of redirecting.
 */
class Migration_Start_Route {

	/**
	 * Hooks the route's registration.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers the route while the start is on.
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
					'args'                => array(
						Migration_Start::KIND_FIELD => array(
							'type'    => 'string',
							'enum'    => array( 'start', 'retry' ),
							'default' => 'start',
						),
					),
				),
			)
		);
	}

	/**
	 * Allows only a user who may migrate, authenticated by the logged-in
	 * cookie and sending the REST nonce, as the form handler requires.
	 *
	 * The status route uses it too. The screen is the only caller of either,
	 * so signed WordPress.com requests, application passwords and any other
	 * auth that sets the user without the cookie are refused. The cookie must
	 * name the current user; with the nonce, that is core's cookie
	 * authentication.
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
	 * Starts the migration. Always answers 200, with:
	 *
	 * - result: as Migration_Start::attempt() returns it.
	 * - code: WordPress.com's error code for a failure, else ''.
	 * - message: the form handler's notice as plain text, never
	 *   WordPress.com's own message.
	 * - type: the notice's type: success, info, warning or error, or '' for
	 *   none.
	 * - actions: [ { label, url } ], the links the plain text loses, such as
	 *   the migration key's.
	 * - status: the status route's current answer, saving a second request.
	 *
	 * No credentials: WordPress.com installs the export key separately.
	 *
	 * @param WP_REST_Request $request The request: kind is start or retry.
	 * @return WP_REST_Response
	 */
	public static function rest_start( WP_REST_Request $request ) {
		$outcome = Migration_Start::attempt( (string) $request->get_param( Migration_Start::KIND_FIELD ) );
		$notice  = Migration_Start::notice( $outcome['result'], $outcome['code'] );

		return new WP_REST_Response(
			array(
				'result'  => $outcome['result'],
				'code'    => $outcome['code'],
				'message' => null === $notice ? '' : self::plain_text( $notice['message'] ),
				'type'    => null === $notice ? '' : $notice['type'],
				'actions' => null === $notice ? array() : $notice['actions'],
				'status'  => Migration_Status::rest_status()->get_data(),
			)
		);
	}

	/**
	 * Converts escaped HTML to one line of plain text. Links keep their
	 * words; an external link's new-tab marker goes.
	 *
	 * @param string $html Escaped HTML.
	 * @return string
	 */
	private static function plain_text( $html ) {
		$html = preg_replace( '#<span class="(?:wpcom-migration-external-link__icon|screen-reader-text)"[^>]*>.*?</span>#s', '', $html );
		return html_entity_decode( wp_strip_all_tags( $html, true ), ENT_QUOTES, 'UTF-8' );
	}
}
