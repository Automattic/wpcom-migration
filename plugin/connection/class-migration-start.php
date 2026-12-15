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
 * POST /migration-plugin/start creates the preview site and answers with the
 * export key; this site stores the key; POST /migration-plugin/run then has
 * WordPress.com copy the site. The key is stored before the run is asked for,
 * so WordPress.com never reaches the export endpoint ahead of it, and
 * WordPress.com never calls back into this site to install it.
 *
 * Off until the wpcom_migration_start_enabled filter turns it on. Even then,
 * offer() decides, for the screen and the handler alike, and never lets a
 * start replace a credential it did not store itself: a user who set up their
 * new site on WordPress.com, or pasted its key, migrates to it from there, as
 * before.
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
	 * Option holding the record of the last start from this site:
	 * { user_id, site_url, credential_id, run_requested, state }. See
	 * remember().
	 *
	 * @var string
	 */
	const RECORD_OPTION = 'wpcom_migration_start_record';

	/**
	 * Option held while a start is under way, so a second post waits its turn
	 * rather than racing the first to store a key. Holds when it was taken.
	 *
	 * @var string
	 */
	const LOCK_OPTION = 'wpcom_migration_start_lock';

	/**
	 * Seconds after which a lock is taken to be left behind by a request that
	 * died, and may be taken again.
	 *
	 * @var int
	 */
	const LOCK_TTL = 120;

	/**
	 * Seconds the start request may take: it creates a site on WordPress.com.
	 *
	 * @var int
	 */
	const START_TIMEOUT = 30;

	/**
	 * Seconds the run request may take: it only asks for the copy.
	 *
	 * @var int
	 */
	const RUN_TIMEOUT = 15;

	/**
	 * States the run request may answer with. Anything else is not understood.
	 *
	 * @var string[]
	 */
	const RUN_STATES = array( 'creating_site', 'running', 'paused', 'failed', 'completed' );

	/**
	 * Registers the form handler.
	 */
	public function __construct() {
		add_action( 'admin_post_' . self::START_ACTION, array( $this, 'handle_start' ) );
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
	}

	/**
	 * Whether starting here is switched on.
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
	 * What the screen offers the current user, and the handler allows.
	 *
	 * 'started' once their own start has asked WordPress.com to copy the
	 * site, while WordPress.com still names that site as theirs; 'start' when
	 * they may start, or ask again after a start of theirs went wrong; null
	 * otherwise, for the screen as it was before this class.
	 *
	 * A start is only offered where WordPress.com answered that no site of
	 * theirs is waiting, and where no credential is stored that some other
	 * setup put there: a key pasted from WordPress.com, one WordPress.com
	 * installed, or one another user's start stored.
	 *
	 * @return string|null
	 */
	public static function offer() {
		if ( ! self::is_enabled() || ! Connection::is_user_connected() ) {
			return null;
		}

		if ( self::is_own_start() ) {
			return self::record()['run_requested'] ? 'started' : 'start';
		}

		if ( self::has_foreign_credential() ) {
			return null;
		}

		return Continue_Url::is_unmatched() ? 'start' : null;
	}

	/**
	 * Starts the migration and redirects back to the screen with the result.
	 */
	public function handle_start() {
		$this->authorize();

		if ( ! self::is_enabled() ) {
			wp_safe_redirect( Connect_Page::page_url() );
			exit;
		}

		if ( ! Connection::is_user_connected() ) {
			self::redirect_with_notice( 'not_connected' );
		}

		// A post from a page loaded before the answer changed, or not from
		// the page at all, gets the screen as it is now.
		if ( 'start' !== self::offer() ) {
			wp_safe_redirect( Connect_Page::page_url() );
			exit;
		}

		if ( ! self::lock() ) {
			self::redirect_with_notice( 'failed', 'start_in_progress' );
		}

		// Leaving the page must not stop the request between storing the key
		// and asking for the run.
		ignore_user_abort( true );

		$status = self::start();
		self::unlock();

		if ( is_wp_error( $status ) ) {
			self::redirect_with_notice( 'failed', $status->get_error_code() );
		}

		self::redirect_with_notice( 'started' );
	}

	/**
	 * Asks WordPress.com to start the migration, stores the export key it
	 * answers with, and asks WordPress.com to run the migration. Asking again
	 * while a migration is under way answers with that one and its key.
	 *
	 * @return array|WP_Error The migration's status, or why it did not start.
	 */
	public static function start() {
		$status = self::request(
			'/migration-plugin/start',
			array(
				'source_url'      => home_url(),
				// The option holds the title HTML-escaped.
				'site_title'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'timezone_string' => wp_timezone_string(),
				'credential'      => Utils::key_auth_required() ? 'public_key' : 'secret',
			),
			self::START_TIMEOUT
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

		$site_url = self::site_url( $status );
		if ( null === $site_url ) {
			return new WP_Error( 'unexpected_response', 'WordPress.com answered with no site.' );
		}

		// Only a finished migration comes back without a key.
		if ( ! isset( $status['export_key'] ) ) {
			if ( 'completed' !== $status['state'] ) {
				return new WP_Error( 'unexpected_response', 'WordPress.com answered with no export key.' );
			}
			self::remember( $site_url, self::credential_id(), true, $status['state'] );
			return $status;
		}

		$installed = self::install_key( $status['export_key'] );
		if ( is_wp_error( $installed ) ) {
			return $installed;
		}

		// Recorded before the run is asked for, so that if asking fails, the
		// user may ask again: the key in place is then this start's own.
		self::remember( $site_url, self::credential_id(), false, $status['state'] );
		Continue_Url::forget();

		$run = self::request(
			'/migration-plugin/run',
			array(
				'source_url' => home_url(),
				'key_id'     => $installed,
			),
			self::RUN_TIMEOUT
		);

		if ( is_wp_error( $run ) ) {
			return $run;
		}

		if ( ! in_array( $run['state'], self::RUN_STATES, true ) ) {
			return new WP_Error( 'unexpected_response', 'WordPress.com answered with a state it should not have.' );
		}

		self::remember( $site_url, self::credential_id(), true, $run['state'] );

		return $run;
	}

	/**
	 * Stores the export key WordPress.com answered with, as the credential
	 * this host verifies.
	 *
	 * @param mixed $export_key { type, value } from the answer.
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

			// Our own fingerprint of what we stored, not one WordPress.com
			// sent: the run checks it against the key it configured.
			return Utils::public_key_fingerprint( Exporter::stored_public_key() );
		}

		if ( 'secret' !== $export_key['type'] ) {
			return new WP_Error( 'export_key_type_mismatch', 'This site verifies exports with a shared secret.' );
		}

		$secret = $export_key['value'];
		if ( 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $secret ) ) {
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
	 * Names the credential this host verifies, without holding it: the public
	 * key's fingerprint, or a hash of the secret. '' when none is stored.
	 *
	 * @return string
	 */
	private static function credential_id() {
		if ( Utils::key_auth_required() ) {
			$public_key = Exporter::stored_public_key();
			return '' === $public_key ? '' : 'key:' . Utils::public_key_fingerprint( $public_key );
		}

		$secret = Exporter::stored_secret();
		return '' === $secret ? '' : 'secret:' . hash( 'sha256', $secret );
	}

	/**
	 * Whether a credential is stored that the current user's start didn't
	 * store: one pasted or installed for a site set up on WordPress.com, or
	 * one another user's start stored. Starting would replace it.
	 *
	 * @return bool
	 */
	private static function has_foreign_credential() {
		$credential_id = self::credential_id();
		if ( '' === $credential_id ) {
			return false;
		}

		$record = self::record();
		return null === $record || get_current_user_id() !== $record['user_id'] || $credential_id !== $record['credential_id'];
	}

	/**
	 * Whether the record is the current user's start, the credential stored
	 * is the one it stored, and WordPress.com still names its site as the one
	 * waiting for them. Once the migration is done, or the site gone,
	 * WordPress.com names none, and the record no longer counts.
	 *
	 * @return bool
	 */
	private static function is_own_start() {
		$record = self::record();

		return null !== $record
			&& get_current_user_id() === $record['user_id']
			&& self::credential_id() === $record['credential_id']
			&& Continue_Url::destination() === $record['site_url'];
	}

	/**
	 * The site's address on WordPress.com in an answer: where the screen's
	 * button leads, the same address the destination lookup answers with.
	 *
	 * @param array $status The answer.
	 * @return string|null
	 */
	private static function site_url( array $status ) {
		$url = $status['site']['manage_url'] ?? null;

		return is_string( $url ) && 0 === strpos( $url, 'https://' ) ? $url : null;
	}

	/**
	 * POSTs to WordPress.com as the current user.
	 *
	 * @param string $path    Path under wpcom/v2.
	 * @param array  $body    The JSON body.
	 * @param int    $timeout Seconds the request may take.
	 * @return array|WP_Error The answer, carrying a state, or an error with
	 *                        WordPress.com's code. Its message is kept for
	 *                        logs; the screen shows only the code.
	 */
	private static function request( $path, array $body, $timeout ) {
		$response = Client::wpcom_json_api_request_as_user(
			$path,
			'2',
			array(
				'method'      => 'POST',
				'timeout'     => $timeout,
				// The endpoints never redirect.
				'redirection' => 0,
			),
			$body,
			'wpcom'
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpcom_unreachable', $response->get_error_message(), array( 'transport_code' => $response->get_error_code() ) );
		}

		$code   = (int) wp_remote_retrieve_response_code( $response );
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 ) {
			return new WP_Error(
				is_array( $answer ) && isset( $answer['code'] ) && is_string( $answer['code'] ) ? sanitize_key( $answer['code'] ) : 'wpcom_http_' . $code,
				is_array( $answer ) && isset( $answer['message'] ) && is_string( $answer['message'] ) ? $answer['message'] : '',
				array( 'status' => $code )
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

		// Jetpack Sync's own hook: it sends the list again.
		do_action( 'jetpack_sync_unlock_sync_callable' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Jetpack's hook.
	}

	/**
	 * Records the current user's start.
	 *
	 * @param string $site_url      The site's address on WordPress.com.
	 * @param string $credential_id What credential_id() names now.
	 * @param bool   $run_requested Whether WordPress.com was asked to copy.
	 * @param string $state         The state WordPress.com last answered with.
	 */
	private static function remember( $site_url, $credential_id, $run_requested, $state ) {
		update_option(
			self::RECORD_OPTION,
			array(
				'user_id'       => get_current_user_id(),
				'site_url'      => $site_url,
				'credential_id' => $credential_id,
				'run_requested' => $run_requested,
				'state'         => $state,
			),
			false
		);
	}

	/**
	 * The record of the last start from this site, if any.
	 *
	 * @return array|null
	 */
	public static function record() {
		$record = get_option( self::RECORD_OPTION );

		if ( ! is_array( $record ) || ! isset( $record['user_id'], $record['site_url'], $record['credential_id'], $record['run_requested'], $record['state'] ) ) {
			return null;
		}

		return $record;
	}

	/**
	 * Deletes the record. Runs when the site disconnects from WordPress.com.
	 */
	public static function forget() {
		delete_option( self::RECORD_OPTION );
	}

	/**
	 * Takes the lock, unless a start that isn't stale holds it.
	 *
	 * @return bool Whether this request holds it now.
	 */
	private static function lock() {
		$taken_at = get_option( self::LOCK_OPTION );
		if ( false !== $taken_at && time() - (int) $taken_at > self::LOCK_TTL ) {
			delete_option( self::LOCK_OPTION );
		}

		// add_option() inserts only where no row exists, so one request wins.
		return add_option( self::LOCK_OPTION, time(), '', false );
	}

	/**
	 * Releases the lock.
	 */
	private static function unlock() {
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * Renders the form that starts the migration, as the screen's primary
	 * button. The button disables itself once pressed, so a second press
	 * doesn't post again.
	 */
	public static function render_start_button() {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="this.querySelector( 'button' ).disabled = true;">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::START_ACTION ); ?>" />
			<?php wp_nonce_field( self::START_ACTION ); ?>
			<button type="submit" class="wpcom-migration-button">
				<?php esc_html_e( 'Migrate to WordPress.com', 'wpcom-migration' ); ?>
			</button>
		</form>
		<?php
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
	 * Stops a form post that is not a nonce-carrying request from someone
	 * who may migrate the site. See Access.
	 */
	private function authorize() {
		if ( ! Access::can_migrate() ) {
			wp_die( esc_html( Access::refusal() ) );
		}

		check_admin_referer( self::START_ACTION );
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
