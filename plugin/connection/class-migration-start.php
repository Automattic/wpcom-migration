<?php
/**
 * Starts the migration from this site: WordPress.com creates a preview site
 * and copies this site into it.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\Jetpack\Connection\Client;
use Automattic\Jetpack\Connection\Plugin_Storage;
use Automattic\WPCOM_Migration\Reprint\Access;
use Automattic\WPCOM_Migration\Reprint\Key_Page;
use Automattic\WPCOM_Migration\Reprint\Settings_Page;
use WordPress\Reprint\Server\Utils;
use WP_Error;

/**
 * The Migrate button's form handler and the WordPress.com request behind it.
 *
 * One request, signed with the current user's token: POST
 * /migration-plugin/start, which creates the preview site and starts the
 * migration. This site sends no credential and receives none. WordPress.com
 * installs the export key afterwards through the REST route it already uses,
 * a request it signs as the same user, and copies the site once the key is in
 * place.
 *
 * Off until the wpcom_migration_start_enabled filter turns it on. Even then,
 * can_start() decides, for the screen and the handler alike: a user who set
 * up their new site on WordPress.com, or pasted its key, migrates to it from
 * there, as before.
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
	 * Option holding { user_id, started_at, blog_id } once a start from this
	 * site succeeded, until WordPress.com has installed the export key or
	 * STARTED_TTL has passed. blog_id names the new site WordPress.com
	 * answered with, or is null when it named none. While it holds, nobody may start again: not a
	 * second press before WordPress.com names the new site, and not another
	 * administrator, whose own start would replace the key.
	 *
	 * @var string
	 */
	const STARTED_OPTION = 'wpcom_migration_start_started';

	/**
	 * Seconds a start holds off another without WordPress.com installing the
	 * key, after which the start is taken to have gone nowhere.
	 *
	 * @var int
	 */
	const STARTED_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Seconds the request may take: it creates a site on WordPress.com.
	 *
	 * @var int
	 */
	const TIMEOUT = 30;

	/**
	 * Option holding the lock a start takes, so only one start from this
	 * site, by anyone, runs at a time: "<time taken>:<random token>". Never
	 * autoloaded, and only ever read and written in the table itself, so
	 * no cache, persistent or not, can show a stale copy.
	 *
	 * @var string
	 */
	const LOCK_OPTION = 'wpcom_migration_start_lock';

	/**
	 * Seconds after which a lock is taken to belong to a start that died
	 * without releasing it, and another start may take it over. Longer than
	 * a start can take: its status, destination and start requests.
	 *
	 * @var int
	 */
	const LOCK_TTL = 2 * MINUTE_IN_SECONDS;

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
	 * Whether the current user may start the migration here: the start is on,
	 * the host verifies keys and certificates, they are connected, no start
	 * from this site is under way, no migration key is stored, WordPress.com
	 * answered that no migration of this site is under way, waiting for them
	 * or completed, and it answered that no site of theirs is waiting. No
	 * answer is not that answer: a completed migration started again would
	 * make a second site. It asks for the status first, and where the
	 * migration goes only when the status reports none.
	 *
	 * A stored key belongs to a site set up on WordPress.com, pasted here or
	 * installed by WordPress.com, and so does a site WordPress.com names; the
	 * user migrates to it from there, as before. A host without OpenSSL gets
	 * its credential only by pasting, as before. A host where the connection
	 * skips certificate checks keeps the screen it had too: the start insists
	 * on them, and would fail there every time.
	 *
	 * @return bool
	 */
	public static function can_start() {
		return self::is_enabled()
			&& Utils::key_auth_required()
			&& ! (int) \Jetpack_Options::get_option( 'fallback_no_verify_ssl_certs' )
			&& Connection::is_user_connected()
			&& ! self::is_started()
			&& '' === Key_Page::stored_key()
			&& Migration_Status::reports_none()
			&& Continue_Url::is_unmatched();
	}

	/**
	 * Whether a start from this site, by anyone, is under way: it succeeded,
	 * and WordPress.com has neither installed the key since, nor reported to
	 * the user who started it that the migration it began was called off, nor
	 * taken longer than STARTED_TTL. Once the key is in place, the screen is
	 * the one for a site whose key WordPress.com installed.
	 *
	 * A call-off counts only for the user who started, and only for the site
	 * the start named: the status is each user's own, and may name an older
	 * migration.
	 *
	 * @return bool
	 */
	public static function is_started() {
		$started = get_option( self::STARTED_OPTION );
		if ( ! is_array( $started ) || ! isset( $started['started_at'] ) ) {
			return false;
		}

		$called_off = isset( $started['user_id'], $started['blog_id'] ) && get_current_user_id() === (int) $started['user_id']
			&& Migration_Status::is_cancelled_for( (int) $started['blog_id'] );

		if ( '' !== Key_Page::stored_key() || time() - (int) $started['started_at'] > self::STARTED_TTL || $called_off ) {
			self::forget();
			return false;
		}

		return true;
	}

	/**
	 * The site on WordPress.com the start under way named, or null when it
	 * named none or no start is under way.
	 *
	 * @return int|null
	 */
	public static function started_blog_id() {
		$started = get_option( self::STARTED_OPTION );
		return self::is_started() && isset( $started['blog_id'] ) ? (int) $started['blog_id'] : null;
	}

	/**
	 * Whether a reported migration is the one the start under way began: the
	 * start named its site, or named none.
	 *
	 * @param array $status A status, as Migration_Status::current() gives it.
	 * @return bool
	 */
	public static function owns( array $status ) {
		if ( ! self::is_started() ) {
			return false;
		}

		$blog_id = self::started_blog_id();
		return null === $blog_id || $blog_id === $status['blog_id'];
	}

	/**
	 * Deletes the record of a start. Runs on deactivation.
	 */
	public static function forget() {
		delete_option( self::STARTED_OPTION );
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

		$outcome = self::attempt();
		self::redirect_with_notice( $outcome['result'], $outcome['code'] );
	}

	/**
	 * Starts the migration for the current user, who may migrate the site
	 * and sent a valid nonce, while the start is switched on: the form
	 * handler's work, and the REST route's. See Migration_Start_Route.
	 *
	 * One start at a time, from this site: between asking WordPress.com
	 * whether a start is offered and recording one, a second start, from
	 * another tab or another administrator, would reach WordPress.com too.
	 * A start that finds another running gets already_starting, and sends
	 * WordPress.com nothing.
	 *
	 * @return array { result, code }: result is started, not_connected,
	 *               not_offered, already_starting (trying again shortly
	 *               may help), failed (trying again may help) or refused;
	 *               code is WordPress.com's error code for a failure, else ''.
	 */
	public static function attempt() {
		$lock = self::lock();
		if ( '' === $lock ) {
			return array(
				'result' => 'already_starting',
				'code'   => '',
			);
		}

		try {
			return self::attempt_locked();
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	 * Takes the start's lock: adds it, or takes over one older than
	 * LOCK_TTL. Not add_option(): it inserts with ON DUPLICATE KEY UPDATE,
	 * so two starts at once could both succeed. Here the table decides:
	 * the insert adds a row only if there is none, and a takeover replaces
	 * only the stale value it read, so of two starts at once, one wins.
	 * When the insert finds a lock that is gone by the time it is read, its
	 * holder released it in between, so the insert is tried once more.
	 *
	 * @return string The lock's value, to release it with, or '' when
	 *                another start holds it.
	 */
	private static function lock() {
		global $wpdb;

		// Not wp_generate_password(): sites can filter it through
		// `random_password`, and the token only has to be unique.
		$value  = time() . ':' . bin2hex( random_bytes( 6 ) );
		$insert = $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, $value );
		$select = $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_OPTION );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A lock lives in the table, never in a cache; both queries are prepared above.
		if ( 1 === (int) $wpdb->query( $insert ) ) {
			return $value;
		}

		$held = $wpdb->get_var( $select );
		if ( null === $held ) {
			return 1 === (int) $wpdb->query( $insert ) ? $value : '';
		}
		if ( time() - (int) $held <= self::LOCK_TTL ) {
			return '';
		}

		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, self::LOCK_OPTION, $held ) );
		// phpcs:enable

		return 1 === (int) $taken ? $value : '';
	}

	/**
	 * Releases the start's lock, if it is still the one lock() took: after
	 * LOCK_TTL, another start may have taken it over.
	 *
	 * @param string $value The lock's value, as lock() gave it.
	 */
	private static function unlock( $value ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock lives in the table, never in a cache.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::LOCK_OPTION, $value ) );
	}

	/**
	 * Deletes the record of a start and the start's lock. Runs on
	 * deactivation.
	 */
	public static function deactivate() {
		self::forget();
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * The work of attempt(), under its lock.
	 *
	 * @return array { result, code }, as attempt() gives it.
	 */
	private static function attempt_locked() {
		if ( ! Connection::is_user_connected() ) {
			return array(
				'result' => 'not_connected',
				'code'   => '',
			);
		}

		// Ask WordPress.com afresh: the stored status may be a minute old, and
		// the user may have set up a site there since. Where the migration
		// goes isn't stored; forgetting it drops this request's answer.
		// can_start() asks for the status first, and where the migration goes
		// only when the status reports none, so a slow or failed status
		// doesn't add a second wait.
		Continue_Url::forget();
		Migration_Status::forget();

		// A post from a page loaded before the answer changed, or not from
		// the page at all, gets the screen as it is now, and says why.
		if ( ! self::can_start() ) {
			return array(
				'result' => 'not_offered',
				'code'   => '',
			);
		}

		$started = self::start();

		// WordPress.com now names the new site, or still the one it had, and
		// reports its migration: drop this request's answers and the stored
		// status.
		Continue_Url::forget();
		Migration_Status::forget();

		if ( is_wp_error( $started ) ) {
			return array(
				'result' => self::is_retryable( $started ) ? 'failed' : 'refused',
				'code'   => (string) $started->get_error_code(),
			);
		}

		update_option(
			self::STARTED_OPTION,
			array(
				'user_id'    => get_current_user_id(),
				'started_at' => time(),
				'blog_id'    => $started['blog_id'],
			),
			false
		);

		return array(
			'result' => 'started',
			'code'   => '',
		);
	}

	/**
	 * Asks WordPress.com to create the preview site and start the migration.
	 * Asking again while a migration is under way answers with that one.
	 *
	 * @return array|WP_Error { blog_id } once WordPress.com has started it,
	 *                        naming the new site, or null when it named none;
	 *                        or why not.
	 */
	public static function start() {
		$body = array(
			'source_url'      => home_url(),
			// The option holds the title HTML-escaped.
			'site_title'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'timezone_string' => wp_timezone_string(),
		);

		// The connection package skips certificate checks on hosts where
		// registration once failed them. Not for this request. Last, so no
		// other filter turns them off again.
		add_filter( 'jetpack_client_verify_ssl_certs', array( __CLASS__, 'verify_ssl_certs' ), PHP_INT_MAX );
		$response = Client::wpcom_json_api_request_as_user(
			'/migration-plugin/start',
			'2',
			array(
				'method'      => 'POST',
				'timeout'     => self::TIMEOUT,
				'sslverify'   => true,
				// The endpoint never redirects.
				'redirection' => 0,
			),
			$body,
			'wpcom'
		);
		remove_filter( 'jetpack_client_verify_ssl_certs', array( __CLASS__, 'verify_ssl_certs' ), PHP_INT_MAX );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'wpcom_unreachable', $response->get_error_message(), array( 'transport_code' => $response->get_error_code() ) );
		}

		$code   = (int) wp_remote_retrieve_response_code( $response );
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code >= 400 ) {
			$error_code = is_array( $answer ) && isset( $answer['code'] ) && is_string( $answer['code'] ) ? sanitize_key( $answer['code'] ) : 'wpcom_http_' . $code;

			if ( 'source_not_ready' === $error_code ) {
				// WordPress.com doesn't know yet that this plugin is active,
				// as right after it was installed. Tell it again; the next
				// try finds it.
				self::announce_plugin();
			}

			return new WP_Error( $error_code, '', array( 'status' => $code ) );
		}

		if ( $code < 200 || $code >= 300 || ! is_array( $answer ) || ! isset( $answer['state'] ) || ! is_string( $answer['state'] ) ) {
			return new WP_Error( 'unexpected_response', '' );
		}

		return array(
			'blog_id' => isset( $answer['site']['blog_id'] ) && is_int( $answer['site']['blog_id'] ) && $answer['site']['blog_id'] > 0 ? $answer['site']['blog_id'] : null,
		);
	}

	/**
	 * Filters jetpack_client_verify_ssl_certs for the start's request. Its
	 * own callback, so removing it leaves any the site added in place.
	 *
	 * @return bool
	 */
	public static function verify_ssl_certs() {
		return true;
	}

	/**
	 * Whether trying again may help: WordPress.com couldn't be reached or
	 * failed, answered in a way it shouldn't, didn't know the plugin yet, was
	 * creating another preview site for the user, or asked to be asked later.
	 * Any other refusal stands.
	 *
	 * @param WP_Error $error Why the start failed.
	 * @return bool
	 */
	private static function is_retryable( WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		return 0 === $status || $status >= 500 || 429 === $status
			|| in_array( $error->get_error_code(), array( 'source_not_ready', 'preview_site_busy' ), true );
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
	 * Renders the notice for the last start, if any. A failure WordPress.com
	 * explains with a known error code gets a message of its own; any other
	 * shows its error code. Never WordPress.com's message.
	 */
	public static function render_result_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Fixed values select a read-only notice.
		$result = sanitize_key( wp_unslash( $_GET[ self::NOTICE_QUERY_ARG ] ?? '' ) );
		$code   = sanitize_key( wp_unslash( $_GET[ self::CODE_QUERY_ARG ] ?? '' ) );
		// phpcs:enable

		$notice = self::notice( $result, $code );
		if ( null === $notice ) {
			return;
		}

		echo '<div class="notice notice-' . esc_attr( $notice['type'] ) . ' inline is-dismissible"><p>' . wp_kses_post( $notice['message'] ) . '</p></div>';
	}

	/**
	 * The notice for a start's result: { type, message }, or null for none.
	 * The type is success, warning or error; the message is escaped HTML.
	 *
	 * @param string $result The result, as attempt() gives it.
	 * @param string $code   The error code alongside a failure, or ''.
	 * @return array|null
	 */
	public static function notice( $result, $code ) {
		$explained = in_array( $result, array( 'failed', 'refused' ), true ) ? self::explain_refusal( $code ) : '';

		if ( '' !== $explained ) {
			$message = $explained;
			$type    = 'error';
		} elseif ( 'started' === $result ) {
			$message = esc_html__( 'Your migration has started. We\'ll email you when your site is ready to preview.', 'wpcom-migration' );
			$type    = 'success';
		} elseif ( 'not_connected' === $result ) {
			$message = esc_html__( 'Connect this site to WordPress.com before you migrate it.', 'wpcom-migration' );
			$type    = 'error';
		} elseif ( 'not_offered' === $result ) {
			$message = esc_html__( 'The migration can\'t be started from here right now. Follow the steps below instead.', 'wpcom-migration' );
			$type    = 'warning';
		} elseif ( 'already_starting' === $result ) {
			$message = esc_html__( 'A migration is already being started from this site. Reload this page in a moment.', 'wpcom-migration' );
			$type    = 'warning';
		} elseif ( 'refused' === $result ) {
			$message = '<strong>' . esc_html__( 'WordPress.com could not start the migration.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: error code. */
					esc_html__( 'Error code: %s. If it happens again, contact WordPress.com support with this code.', 'wpcom-migration' ),
					'<code>' . esc_html( '' !== $code ? $code : 'unknown' ) . '</code>'
				);
			$type = 'error';
		} elseif ( 'failed' === $result ) {
			$message = '<strong>' . esc_html__( 'The migration could not start.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: error code. */
					esc_html__( 'Error code: %s. Try again in a moment.', 'wpcom-migration' ),
					'<code>' . esc_html( '' !== $code ? $code : 'unknown' ) . '</code>'
				);
			$type = 'error';
		} else {
			return null;
		}

		return array(
			'type'    => $type,
			'message' => $message,
		);
	}

	/**
	 * The message for a refusal WordPress.com explains with its error code,
	 * or '' for any other.
	 *
	 * @param string $code The error code.
	 * @return string Escaped HTML.
	 */
	private static function explain_refusal( $code ) {
		if ( 'preview_site_limit_reached' === $code ) {
			return '<strong>' . esc_html__( 'WordPress.com can\'t create another preview site for your account.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: a link reading "WordPress.com". */
					esc_html__( 'Confirm your email address, or keep or delete one of your preview sites on %s, then try again.', 'wpcom-migration' ),
					Settings_Page::wordpress_com_link()
				);
		}

		if ( 'preview_site_busy' === $code ) {
			return '<strong>' . esc_html__( 'Another preview site is being created for your account.', 'wpcom-migration' ) . '</strong> '
				. esc_html__( 'Wait a moment, then try again.', 'wpcom-migration' );
		}

		if ( 'preview_site_rate_limited' === $code ) {
			return '<strong>' . esc_html__( 'Too many preview sites were created recently.', 'wpcom-migration' ) . '</strong> '
				. esc_html__( 'Wait a while, then try again.', 'wpcom-migration' );
		}

		if ( 'preview_site_blocked' === $code ) {
			return '<strong>' . esc_html__( 'WordPress.com can\'t create a preview site for this account.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: error code. */
					esc_html__( 'Contact WordPress.com support with this code: %s.', 'wpcom-migration' ),
					'<code>' . esc_html( $code ) . '</code>'
				);
		}

		return '';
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
	 * Stops a request that is not a nonce-carrying form post from someone who
	 * may migrate the site. See Access.
	 */
	private function authorize() {
		if ( ! Access::can_migrate() ) {
			wp_die( esc_html( Access::refusal() ) );
		}

		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_die( esc_html__( 'Start the migration from the migration screen.', 'wpcom-migration' ), '', array( 'response' => 405 ) );
		}

		check_admin_referer( self::START_ACTION );
	}

	/**
	 * Redirects back to the screen with a result code and exits.
	 *
	 * @param string $result One of started, not_connected, not_offered,
	 *                       already_starting, failed or refused.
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
