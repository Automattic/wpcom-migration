<?php
/**
 * The "Connect and migrate" button's request to start once connected.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration;

/**
 * Remembers that the current user pressed "Connect and migrate", so the
 * screen they come back to after connecting starts the migration once.
 *
 * Only the button's nonced form post records the request; landing on the
 * screen never does. The record is per user and per site, lasts TTL, and the
 * return from WordPress.com consumes it whether or not a start follows. A
 * connect that ends anywhere else drops it. The
 * start itself still goes through Migration_Start::attempt(), which checks
 * everything again.
 */
class Start_After_Connect {

	/**
	 * User option, per site, holding when the button was pressed.
	 *
	 * @var string
	 */
	const USER_OPTION = 'wpcom_migration_start_after_connect';

	/**
	 * Seconds the request lasts: long enough to sign up on WordPress.com.
	 *
	 * @var int
	 */
	const TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Whether this request is the return that consumed a fresh record.
	 *
	 * @var bool
	 */
	private static $due = false;

	/**
	 * Records the current user's request.
	 */
	public static function remember() {
		update_user_option( get_current_user_id(), self::USER_OPTION, time() );
	}

	/**
	 * Deletes the current user's request.
	 */
	public static function forget() {
		delete_user_option( get_current_user_id(), self::USER_OPTION );
	}

	/**
	 * Deletes every user's request on this site. Runs on deactivation.
	 */
	public static function forget_all() {
		global $wpdb;

		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . self::USER_OPTION, '', true );
		self::$due = false;
	}

	/**
	 * Deletes the current user's request and notes for this request whether
	 * it was fresh. Called once, on the return from WordPress.com.
	 *
	 * @return bool Whether it was fresh.
	 */
	public static function consume() {
		$pressed = (int) get_user_option( self::USER_OPTION );
		self::forget();

		self::$due = $pressed > 0 && time() - $pressed <= self::TTL;
		return self::$due;
	}

	/**
	 * Whether this request consumed a fresh request: the screen then starts
	 * the migration, if it offers one.
	 *
	 * @return bool
	 */
	public static function is_due() {
		return self::$due;
	}
}
