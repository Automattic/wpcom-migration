<?php
/**
 * Starts the migration from the screen's script, without a page load.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\WPCOM_Migration\Reprint\REST_Controller;
use WP_REST_Response;
use WP_REST_Server;

/**
 * POST wpcom-migration/v1/migration/start: the Migrate button's form handler
 * as a REST route. Who may call it, and what it does, are the form
 * handler's: Migration_Start::attempt() does the work, and the route answers
 * with the result instead of redirecting.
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
	 * route is. Someone who may migrate the site, with the REST nonce; see
	 * REST_Controller::permission_check().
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
					'permission_callback' => array( new REST_Controller(), 'permission_check' ),
				),
			)
		);
	}

	/**
	 * Starts the migration and answers, with a 200 whatever the result:
	 *
	 * - result: started, not_connected, not_offered, failed (trying again may
	 *   help) or refused, as Migration_Start::attempt() gives it.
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
