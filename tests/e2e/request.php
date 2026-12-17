<?php
/**
 * Sends signed and unsigned requests to a Playground site running the built
 * plugin and checks the export endpoint's answers for one credential state.
 *
 * Usage: php tests/e2e/request.php <base-url> <built-plugin-dir> <scenario>
 *
 * Scenarios: secret, no-credential, screen, screen-hmac,
 * provisioning-hmac, provisioning-key, connection, menu. The secret must match
 * the one the matching blueprint stores.
 *
 * @package wpcom-migration
 */

if ( 4 !== $argc ) {
	wpcom_migration_e2e_fail( 'Usage: php tests/e2e/request.php <base-url> <built-plugin-dir> <scenario>' );
}

$wpcom_migration_base_url   = rtrim( $argv[1], '/' );
$wpcom_migration_plugin_dir = rtrim( $argv[2], '/' );
$wpcom_migration_scenario   = $argv[3];
$wpcom_migration_secret     = 'smoke-secret-0123456789abcdef0123456789abcdef';
$wpcom_migration_endpoint   = $wpcom_migration_base_url . '/?reprint-api-wpcom-migration&endpoint=preflight';

$wpcom_migration_server_src = $wpcom_migration_plugin_dir . '/vendor/wp-php-toolkit/reprint-server/src/';
if ( ! is_file( $wpcom_migration_server_src . 'class-hmac-client.php' ) ) {
	wpcom_migration_e2e_fail( 'Not a built plugin tree (no HMAC client): ' . $wpcom_migration_plugin_dir );
}
foreach ( array( 'class-envelope-signer.php', 'class-utils.php', 'class-hmac-client.php', 'class-public-key-client.php' ) as $wpcom_migration_server_file ) {
	require_once $wpcom_migration_server_src . $wpcom_migration_server_file;
}
require_once __DIR__ . '/provisioning-steps.php';

switch ( $wpcom_migration_scenario ) {
	case 'secret':
		// A stored secret is all it takes: a signed request is served.
		wpcom_migration_e2e_assert_open( $wpcom_migration_endpoint, wpcom_migration_e2e_signed_headers( $wpcom_migration_secret, $wpcom_migration_endpoint ) );

		// Unsigned: refused, in the code the client maps to its message.
		$response = wpcom_migration_e2e_request( $wpcom_migration_endpoint, array() );
		wpcom_migration_e2e_expect_status( $response, 403 );
		wpcom_migration_e2e_expect_error_json( $response, 403, 'missing_header' );

		// A client from before Reprint 0.11 sends X-Auth-Content-Hash and is
		// told to update.
		$response = wpcom_migration_e2e_request( $wpcom_migration_endpoint, array_merge( wpcom_migration_e2e_signed_headers( $wpcom_migration_secret, $wpcom_migration_endpoint ), array( 'X-Auth-Content-Hash: irrelevant' ) ) );
		wpcom_migration_e2e_expect_status( $response, 403 );
		wpcom_migration_e2e_expect_error_json( $response, 403, 'client_update_required' );
		break;

	case 'screen':
	case 'screen-hmac':
	case 'menu':
		// The blueprint's runPHP steps are the whole test; there is nothing
		// to ask the site over HTTP.
		break;

	case 'no-credential':
		// Nothing stored on a host that requires keys: signed or not, the
		// exporter answers as Reprint does.
		$unsigned = wpcom_migration_e2e_request( $wpcom_migration_endpoint, array() );
		$signed   = wpcom_migration_e2e_request( $wpcom_migration_endpoint, wpcom_migration_e2e_signed_headers( $wpcom_migration_secret, $wpcom_migration_endpoint ) );
		foreach ( array( $unsigned, $signed ) as $response ) {
			wpcom_migration_e2e_expect_status( $response, 503 );
			wpcom_migration_e2e_expect_error_json( $response, 503, 'no_keys_enrolled' );
		}
		break;

	case 'provisioning-hmac':
		// On a host without OpenSSL, WordPress.com installs the plugin through
		// core, then provisions the exporter with a shared secret and an
		// application password. All over HTTP with basic auth, as
		// WordPress.com sends it.
		$rotate_url = $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1/reprint/rotate-export-secret';

		// Nothing stored yet: not set up, in Reprint's words.
		$response = wpcom_migration_e2e_request( $wpcom_migration_endpoint, wpcom_migration_e2e_signed_headers( $wpcom_migration_secret, $wpcom_migration_endpoint ) );
		wpcom_migration_e2e_expect_status( $response, 503 );
		wpcom_migration_e2e_expect_error_json( $response, 503, 'not_configured' );

		// The routes exist.
		$response = wpcom_migration_e2e_request( $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1', array() );
		wpcom_migration_e2e_expect_status( $response, 200 );
		$json = wpcom_migration_e2e_expect_json( $response );
		foreach ( array( '/wpcom-migration/v1/reprint/rotate-export-secret', '/wpcom-migration/v1/reprint/install-public-key' ) as $route ) {
			if ( ! isset( $json['routes'][ $route ] ) ) {
				wpcom_migration_e2e_fail( "Namespace index lacks $route: " . $response['body'] );
			}
		}

		// Nobody: 401. An editor: 403.
		$response = wpcom_migration_e2e_request( $rotate_url, array(), 'POST' );
		wpcom_migration_e2e_expect_status( $response, 401 );
		wpcom_migration_e2e_expect_rest_error( $response, 'rest_forbidden' );

		$response = wpcom_migration_e2e_request( $rotate_url, wpcom_migration_e2e_basic_auth_headers( 'e2e-editor', WPCOM_MIGRATION_E2E_EDITOR_APP_PASSWORD ), 'POST' );
		wpcom_migration_e2e_expect_status( $response, 403 );
		wpcom_migration_e2e_expect_rest_error( $response, 'rest_forbidden' );

		$admin_headers = wpcom_migration_e2e_basic_auth_headers( 'admin', WPCOM_MIGRATION_E2E_ADMIN_APP_PASSWORD );

		// No OpenSSL, so no key could ever be verified.
		$response = wpcom_migration_e2e_request( $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1/reprint/install-public-key', $admin_headers, 'POST', array( 'public_key' => 'irrelevant' ) );
		wpcom_migration_e2e_expect_status( $response, 501 );
		wpcom_migration_e2e_expect_rest_error( $response, 'wpcom_migration_key_auth_unsupported' );

		// An administrator rotates: a fresh 64-hex secret and the export URL.
		$response = wpcom_migration_e2e_request( $rotate_url, $admin_headers, 'POST' );
		wpcom_migration_e2e_expect_status( $response, 200 );
		$json = wpcom_migration_e2e_expect_json( $response );
		if ( ! isset( $json['secret'] ) || ! preg_match( '/^[0-9a-f]{64}$/', $json['secret'] ) ) {
			wpcom_migration_e2e_fail( 'Rotate did not return a 64-hex secret: ' . $response['body'] );
		}
		if ( ! isset( $json['export_url'] ) || $wpcom_migration_base_url . '/?reprint-api-wpcom-migration' !== $json['export_url'] ) {
			wpcom_migration_e2e_fail( 'Rotate returned an unexpected export_url: ' . $response['body'] );
		}
		$rotated_secret = $json['secret'];

		// The secret WordPress.com received serves a real export.
		wpcom_migration_e2e_assert_open( $wpcom_migration_endpoint, wpcom_migration_e2e_signed_headers( $rotated_secret, $wpcom_migration_endpoint ) );

		// Rotating again retires the old secret: a request signed with it is
		// refused, while the new one is served.
		$response = wpcom_migration_e2e_request( $rotate_url, $admin_headers, 'POST' );
		wpcom_migration_e2e_expect_status( $response, 200 );
		$json = wpcom_migration_e2e_expect_json( $response );
		if ( ! isset( $json['secret'] ) || ! preg_match( '/^[0-9a-f]{64}$/', $json['secret'] ) ) {
			wpcom_migration_e2e_fail( 'Second rotate did not return a 64-hex secret: ' . $response['body'] );
		}
		$new_secret = $json['secret'];

		$response = wpcom_migration_e2e_request( $wpcom_migration_endpoint, wpcom_migration_e2e_signed_headers( $rotated_secret, $wpcom_migration_endpoint ) );
		wpcom_migration_e2e_expect_status( $response, 403 );
		wpcom_migration_e2e_expect_error_json( $response, 403, 'signature_mismatch' );

		wpcom_migration_e2e_assert_open( $wpcom_migration_endpoint, wpcom_migration_e2e_signed_headers( $new_secret, $wpcom_migration_endpoint ) );
		break;

	case 'provisioning-key':
		// WordPress.com provisions a site that verifies keys: it installs its
		// public key and signs every export request with the private half.
		$install_url = $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1/reprint/install-public-key';

		list( $private_key, $public_key ) = WordPress\Reprint\Server\PublicKeyClient::generate_keypair();
		$key_client                       = new WordPress\Reprint\Server\PublicKeyClient( $private_key );

		// The route exists.
		$response = wpcom_migration_e2e_request( $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1', array() );
		wpcom_migration_e2e_expect_status( $response, 200 );
		$json = wpcom_migration_e2e_expect_json( $response );
		if ( ! isset( $json['routes']['/wpcom-migration/v1/reprint/install-public-key'] ) ) {
			wpcom_migration_e2e_fail( 'Namespace index lacks install-public-key: ' . $response['body'] );
		}

		// Nobody: 401. An editor: 403.
		$response = wpcom_migration_e2e_request( $install_url, array(), 'POST', array( 'public_key' => $public_key ) );
		wpcom_migration_e2e_expect_status( $response, 401 );
		wpcom_migration_e2e_expect_rest_error( $response, 'rest_forbidden' );

		$response = wpcom_migration_e2e_request( $install_url, wpcom_migration_e2e_basic_auth_headers( 'e2e-editor', WPCOM_MIGRATION_E2E_EDITOR_APP_PASSWORD ), 'POST', array( 'public_key' => $public_key ) );
		wpcom_migration_e2e_expect_status( $response, 403 );
		wpcom_migration_e2e_expect_rest_error( $response, 'rest_forbidden' );

		$admin_headers = wpcom_migration_e2e_basic_auth_headers( 'admin', WPCOM_MIGRATION_E2E_ADMIN_APP_PASSWORD );

		// This host verifies keys, so a secret would never be accepted.
		$response = wpcom_migration_e2e_request( $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1/reprint/rotate-export-secret', $admin_headers, 'POST' );
		wpcom_migration_e2e_expect_status( $response, 501 );
		wpcom_migration_e2e_expect_rest_error( $response, 'wpcom_migration_secret_auth_unsupported' );

		// Not a key, a private key, and a key under 3072 bits: each refused
		// with Reprint's reason.
		$weak_key = openssl_pkey_get_details(
			openssl_pkey_new(
				array(
					'private_key_bits' => 2048,
					'private_key_type' => OPENSSL_KEYTYPE_RSA,
				)
			)
		)['key'];
		foreach ( array( 'not a key', $private_key, $weak_key ) as $bad_key ) {
			$response = wpcom_migration_e2e_request( $install_url, $admin_headers, 'POST', array( 'public_key' => $bad_key ) );
			wpcom_migration_e2e_expect_status( $response, 400 );
			wpcom_migration_e2e_expect_rest_error( $response, 'wpcom_migration_invalid_public_key' );
		}

		// An administrator installs the key: the id the client computes, and
		// the export URL.
		$response = wpcom_migration_e2e_request( $install_url, $admin_headers, 'POST', array( 'public_key' => $public_key ) );
		wpcom_migration_e2e_expect_status( $response, 200 );
		$json = wpcom_migration_e2e_expect_json( $response );
		if ( ! isset( $json['key_id'] ) || $key_client->get_key_id() !== $json['key_id'] ) {
			wpcom_migration_e2e_fail( 'Install returned the wrong key_id (want ' . $key_client->get_key_id() . '): ' . $response['body'] );
		}
		if ( ! isset( $json['export_url'] ) || $wpcom_migration_base_url . '/?reprint-api-wpcom-migration' !== $json['export_url'] ) {
			wpcom_migration_e2e_fail( 'Install returned an unexpected export_url: ' . $response['body'] );
		}

		// The key serves a real export.
		wpcom_migration_e2e_assert_open( $wpcom_migration_endpoint, wpcom_migration_e2e_key_signed_headers( $key_client, $wpcom_migration_endpoint ) );

		// Installing another key, sent as PEM, retires the first.
		list( $second_private_key, $second_public_key ) = WordPress\Reprint\Server\PublicKeyClient::generate_keypair();
		$second_client                                  = new WordPress\Reprint\Server\PublicKeyClient( $second_private_key );

		$response = wpcom_migration_e2e_request( $install_url, $admin_headers, 'POST', array( 'public_key' => WordPress\Reprint\Server\Utils::public_key_to_pem( $second_public_key ) ) );
		wpcom_migration_e2e_expect_status( $response, 200 );
		$json = wpcom_migration_e2e_expect_json( $response );
		if ( ! isset( $json['key_id'] ) || $second_client->get_key_id() !== $json['key_id'] ) {
			wpcom_migration_e2e_fail( 'A PEM install returned the wrong key_id (want ' . $second_client->get_key_id() . '): ' . $response['body'] );
		}

		// The retired key is unknown now, and says so in the code the client
		// maps to its message.
		$response = wpcom_migration_e2e_request( $wpcom_migration_endpoint, wpcom_migration_e2e_key_signed_headers( $key_client, $wpcom_migration_endpoint ) );
		wpcom_migration_e2e_expect_status( $response, 403 );
		wpcom_migration_e2e_expect_error_json( $response, 403, 'unknown_key' );

		wpcom_migration_e2e_assert_open( $wpcom_migration_endpoint, wpcom_migration_e2e_key_signed_headers( $second_client, $wpcom_migration_endpoint ) );

		// A secret-signed request on a site that verifies keys is refused.
		$response = wpcom_migration_e2e_request( $wpcom_migration_endpoint, wpcom_migration_e2e_signed_headers( $wpcom_migration_secret, $wpcom_migration_endpoint ) );
		wpcom_migration_e2e_expect_status( $response, 403 );
		wpcom_migration_e2e_expect_error_json( $response, 403, 'requires_key_auth' );

		// Removing the key: the route exists and refuses whoever may not install.
		$remove_url = $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1/reprint/remove-public-key';
		$response   = wpcom_migration_e2e_request( $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1', array() );
		if ( ! isset( wpcom_migration_e2e_expect_json( $response )['routes']['/wpcom-migration/v1/reprint/remove-public-key'] ) ) {
			wpcom_migration_e2e_fail( 'Namespace index lacks remove-public-key: ' . $response['body'] );
		}
		$remove_body = array(
			'public_key' => $second_public_key,
			'blog_id'    => 123456,
		);
		$response    = wpcom_migration_e2e_request( $remove_url, array(), 'POST', $remove_body );
		wpcom_migration_e2e_expect_status( $response, 401 );
		wpcom_migration_e2e_expect_rest_error( $response, 'rest_forbidden' );
		$response = wpcom_migration_e2e_request( $remove_url, wpcom_migration_e2e_basic_auth_headers( 'e2e-editor', WPCOM_MIGRATION_E2E_EDITOR_APP_PASSWORD ), 'POST', $remove_body );
		wpcom_migration_e2e_expect_status( $response, 403 );
		wpcom_migration_e2e_expect_rest_error( $response, 'rest_forbidden' );

		// Malformed bodies: 400.
		$malformed = array(
			array( $remove_url, array( 'public_key' => $second_public_key ) ),
			array( $remove_url, array( 'blog_id' => 123456 ) ),
			array( $remove_url, array_merge( $remove_body, array( 'blog_id' => 0 ) ) ),
			array( $remove_url, array_merge( $remove_body, array( 'blog_id' => 'abc' ) ) ),
			array( $remove_url, array_merge( $remove_body, array( 'public_key' => 'not a key' ) ) ),
		);
		foreach ( $malformed as list( $url, $body ) ) {
			$response = wpcom_migration_e2e_request( $url, $admin_headers, 'POST', $body );
			wpcom_migration_e2e_expect_status( $response, 400 );
		}

		// The retired key is not removed; the installed one, sent with no
		// blog_id, matches on the key alone.
		$response = wpcom_migration_e2e_request( $remove_url, $admin_headers, 'POST', array_merge( $remove_body, array( 'public_key' => $public_key ) ) );
		wpcom_migration_e2e_expect_status( $response, 200 );
		if ( array(
			'removed' => false,
			'reason'  => 'key_mismatch',
		) !== wpcom_migration_e2e_expect_json( $response ) ) {
			wpcom_migration_e2e_fail( 'Removing a retired key should answer key_mismatch: ' . $response['body'] );
		}
		$response = wpcom_migration_e2e_request( $remove_url, $admin_headers, 'POST', $remove_body );
		wpcom_migration_e2e_expect_status( $response, 200 );
		if ( array( 'removed' => true ) !== wpcom_migration_e2e_expect_json( $response ) ) {
			wpcom_migration_e2e_fail( 'Removing the installed key should answer removed: ' . $response['body'] );
		}

		// Gone: the export says not set up, and a second remove has nothing to do.
		$response = wpcom_migration_e2e_request( $wpcom_migration_endpoint, wpcom_migration_e2e_key_signed_headers( $second_client, $wpcom_migration_endpoint ) );
		wpcom_migration_e2e_expect_status( $response, 503 );
		wpcom_migration_e2e_expect_error_json( $response, 503, 'no_keys_enrolled' );
		$response = wpcom_migration_e2e_request( $remove_url, $admin_headers, 'POST', $remove_body );
		if ( array(
			'removed' => false,
			'reason'  => 'no_key',
		) !== wpcom_migration_e2e_expect_json( $response ) ) {
			wpcom_migration_e2e_fail( 'A second remove should answer no_key: ' . $response['body'] );
		}
		break;

	case 'connection':
		// Over HTTP, unsigned: the routes exist and refuse.
		$response = wpcom_migration_e2e_request( $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1', array() );
		wpcom_migration_e2e_expect_status( $response, 200 );
		$json = wpcom_migration_e2e_expect_json( $response );
		foreach ( array( '/wpcom-migration/v1/reprint/rotate-export-secret', '/wpcom-migration/v1/reprint/install-public-key' ) as $route ) {
			if ( ! isset( $json['routes'][ $route ] ) ) {
				wpcom_migration_e2e_fail( "Namespace index lacks $route: " . $response['body'] );
			}
		}

		$response = wpcom_migration_e2e_request( $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1/reprint/rotate-export-secret', array(), 'POST' );
		wpcom_migration_e2e_expect_status( $response, 401 );
		wpcom_migration_e2e_expect_rest_error( $response, 'rest_forbidden' );

		// Signed JSON as WordPress.com sends it, with the user token the
		// blueprint's last step planted: install for a site, then remove.
		$install_url          = $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1/reprint/install-public-key';
		$remove_url           = $wpcom_migration_base_url . '/wp-json/wpcom-migration/v1/reprint/remove-public-key';
		list( , $public_key ) = WordPress\Reprint\Server\PublicKeyClient::generate_keypair();
		$fields               = array(
			'public_key' => $public_key,
			'blog_id'    => 123456,
		);
		$body                 = json_encode( $fields );
		$other_site_body      = json_encode( array_merge( $fields, array( 'blog_id' => 999 ) ) );

		$response = wpcom_migration_e2e_jetpack_signed_request( $install_url, $body );
		wpcom_migration_e2e_expect_status( $response, 200 );
		$json = wpcom_migration_e2e_expect_json( $response );
		if ( ! isset( $json['key_id'] ) || WordPress\Reprint\Server\Utils::public_key_fingerprint( $public_key ) !== $json['key_id'] ) {
			wpcom_migration_e2e_fail( 'Signed install returned an unexpected key_id: ' . $response['body'] );
		}

		// A body changed after signing fails the body hash.
		$response = wpcom_migration_e2e_jetpack_signed_request( $remove_url, $body, $other_site_body );
		wpcom_migration_e2e_expect_status( $response, 400 );
		wpcom_migration_e2e_expect_rest_error( $response, 'rest_invalid_signature' );

		// A body signed with the wrong secret fails the signature, and the key stays.
		$response = wpcom_migration_e2e_jetpack_signed_request( $remove_url, $body, null, 'not-the-secret' );
		wpcom_migration_e2e_expect_status( $response, 400 );
		wpcom_migration_e2e_expect_rest_error( $response, 'rest_invalid_signature' );

		// The blog_id was stored: another site's remove misses, this site's removes.
		$expected_answers = array(
			array( $other_site_body, '{"removed":false,"reason":"blog_mismatch"}' ),
			array( $body, '{"removed":true}' ),
			array( $body, '{"removed":false,"reason":"no_key"}' ),
		);
		foreach ( $expected_answers as list( $remove_body, $answer ) ) {
			$response = wpcom_migration_e2e_jetpack_signed_request( $remove_url, $remove_body );
			wpcom_migration_e2e_expect_status( $response, 200 );
			if ( json_decode( $answer, true ) !== wpcom_migration_e2e_expect_json( $response ) ) {
				wpcom_migration_e2e_fail( "Signed remove should answer $answer, got: " . $response['body'] );
			}
		}
		break;

	default:
		wpcom_migration_e2e_fail( 'Unknown scenario: ' . $wpcom_migration_scenario );
}

fwrite( STDOUT, "Scenario '$wpcom_migration_scenario' passed.\n" );

/**
 * Asserts a signed preflight request is served.
 *
 * @param string   $url     Preflight endpoint URL.
 * @param string[] $headers Signature header lines for $url.
 */
function wpcom_migration_e2e_assert_open( $url, array $headers ) {
	$response = wpcom_migration_e2e_request( $url, $headers );
	wpcom_migration_e2e_expect_status( $response, 200 );
	$json = wpcom_migration_e2e_expect_json( $response );
	foreach ( array( 'ok', 'protocol_version', 'php', 'wp_detect' ) as $key ) {
		if ( ! array_key_exists( $key, $json ) ) {
			wpcom_migration_e2e_fail( "Preflight JSON lacks the '$key' key: " . $response['body'] );
		}
	}
	if ( true !== $json['ok'] ) {
		wpcom_migration_e2e_fail(
			sprintf(
				"Preflight reported ok=false. error=%s wp_detect=%s db=%s\nBody: %s",
				isset( $json['error'] ) ? print_r( $json['error'], true ) : '(absent)',
				isset( $json['wp_detect'] ) ? print_r( $json['wp_detect'], true ) : '(absent)',
				isset( $json['db'] ) ? print_r( $json['db'], true ) : '(absent)',
				$response['body']
			)
		);
	}
	wpcom_migration_e2e_expect_header( $response, 'access-control-allow-origin', '*' );
}

/**
 * X-Auth-* header lines for a GET signed with the shared secret.
 *
 * @param string $secret The shared secret.
 * @param string $url    The request URL; its path and query are signed.
 * @return string[]
 */
function wpcom_migration_e2e_signed_headers( $secret, $url ) {
	$client = new Site_Export_HMAC_Client( $secret );
	$lines  = array();
	foreach ( $client->get_auth_headers( 'GET', $url ) as $name => $value ) {
		$lines[] = $name . ': ' . $value;
	}
	return $lines;
}

/**
 * X-Auth-* header lines for a GET signed with a private key.
 *
 * @param WordPress\Reprint\Server\PublicKeyClient $client The signing client.
 * @param string                                   $url    The request URL; its path and query are signed.
 * @return string[]
 */
function wpcom_migration_e2e_key_signed_headers( $client, $url ) {
	$lines = array();
	foreach ( $client->get_auth_headers( 'GET', $url ) as $name => $value ) {
		$lines[] = $name . ': ' . $value;
	}
	return $lines;
}

/**
 * POSTs a JSON body signed with the Jetpack user token connection-steps.php
 * plants, as WordPress.com signs it: the token, timestamp, nonce and body
 * hash go in the query, with an HMAC-SHA1 of them, the method, host, port,
 * path and query.
 *
 * @param string      $url       REST route URL.
 * @param string      $body      JSON body to sign.
 * @param string|null $sent_body Body to send instead, to test tampering.
 * @param string|null $secret    Secret to sign with instead, to test a bad signature.
 * @return array See wpcom_migration_e2e_request().
 */
function wpcom_migration_e2e_jetpack_signed_request( $url, $body, $sent_body = null, $secret = null ) {
	// Matches WPCOM_MIGRATION_E2E_USER_TOKEN in connection-steps.php.
	list( $token_key, $token_secret, $user_id ) = explode( '.', 'e2euserkey.e2eusersecret.1' );
	$token_secret                               = $secret ?? $token_secret;

	$query = array(
		'_for'      => 'jetpack',
		'token'     => $token_key . ':1:' . $user_id,
		'timestamp' => (string) time(),
		'nonce'     => substr( bin2hex( random_bytes( 6 ) ), 0, 10 ),
		'body-hash' => base64_encode( sha1( $body, true ) ),
	);

	// The site signs the Host header with the port PHP reports. Playground
	// reports port 80 whatever it listens on, so the host carries the port.
	$parts  = parse_url( $url );
	$host   = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	$pieces = array( $query['token'], $query['timestamp'], $query['nonce'], $query['body-hash'], 'POST', $host, 80, $parts['path'] );
	$pairs  = array();
	foreach ( $query as $name => $value ) {
		$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
	}
	sort( $pairs );

	$query['signature'] = base64_encode( hash_hmac( 'sha1', implode( "\n", array_merge( $pieces, $pairs ) ) . "\n", $token_secret, true ) );

	return wpcom_migration_e2e_request( $url . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ), array(), 'POST', $sent_body ?? $body );
}

/**
 * A basic-auth header line for an application password, as WordPress.com
 * sends it.
 *
 * @param string $user_login The user.
 * @param string $password   The application password.
 * @return string[]
 */
function wpcom_migration_e2e_basic_auth_headers( $user_login, $password ) {
	return array( 'Authorization: Basic ' . base64_encode( $user_login . ':' . $password ) );
}

/**
 * Fails unless the body is a WordPress REST error with the given code.
 *
 * @param array  $response Response from wpcom_migration_e2e_request().
 * @param string $code     Expected 'code' value.
 */
function wpcom_migration_e2e_expect_rest_error( array $response, $code ) {
	$json = wpcom_migration_e2e_expect_json( $response );
	if ( ! isset( $json['code'] ) || $code !== $json['code'] ) {
		wpcom_migration_e2e_fail( sprintf( 'Expected REST error %s, got: %s', $code, $response['body'] ) );
	}
}

/**
 * Sends a request.
 *
 * @param string            $url       Request URL.
 * @param string[]          $headers   Header lines.
 * @param string            $method    HTTP method.
 * @param array|string|null $json_body Body to send as JSON, already encoded
 *                                    when a string, or null for none.
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function wpcom_migration_e2e_request( $url, array $headers, $method = 'GET', $json_body = null ) {
	$http = array(
		'method'        => $method,
		'ignore_errors' => true,
		'timeout'       => 120,
	);
	if ( null !== $json_body ) {
		$headers[]       = 'Content-Type: application/json';
		$http['content'] = is_string( $json_body ) ? $json_body : json_encode( $json_body );
	}
	$http['header'] = implode( "\r\n", $headers );

	$context = stream_context_create( array( 'http' => $http ) );

	$body = file_get_contents( $url, false, $context );
	if ( false === $body ) {
		wpcom_migration_e2e_fail( 'Request failed: ' . $url );
	}

	$status         = 0;
	$parsed_headers = array();
	foreach ( $http_response_header as $line ) {
		if ( preg_match( '#^HTTP/\S+\s+(\d{3})#', $line, $match ) ) {
			// A redirect chain repeats the status line; the last one wins.
			$status         = (int) $match[1];
			$parsed_headers = array();
			continue;
		}
		$parts = explode( ':', $line, 2 );
		if ( 2 === count( $parts ) ) {
			$parsed_headers[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
		}
	}

	return array(
		'status'  => $status,
		'headers' => $parsed_headers,
		'body'    => $body,
	);
}

/**
 * Fails unless the response has the given status.
 *
 * @param array $response Response from wpcom_migration_e2e_request().
 * @param int   $expected Expected status code.
 */
function wpcom_migration_e2e_expect_status( array $response, $expected ) {
	if ( $expected !== $response['status'] ) {
		wpcom_migration_e2e_fail( sprintf( 'Expected HTTP %d, got %d: %s', $expected, $response['status'], substr( $response['body'], 0, 300 ) ) );
	}
}

/**
 * Fails unless the response carries the given header value.
 *
 * @param array  $response Response from wpcom_migration_e2e_request().
 * @param string $name     Lower-case header name.
 * @param string $expected Expected value.
 */
function wpcom_migration_e2e_expect_header( array $response, $name, $expected ) {
	if ( ! isset( $response['headers'][ $name ] ) || $expected !== $response['headers'][ $name ] ) {
		wpcom_migration_e2e_fail( sprintf( 'Expected header %s: %s, got: %s', $name, $expected, isset( $response['headers'][ $name ] ) ? $response['headers'][ $name ] : '(absent)' ) );
	}
}

/**
 * Fails unless the body is a JSON object; returns it.
 *
 * @param array $response Response from wpcom_migration_e2e_request().
 * @return array
 */
function wpcom_migration_e2e_expect_json( array $response ) {
	$json = json_decode( $response['body'], true );
	if ( ! is_array( $json ) ) {
		wpcom_migration_e2e_fail( 'Expected a JSON body, got: ' . substr( $response['body'], 0, 300 ) );
	}
	return $json;
}

/**
 * Fails unless the body is the exporter's error JSON with the given code and
 * Reprint's auth_version, and the given reason when one is named.
 *
 * @param array       $response Response from wpcom_migration_e2e_request().
 * @param int         $code     Expected 'code' value.
 * @param string|null $reason   Expected 'reason' value, or null to skip the check.
 */
function wpcom_migration_e2e_expect_error_json( array $response, $code, $reason = null ) {
	$json = wpcom_migration_e2e_expect_json( $response );
	if ( ! isset( $json['code'], $json['error'] ) || $code !== (int) $json['code'] ) {
		wpcom_migration_e2e_fail( sprintf( 'Expected error JSON with code %d, got: %s', $code, $response['body'] ) );
	}
	if ( ! isset( $json['auth_version'] ) || 2 !== $json['auth_version'] ) {
		wpcom_migration_e2e_fail( 'Expected error JSON with auth_version 2, got: ' . $response['body'] );
	}
	if ( null !== $reason && ( ! isset( $json['reason'] ) || $reason !== $json['reason'] ) ) {
		wpcom_migration_e2e_fail( sprintf( 'Expected error JSON with reason %s, got: %s', $reason, $response['body'] ) );
	}
}

/**
 * Prints a message to STDERR and exits non-zero.
 *
 * @param string $message What went wrong.
 */
function wpcom_migration_e2e_fail( $message ) {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
}
