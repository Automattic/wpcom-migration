<?php
/**
 * Starts the migration from this site: WordPress.com creates a preview site
 * and copies this site into it.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\Jetpack\Connection\Client;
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
 * On unless the wpcom_migration_start_enabled filter turns it off, and off
 * for a while whenever WordPress.com answers that its start is switched off
 * (see is_available()). Even then, can_start() decides, for the screen and
 * the handler alike: a user who set up their new site on WordPress.com, or
 * pasted its key, migrates to it from there, as before. can_retry() decides
 * whether a failed migration may be started again from here.
 */
class Migration_Start {

	/**
	 * The admin-post action that starts the migration.
	 *
	 * @var string
	 */
	const START_ACTION = 'wpcom_migration_start';

	/**
	 * Form field and route argument saying what a post is for: 'start' (the
	 * default) or 'retry'. A post only does what it asks for, so a Migrate
	 * form from an older page never tries a failed migration again.
	 *
	 * @var string
	 */
	const KIND_FIELD = 'kind';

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
	 * Option holding { user_id, started_at, blog_id, retry, failed_started_at }
	 * once a start from this site succeeded, until is_started() ends it.
	 * started_at is when it was written. blog_id names the site WordPress.com
	 * answered with, or is null when it named none. retry says it tried a
	 * failed migration again, and failed_started_at is when that failed run
	 * was queued, as the status said before the retry. While it holds, nobody
	 * may start again: not a second press before WordPress.com names the new
	 * site, and not another administrator, whose own start would replace the
	 * key.
	 *
	 * @var string
	 */
	const STARTED_OPTION = 'wpcom_migration_start_started';

	/**
	 * Most seconds a start is held, whatever the status says.
	 *
	 * @var int
	 */
	const STARTED_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Most seconds a start is held while its site is reported as not run yet:
	 * set up but not copying, or, for a retry, still the run that failed.
	 * After that the screen shows the status as it is, with Start migration
	 * or Try again.
	 *
	 * @var int
	 */
	const NOT_RUN_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Seconds the request may take. It creates a site on WordPress.com, which
	 * suggests allowing 15 to 20 seconds.
	 *
	 * @var int
	 */
	const TIMEOUT = 20;

	/**
	 * Refusals that may clear in a moment, whatever the HTTP status.
	 *
	 * @var string[]
	 */
	const RETRYABLE_CODES = array( 'preview_site_busy', 'migration_plugin_start_in_progress', 'site_migration_already_in_progress', self::NOT_QUEUED_CODE );

	/**
	 * WordPress.com's code for a start that set up the preview site and the
	 * run but couldn't queue the copy. Starting again queues it.
	 *
	 * @var string
	 */
	const NOT_QUEUED_CODE = 'site_migration_not_queued';

	/**
	 * WordPress.com's codes for a start already under way.
	 *
	 * @var string[]
	 */
	const ALREADY_STARTING_CODES = array( 'migration_plugin_start_in_progress', 'site_migration_already_in_progress' );

	/**
	 * Explained codes shown as a warning, not an error: nothing went wrong
	 * that waiting won't fix.
	 *
	 * @var string[]
	 */
	const WARNING_CODES = array( ...self::ALREADY_STARTING_CODES, self::NOT_QUEUED_CODE );

	/**
	 * Option holding the blog_id of the site on WordPress.com whose failed
	 * migration a start didn't try again: WordPress.com tries a failed one
	 * again once. 0 stands for a status naming no site. Cleared once that
	 * site's status is seen in another state, as when it runs again.
	 *
	 * @var string
	 */
	const RETRY_SPENT_OPTION = 'wpcom_migration_start_retry_spent';

	/**
	 * Our code for a start WordPress.com answered with the failed migration,
	 * not trying it again.
	 *
	 * @var string
	 */
	const RETRY_UNAVAILABLE_CODE = 'retry_unavailable';

	/**
	 * Codes whose notice links to the migration key.
	 *
	 * @var string[]
	 */
	const KEY_LINK_CODES = array( 'preview_site_unavailable', 'preview_site_blocked', Migration_Status::SOURCE_MISMATCH_CODE, self::RETRY_UNAVAILABLE_CODE );

	/**
	 * WordPress.com's code, with a 503, for a status or start while its start
	 * is switched off.
	 *
	 * @var string
	 */
	const ROUTES_DISABLED_CODE = 'migration_plugin_routes_disabled';

	/**
	 * WordPress's code, with a 404, for a route WordPress.com doesn't have
	 * yet. Its start is off then too.
	 *
	 * @var string
	 */
	const NO_ROUTE_CODE = 'rest_no_route';

	/**
	 * Option, per site, holding when WordPress.com last answered that its
	 * start is switched off. The switch is WordPress.com's, for everyone, so
	 * it isn't per user. It outlives ROUTES_DISABLED_TTL, so a status stored
	 * before it is never trusted again.
	 *
	 * @var string
	 */
	const ROUTES_DISABLED_OPTION = 'wpcom_migration_start_routes_disabled';

	/**
	 * Seconds the plugin trusts that answer before asking again.
	 *
	 * @var int
	 */
	const ROUTES_DISABLED_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Transient, per site, set when WordPress.com answers a status: its start
	 * is on. Only then do requests wait for WordPress.com as long as a start
	 * needs; otherwise they keep to the short waits of the start off.
	 *
	 * @var string
	 */
	const OFFERED_TRANSIENT = 'wpcom_migration_start_offered';

	/**
	 * Seconds that answer is trusted.
	 *
	 * @var int
	 */
	const OFFERED_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Our result for a start WordPress.com has switched off. Its notice says
	 * the user can still migrate on WordPress.com.
	 *
	 * @var string
	 */
	const UNAVAILABLE_RESULT = 'unavailable';

	/**
	 * Our result for a start WordPress.com answered with a migration that
	 * already completed. It created nothing.
	 *
	 * @var string
	 */
	const COMPLETED_RESULT = 'completed';

	/**
	 * Our code for a start WordPress.com turned down with a 401 while this
	 * site's clock is wrong (see note_clock()).
	 *
	 * @var string
	 */
	const CLOCK_CODE = 'site_clock_wrong';

	/**
	 * Most seconds this site's clock may differ from WordPress.com's before
	 * a 401 is put down to it.
	 *
	 * @var int
	 */
	const CLOCK_SKEW = 5 * MINUTE_IN_SECONDS;

	/**
	 * Transient, per site, set when a 401 from WordPress.com says this
	 * site's clock is wrong, and cleared by any other 401 or a success. The
	 * screen says so while it's set.
	 *
	 * @var string
	 */
	const CLOCK_TRANSIENT = 'wpcom_migration_clock_wrong';

	/**
	 * Seconds that answer is trusted.
	 *
	 * @var int
	 */
	const CLOCK_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Whether a start failed in this request, after which it asks
	 * WordPress.com nothing more.
	 *
	 * @var bool
	 */
	private static $failed_in_request = false;

	/**
	 * Registers the form handler.
	 */
	public function __construct() {
		add_action( 'admin_post_' . self::START_ACTION, array( $this, 'handle_start' ) );
		add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
	}

	/**
	 * Whether starting here is switched on. WordPress.com can still switch
	 * it off; see is_available().
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		/**
		 * Filters whether the screen starts the migration itself rather than
		 * sending the user to WordPress.com to start it. Return false to
		 * always send the user to WordPress.com.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'wpcom_migration_start_enabled', true );
	}

	/**
	 * Whether WordPress.com offers the start: it hasn't answered in the last
	 * ROUTES_DISABLED_TTL that its start is switched off. Reads only an
	 * option.
	 *
	 * @return bool
	 */
	public static function is_offered_by_wpcom() {
		$disabled_at = self::routes_disabled_at();
		return 0 === $disabled_at || time() - $disabled_at >= self::ROUTES_DISABLED_TTL;
	}

	/**
	 * When WordPress.com last answered that its start is switched off, or 0
	 * for never.
	 *
	 * @return int
	 */
	public static function routes_disabled_at() {
		return (int) get_option( self::ROUTES_DISABLED_OPTION, 0 );
	}

	/**
	 * Whether the start is available and WordPress.com answered a status in
	 * the last OFFERED_TTL, so it's worth waiting for its answers.
	 *
	 * @return bool
	 */
	public static function is_confirmed() {
		return self::is_available() && false !== get_transient( self::OFFERED_TRANSIENT );
	}

	/**
	 * Records that WordPress.com answered a status.
	 */
	public static function note_offered() {
		set_transient( self::OFFERED_TRANSIENT, time(), self::OFFERED_TTL );
	}

	/**
	 * Whether the screens offer the start: is_enabled() and
	 * is_offered_by_wpcom(). While it's false the plugin behaves as with the
	 * start off, except that its REST routes stay registered.
	 *
	 * @return bool
	 */
	public static function is_available() {
		return self::is_enabled() && self::is_offered_by_wpcom();
	}

	/**
	 * Records an answer from WordPress.com, if it says its start is switched
	 * off: a 503 with ROUTES_DISABLED_CODE, or a 404 with NO_ROUTE_CODE or no
	 * code, for a route it doesn't have. Any other answer, such as a 401 for
	 * a bad signature, isn't the switch.
	 *
	 * @param int    $http The HTTP status.
	 * @param string $code The error code, or '' for none.
	 * @return bool Whether it said so.
	 */
	public static function note_routes_disabled( $http, $code ) {
		$http = (int) $http;
		$off  = ( 503 === $http && self::ROUTES_DISABLED_CODE === $code )
			|| ( 404 === $http && in_array( $code, array( self::NO_ROUTE_CODE, '' ), true ) );
		if ( ! $off ) {
			return false;
		}

		update_option( self::ROUTES_DISABLED_OPTION, time(), false );
		delete_transient( self::OFFERED_TRANSIENT );
		return true;
	}

	/**
	 * Records whether an answer from WordPress.com says this site's clock is
	 * wrong, which spoils the timestamp every signed request carries: a 401
	 * whose Date header is more than CLOCK_SKEW from time(), or, without a
	 * usable Date header, a 401 refusing the signature as too old. Any other
	 * 401, or a success, clears the record.
	 *
	 * @param array|\WP_Error $response The response.
	 * @return bool Whether it said so.
	 */
	public static function note_clock( $response ) {
		if ( is_wp_error( $response ) ) {
			return false;
		}

		$http = (int) wp_remote_retrieve_response_code( $response );
		if ( 401 !== $http ) {
			if ( $http >= 200 && $http < 300 && self::is_clock_wrong() ) {
				delete_transient( self::CLOCK_TRANSIENT );
			}
			return false;
		}

		$date = wp_remote_retrieve_header( $response, 'date' );
		$time = is_string( $date ) && '' !== $date ? strtotime( $date ) : false;
		if ( false !== $time && $time > 0 ) {
			$wrong = abs( time() - $time ) > self::CLOCK_SKEW;
		} else {
			$answer = json_decode( wp_remote_retrieve_body( $response ), true );
			$wrong  = is_array( $answer ) && 'invalid_signature' === ( $answer['code'] ?? '' )
				&& 'The timestamp is too old.' === ( $answer['message'] ?? '' );
		}

		if ( $wrong ) {
			set_transient( self::CLOCK_TRANSIENT, time(), self::CLOCK_TTL );
		} elseif ( self::is_clock_wrong() ) {
			delete_transient( self::CLOCK_TRANSIENT );
		}
		return $wrong;
	}

	/**
	 * Whether WordPress.com recently turned down a request because this
	 * site's clock is wrong.
	 *
	 * @return bool
	 */
	public static function is_clock_wrong() {
		return false !== get_transient( self::CLOCK_TRANSIENT );
	}

	/**
	 * Whether the current user may start the migration here: may_offer(), no
	 * start under way, and either WordPress.com reports no migration of this
	 * site (none under way, waiting, completed or with its team) and no site
	 * of theirs waiting for it, or is_ready_in_preview().
	 *
	 * No answer counts as a no: starting a completed migration again would
	 * make a second site. The status is asked first; the destination only
	 * when the status reports none.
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
		if ( ! self::may_offer() || self::is_started() ) {
			return false;
		}

		if ( Migration_Status::reports_none() ) {
			return Continue_Url::is_unmatched();
		}

		$status = Migration_Status::current();
		return null !== $status && self::is_ready_in_preview( $status );
	}

	/**
	 * Whether a status is a migration set up into a live preview but not yet
	 * copying, and not with WordPress.com's team, as after a start answered
	 * with NOT_QUEUED_CODE. Starting again queues it.
	 *
	 * Without a live preview, the migration was set up another way, and a
	 * start would create a new preview site instead.
	 *
	 * @param array $status A status, as Migration_Status::current() gives it.
	 * @return bool
	 */
	private static function is_ready_in_preview( array $status ) {
		return 'ready' === $status['state'] && ! Migration_Status::is_assisted( $status ) && self::has_live_preview( $status );
	}

	/**
	 * Whether a status names a preview site that hasn't expired.
	 *
	 * @param array $status A status, as Migration_Status::current() gives it.
	 * @return bool
	 */
	private static function has_live_preview( array $status ) {
		$preview = $status['preview'];
		return null !== $preview && ( null === $preview['expires_at'] || $preview['expires_at'] > time() );
	}

	/**
	 * Whether the screen shows the old-address notice: WordPress.com refused
	 * the status with SOURCE_MISMATCH_CODE and may_offer() holds.
	 *
	 * The screen and the status route both use this, so the script only
	 * reloads to a screen that shows the notice.
	 *
	 * @return bool
	 */
	public static function shows_source_mismatch() {
		return self::may_offer() && Migration_Status::is_source_mismatch();
	}

	/**
	 * Whether the current user may try a failed migration again from here:
	 * the host allows starts, none is under way, and WordPress.com reports
	 * this user's migration failed, not with its team, into a preview site
	 * that hasn't expired, and no start has yet been answered with it. A
	 * stored key doesn't stop it: WordPress.com installed it for the run that
	 * failed.
	 *
	 * Without a live preview, a start would create a new preview site and
	 * replace the key, so a migration set up another way isn't tried again.
	 *
	 * @return bool
	 */
	public static function can_retry() {
		if ( ! self::host_allows() || self::is_started() ) {
			return false;
		}

		$status = Migration_Status::current();
		if ( null === $status || 'failed' !== $status['state'] || Migration_Status::is_assisted( $status ) ) {
			return false;
		}

		return self::has_live_preview( $status ) && ! self::is_retry_spent( $status['blog_id'] );
	}

	/**
	 * Forgets a spent retry once its site's status is seen in a state other
	 * than failed: a later failure may be tried again.
	 *
	 * @param array|null $status A status, as Migration_Status::current() gives it.
	 */
	public static function note_status( $status ) {
		if ( null === $status || 'failed' === $status['state'] ) {
			return;
		}

		if ( self::is_retry_spent( $status['blog_id'] ) ) {
			delete_option( self::RETRY_SPENT_OPTION );
		}
	}

	/**
	 * Whether a start was already answered with a site's failed migration.
	 *
	 * @param int|null $blog_id The site on WordPress.com, or null for none.
	 * @return bool
	 */
	private static function is_retry_spent( $blog_id ) {
		$spent = get_option( self::RETRY_SPENT_OPTION );
		return false !== $spent && (int) $spent === (int) $blog_id;
	}

	/**
	 * Whether a start could be offered before asking WordPress.com:
	 * host_allows(), and no migration key is stored.
	 *
	 * @return bool
	 */
	private static function may_offer() {
		return self::host_allows() && '' === Key_Page::stored_key();
	}

	/**
	 * Whether a user who connects could be offered a start: may_offer()
	 * without the connection. For the connect screen's "Connect and migrate".
	 *
	 * @return bool
	 */
	public static function may_offer_before_connecting() {
		return self::host_verifies() && '' === Key_Page::stored_key();
	}

	/**
	 * Whether host_verifies() and the user is connected.
	 *
	 * @return bool
	 */
	private static function host_allows() {
		return self::host_verifies() && Connection::is_user_connected();
	}

	/**
	 * Whether the start is available and the host verifies keys and
	 * certificates.
	 *
	 * @return bool
	 */
	private static function host_verifies() {
		return self::is_available()
			&& Utils::key_auth_required()
			&& ! (int) \Jetpack_Options::get_option( 'fallback_no_verify_ssl_certs' );
	}

	/**
	 * Whether a start from this site, by anyone, is under way. Never longer
	 * than STARTED_TTL.
	 *
	 * For the user who started, only their own status counts:
	 *
	 * - for the started site, the start holds while that site is reported as
	 *   not run yet (see holds_for()), for up to NOT_RUN_TTL, and ends as soon
	 *   as it's reported in any other state, as a failure with a newer
	 *   started_at;
	 * - for another site, it holds for up to NOT_RUN_TTL;
	 * - with no status, none, or a call-off it can't tie to a site,
	 *   WordPress.com hasn't caught up yet, and it holds.
	 *
	 * The status is each user's own, so anyone else can't read it. For them a
	 * stored key ends a start that isn't a retry, and a retry holds for up to
	 * NOT_RUN_TTL, as it starts with the failed run's key stored. Either way
	 * the record stays for the user who started.
	 *
	 * @return bool
	 */
	public static function is_started() {
		$started = get_option( self::STARTED_OPTION );
		if ( ! is_array( $started ) || ! isset( $started['started_at'] ) ) {
			return false;
		}

		$age = time() - (int) $started['started_at'];
		if ( $age > self::STARTED_TTL ) {
			self::forget();
			return false;
		}

		if ( ! isset( $started['user_id'] ) || get_current_user_id() !== (int) $started['user_id'] ) {
			return empty( $started['retry'] ) ? '' === Key_Page::stored_key() : $age <= self::NOT_RUN_TTL;
		}

		$status = Migration_Status::current();
		$site   = null === $status ? 'unknown' : self::site_of( $started, $status );
		if ( 'unknown' === $site ) {
			return true;
		}

		if ( $age <= self::NOT_RUN_TTL && ( 'other' === $site || self::not_run( $started, $status ) ) ) {
			return true;
		}

		self::forget();
		return false;
	}

	/**
	 * Whether a reported migration is the start under way's site, not run
	 * yet: ready, or for a retry, failed with the same started_at as before
	 * the retry. The screen shows such a start as started.
	 *
	 * @param array $status A status, as Migration_Status::current() gives it.
	 * @return bool
	 */
	public static function holds_for( array $status ) {
		$started = get_option( self::STARTED_OPTION );
		return self::is_started() && 'own' === self::site_of( $started, $status ) && self::not_run( $started, $status );
	}

	/**
	 * Which site a status reports, for a start: own (by blog_id, or, when
	 * the start named none, any site WordPress.com reports), other, or
	 * unknown (none, or a call-off it can't tie to a site).
	 *
	 * @param array $started The start's record.
	 * @param array $status  A status, as Migration_Status::current() gives it.
	 * @return string
	 */
	private static function site_of( array $started, array $status ) {
		if ( 'none' === $status['state'] ) {
			return 'unknown';
		}

		if ( ! isset( $started['blog_id'] ) ) {
			return 'cancelled' === $status['state'] ? 'unknown' : 'own';
		}

		if ( null === $status['blog_id'] ) {
			return 'unknown';
		}

		return (int) $started['blog_id'] === $status['blog_id'] ? 'own' : 'other';
	}

	/**
	 * Whether the started site's status says it hasn't run yet.
	 *
	 * @param array $started The start's record.
	 * @param array $status  The started site's status.
	 * @return bool
	 */
	private static function not_run( array $started, array $status ) {
		if ( empty( $started['retry'] ) ) {
			return 'ready' === $status['state'];
		}

		return 'failed' === $status['state'] && ( $started['failed_started_at'] ?? null ) === ( $status['started_at'] ?? null );
	}

	/**
	 * Where the screen's WordPress.com button leads when the status names no
	 * site: where WordPress.com says the migration goes, except after a start
	 * failed in this request, when asking it again could outlast the host's
	 * time limit.
	 *
	 * @return string
	 */
	public static function continue_url() {
		return self::$failed_in_request ? Connect_Page::SITES_URL : Connect_Page::continue_url();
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
	 * Deletes the record of a start.
	 */
	public static function forget() {
		delete_option( self::STARTED_OPTION );
	}

	/**
	 * Deletes the records of a start, of a spent retry, of WordPress.com's
	 * start being switched off and of a wrong clock. Runs on deactivation.
	 */
	public static function forget_all() {
		self::forget();
		delete_option( self::RETRY_SPENT_OPTION );
		delete_option( self::ROUTES_DISABLED_OPTION );
		delete_transient( self::OFFERED_TRANSIENT );
		delete_transient( self::CLOCK_TRANSIENT );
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

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize() checked it.
		$kind    = sanitize_key( wp_unslash( $_POST[ self::KIND_FIELD ] ?? '' ) );
		$outcome = self::attempt( $kind );
		self::redirect_with_notice( $outcome['result'], $outcome['code'] );
	}

	/**
	 * Starts the migration, or tries a failed one again (see can_retry()),
	 * for the form handler and Migration_Start_Route. Callers have already
	 * checked the user and nonce.
	 *
	 * @param string $kind 'retry' to try a failed migration again; anything
	 *                     else starts one.
	 * @return array { result, code }: result is started, not_connected,
	 *               not_offered, unavailable (WordPress.com's start is
	 *               switched off), completed (the migration already
	 *               completed), failed (retry may help) or refused; code is
	 *               WordPress.com's error code for a failure, CLOCK_CODE for
	 *               a 401 while this site's clock is wrong, or
	 *               RETRY_UNAVAILABLE_CODE when it won't try a failed one
	 *               again, else ''.
	 */
	public static function attempt( $kind = 'start' ) {
		if ( ! Connection::is_user_connected() ) {
			return array(
				'result' => 'not_connected',
				'code'   => '',
			);
		}

		if ( ! self::is_offered_by_wpcom() ) {
			return array(
				'result' => self::UNAVAILABLE_RESULT,
				'code'   => '',
			);
		}

		// Ask WordPress.com afresh: the stored status and destination may be
		// a minute old, and the user may have set up a site there since.
		// can_start() asks for the status first, and where the migration goes
		// only when the status reports none, so a slow or failed status
		// doesn't add a second wait.
		Continue_Url::forget();
		Migration_Status::forget();

		// A post from a page loaded before the answer changed, or not from
		// the page at all, gets the screen as it is now, and says why.
		$retry = 'retry' === $kind;
		if ( $retry ? ! self::can_retry() : ! self::can_start() ) {
			// The status may have just said WordPress.com's start is off.
			return array(
				'result' => self::is_offered_by_wpcom() ? 'not_offered' : self::UNAVAILABLE_RESULT,
				'code'   => '',
			);
		}
		$failed = $retry ? Migration_Status::current() : null;

		$started = self::start();

		if ( is_wp_error( $started ) && self::is_routes_disabled( $started ) ) {
			// Nothing started. The screen goes back to the start off, quietly.
			return array(
				'result' => self::UNAVAILABLE_RESULT,
				'code'   => '',
			);
		}

		if ( is_wp_error( $started ) ) {
			// WordPress.com may have started it anyway, as after a timeout, so
			// the next request asks again. This one keeps the answers it has,
			// and asks nothing more: that could outlast the host's time limit.
			delete_transient( Migration_Status::transient() );
			delete_transient( Continue_Url::transient() );
			self::$failed_in_request = true;
			return array(
				'result' => self::is_retryable( $started ) ? 'failed' : 'refused',
				'code'   => (string) $started->get_error_code(),
			);
		}

		// WordPress.com now names the new site, or still the one it had, and
		// reports its migration: drop this request's answers and the stored
		// status.
		Continue_Url::forget();
		Migration_Status::forget();

		// Answered with the failed migration: WordPress.com won't try it
		// again, so the screen offers the key instead.
		if ( 'failed' === $started['state'] ) {
			update_option( self::RETRY_SPENT_OPTION, (int) ( $started['blog_id'] ?? ( $failed['blog_id'] ?? 0 ) ), false );
			return array(
				'result' => 'refused',
				'code'   => self::RETRY_UNAVAILABLE_CODE,
			);
		}

		// Answered with a migration that already completed: WordPress.com
		// created nothing, and the status now reports it.
		if ( 'completed' === $started['state'] ) {
			return array(
				'result' => self::COMPLETED_RESULT,
				'code'   => '',
			);
		}

		update_option(
			self::STARTED_OPTION,
			array(
				'user_id'           => get_current_user_id(),
				'started_at'        => time(),
				'blog_id'           => $started['blog_id'] ?? ( $failed['blog_id'] ?? null ),
				'retry'             => $retry,
				'failed_started_at' => $failed['started_at'] ?? null,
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
	 * @return array|WP_Error { blog_id, state } once WordPress.com answered:
	 *                        the site it named, or null when it named none,
	 *                        and the migration's state; or why not.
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
			return new WP_Error( self::timed_out( $response ) ? 'wpcom_timeout' : 'wpcom_unreachable', $response->get_error_message(), array( 'transport_code' => $response->get_error_code() ) );
		}

		$code        = (int) wp_remote_retrieve_response_code( $response );
		$answer      = json_decode( wp_remote_retrieve_body( $response ), true );
		$clock_wrong = self::note_clock( $response );

		if ( $code >= 400 ) {
			$error_code = is_array( $answer ) && isset( $answer['code'] ) && is_string( $answer['code'] ) ? sanitize_key( $answer['code'] ) : 'wpcom_http_' . $code;
			if ( $clock_wrong ) {
				$error_code = self::CLOCK_CODE;
			}

			return new WP_Error( $error_code, '', array( 'status' => $code ) );
		}

		// WordPress.com's team has the migration, so nothing was started,
		// whatever the state.
		if ( $code >= 200 && $code < 300 && is_array( $answer ) && isset( $answer['assisted'] ) && true === $answer['assisted'] ) {
			return new WP_Error( 'migration_assisted', '', array( 'status' => $code ) );
		}

		if ( $code < 200 || $code >= 300 || ! is_array( $answer ) || ! isset( $answer['state'] ) || ! is_string( $answer['state'] ) ) {
			return new WP_Error( 'unexpected_response', '' );
		}

		return array(
			'blog_id' => isset( $answer['site']['blog_id'] ) && is_int( $answer['site']['blog_id'] ) && $answer['site']['blog_id'] > 0 ? $answer['site']['blog_id'] : null,
			'state'   => $answer['state'],
		);
	}

	/**
	 * Whether a start's error says WordPress.com's start is switched off, and
	 * if so records it.
	 *
	 * @param WP_Error $error Why the start failed.
	 * @return bool
	 */
	private static function is_routes_disabled( WP_Error $error ) {
		$data = $error->get_error_data();
		$http = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$code = (string) $error->get_error_code();

		// start() names an answer with no code by its status.
		return self::note_routes_disabled( $http, 'wpcom_http_' . $http === $code ? '' : $code );
	}

	/**
	 * Whether a request failed by timing out, rather than for a lasting reason
	 * such as a bad certificate. cURL reports error 28; other transports say
	 * "timed out".
	 *
	 * @param WP_Error $error Why the request failed.
	 * @return bool
	 */
	public static function timed_out( WP_Error $error ) {
		foreach ( $error->get_error_messages() as $message ) {
			if ( preg_match( '/\bcURL error 28\b|\btimed out\b/i', (string) $message ) ) {
				return true;
			}
		}
		return false;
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
	 * Whether trying again may help: WordPress.com was unreachable, failed,
	 * gave an unexpected answer, didn't accept the request's signature (a
	 * 401), asked to be asked later, or refused with one of RETRYABLE_CODES.
	 * Only the user retries; nothing here does.
	 *
	 * @param WP_Error $error Why the start failed.
	 * @return bool
	 */
	private static function is_retryable( WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		return 0 === $status || $status >= 500 || 401 === $status || 429 === $status
			|| in_array( $error->get_error_code(), self::RETRYABLE_CODES, true );
	}

	/**
	 * Renders the form that starts the migration. The button disables itself
	 * once pressed, so a second press doesn't post again.
	 *
	 * @param string $label     What the button reads; '' for the start screen's
	 *                          "Migrate to WordPress.com".
	 * @param string $kind      start, or retry to try a failed migration again.
	 * @param bool   $secondary Whether the button is a secondary one.
	 */
	public static function render_start_button( $label = '', $kind = 'start', $secondary = false ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="this.querySelector( 'button' ).disabled = true;">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::START_ACTION ); ?>" />
			<input type="hidden" name="<?php echo esc_attr( self::KIND_FIELD ); ?>" value="<?php echo esc_attr( 'retry' === $kind ? 'retry' : 'start' ); ?>" />
			<?php wp_nonce_field( self::START_ACTION ); ?>
			<button type="submit" class="wpcom-migration-button<?php echo $secondary ? ' wpcom-migration-button--secondary' : ''; ?>">
				<?php echo esc_html( '' !== $label ? $label : __( 'Migrate to WordPress.com', 'wpcom-migration' ) ); ?>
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
	 * The notice for a start's result.
	 *
	 * @param string $result The result from attempt().
	 * @param string $code   Error code for a failure, or ''.
	 * @return array|null { type: success|info|warning|error, message:
	 *                    escaped HTML, actions: [ { label, url } ] }, or
	 *                    null for none.
	 *                    actions repeat the message's key link for a script,
	 *                    which shows the message as plain text.
	 */
	public static function notice( $result, $code ) {
		$explained = in_array( $result, array( 'failed', 'refused' ), true ) ? self::explain_refusal( $code ) : '';

		if ( '' !== $explained ) {
			$message = $explained;
			$type    = in_array( $code, self::WARNING_CODES, true ) ? 'warning' : 'error';
		} elseif ( 'failed' === $result && 'wpcom_timeout' === $code ) {
			// WordPress.com may have started it anyway. Starting again is
			// safe: it answers with the migration under way.
			$message = '<strong>' . esc_html__( 'WordPress.com didn\'t answer in time, so your migration may still be starting.', 'wpcom-migration' ) . '</strong> '
				. esc_html__( 'Reload this page in a moment to see. If it hasn\'t started, it\'s safe to try again.', 'wpcom-migration' ) . ' '
				. sprintf(
					/* translators: %s: error code. */
					esc_html( Settings_Page::checked_format( __( 'Error code: %s.', 'wpcom-migration' ), 'Error code: %s.', 1 ) ),
					'<code>' . esc_html( $code ) . '</code>'
				);
			$type = 'warning';
		} elseif ( self::COMPLETED_RESULT === $result ) {
			$message = esc_html__( 'Your migration had already finished, so nothing new was started.', 'wpcom-migration' );
			$type    = 'info';
		} elseif ( 'started' === $result ) {
			$message = esc_html__( 'Your migration has started. We\'ll email you when your site is ready to preview.', 'wpcom-migration' );
			$type    = 'success';
		} elseif ( 'not_connected' === $result ) {
			$message = esc_html__( 'Connect this site to WordPress.com before you migrate it.', 'wpcom-migration' );
			$type    = 'error';
		} elseif ( self::UNAVAILABLE_RESULT === $result ) {
			$message = esc_html__( 'Starting a migration from here isn\'t available right now. You can still migrate on WordPress.com.', 'wpcom-migration' );
			$type    = 'info';
		} elseif ( 'not_offered' === $result ) {
			$message = esc_html__( 'The migration can\'t be started from here right now. Follow the steps below instead.', 'wpcom-migration' );
			$type    = 'warning';
		} elseif ( 'refused' === $result ) {
			$message = '<strong>' . esc_html__( 'WordPress.com could not start the migration.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: error code. */
					esc_html( Settings_Page::checked_format( __( 'Error code: %s. If it happens again, contact WordPress.com support with this code.', 'wpcom-migration' ), 'Error code: %s. If it happens again, contact WordPress.com support with this code.', 1 ) ),
					'<code>' . esc_html( '' !== $code ? $code : 'unknown' ) . '</code>'
				);
			$type = 'error';
		} elseif ( 'failed' === $result ) {
			$message = '<strong>' . esc_html__( 'The migration could not start.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: error code. */
					esc_html( Settings_Page::checked_format( __( 'Error code: %s. Try again in a moment.', 'wpcom-migration' ), 'Error code: %s. Try again in a moment.', 1 ) ),
					'<code>' . esc_html( '' !== $code ? $code : 'unknown' ) . '</code>'
				);
			$type = 'error';
		} else {
			return null;
		}

		$actions = array();
		if ( '' !== $explained && in_array( $code, self::KEY_LINK_CODES, true ) ) {
			$actions[] = array(
				'label' => __( 'Add Migration Key', 'wpcom-migration' ),
				'url'   => Key_Page::page_url(),
			);
		}

		return array(
			'type'    => $type,
			'message' => $message,
			'actions' => $actions,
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
		if ( self::CLOCK_CODE === $code ) {
			return self::clock_message();
		}

		if ( 'preview_site_limit_reached' === $code ) {
			return '<strong>' . esc_html__( 'WordPress.com can\'t create another preview site for your account.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: a link reading "WordPress.com". */
					esc_html( Settings_Page::checked_format( __( 'Confirm your email address, or keep or delete one of your preview sites on %s, then try again.', 'wpcom-migration' ), 'Confirm your email address, or keep or delete one of your preview sites on %s, then try again.', 1 ) ),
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

		if ( self::NOT_QUEUED_CODE === $code ) {
			return '<strong>' . esc_html__( 'WordPress.com has set up your site but couldn\'t start copying it yet.', 'wpcom-migration' ) . '</strong> '
				. esc_html__( 'Wait a moment, then press Start migration.', 'wpcom-migration' );
		}

		if ( in_array( $code, self::ALREADY_STARTING_CODES, true ) ) {
			return '<strong>' . esc_html__( 'WordPress.com is already starting this site\'s migration.', 'wpcom-migration' ) . '</strong> '
				. esc_html__( 'Reload this page in a moment to follow its progress.', 'wpcom-migration' );
		}

		// Previews unavailable or blocked for the account: the key still works.
		if ( in_array( $code, array( 'preview_site_unavailable', 'preview_site_blocked' ), true ) ) {
			return '<strong>' . esc_html__( 'WordPress.com can\'t create a preview site for this account.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: a link reading "Add Migration Key". */
					esc_html( Settings_Page::checked_format( __( 'You can still migrate by copying over the migration key: %s.', 'wpcom-migration' ), 'You can still migrate by copying over the migration key: %s.', 1 ) ),
					Settings_Page::key_link()
				) . ' '
				. sprintf(
					/* translators: %s: error code. */
					esc_html( Settings_Page::checked_format( __( 'For help, contact WordPress.com support with this code: %s.', 'wpcom-migration' ), 'For help, contact WordPress.com support with this code: %s.', 1 ) ),
					'<code>' . esc_html( $code ) . '</code>'
				);
		}

		if ( Migration_Status::SOURCE_MISMATCH_CODE === $code ) {
			return '<strong>' . esc_html__( 'WordPress.com has an old address for this site, so it can\'t start your migration from here.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: a link reading "Add Migration Key". */
					esc_html( Settings_Page::checked_format( __( 'You can still migrate by copying over the migration key: %s.', 'wpcom-migration' ), 'You can still migrate by copying over the migration key: %s.', 1 ) ),
					Settings_Page::key_link()
				);
		}

		if ( self::RETRY_UNAVAILABLE_CODE === $code ) {
			return '<strong>' . esc_html__( 'WordPress.com couldn\'t try your migration again.', 'wpcom-migration' ) . '</strong> '
				. sprintf(
					/* translators: %s: a link reading "Add Migration Key". */
					esc_html( Settings_Page::checked_format( __( 'You can still migrate by copying over the migration key: %s.', 'wpcom-migration' ), 'You can still migrate by copying over the migration key: %s.', 1 ) ),
					Settings_Page::key_link()
				);
		}

		if ( 'migration_assisted' === $code ) {
			return '<strong>' . esc_html__( 'WordPress.com\'s team is already taking care of this site\'s migration.', 'wpcom-migration' ) . '</strong> '
				. esc_html__( 'There\'s nothing to start here.', 'wpcom-migration' );
		}

		return '';
	}

	/**
	 * Renders a notice while is_clock_wrong(), unless the start's notice
	 * already says it.
	 */
	public static function render_clock_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A fixed value hides a read-only notice.
		$code = sanitize_key( wp_unslash( $_GET[ self::CODE_QUERY_ARG ] ?? '' ) );
		if ( ! self::is_clock_wrong() || self::CLOCK_CODE === $code ) {
			return;
		}

		echo '<div class="notice notice-error inline"><p>' . wp_kses_post( self::clock_message() ) . '</p></div>';
	}

	/**
	 * The message for a request WordPress.com turned down because this
	 * site's clock is wrong.
	 *
	 * @return string Escaped HTML.
	 */
	private static function clock_message() {
		return '<strong>' . esc_html__( 'This site\'s clock is wrong, so WordPress.com can\'t accept its requests.', 'wpcom-migration' ) . '</strong> '
			. esc_html__( 'Check the time on your site\'s server, or ask your web host to correct it, then try again.', 'wpcom-migration' );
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
	 *                       unavailable, completed, failed or refused.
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
