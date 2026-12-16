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
 * answer is theirs: it searches their sites. Asks on every page load, at most
 * once per request, and stores nothing, so a site set up on WordPress.com, or
 * WordPress.com answering again after a failure, shows on the next load. A
 * failed fetch leaves the button the default link. Only an answer of no match
 * counts as unmatched, so a failed fetch doesn't send anyone to start over.
 * Without a connected user nothing is asked: the screen only links to
 * WordPress.com for a connected user. On a network, each site asks for
 * itself, with its own URL.
 */
class Continue_Url {

	/**
	 * Transient name, before the user ID, in which earlier versions kept each
	 * user's answer. Nothing writes it now; forget() and forget_all() delete
	 * what is left.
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
	 * Seconds the request may take. Every load of the screen waits for it, but
	 * a slow WordPress.com answering is better than none: without an answer
	 * the screen can't offer the start.
	 *
	 * @var int
	 */
	const TIMEOUT = 10;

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
	 * Forgets this request's answer, so the next check asks again, and
	 * deletes what earlier versions stored for the current user. Runs when
	 * they authorize the connection or disconnect it, and around a start.
	 */
	public static function forget() {
		self::$destination = false;
		self::$unmatched   = false;
		delete_transient( self::transient() );
	}

	/**
	 * Deletes every user's answer that earlier versions stored, and the
	 * legacy site-wide one. Runs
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
	 * The fetched destination, noting whether WordPress.com answered that
	 * there is none.
	 *
	 * @return string|null
	 */
	private static function lookup() {
		$answer          = self::fetch();
		$destination     = null === $answer ? null : $answer['destination'];
		self::$unmatched = null !== $answer && null === $destination;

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
			'timeout'     => self::TIMEOUT,
			// Each hop gets its own timeout; the endpoint never redirects.
			'redirection' => 0,
		);

		$response = Client::wpcom_json_api_request_as_user( $path, '2', $args, null, 'wpcom' );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['matched'] ) || ! is_bool( $body['matched'] ) ) {
			return null;
		}

		$destination = null;
		if ( $body['matched'] ) {
			if ( ! isset( $body['url'] ) || ! is_string( $body['url'] ) || '' === $body['url'] ) {
				return null;
			}
			$destination = $body['url'];
		}

		return array( 'destination' => $destination );
	}
}
