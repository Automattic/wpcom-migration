<?php
/**
 * Answers the plugin's WordPress.com endpoints inside Playground, so no
 * scenario calls public-api.wordpress.com. install-http-mock.php loads it as
 * a must-use plugin.
 *
 * Each endpoint has an option prefix: wpcom_migration_e2e_destination for
 * migration-plugin/destination, wpcom_migration_e2e_start for
 * migration-plugin/start, wpcom_migration_e2e_status for
 * migration-plugin/status, and wpcom_migration_e2e_active_plugins for
 * sites/<id>/jetpack-active-connected-plugins. The destination answer is
 * unmatched with a 200, the status answer is no migration with a 200, and the
 * others are an empty object with a 200,
 * unless a step sets <prefix>_response (a raw body, "fail" for a timeout, or
 * "fail-tls" for a certificate error), <prefix>_status or <prefix>_headers
 * (an array of response headers). Every request bumps
 * <prefix>_requests and is recorded, with its body, in <prefix>_last.
 *
 * @package wpcom-migration
 */

/**
 * Records a mocked request and builds its response.
 *
 * @param string $prefix       Option prefix, e.g. wpcom_migration_e2e_destination.
 * @param string $default_body Body when the step set none.
 * @param string $url          Requested URL.
 * @param array  $args         Request arguments.
 * @return array|WP_Error
 */
function wpcom_migration_e2e_mock_response( $prefix, $default_body, $url, $args ) {
	update_option( $prefix . '_requests', (int) get_option( $prefix . '_requests', 0 ) + 1, false );
	update_option(
		$prefix . '_last',
		array(
			'url'         => $url,
			'timeout'     => isset( $args['timeout'] ) ? $args['timeout'] : null,
			'redirection' => isset( $args['redirection'] ) ? $args['redirection'] : null,
			'method'      => isset( $args['method'] ) ? $args['method'] : null,
			'sslverify'   => isset( $args['sslverify'] ) ? $args['sslverify'] : null,
			'body'        => isset( $args['body'] ) ? $args['body'] : null,
		),
		false
	);

	$body = get_option( $prefix . '_response', $default_body );
	if ( 'fail' === $body ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 2001 milliseconds' );
	}
	if ( 'fail-tls' === $body ) {
		return new WP_Error( 'http_request_failed', 'cURL error 60: SSL certificate problem: unable to get local issuer certificate' );
	}

	$status = (int) get_option( $prefix . '_status', 200 );

	return array(
		'headers'  => (array) get_option( $prefix . '_headers', array() ),
		'body'     => $body,
		'response' => array(
			'code'    => $status,
			'message' => get_status_header_desc( $status ),
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

add_filter(
	'pre_http_request',
	function ( $response, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://public-api.wordpress.com/wpcom/v2/migration-plugin/destination' ) ) {
			return $response;
		}

		return wpcom_migration_e2e_mock_response( 'wpcom_migration_e2e_destination', '{"matched":false,"site_slug":null,"url":"https://my.wordpress.com/sites","ttl":60}', $url, $args );
	},
	10,
	3
);

add_filter(
	'pre_http_request',
	function ( $response, $args, $url ) {
		if ( 0 === strpos( $url, 'https://public-api.wordpress.com/wpcom/v2/migration-plugin/start' ) ) {
			return wpcom_migration_e2e_mock_response( 'wpcom_migration_e2e_start', '{}', $url, $args );
		}

		if ( 0 === strpos( $url, 'https://public-api.wordpress.com/wpcom/v2/migration-plugin/status' ) ) {
			return wpcom_migration_e2e_mock_response( 'wpcom_migration_e2e_status', '{"state":"none","poll_after":null}', $url, $args );
		}

		// What the connection package sends, without Sync, when the plugins
		// using the connection change.
		if ( 1 === preg_match( '#^https://public-api\.wordpress\.com/wpcom/v2/sites/\d+/jetpack-active-connected-plugins#', $url ) ) {
			return wpcom_migration_e2e_mock_response( 'wpcom_migration_e2e_active_plugins', '{}', $url, $args );
		}

		return $response;
	},
	10,
	3
);
