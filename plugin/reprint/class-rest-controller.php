<?php
/**
 * REST routes WordPress.com calls to provision the exporter.
 *
 * Two ways in: core's own authentication (an application password, or a
 * cookie with a valid REST nonce) or a Jetpack user token. Either way the
 * caller must be an administrator. A user set by anything else is refused.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration\Reprint;

use Automattic\Jetpack\Connection\Rest_Authentication;
use InvalidArgumentException;
use WordPress\Reprint\Server\PublicKeyServer;
use WordPress\Reprint\Server\Utils;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * POST wpcom-migration/v1/reprint/rotate-export-secret, install-public-key
 * and remove-public-key.
 */
class REST_Controller extends WP_REST_Controller {

	/**
	 * The API namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'wpcom-migration/v1';

	/**
	 * The REST base path.
	 *
	 * @var string
	 */
	protected $rest_base = 'reprint';

	/**
	 * Registers the routes. Always registered: the permission check refuses
	 * anyone else, and a 404 would read as "plugin absent".
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/rotate-export-secret',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rotate_secret' ),
					'permission_callback' => array( $this, 'permission_check' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/install-public-key',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'install_public_key' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => array(
						'public_key' => array(
							'description' => __( 'RSA public key, as PEM or one line of base64.', 'wpcom-migration' ),
							'type'        => 'string',
							'required'    => true,
						),
						// Optional: older WordPress.com sends only the key. Junk
						// is stored as 0, since a failed install stops the
						// migration. A stored 0 lets a removal with this key
						// match whatever site it names.
						'blog_id'    => array(
							'description'       => __( 'The WordPress.com site the key is for.', 'wpcom-migration' ),
							'type'              => 'integer',
							'sanitize_callback' => array( self::class, 'sanitize_blog_id' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/remove-public-key',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'remove_public_key' ),
					'permission_callback' => array( $this, 'permission_check' ),
					'args'                => array(
						'public_key' => array(
							'description' => __( 'The public key to remove, as PEM or one line of base64.', 'wpcom-migration' ),
							'type'        => 'string',
							'required'    => true,
						),
						'blog_id'    => array(
							'description' => __( 'The WordPress.com site the key was installed for.', 'wpcom-migration' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'required'    => true,
						),
					),
				),
			)
		);
	}

	/**
	 * A blog_id as a positive integer, or 0 for anything else.
	 *
	 * @param mixed $value The value sent.
	 * @return int
	 */
	public static function sanitize_blog_id( $value ) {
		if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return max( 0, (int) $value );
		}
		return 0;
	}

	/**
	 * The export endpoint, so the caller need not know the query-arg
	 * convention.
	 *
	 * @return string
	 */
	public function export_url() {
		return home_url( '/?' . Exporter::QUERY_VAR );
	}

	/**
	 * Rotates the shared secret and returns it.
	 *
	 * Uses random_bytes() rather than wp_generate_password(): that helper is
	 * for passwords a person types, and sites can filter it through
	 * `random_password`, an extension point a credential should not have.
	 *
	 * @return WP_REST_Response|WP_Error The new secret, or a 500 or 501.
	 */
	public function rotate_secret() {
		// Where OpenSSL can verify keys, Reprint signs with them and its
		// servers stop accepting secrets, so a secret issued here would go
		// unused.
		if ( Utils::key_auth_required() ) {
			return new WP_Error(
				'wpcom_migration_secret_auth_unsupported',
				__( 'This site verifies exports with public keys. Install a public key instead.', 'wpcom-migration' ),
				array( 'status' => 501 )
			);
		}

		$secret = bin2hex( random_bytes( 32 ) );

		if ( ! Exporter::store_secret( $secret ) ) {
			return new WP_Error(
				'wpcom_migration_secret_not_stored',
				__( 'Failed to persist the new secret.', 'wpcom-migration' ),
				array( 'status' => 500 )
			);
		}

		Exporter::record_event( 'secret_rotated', array( 'user_id' => get_current_user_id() ) );

		return new WP_REST_Response(
			array(
				'secret'     => $secret,
				'export_url' => $this->export_url(),
			),
			200
		);
	}

	/**
	 * Replaces the enrolled public key and returns its key id.
	 *
	 * Reprint checks and canonicalizes the key, so the id returned is the one
	 * the client computes from its private key. Installing the stored key
	 * again counts as a new install: it restarts the key's clock and takes
	 * the request's blog_id, or none.
	 *
	 * @param WP_REST_Request $request The request, carrying public_key and
	 *                                 optionally blog_id.
	 * @return WP_REST_Response|WP_Error The key id, or a 400, 500 or 501.
	 */
	public function install_public_key( WP_REST_Request $request ) {
		if ( ! Utils::key_auth_required() ) {
			return new WP_Error(
				'wpcom_migration_key_auth_unsupported',
				__( 'This site cannot verify public keys. Rotate the export secret instead.', 'wpcom-migration' ),
				array( 'status' => 501 )
			);
		}

		try {
			$public_key = PublicKeyServer::assert_valid_public_key( (string) $request['public_key'] );
		} catch ( InvalidArgumentException $exception ) {
			return new WP_Error(
				'wpcom_migration_invalid_public_key',
				$exception->getMessage(),
				array( 'status' => 400 )
			);
		}

		if ( ! Exporter::store_public_key( $public_key, 'api', (int) $request['blog_id'] ) ) {
			return new WP_Error(
				'wpcom_migration_public_key_not_stored',
				__( 'Failed to persist the public key.', 'wpcom-migration' ),
				array( 'status' => 500 )
			);
		}

		$key_id = Utils::public_key_fingerprint( $public_key );

		Exporter::record_event(
			'public_key_installed',
			array(
				'user_id' => get_current_user_id(),
				'key_id'  => $key_id,
			)
		);

		return new WP_REST_Response(
			array(
				'key_id'     => $key_id,
				'export_url' => $this->export_url(),
			),
			200
		);
	}

	/**
	 * Removes the stored public key once WordPress.com has finished with it.
	 *
	 * Removes it only if it is the key sent and, when it was installed with a
	 * blog_id, for that site, so a late call can't remove a newer key. Leaves
	 * any secret in place.
	 *
	 * @param WP_REST_Request $request The request, carrying public_key and blog_id.
	 * @return WP_REST_Response|WP_Error {removed: true}, {removed: false,
	 *                                   reason}, or a 400.
	 */
	public function remove_public_key( WP_REST_Request $request ) {
		try {
			$public_key = PublicKeyServer::assert_valid_public_key( (string) $request['public_key'] );
		} catch ( InvalidArgumentException $exception ) {
			return new WP_Error(
				'wpcom_migration_invalid_public_key',
				$exception->getMessage(),
				array( 'status' => 400 )
			);
		}

		$reason = Exporter::remove_public_key( $public_key, (int) $request['blog_id'] );
		if ( '' === $reason ) {
			return new WP_REST_Response( array( 'removed' => true ), 200 );
		}

		return new WP_REST_Response(
			array(
				'removed' => false,
				'reason'  => $reason,
			),
			200
		);
	}

	/**
	 * Someone who may migrate the site (see Access), authenticated by a
	 * Jetpack user token or by core.
	 *
	 * @return bool
	 */
	public function permission_check() {
		$user = wp_get_current_user();
		if ( ! $user || ! $user->exists() ) {
			return false;
		}

		// Two ways in, neither weaker than the other: a Jetpack user token
		// (WordPress.com calling a connected site) or core's own
		// authentication (an application password, or a cookie with a valid
		// REST nonce). A user set by anything else — a plugin forcing a
		// login on every request, say — is refused.
		if ( ! Rest_Authentication::is_signed_with_user_token() && ! self::is_wordpress_authenticated() ) {
			return false;
		}

		return Access::can_migrate( $user );
	}

	/**
	 * Whether core, not Jetpack, authenticated the current user: an
	 * application password validated on this request, or the REST cookie
	 * nonce, checked the way core's rest_cookie_check_errors() checks it.
	 *
	 * @return bool
	 */
	private static function is_wordpress_authenticated() {
		if ( Rest_Authentication::is_signed_with_user_token() || Rest_Authentication::is_signed_with_blog_token() ) {
			return false;
		}

		if ( null !== rest_get_authenticated_app_password() ) {
			return true;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- This is the nonce check.
		$nonce = null;
		if ( isset( $_REQUEST['_wpnonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) );
		} elseif ( isset( $_SERVER['HTTP_X_WP_NONCE'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) );
		}
		// phpcs:enable

		return null !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}
}
