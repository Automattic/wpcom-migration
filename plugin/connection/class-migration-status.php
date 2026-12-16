<?php
/**
 * How the migration of this site is going, as WordPress.com reports it.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\Jetpack\Connection\Client;
use Automattic\WPCOM_Migration\Reprint\REST_Controller;
use Automattic\WPCOM_Migration\Reprint\Settings_Page;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Asks WordPress.com for the state of this site's migration, however it was
 * started, and serves it to the screen and to the screen's script.
 *
 * Fetches GET /migration-plugin/status signed with the current user's token,
 * since the answer is theirs: it looks at their sites. Checks certificates
 * whatever the connection's setting, as the start does. Keeps the answer in a
 * transient per user, for as long as WordPress.com says to wait before asking
 * again. A failed fetch counts as unknown, never as no migration, and isn't
 * stored: the next request asks again, so a slow or failed answer doesn't hide
 * the start. The screen's script, given no state, waits RETRY_AFTER before
 * asking again.
 *
 * One refusal is told apart: WordPress.com's address for this site isn't this
 * site's, as after a change of domain it hasn't heard of. Where a start
 * could otherwise be offered, the screen then says so, and the script stops
 * asking: asking again won't change it until the user acts. Elsewhere it is
 * only unknown. It isn't stored either, so the next visit asks.
 *
 * Everything in the answer is display data. Only the fields the screen shows
 * are kept, text is kept as plain text and escaped where it's printed, and
 * links are kept only when they lead to WordPress.com over https.
 */
class Migration_Status {

	/**
	 * Every state WordPress.com reports. An answer with another is not
	 * understood.
	 *
	 * @var string[]
	 */
	const STATES = array( 'none', 'ready', 'creating_site', 'running', 'paused', 'failed', 'completed', 'cancelled' );

	/**
	 * States in which the migration moves on its own, so the screen's script
	 * asks again until it changes.
	 *
	 * @var string[]
	 */
	const UNDER_WAY_STATES = array( 'creating_site', 'running' );

	/**
	 * The finding WordPress.com reports when it couldn't connect to this site
	 * to copy it: the user copies over the migration key instead.
	 *
	 * @var string
	 */
	const CONNECTION_FAILED_FINDING = 'source_connection_failed';

	/**
	 * States in which the migration stopped and waits for the user on
	 * WordPress.com.
	 *
	 * @var string[]
	 */
	const ATTENTION_STATES = array( 'paused', 'failed' );

	/**
	 * States in which WordPress.com's team still has a migration it says is
	 * assisted.
	 *
	 * @var string[]
	 */
	const ASSISTED_STATES = array( 'ready', 'creating_site', 'running', 'paused', 'failed' );

	/**
	 * The error code WordPress.com refuses the status, and the start, with
	 * when its address for this site isn't this site's.
	 *
	 * @var string
	 */
	const SOURCE_MISMATCH_CODE = 'migration_plugin_source_mismatch';

	/**
	 * Transient name, before the user ID, holding { status }: the trimmed
	 * answer. Versions from before #40 also kept null, for a failed fetch;
	 * that is now asked again.
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'wpcom_migration_status_';

	/**
	 * Seconds the screen's script waits before asking again after a failed
	 * fetch: longer than SETTLED_TTL, so an open screen doesn't ask a
	 * WordPress.com that can't answer often.
	 *
	 * @var int
	 */
	const RETRY_AFTER = 2 * MINUTE_IN_SECONDS;

	/**
	 * Seconds an answer is kept when WordPress.com doesn't say when to ask
	 * again: it has nothing under way. Short, so a migration set up on
	 * WordPress.com shows here soon.
	 *
	 * @var int
	 */
	const SETTLED_TTL = MINUTE_IN_SECONDS;

	/**
	 * Fewest seconds an answer is kept, and the script waits between asks.
	 *
	 * @var int
	 */
	const MIN_TTL = 5;

	/**
	 * Most seconds an answer is kept.
	 *
	 * @var int
	 */
	const MAX_TTL = HOUR_IN_SECONDS;

	/**
	 * Seconds the request may take. The screen waits for it, but at most once
	 * per request, and only while no answer is stored; a slow WordPress.com
	 * answering is better than none: an unknown status offers no start.
	 *
	 * @var int
	 */
	const TIMEOUT = 10;

	/**
	 * Hosts whose links the screen follows, and their subdomains.
	 *
	 * @var string[]
	 */
	const LINK_HOSTS = array( 'wordpress.com', 'wpcomstaging.com' );

	/**
	 * Most steps the progress screen lists. More are more than a list can
	 * show: the screen then shows steps of its own.
	 *
	 * @var int
	 */
	const MAX_STEPS = 30;

	/**
	 * Most characters kept of a step's label.
	 *
	 * @var int
	 */
	const MAX_LABEL_LENGTH = 100;

	/**
	 * Most characters kept of a message: the progress message, or the error.
	 *
	 * @var int
	 */
	const MAX_MESSAGE_LENGTH = 300;

	/**
	 * Script handle for migration-status.js.
	 *
	 * @var string
	 */
	const SCRIPT_HANDLE = 'wpcom-migration-status';

	/**
	 * The statuses looked up in this request, by site and user: an array, or
	 * null when unknown.
	 *
	 * @var array<string,array|null>
	 */
	private static $statuses = array();

	/**
	 * Whether WordPress.com refused the status in this request because its
	 * address for this site isn't this site's, by site and user.
	 *
	 * @var array<string,bool>
	 */
	private static $mismatches = array();

	/**
	 * Registers the script's route.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Registers GET wpcom-migration/v1/migration/status, the script's way to
	 * learn that the state changed, while the start is switched on.
	 */
	public static function register_routes() {
		if ( ! Migration_Start::is_enabled() ) {
			return;
		}

		register_rest_route(
			'wpcom-migration/v1',
			'/migration/status',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( __CLASS__, 'rest_status' ),
					'permission_callback' => array( new REST_Controller(), 'permission_check' ),
				),
			)
		);
	}

	/**
	 * Answers the script: the state, whether a start from this site is under
	 * way, whether WordPress.com's team has the migration (null when
	 * unknown), whether the screen says WordPress.com's address for this
	 * site isn't this site's (see Migration_Start::shows_source_mismatch()),
	 * what the progress screen shows (see shown(): the message, the steps,
	 * the current one and the percent), and when to ask again. A state of
	 * null means unknown, or not shown here.
	 *
	 * @return WP_REST_Response
	 */
	public static function rest_status() {
		$status   = self::current();
		$shown    = self::shown();
		$progress = self::progress( $shown );

		return new WP_REST_Response(
			array(
				'state'           => null === $status ? null : $status['state'],
				'message'         => null === $shown ? '' : $shown['message'],
				'started'         => Connection::is_user_connected() && Migration_Start::is_started(),
				'assisted'        => null === $status ? null : self::is_assisted( $status ),
				'source_mismatch' => Migration_Start::shows_source_mismatch(),
				'steps'           => $progress['steps'],
				'step'            => $progress['step'],
				'percent'         => $progress['percent'],
				'poll_after'      => self::poll_after( $status ),
			)
		);
	}

	/**
	 * The current user's status of this site's migration: { state, assisted,
	 * message, progress, error, findings, connection_failed, manage_url,
	 * blog_id, preview, domain, poll_after }, or null when it's unknown or
	 * not asked for. It is asked for only while the start is switched on and
	 * the user is connected. A status kept before assisted was kept has
	 * none; see is_assisted().
	 *
	 * @return array|null
	 */
	public static function current() {
		if ( ! Migration_Start::is_enabled() || ! Connection::is_user_connected() ) {
			return null;
		}

		$key = self::memo_key();
		if ( ! array_key_exists( $key, self::$statuses ) ) {
			$found                    = self::lookup();
			self::$statuses[ $key ]   = is_array( $found ) ? $found : null;
			self::$mismatches[ $key ] = self::SOURCE_MISMATCH_CODE === $found;
		}

		return self::$statuses[ $key ];
	}

	/**
	 * Whether WordPress.com refused the current user's status because its
	 * address for this site isn't this site's. The status is then unknown.
	 *
	 * @return bool
	 */
	public static function is_source_mismatch() {
		if ( null !== self::current() ) {
			return false;
		}

		return self::$mismatches[ self::memo_key() ] ?? false;
	}

	/**
	 * Whether a status says WordPress.com's team has a migration it's still
	 * working on: one of ASSISTED_STATES. Nothing is started, retried or
	 * keyed from here then. A completed one is shown as any other completed
	 * one, with its preview or its domain to connect; none or one called off
	 * as any other.
	 *
	 * @param array $status A status, as current() gives it.
	 * @return bool
	 */
	public static function is_assisted( array $status ) {
		return true === ( $status['assisted'] ?? false ) && in_array( $status['state'], self::ASSISTED_STATES, true );
	}

	/**
	 * Whether WordPress.com answered that no migration of this site is under
	 * way, waiting for the user or completed: none, or one called off. An
	 * unknown status is not that answer.
	 *
	 * @return bool
	 */
	public static function reports_none() {
		$status = self::current();
		return null !== $status && in_array( $status['state'], array( 'none', 'cancelled' ), true );
	}

	/**
	 * Whether WordPress.com reports a migration of this site that isn't over
	 * or called off: one under way, waiting for the user, or completed. The
	 * screen then shows it, and offers no start.
	 *
	 * @return bool
	 */
	public static function reports_migration() {
		$status = self::current();
		return null !== $status && ! in_array( $status['state'], array( 'none', 'cancelled' ), true );
	}

	/**
	 * Whether WordPress.com reports, to the current user, that the migration
	 * into a site was called off.
	 *
	 * @param int $blog_id The site on WordPress.com.
	 * @return bool
	 */
	public static function is_cancelled_for( $blog_id ) {
		$status = self::current();
		return null !== $status && 'cancelled' === $status['state'] && $blog_id === $status['blog_id'];
	}

	/**
	 * The status the progress screen shows: the current user's, when it is
	 * being prepared or copied, or it is the start under way here set up and
	 * waiting. Else null: the screen then shows a start's first step, with no
	 * percent, message or link of its own. A status for another migration,
	 * such as an older one called off, is never shown as this one's.
	 *
	 * The screen and the route both go by it, so they agree on what the
	 * script shows.
	 *
	 * @return array|null
	 */
	public static function shown() {
		$status = self::current();
		if ( null === $status ) {
			return null;
		}

		if ( in_array( $status['state'], self::UNDER_WAY_STATES, true ) ) {
			return $status;
		}

		return 'ready' === $status['state'] && Migration_Start::owns( $status ) ? $status : null;
	}

	/**
	 * What the progress bar shows for a status: { steps, step, percent }.
	 * steps are the labels in order and step the current one, counted from 1.
	 * percent is 0–100, or null when WordPress.com doesn't say; the bar then
	 * shows the step alone.
	 *
	 * WordPress.com's own steps when it gives them; else the same four steps
	 * it gives, with the current one from the state, so the bar doesn't
	 * change its steps once WordPress.com gives them. A start not yet set up,
	 * the new site being created, or set up and waiting is at the first step,
	 * Creating your site. A migration running is at the second, Checking your
	 * site, which is where WordPress.com's run begins: the bar never goes back
	 * a step when WordPress.com's own steps arrive.
	 *
	 * @param array|null $status A status, as current() gives it, or null when
	 *                           unknown.
	 * @return array
	 */
	public static function progress( $status ) {
		// A status kept before progress was kept has none.
		$progress = null === $status ? null : ( $status['progress'] ?? null );
		$percent  = null === $progress ? null : $progress['percent'];

		if ( null !== $progress && null !== $progress['steps'] ) {
			return array(
				'steps'   => $progress['steps'],
				'step'    => $progress['step'],
				'percent' => $percent,
			);
		}

		$state = null === $status ? 'none' : $status['state'];

		return array(
			'steps'   => array(
				__( 'Creating your site', 'wpcom-migration' ),
				__( 'Checking your site', 'wpcom-migration' ),
				__( 'Copying your site', 'wpcom-migration' ),
				__( 'Finishing up', 'wpcom-migration' ),
			),
			'step'    => 'running' === $state ? 2 : 1,
			'percent' => $percent,
		);
	}

	/**
	 * How the progress bar's text reads, for the screen and the script alike:
	 * step, with the step's number, the count and its label; percent, with
	 * the percent and that text.
	 *
	 * @return array{step: string, percent: string}
	 */
	public static function progress_formats() {
		return array(
			/* translators: 1: the current step's number, 2: how many steps there are, 3: the current step, such as "Copying your site". */
			'step'    => Settings_Page::checked_format( __( 'Step %1$d of %2$d: %3$s', 'wpcom-migration' ), 'Step %1$d of %2$d: %3$s', 3, true ),
			/* translators: 1: how far along the migration is, as a percent, 2: the current step, such as "Step 2 of 4: Checking your site". */
			'percent' => Settings_Page::checked_format( __( '%1$d%% · %2$s', 'wpcom-migration' ), '%1$d%% · %2$s', 2, true ),
		);
	}

	/**
	 * Seconds the script waits before asking again.
	 *
	 * @param array|null $status A status, or null when unknown.
	 * @return int
	 */
	public static function poll_after( $status ) {
		if ( null === $status ) {
			return self::RETRY_AFTER;
		}

		return null === $status['poll_after'] ? self::SETTLED_TTL : $status['poll_after'];
	}

	/**
	 * Deletes the current user's stored answer, so the next check asks
	 * again. Runs when a start succeeds or fails.
	 */
	public static function forget() {
		unset( self::$statuses[ self::memo_key() ], self::$mismatches[ self::memo_key() ] );
		delete_transient( self::transient() );
	}

	/**
	 * Deletes every user's stored answer. Runs on deactivation. With a
	 * persistent object cache the transients aren't in the database; they run
	 * out on their own.
	 */
	public static function forget_all() {
		global $wpdb;

		self::$statuses   = array();
		self::$mismatches = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No API deletes transients by prefix.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_' . self::TRANSIENT_PREFIX ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . self::TRANSIENT_PREFIX ) . '%'
			)
		);
	}

	/**
	 * The key of the current site and user's status in this request.
	 *
	 * @return string
	 */
	private static function memo_key() {
		return get_current_blog_id() . ':' . get_current_user_id();
	}

	/**
	 * The current user's transient name.
	 *
	 * @return string
	 */
	public static function transient() {
		return self::TRANSIENT_PREFIX . get_current_user_id();
	}

	/**
	 * Enqueues the script that asks again while the migration moves, and
	 * reloads the screen when its state changes, or, on the screen that says a
	 * start is under way, when it no longer is. The screen calls it while it
	 * renders; the script goes in the footer.
	 *
	 * @param string    $state    The state the screen shows: one of STATES.
	 * @param bool|null $started  Whether the screen says a start is under way,
	 *                            or null when the screen doesn't depend on it.
	 * @param bool      $assisted Whether the screen says WordPress.com's team
	 *                            has the migration: the script reloads once
	 *                            the answer differs.
	 */
	public static function enqueue_script( $state, $started = null, $assisted = false ) {
		$plugin_file = dirname( __DIR__ ) . '/wpcom_migration.php';
		$plugin_data = get_file_data( $plugin_file, array( 'Version' => 'Version' ) );
		$version     = '' !== $plugin_data['Version'] ? $plugin_data['Version'] : false;

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'connection/migration-status.js', $plugin_file ),
			array(),
			$version,
			true
		);
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'var wpcomMigrationStatus = ' . wp_json_encode(
				array(
					'url'       => rest_url( 'wpcom-migration/v1/migration/status' ),
					'nonce'     => wp_create_nonce( 'wp_rest' ),
					'state'     => $state,
					'started'   => $started,
					'formats'   => self::progress_formats(),
					'pollAfter' => self::poll_after( self::current() ),
					'assisted'  => $assisted,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * The stored status while it is fresh, else a fetched one. Only an answer
	 * is stored, never a failure, nor WordPress.com's refusal over the site's
	 * address: the next visit asks again.
	 *
	 * @return array|string|null The status, SOURCE_MISMATCH_CODE, or null when
	 *                           unknown.
	 */
	private static function lookup() {
		$stored = get_transient( self::transient() );
		if ( is_array( $stored ) && isset( $stored['status'] ) && is_array( $stored['status'] ) ) {
			return $stored['status'];
		}

		$status = self::fetch();
		if ( is_array( $status ) ) {
			set_transient( self::transient(), array( 'status' => $status ), self::poll_after( $status ) );
		}

		return $status;
	}

	/**
	 * Asks WordPress.com, as the current user.
	 *
	 * @return array|string|null The trimmed answer, SOURCE_MISMATCH_CODE when
	 *                           WordPress.com's address for this site isn't
	 *                           this site's, or null when the answer is missing
	 *                           or not understood.
	 */
	private static function fetch() {
		$path = add_query_arg( 'source_url', rawurlencode( home_url() ), '/migration-plugin/status' );

		// As for the start: certificates are checked, whatever the connection
		// package's fallback says.
		add_filter( 'jetpack_client_verify_ssl_certs', array( Migration_Start::class, 'verify_ssl_certs' ), PHP_INT_MAX );
		$response = Client::wpcom_json_api_request_as_user(
			$path,
			'2',
			array(
				'method'      => 'GET',
				'timeout'     => self::TIMEOUT,
				'sslverify'   => true,
				// The endpoint never redirects.
				'redirection' => 0,
			),
			null,
			'wpcom'
		);
		remove_filter( 'jetpack_client_verify_ssl_certs', array( Migration_Start::class, 'verify_ssl_certs' ), PHP_INT_MAX );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			$error = json_decode( wp_remote_retrieve_body( $response ), true );
			return $code >= 400 && is_array( $error ) && isset( $error['code'] ) && self::SOURCE_MISMATCH_CODE === $error['code'] ? self::SOURCE_MISMATCH_CODE : null;
		}

		return self::trim( json_decode( wp_remote_retrieve_body( $response ), true ) );
	}

	/**
	 * Keeps the fields the screen shows from an answer, each checked for its
	 * type, and links only to WordPress.com.
	 *
	 * @param mixed $answer The decoded answer.
	 * @return array|null The status, or null when the answer has no known state.
	 */
	private static function trim( $answer ) {
		if ( ! is_array( $answer ) || ! isset( $answer['state'] ) || ! in_array( $answer['state'], self::STATES, true ) ) {
			return null;
		}

		// Every finding counts for the connection failure, labelled or not;
		// up to ten labels are shown.
		$findings          = array();
		$connection_failed = false;
		if ( isset( $answer['findings'] ) && is_array( $answer['findings'] ) ) {
			foreach ( $answer['findings'] as $finding ) {
				if ( self::CONNECTION_FAILED_FINDING === self::text( $finding, 'code' ) ) {
					$connection_failed = true;
				}
				$label = self::text( $finding, 'label' );
				if ( '' !== $label && count( $findings ) < 10 ) {
					$findings[] = $label;
				}
			}
		}

		$preview = null;
		if ( isset( $answer['preview'] ) && is_array( $answer['preview'] ) ) {
			$expires_at = strtotime( self::text( $answer['preview'], 'expires_at' ) );
			$preview    = array(
				'share_url'  => self::link( $answer['preview'], 'share_url' ),
				'expires_at' => false === $expires_at ? null : $expires_at,
			);
		}

		$domain = null;
		if ( isset( $answer['domain'] ) && is_array( $answer['domain'] ) ) {
			$domain = array(
				'source_domain' => self::text( $answer['domain'], 'source_domain' ),
				'connect_url'   => self::link( $answer['domain'], 'connect_url' ),
			);
		}

		$poll_after = isset( $answer['poll_after'] ) && is_int( $answer['poll_after'] )
			? max( self::MIN_TTL, min( self::MAX_TTL, $answer['poll_after'] ) )
			: null;

		return array(
			'state'             => $answer['state'],
			// Only a true bool: WordPress.com's team has it.
			'assisted'          => isset( $answer['assisted'] ) && true === $answer['assisted'],
			'message'           => self::text( $answer['progress'] ?? null, 'message', self::MAX_MESSAGE_LENGTH ),
			'progress'          => self::trim_progress( $answer['progress'] ?? null ),
			'error'             => self::text( $answer['error'] ?? null, 'message', self::MAX_MESSAGE_LENGTH ),
			'findings'          => $findings,
			'connection_failed' => $connection_failed,
			'manage_url'        => self::link( $answer['site'] ?? null, 'manage_url' ),
			'blog_id'           => isset( $answer['site']['blog_id'] ) && is_int( $answer['site']['blog_id'] ) ? $answer['site']['blog_id'] : null,
			'preview'           => $preview,
			'domain'            => $domain,
			'poll_after'        => $poll_after,
		);
	}

	/**
	 * Keeps the progress bar's fields: { percent, step, steps }. percent is
	 * an integer clamped to 0–100, or null. steps are the labels, kept with
	 * step only when step is one of them and there are at most MAX_STEPS;
	 * else both are null.
	 *
	 * @param mixed $progress The answer's progress.
	 * @return array|null Null when the answer has none.
	 */
	private static function trim_progress( $progress ) {
		if ( ! is_array( $progress ) ) {
			return null;
		}

		$percent = isset( $progress['percent'] ) && is_int( $progress['percent'] )
			? max( 0, min( 100, $progress['percent'] ) )
			: null;

		$steps = array();
		if ( isset( $progress['steps'] ) && is_array( $progress['steps'] ) && count( $progress['steps'] ) <= self::MAX_STEPS ) {
			foreach ( $progress['steps'] as $step ) {
				$label = self::text( $step, 'label', self::MAX_LABEL_LENGTH );
				if ( '' === $label ) {
					// A step without a label can't be shown, nor the ones
					// counted after it.
					$steps = array();
					break;
				}
				$steps[] = $label;
			}
		}

		$step = isset( $progress['step'] ) && is_int( $progress['step'] ) ? $progress['step'] : 0;
		if ( array() === $steps || $step < 1 || $step > count( $steps ) ) {
			$steps = null;
			$step  = null;
		}

		return array(
			'percent' => $percent,
			'step'    => $step,
			'steps'   => $steps,
		);
	}

	/**
	 * A field's text, as plain text on one line, or '' when it isn't a string
	 * or isn't valid UTF-8. Tags are stripped, but characters such as < and &
	 * are kept as they are, not as entities: the screen escapes the text
	 * where it prints it, and the script puts it in as text.
	 *
	 * Answers kept by #37 and #38 hold entities, such as &lt;, which the script
	 * shows as written until they run out.
	 *
	 * @param mixed    $fields An array of fields, or anything else.
	 * @param string   $key    The field.
	 * @param int|null $max    Most characters kept, with an ellipsis in place
	 *                         of the rest, or null for no limit.
	 * @return string
	 */
	private static function text( $fields, $key, $max = null ) {
		if ( ! is_array( $fields ) || ! isset( $fields[ $key ] ) || ! is_string( $fields[ $key ] ) ) {
			return '';
		}

		$text = wp_check_invalid_utf8( $fields[ $key ] );
		$text = trim( (string) preg_replace( '/[\s\x00-\x1f\x7f]+/u', ' ', wp_strip_all_tags( $text ) ) );

		if ( null !== $max && mb_strlen( $text, 'UTF-8' ) > $max ) {
			$text = rtrim( mb_substr( $text, 0, $max - 1, 'UTF-8' ) ) . "\u{2026}";
		}

		return $text;
	}

	/**
	 * A field's link when it leads to WordPress.com over https, else ''.
	 *
	 * @param mixed  $fields An array of fields, or anything else.
	 * @param string $key    The field.
	 * @return string
	 */
	private static function link( $fields, $key ) {
		if ( ! is_array( $fields ) || ! isset( $fields[ $key ] ) || ! is_string( $fields[ $key ] ) ) {
			return '';
		}

		return self::is_wordpress_com_url( $fields[ $key ] ) ? $fields[ $key ] : '';
	}

	/**
	 * Whether a URL is https on one of LINK_HOSTS or their subdomains, with
	 * no credentials or port in it.
	 *
	 * @param string $url The URL.
	 * @return bool
	 */
	public static function is_wordpress_com_url( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || ! isset( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return false;
		}

		// Only what a browser reads as the same address: no backslashes,
		// whitespace or control characters for it to reinterpret.
		if ( 1 === preg_match( '#[\\\\\s\x00-\x1f\x7f]#', $url ) ) {
			return false;
		}

		$host = strtolower( $parts['host'] );
		foreach ( self::LINK_HOSTS as $allowed ) {
			if ( $host === $allowed || substr( $host, -strlen( '.' . $allowed ) ) === '.' . $allowed ) {
				return true;
			}
		}

		return false;
	}
}
