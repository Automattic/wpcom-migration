<?php
/**
 * Starts the migration from this site: WordPress.com creates a preview site
 * and hands back the export key, which this site stores before WordPress.com
 * starts copying.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\Jetpack\Connection\Client;
use Automattic\Jetpack\Connection\Plugin_Storage;
use Automattic\WPCOM_Migration\Reprint\Access;
use Automattic\WPCOM_Migration\Reprint\Credential_Storage_Exception;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use InvalidArgumentException;
use WordPress\Reprint\Server\Utils;
use WP_Error;

/**
 * The Migrate button's form handler and the WordPress.com requests behind it.
 *
 * Starting takes two requests, both signed with the current user's token:
 * POST /migration-plugin/start creates the preview site, configures the
 * migration and answers with the export key; this site stores the key; POST
 * /migration-plugin/run then queues the copy. The key is stored before the
 * run is queued, so WordPress.com never reaches the export endpoint ahead of
 * it, and WordPress.com never calls back into this site to install it.
 *
 * Off until the wpcom_migration_start_enabled filter turns it on, and only
 * for a user WordPress.com has no site waiting for: one who set up their new
 * site there migrates to it from there, as before.
 */
class Migration_Start {

	/**
	 * The admin-post action that starts the migration.
	 *
	 * @var string
	 */
	const START_ACTION = 'wpcom_migration_start';

	/**
	 * Query argument carrying the result of a start back to the screen.
	 *
	 * @var string
	 */
	const NOTICE_QUERY_ARG = 'wpcom_migration_start_notice';

	/**
	 * Query argument carrying an error code alongside a failure result.
	 *
	 * @var string
	 */
	const CODE_QUERY_ARG = 'wpcom_migration_start_code';

	/**
	 * Option holding { status, fetched_at }: WordPress.com's last answer about
	 * this site's migration.
	 *
	 * @var string
	 */
	const STATUS_OPTION = 'wpcom_migration_start_status';

	/**
	 * Where a start may come from, for WordPress.com's attribution. The first
	 * is the default.
	 *
	 * @var string[]
	 */
	const REFS = array( 'plugin', 'jetpack-cta' );

	/**
	 * Seconds each request may take. Starting creates a site on WordPress.com.
	 *
	 * @var int
	 */
	const TIMEOUT = 30;

	/**
	 * Registers the form handler.
	 */
	public function __construct() {
		add_action( 'admin_post_' . self::START_ACTION, array( $this, 'handle_start' ) );
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
	}

	/**
	 * Whether the screen offers to start the migration here.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		/**
		 * Filters whether the screen starts the migration itself rather than
		 * sending the user to WordPress.com to start it.
		 *
		 * @param bool $enabled Default false.
		 */
		return (bool) apply_filters( 'wpcom_migration_start_enabled', false );
	}

	/**
	 * Starts the migration and redirects back to the screen with the result.
	 */
	public function handle_start() {
		if ( ! Access::can_migrate() ) {
			wp_die( esc_html( Access::refusal() ) );
		}

		check_admin_referer( self::START_ACTION );

		if ( ! self::is_enabled() ) {
			wp_safe_redirect( Connect_Page::page_url() );
			exit;
		}

		if ( ! Connection::is_user_connected() ) {
			self::redirect_with_notice( 'not_connected' );
		}

		// A user who set up their new site on WordPress.com migrates to it from
		// there, as the screen tells them. Only an answer of no site waiting
		// lets this start one, as the screen only offers it then, or a start
		// of this site's own being asked again.
		if ( null === self::stored_status() && ! Continue_Url::is_unmatched() ) {
			wp_safe_redirect( Connect_Page::page_url() );
			exit;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above.
		$ref = sanitize_key( wp_unslash( $_REQUEST['ref'] ?? '' ) );

		$status = self::start( $ref );
		if ( is_wp_error( $status ) ) {
			self::redirect_with_notice( 'failed', $status->get_error_code() );
		}

		self::redirect_with_notice( 'started' );
	}

	/**
	 * Asks WordPress.com to start the migration, stores the export key it
	 * answers with, and has WordPress.com run the migration. Asking again
	 * while a migration is under way answers with that one and its key.
	 *
	 * @param string $ref Where the start came from, one of REFS.
	 * @return array|WP_Error The migration's status, or why it did not start.
	 */
	public static function start( $ref = '' ) {
		$status = self::request(
			'/migration-plugin/start',
			array(
				'source_url'      => home_url(),
				'site_title'      => get_bloginfo( 'name' ),
				'timezone_string' => (string) get_option( 'timezone_string' ),
				'credential'      => Utils::key_auth_required() ? 'public_key' : 'secret',
				'ref'             => in_array( $ref, self::REFS, true ) ? $ref : self::REFS[0],
			)
		);

		if ( is_wp_error( $status ) ) {
			if ( 'source_not_ready' === $status->get_error_code() ) {
				// WordPress.com doesn't know yet that this plugin is active,
				// as right after it was installed. Tell it again; the next
				// try finds it.
				self::announce_plugin();
			}
			return $status;
		}

		// A finished migration needs no key.
		if ( ! isset( $status['export_key'] ) ) {
			self::remember( $status );
			return $status;
		}

		$key_id = self::install_key( $status['export_key'] );
		if ( is_wp_error( $key_id ) ) {
			return $key_id;
		}

		$status = self::request(
			'/migration-plugin/run',
			array(
				'source_url' => home_url(),
				'key_id'     => $key_id,
			)
		);

		if ( ! is_wp_error( $status ) ) {
			self::remember( $status );
			// The new site is now the one waiting; the screen's button asks afresh.
			Continue_Url::forget();
		}

		return $status;
	}

	/**
	 * Stores the export key WordPress.com answered with, as the credential
	 * this host verifies.
	 *
	 * @param mixed $export_key { type, value, key_id } from the answer.
	 * @return string|null|WP_Error The stored public key's id, null for a
	 *                              secret, or why it was not stored.
	 */
	private static function install_key( $export_key ) {
		if ( ! is_array( $export_key ) || ! isset( $export_key['type'], $export_key['value'] ) || ! is_string( $export_key['value'] ) ) {
			return new WP_Error( 'invalid_export_key', 'WordPress.com answered with no usable export key.' );
		}

		if ( Utils::key_auth_required() ) {
			if ( 'public_key' !== $export_key['type'] ) {
				return new WP_Error( 'export_key_type_mismatch', 'This site verifies exports with public keys.' );
			}

			try {
				Exporter::enroll_public_key( $export_key['value'], 'start' );
			} catch ( InvalidArgumentException $exception ) {
				return new WP_Error( 'invalid_export_key', $exception->getMessage() );
			} catch ( Credential_Storage_Exception $exception ) {
				return new WP_Error( 'credential_not_stored', $exception->getMessage() );
			}

			// Our own fingerprint of what we stored, not the one WordPress.com
			// sent: /run checks it against the key it configured.
			return Utils::public_key_fingerprint( Exporter::stored_public_key() );
		}

		if ( 'secret' !== $export_key['type'] ) {
			return new WP_Error( 'export_key_type_mismatch', 'This site verifies exports with a shared secret.' );
		}

		$secret = $export_key['value'];
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $secret ) ) {
			return new WP_Error( 'invalid_export_key', 'The shared secret is not 64 hexadecimal characters.' );
		}

		if ( Exporter::stored_secret() !== $secret ) {
			if ( ! Exporter::store_secret( $secret ) ) {
				return new WP_Error( 'credential_not_stored', 'The shared secret could not be stored.' );
			}
			Exporter::record_event( 'secret_installed', array( 'user_id' => get_current_user_id() ) );
		}

		return null;
	}

	/**
	 * POSTs to WordPress.com as the current user.
	 *
	 * @param string $path Path under wpcom/v2.
	 * @param array  $body The JSON body.
	 * @return array|WP_Error The answer, or an error carrying WordPress.com's
	 *                        code and its status, retry_after and reason.
	 */
	private static function request( $path, array $body ) {
		$response = Client::wpcom_json_api_request_as_user(
			$path,
			'2',
			array(
				'method'      => 'POST',
				'timeout'     => self::TIMEOUT,
				// The endpoints never redirect.
				'redirection' => 0,
			),
			$body,
			'wpcom'
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpcom_unreachable', $response->get_error_message() );
		}

		$code   = (int) wp_remote_retrieve_response_code( $response );
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 ) {
			$data = is_array( $answer ) && isset( $answer['data'] ) && is_array( $answer['data'] ) ? $answer['data'] : array();

			return new WP_Error(
				is_array( $answer ) && isset( $answer['code'] ) && is_string( $answer['code'] ) ? sanitize_key( $answer['code'] ) : 'wpcom_http_' . $code,
				is_array( $answer ) && isset( $answer['message'] ) && is_string( $answer['message'] ) ? $answer['message'] : '',
				array(
					'status'      => $code,
					'retry_after' => isset( $data['retry_after'] ) ? (int) $data['retry_after'] : null,
					'reason'      => isset( $data['reason'] ) && is_string( $data['reason'] ) ? sanitize_key( $data['reason'] ) : null,
				)
			);
		}

		if ( ! is_array( $answer ) || ! isset( $answer['state'] ) || ! is_string( $answer['state'] ) ) {
			return new WP_Error( 'unexpected_response', 'WordPress.com answered with no migration state.' );
		}

		return $answer;
	}

	/**
	 * Tells WordPress.com which plugins use the connection: through Sync when
	 * Jetpack runs it, else directly.
	 */
	private static function announce_plugin() {
		Plugin_Storage::update_active_plugins_option();

		// Jetpack Sync's own hook; it sends the list on this request's shutdown.
		do_action( 'jetpack_sync_unlock_sync_callable' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Jetpack's hook.
	}

	/**
	 * Stores WordPress.com's answer about the migration.
	 *
	 * @param array $status The answer.
	 */
	private static function remember( array $status ) {
		update_option(
			self::STATUS_OPTION,
			array(
				'status'     => $status,
				'fetched_at' => time(),
			),
			false
		);
	}

	/**
	 * WordPress.com's last answer about this site's migration, if any.
	 *
	 * @return array|null
	 */
	public static function stored_status() {
		$stored = get_option( self::STATUS_OPTION );

		return is_array( $stored ) && isset( $stored['status'] ) && is_array( $stored['status'] ) ? $stored['status'] : null;
	}

	/**
	 * Deletes the stored answer. Runs when the site leaves WordPress.com.
	 */
	public static function forget() {
		delete_option( self::STATUS_OPTION );
	}

	/**
	 * Renders the form that starts the migration, as the screen's primary
	 * button.
	 */
	public static function render_start_button() {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::START_ACTION ); ?>" />
			<?php wp_nonce_field( self::START_ACTION ); ?>
			<button type="submit" class="wpcom-migration-button">
				<?php esc_html_e( 'Migrate to WordPress.com', 'wpcom-migration' ); ?>
			</button>
		</form>
		<?php
	}

	/**
	 * The page where WordPress.com shows the migration, once it has a site.
	 *
	 * @return string|null
	 */
	public static function manage_url() {
		$status = self::stored_status();

		return isset( $status['site']['manage_url'] ) && is_string( $status['site']['manage_url'] ) ? $status['site']['manage_url'] : null;
	}

	/**
	 * Renders the notice for the last start, if any. A failure shows its
	 * error code, never WordPress.com's message.
	 */
	public static function render_result_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Fixed values select a read-only notice.
		$result = sanitize_key( wp_unslash( $_GET[ self::NOTICE_QUERY_ARG ] ?? '' ) );
		$code   = sanitize_key( wp_unslash( $_GET[ self::CODE_QUERY_ARG ] ?? '' ) );
		// phpcs:enable

		if ( 'started' === $result ) {
			$message = esc_html__( 'Your migration has started. We\'ll email you when your site is ready to preview.', 'wpcom-migration' );
			$type    = 'success';
		} elseif ( 'not_connected' === $result ) {
			$message = esc_html__( 'Connect this site to WordPress.com before you migrate it.', 'wpcom-migration' );
			$type    = 'error';
		} elseif ( 'failed' === $result ) {
			$message = '<strong>' . esc_html__( 'The migration could not start.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: error code. */
					esc_html__( 'Error code: %s. Try again in a moment.', 'wpcom-migration' ),
					'<code>' . esc_html( '' !== $code ? $code : 'unknown' ) . '</code>'
				);
			$type = 'error';
		} else {
			return;
		}

		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline is-dismissible"><p>' . wp_kses_post( $message ) . '</p></div>';
	}

	/**
	 * Drops the result from the address bar once the screen renders.
	 *
	 * @param string[] $args Query arguments wp-admin removes.
	 * @return string[]
	 */
	public function removable_query_args( $args ) {
		$args[] = self::NOTICE_QUERY_ARG;
		$args[] = self::CODE_QUERY_ARG;
		return $args;
	}

	/**
	 * Redirects back to the screen with a result code and exits.
	 *
	 * @param string $result One of started, not_connected, failed.
	 * @param string $code   Error code to show alongside a failure, if any.
	 */
	private static function redirect_with_notice( $result, $code = '' ) {
		$url = add_query_arg( self::NOTICE_QUERY_ARG, $result, Connect_Page::page_url() );
		if ( '' !== $code ) {
			$url = add_query_arg( self::CODE_QUERY_ARG, $code, $url );
		}

		wp_safe_redirect( $url );
		exit;
	}
}
