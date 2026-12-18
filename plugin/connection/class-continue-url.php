<?php
/**
 * Where the screen's WordPress.com button leads, as WordPress.com decides.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

use Automattic\Jetpack\Connection\Client;

/**
 * Asks WordPress.com which of its sites this site is migrating into and
 * points the screen's button there.
 *
 * Fetches { matched, url } signed with the current user's token, since the
 * answer is theirs: it searches their sites. Takes only a WordPress.com
 * URL. Keeps the answer in a transient per user, briefly, so a slow
 * WordPress.com doesn't hold up every load of the screen, and a failed fetch
 * a little longer. A failed fetch leaves the button the default link. Only an
 * answer of no match counts as unmatched, so a failed fetch doesn't send
 * anyone to start over. Without a connected user nothing is asked: the
 * screen only links to WordPress.com for a connected user. On a network, each
 * site asks for itself, with its own URL.
 */
class Continue_Url {

	/**
	 * Transient name, before the user ID, holding { destination }, plus
	 * { unmatched } after an answer of no match.
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'wpcom_migration_continue_url_';

	/**
	 * The site-wide option holding { destination, expires_at } that versions
	 * before the per-user transient kept.
	 *
	 * @var string
	 */
	const LEGACY_OPTION = 'wpcom_migration_continue_url';

	/**
	 * Seconds the request may take unless Migration_Start::is_confirmed():
	 * with the start off, or before WordPress.com has answered a status. Only
	 * the button's link waits on it then, so a slow WordPress.com shouldn't
	 * hold up the screen.
	 *
	 * @var int
	 */
	const TIMEOUT = 2;

	/**
	 * Seconds the request may take while Migration_Start::is_confirmed(). A
	 * slow answer is better than none: without one the screen can't offer the
	 * start.
	 *
	 * @var int
	 */
	const START_TIMEOUT = 10;

	/**
	 * Seconds a matched site is kept. Short, so the screen stays close to
	 * WordPress.com's answer; every action asks again first anyway.
	 *
	 * @var int
	 */
	const MATCHED_TTL = MINUTE_IN_SECONDS;

	/**
	 * Seconds an answer of no match is kept. Shorter still, so a site set up
	 * on WordPress.com shows here soon; every action asks again first anyway.
	 *
	 * @var int
	 */
	const UNMATCHED_TTL = 15;

	/**
	 * Seconds a failed fetch is kept unless Migration_Start::is_confirmed(),
	 * so a WordPress.com that can't answer doesn't hold up every load.
	 *
	 * @var int
	 */
	const RETRY_AFTER = 5 * MINUTE_IN_SECONDS;

	/**
	 * Seconds a failed fetch is kept while Migration_Start::is_confirmed().
	 * Short, so one failure doesn't hide the start for long.
	 *
	 * @var int
	 */
	const START_RETRY_AFTER = 30;

	/**
	 * The destination for this request: a URL, null when there is none, or
	 * false until looked up.
	 *
	 * @var string|null|false
	 */
	private static $destination = false;

	/**
	 * Whether WordPress.com answered that no site of the user's is waiting.
	 *
	 * @var bool
	 */
	private static $unmatched = false;

	/**
	 * Filters wpcom_migration_continue_url.
	 *
	 * @param string $url The URL so far.
	 * @return string The destination site's URL, or $url when there is none.
	 */
	public static function filter( $url ) {
		return self::destination() ?? $url;
	}

	/**
	 * The destination site's URL, when WordPress.com matched one.
	 *
	 * @return string|null
	 */
	public static function destination() {
		if ( ! Connection::is_user_connected() ) {
			return null;
		}

		if ( false === self::$destination ) {
			self::$destination = self::lookup();
		}

		return self::$destination;
	}

	/**
	 * Whether WordPress.com answered that none of the user's sites is waiting
	 * for this one, rather than not answering at all.
	 *
	 * @return bool
	 */
	public static function is_unmatched() {
		return null === self::destination() && self::$unmatched;
	}

	/**
	 * Forgets the current user's answer, so the next check asks again. Runs
	 * when they authorize the connection or disconnect it, and around a start.
	 */
	public static function forget() {
		self::$destination = false;
		self::$unmatched   = false;
		delete_transient( self::transient() );
	}

	/**
	 * Deletes every user's stored answer, and the legacy site-wide one. Runs
	 * on deactivation, which removing the plugin always comes after. With a
	 * persistent object cache the transients aren't in the database; they run
	 * out with their ttl.
	 */
	public static function forget_all() {
		global $wpdb;

		self::$destination = false;
		self::$unmatched   = false;
		delete_option( self::LEGACY_OPTION );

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
	 * The current user's transient name.
	 *
	 * @return string
	 */
	public static function transient() {
		return self::TRANSIENT_PREFIX . get_current_user_id();
	}

	/**
	 * The stored destination while it is fresh, else a fetched one, noting
	 * whether WordPress.com answered that there is none.
	 *
	 * @return string|null
	 */
	private static function lookup() {
		$stored = get_transient( self::transient() );
		if ( is_array( $stored ) && array_key_exists( 'destination', $stored ) ) {
			$destination     = is_string( $stored['destination'] ) && Migration_Status::is_wordpress_com_url( $stored['destination'] ) ? $stored['destination'] : null;
			self::$unmatched = null === $destination && ! empty( $stored['unmatched'] );
			return $destination;
		}

		$answer          = self::fetch();
		$destination     = null === $answer ? null : $answer['destination'];
		self::$unmatched = null !== $answer && null === $destination;

		$value = array( 'destination' => $destination );
		if ( self::$unmatched ) {
			$value['unmatched'] = true;
			$ttl                = self::UNMATCHED_TTL;
		} else {
			$retry_after = Migration_Start::is_confirmed() ? self::START_RETRY_AFTER : self::RETRY_AFTER;
			$ttl         = null === $destination ? $retry_after : self::MATCHED_TTL;
		}
		set_transient( self::transient(), $value, $ttl );

		return $destination;
	}

	/**
	 * Asks WordPress.com, as the current user.
	 *
	 * @return array|null { destination }, null without a match, or null when
	 *                    the answer is missing or not understood.
	 */
	private static function fetch() {
		$path = add_query_arg( 'source_url', rawurlencode( home_url() ), '/migration-plugin/destination' );
		$args = array(
			'method'      => 'GET',
			'timeout'     => Migration_Start::is_confirmed() ? self::START_TIMEOUT : self::TIMEOUT,
			// Each hop gets its own timeout; the endpoint never redirects.
			'redirection' => 0,
		);

		// Certificate checks follow the connection's setting, unlike the start:
		// the host check on the URL keeps the link on WordPress.com anyway.
		$response = Client::wpcom_json_api_request_as_user( $path, '2', $args, null, 'wpcom' );

		if ( is_wp_error( $response ) ) {
			return null;
		}

		// A 401 is no answer, but may say this site's clock is wrong.
		Migration_Start::note_clock( $response );
		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['matched'] ) || ! is_bool( $body['matched'] ) ) {
			return null;
		}

		$destination = null;
		if ( $body['matched'] ) {
			// The screen links to it and the connect return redirects to it.
			if ( ! isset( $body['url'] ) || ! is_string( $body['url'] ) || ! Migration_Status::is_wordpress_com_url( $body['url'] ) ) {
				return null;
			}
			$destination = $body['url'];
		}

		return array( 'destination' => $destination );
	}
}
