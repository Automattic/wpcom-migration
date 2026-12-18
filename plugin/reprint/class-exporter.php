<?php
/**
 * Signed Reprint export.
 *
 * Modeled on Jetpack's Reprint_Exporter (Automattic/jetpack#52278).
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration\Reprint;

use RuntimeException;
use WordPress\Reprint\Server\HTTPServer;
use WordPress\Reprint\Server\PublicKeyServer;
use WordPress\Reprint\Server\RequestAuthenticator;
use WordPress\Reprint\Server\Utils;

/**
 * Owns the export credentials and answers ?reprint-api-wpcom-migration.
 */
class Exporter {

	/**
	 * Query argument that selects the export endpoint.
	 *
	 * @var string
	 */
	const QUERY_VAR = 'reprint-api-wpcom-migration';

	/**
	 * Option holding the HMAC shared secret.
	 *
	 * @var string
	 */
	const SECRET_OPTION = 'wpcom_migration_reprint_secret';

	/**
	 * Option holding the enrolled public key, in one-line form.
	 *
	 * @var string
	 */
	const PUBLIC_KEY_OPTION = 'wpcom_migration_reprint_public_key';

	/**
	 * Option holding how a key stored before PUBLIC_KEY_META_OPTION existed
	 * got here: 'api' or 'pasted'.
	 *
	 * @var string
	 */
	const PUBLIC_KEY_SOURCE_OPTION = 'wpcom_migration_reprint_public_key_source';

	/**
	 * Option holding the public key's metadata: key_id, source ('api' when
	 * WordPress.com installed it through the REST route, 'pasted' when an
	 * administrator pasted it into wp-admin), user_id, stored_at,
	 * last_used_at, nonce (random per store) and blog_id (the WordPress.com
	 * site it was installed for, or 0 when not given).
	 *
	 * @var string
	 */
	const PUBLIC_KEY_META_OPTION = 'wpcom_migration_reprint_public_key_meta';

	/**
	 * Option holding the secret's metadata, shaped like the public key's.
	 *
	 * @var string
	 */
	const SECRET_META_OPTION = 'wpcom_migration_reprint_secret_meta';

	/**
	 * Option holding when the public key expired, until a key is stored or
	 * deleted.
	 *
	 * @var string
	 */
	const PUBLIC_KEY_EXPIRED_OPTION = 'wpcom_migration_reprint_public_key_expired_at';

	/**
	 * Option set once credentials stored without metadata have been given it.
	 * After that, a credential without metadata of its own isn't live.
	 *
	 * @var string
	 */
	const META_UPGRADED_OPTION = 'wpcom_migration_reprint_meta_upgraded';

	/**
	 * Each credential's metadata option.
	 *
	 * @var string[]
	 */
	const META_OPTIONS = array(
		self::SECRET_OPTION     => self::SECRET_META_OPTION,
		self::PUBLIC_KEY_OPTION => self::PUBLIC_KEY_META_OPTION,
	);

	/**
	 * Seconds a credential stays after it was stored or last used.
	 *
	 * @var int
	 */
	const UNUSED_TTL = 30 * DAY_IN_SECONDS;

	/**
	 * Minimum seconds between writes of last_used_at. Every export chunk is a
	 * request.
	 *
	 * @var int
	 */
	const LAST_USE_INTERVAL = 10 * MINUTE_IN_SECONDS;

	/**
	 * The options only this class may write.
	 *
	 * @var string[]
	 */
	const GUARDED_OPTIONS = array(
		self::SECRET_OPTION,
		self::PUBLIC_KEY_OPTION,
		self::SECRET_META_OPTION,
		self::PUBLIC_KEY_META_OPTION,
		self::META_UPGRADED_OPTION,
	);

	/**
	 * Options earlier versions kept, deleted along with the credentials.
	 *
	 * @var string[]
	 */
	const OBSOLETE_OPTIONS = array(
		'wpcom_migration_reprint_secret_hash',
		'wpcom_migration_reprint_public_key_hash',
	);

	/**
	 * Clock-skew tolerance, in seconds, allowed for request signatures.
	 *
	 * @var int
	 */
	const CLOCK_SKEW = 300;

	/**
	 * Action fired for export events.
	 *
	 * @var string
	 */
	const EVENT_ACTION = 'wpcom_migration_reprint_export_event';

	/**
	 * Whether the exporter is in the middle of one of its own option writes.
	 *
	 * @var bool
	 */
	private static $writing_own_options = false;

	/**
	 * Registers the write veto and, on an export request, the handler.
	 *
	 * Runs at plugin-file load. The handler itself waits for plugins_loaded,
	 * once pluggable.php has defined the functions it may call. The lowest
	 * priority there is the earliest point the request can be answered.
	 */
	public static function maybe_init() {
		self::protect_options();

		// A deleted site's tables go with it; its place on the list must too,
		// or a later site given the same ID would start on it.
		add_action( 'wp_uninitialize_site', array( __CLASS__, 'delist_deleted_site' ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}

		add_action( 'plugins_loaded', array( new self(), 'handle_request' ), PHP_INT_MIN );
	}

	/**
	 * Blocks writes to the export options from anywhere but this class.
	 *
	 * Whoever sets one can export the whole site, since they pick the
	 * credential and can then sign their own requests. Allowed by where the
	 * write came from, not by who is logged in: the usual arbitrary-option-write
	 * bug is a form missing its nonce, running in an administrator's own
	 * session.
	 */
	public static function protect_options() {
		foreach ( self::GUARDED_OPTIONS as $option ) {
			// Last word: a later filter must not be able to reinstate the value.
			add_filter( "pre_update_option_{$option}", array( __CLASS__, 'veto_foreign_update' ), PHP_INT_MAX, 2 );
		}

		// add_option() has no filter that can cancel a write, only actions either
		// side of the insert, so stopping the request is the only lever.
		add_action( 'add_option', array( __CLASS__, 'veto_foreign_add' ), 10, 1 );

		// The network's list of sites with a credential. Network options have
		// no pre-insert action, but every add and update on a network runs
		// sanitize_option() before writing.
		add_filter( 'sanitize_option_' . Network_Sites::OPTION, array( __CLASS__, 'veto_foreign_network_write' ), PHP_INT_MAX );
	}

	/**
	 * Cancels a foreign update by handing back the value already stored.
	 *
	 * @param mixed $value     The incoming value.
	 * @param mixed $old_value The value currently stored.
	 * @return mixed The incoming value for our own writes, the stored one otherwise.
	 */
	public static function veto_foreign_update( $value, $old_value ) {
		return self::$writing_own_options ? $value : $old_value;
	}

	/**
	 * Cancels a foreign write to the network's site list by writing back the
	 * value already stored.
	 *
	 * @param mixed $value The incoming value.
	 * @return mixed The incoming value for our own writes, the stored one otherwise.
	 */
	public static function veto_foreign_network_write( $value ) {
		if ( self::$writing_own_options ) {
			return $value;
		}

		return get_site_option( Network_Sites::OPTION, array() );
	}

	/**
	 * Stops the request when something else tries to create a guarded option.
	 *
	 * @param string $option The option being added.
	 */
	public static function veto_foreign_add( $option ) {
		if ( ! in_array( $option, self::GUARDED_OPTIONS, true ) ) {
			return;
		}

		if ( self::$writing_own_options ) {
			return;
		}

		wp_die(
			esc_html__( 'Reprint export options can only be written by the Migrate to WordPress.com plugin.', 'wpcom-migration' ),
			esc_html__( 'Forbidden', 'wpcom-migration' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * Writes one of the export options with the guard held open.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value to store.
	 * @return bool Whether the value was changed.
	 */
	private static function write_option( $option, $value ) {
		self::$writing_own_options = true;
		try {
			if ( ! self::join_network_list() ) {
				return false;
			}

			return update_option( $option, $value, false );
		} finally {
			self::$writing_own_options = false;
		}
	}

	/**
	 * Puts the current site on the network's list, so that network
	 * deactivation reaches it. The connection calls this before it writes
	 * the site's WordPress.com tokens. Does nothing on a single site.
	 *
	 * @return bool Whether the site is on the list, or this is a single site.
	 */
	public static function enlist_current_site() {
		self::$writing_own_options = true;
		try {
			return self::join_network_list();
		} finally {
			self::$writing_own_options = false;
		}
	}

	/**
	 * Adds the current site to the network's list. A site joins with
	 * nothing stored, so that whatever was written while it was off the
	 * list never counts. Call it with the guard held open.
	 *
	 * @return bool Whether the site is on the list, or this is a single site.
	 */
	private static function join_network_list() {
		if ( ! is_multisite() || Network_Sites::has_current() ) {
			return true;
		}

		self::delete_credentials();
		return Network_Sites::add_current();
	}

	/**
	 * Takes a site off the network's list, with the guard held open.
	 *
	 * @param int $site_id The site's ID.
	 */
	private static function delist( $site_id ) {
		self::$writing_own_options = true;
		try {
			Network_Sites::remove( $site_id );
		} finally {
			self::$writing_own_options = false;
		}
	}

	/**
	 * Takes a site being deleted off the network's list.
	 *
	 * @param \WP_Site $site The site being deleted.
	 */
	public static function delist_deleted_site( $site ) {
		self::delist( (int) $site->blog_id );
	}

	/**
	 * Reports an export event.
	 *
	 * @param string $event   Event name.
	 * @param array  $context Details of the event.
	 */
	public static function record_event( $event, array $context = array() ) {
		/**
		 * Fires when the Reprint exporter serves, refuses, or changes state.
		 *
		 * A request the handler ignores fires nothing, and no event carries the
		 * secret or the signature.
		 *
		 * @param string $event   One of export_served, export_refused,
		 *                        secret_rotated, secret_removed,
		 *                        secret_expired, public_key_installed,
		 *                        public_key_removed, public_key_expired,
		 *                        credentials_discarded.
		 * @param array  $context Details of the event.
		 */
		do_action( 'wpcom_migration_reprint_export_event', $event, $context );
	}

	/**
	 * Discards any stored export credentials.
	 *
	 * Runs on plugin activation and deactivation, clearing whatever was
	 * written while protect_options() was not in place. On a network
	 * activation or deactivation, which runs on the main site only, it
	 * clears every site on the network's list and empties the list.
	 *
	 * @param bool $network_wide Whether WordPress is activating or
	 *                           deactivating the plugin for the whole network.
	 */
	public static function discard_credentials( $network_wide = false ) {
		if ( ! is_multisite() ) {
			self::discard_site_credentials();
			return;
		}

		if ( $network_wide ) {
			Network_Sites::drain( array( __CLASS__, 'discard_site_credentials' ) );
			// The main site may hold credentials written by something else.
			self::discard_site_credentials();
			return;
		}

		self::discard_site_credentials();
		self::delist( get_current_blog_id() );
	}

	/**
	 * Discards the current site's credentials and reports it.
	 */
	public static function discard_site_credentials() {
		if ( self::delete_credentials() ) {
			self::record_event(
				'credentials_discarded',
				array( 'boundary' => current_filter() )
			);
		}
	}

	/**
	 * Deletes the current site's credentials and the options kept with them.
	 *
	 * @return bool Whether a credential was deleted.
	 */
	private static function delete_credentials() {
		$had_any = false;
		foreach ( array_keys( self::META_OPTIONS ) as $option ) {
			$had_any = delete_option( $option ) || $had_any;
		}
		foreach ( self::META_OPTIONS as $option ) {
			delete_option( $option );
		}
		delete_option( self::PUBLIC_KEY_SOURCE_OPTION );
		delete_option( self::PUBLIC_KEY_EXPIRED_OPTION );
		foreach ( self::OBSOLETE_OPTIONS as $option ) {
			delete_option( $option );
		}
		return $had_any;
	}

	/**
	 * Discards the stored secret, leaving any public key in place.
	 */
	public static function discard_secret() {
		self::discard_credential( self::SECRET_OPTION, 'secret_removed' );
		delete_option( self::SECRET_META_OPTION );
	}

	/**
	 * Discards the stored public key, leaving any secret in place.
	 */
	public static function discard_public_key() {
		self::discard_credential( self::PUBLIC_KEY_OPTION, 'public_key_removed' );
		delete_option( self::PUBLIC_KEY_META_OPTION );
		delete_option( self::PUBLIC_KEY_SOURCE_OPTION );
		delete_option( self::PUBLIC_KEY_EXPIRED_OPTION );
	}

	/**
	 * Deletes one credential.
	 *
	 * @param string $option The credential's option.
	 * @param string $event  Event to report when anything was deleted.
	 */
	private static function discard_credential( $option, $event ) {
		if ( delete_option( $option ) ) {
			self::record_event( $event, array( 'user_id' => get_current_user_id() ) );
		}
	}

	/**
	 * Stores a shared secret.
	 *
	 * @param string $secret The new secret.
	 * @return bool Whether the secret is now stored.
	 */
	public static function store_secret( $secret ) {
		if ( ! is_string( $secret ) || '' === $secret ) {
			return false;
		}

		return self::store_credential( self::SECRET_OPTION, $secret, '' );
	}

	/**
	 * Stores a public key, replacing any key stored before.
	 *
	 * Takes the one-line form PublicKeyServer::assert_valid_public_key()
	 * returns. Saving a key leaves any secret in place.
	 *
	 * @param string $public_key The one-line public key.
	 * @param string $source     'api' or 'pasted'. See PUBLIC_KEY_META_OPTION.
	 * @param int    $blog_id    The WordPress.com site it is for, or 0.
	 * @return bool Whether the key is now stored.
	 */
	public static function store_public_key( $public_key, $source = 'pasted', $blog_id = 0 ) {
		if ( ! is_string( $public_key ) || '' === $public_key ) {
			return false;
		}

		if ( ! self::store_credential( self::PUBLIC_KEY_OPTION, $public_key, $source, $blog_id ) ) {
			return false;
		}

		delete_option( self::PUBLIC_KEY_SOURCE_OPTION );
		delete_option( self::PUBLIC_KEY_EXPIRED_OPTION );
		return true;
	}

	/**
	 * Stores a credential with new metadata, starting its clock now even when
	 * the value is unchanged.
	 *
	 * The metadata goes first, so until the credential lands the old one has
	 * metadata that isn't its own and isn't live.
	 *
	 * @param string $option  The credential's option.
	 * @param string $value   The credential.
	 * @param string $source  'api', 'pasted', or '' for unknown.
	 * @param int    $blog_id The WordPress.com site a public key is for, or 0.
	 * @return bool Whether the credential and its metadata are now stored.
	 */
	private static function store_credential( $option, $value, $source, $blog_id = 0 ) {
		self::upgrade_meta();

		return self::write_checked( self::META_OPTIONS[ $option ], self::new_meta( $option, $value, $source, $blog_id ) )
			&& self::write_checked( $option, $value );
	}

	/**
	 * Writes one of the export options and reads it back from the database.
	 * update_option() reports false for an unchanged value, and can miss a
	 * row another request deleted meanwhile.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value to store.
	 * @return bool Whether the option now holds the value.
	 */
	private static function write_checked( $option, $value ) {
		self::clear_option_cache( $option );
		self::write_option( $option, $value );
		self::clear_option_cache( $option );
		return get_option( $option ) === $value;
	}

	/**
	 * Drops an option from the object cache, so the next read goes to the
	 * database.
	 *
	 * @param string $option Option name.
	 */
	private static function clear_option_cache( $option ) {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Gives each credential stored without metadata its own, starting its clock
	 * now, so the upgrade doesn't cut off a running migration. Runs until the
	 * marker is set, and is safe to run twice: it only adds missing rows.
	 */
	private static function upgrade_meta() {
		if ( get_option( self::META_UPGRADED_OPTION ) ) {
			return;
		}

		foreach ( self::META_OPTIONS as $option => $meta_option ) {
			$value = get_option( $option );
			if ( ! is_string( $value ) || '' === $value ) {
				continue;
			}

			$meta            = self::new_meta( $option, $value, self::PUBLIC_KEY_OPTION === $option ? self::legacy_source() : '' );
			$meta['user_id'] = 0;
			self::add_option_if_missing( $meta_option, $meta );
		}

		self::write_option( self::META_UPGRADED_OPTION, true );
	}

	/**
	 * Metadata for a credential stored now.
	 *
	 * @param string $option  The credential's option.
	 * @param string $value   The credential.
	 * @param string $source  'api', 'pasted', or '' for unknown.
	 * @param int    $blog_id The WordPress.com site a public key is for, or 0.
	 * @return array
	 */
	private static function new_meta( $option, $value, $source, $blog_id = 0 ) {
		$meta = array(
			'key_id'       => self::credential_id( $option, $value ),
			'source'       => $source,
			'user_id'      => get_current_user_id(),
			'stored_at'    => time(),
			'last_used_at' => 0,
			// Tells apart two stores of one value in the same second, so a
			// conditional delete of the older can't hit the newer.
			'nonce'        => wp_generate_password( 12, false ),
		);
		if ( self::PUBLIC_KEY_OPTION === $option ) {
			$meta['blog_id'] = max( 0, (int) $blog_id );
		}
		return $meta;
	}

	/**
	 * Identifies a credential without revealing it: the key id for a public
	 * key, a hash prefix for a secret.
	 *
	 * @param string $option The credential's option.
	 * @param string $value  The credential.
	 * @return string
	 */
	private static function credential_id( $option, $value ) {
		if ( self::PUBLIC_KEY_OPTION === $option ) {
			try {
				return Utils::public_key_fingerprint( $value );
			} catch ( \InvalidArgumentException $exception ) {
				// Not a key Reprint can read; the hash below still tells values apart.
				unset( $exception );
			}
		}

		return substr( hash( 'sha256', $value ), 0, 16 );
	}

	/**
	 * A credential's metadata, or null when it has none of its own.
	 *
	 * @param string $option The credential's option.
	 * @param string $value  The credential.
	 * @return array|null
	 */
	private static function credential_meta( $option, $value ) {
		$meta = get_option( self::META_OPTIONS[ $option ] );
		if ( is_array( $meta ) && isset( $meta['key_id'], $meta['stored_at'] ) && self::credential_id( $option, $value ) === $meta['key_id'] ) {
			return $meta;
		}

		return null;
	}

	/**
	 * Adds an option only while no row holds it. add_option() would
	 * overwrite a row added since its read.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value to store.
	 * @return bool Whether the row was added.
	 */
	private static function add_option_if_missing( $option, $value ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- add_option() can't refuse an existing row.
		$added = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
				$option,
				maybe_serialize( $value )
			)
		);
		self::clear_option_cache( $option );

		return (bool) $added;
	}

	/**
	 * The stored secret, or '' for none. On a network, a site off the list
	 * has none, whatever its options hold.
	 *
	 * @return string
	 */
	public static function stored_secret() {
		return self::get_state()['has_secret'] ? (string) get_option( self::SECRET_OPTION ) : '';
	}

	/**
	 * The stored public key, or '' for none. On a network, a site off the
	 * list has none, whatever its options hold.
	 *
	 * @return string
	 */
	public static function stored_public_key() {
		return self::get_state()['has_public_key'] ? (string) get_option( self::PUBLIC_KEY_OPTION ) : '';
	}

	/**
	 * How the stored public key got here.
	 *
	 * @return string 'api', 'pasted', or '' when not recorded.
	 */
	public static function public_key_source() {
		$meta   = get_option( self::PUBLIC_KEY_META_OPTION );
		$source = is_array( $meta ) ? ( $meta['source'] ?? '' ) : '';
		return in_array( $source, array( 'api', 'pasted' ), true ) ? $source : '';
	}

	/**
	 * The source recorded for a key stored before PUBLIC_KEY_META_OPTION
	 * existed, or ''.
	 *
	 * @return string
	 */
	private static function legacy_source() {
		$source = get_option( self::PUBLIC_KEY_SOURCE_OPTION, '' );
		return in_array( $source, array( 'api', 'pasted' ), true ) ? $source : '';
	}

	/**
	 * Removes the stored public key once WordPress.com is done with it, if it
	 * is the key given and was installed for the site given, by deleting its
	 * metadata. A key installed without a site matches on the key alone. Any
	 * secret stays.
	 *
	 * @param string $public_key The one-line public key.
	 * @param int    $blog_id    The WordPress.com site it was installed for.
	 * @return string '' when removed, or why not: 'no_key', 'key_mismatch',
	 *                'blog_mismatch', or 'key_changed' when it changed under
	 *                the delete.
	 */
	public static function remove_public_key( $public_key, $blog_id ) {
		$stored = self::stored_public_key();
		if ( '' === $stored ) {
			return 'no_key';
		}
		if ( $stored !== $public_key ) {
			return 'key_mismatch';
		}

		$meta = self::credential_meta( self::PUBLIC_KEY_OPTION, $stored );
		if ( null === $meta ) {
			return 'key_changed';
		}

		$key_blog_id = (int) ( $meta['blog_id'] ?? 0 );
		if ( $key_blog_id > 0 && (int) $blog_id !== $key_blog_id ) {
			return 'blog_mismatch';
		}

		// Deletes only the metadata, which decides whether the key is live,
		// and only while it is the row read, as expiry does. The key's row
		// stays, unread, until the next store overwrites it.
		if ( ! self::delete_option_if( self::PUBLIC_KEY_META_OPTION, maybe_serialize( $meta ) ) ) {
			// An export may have recorded a use since the read. Retry once if
			// that is all that changed; a store since then leaves the key.
			$now = self::credential_meta( self::PUBLIC_KEY_OPTION, $stored );
			if ( null === $now || self::without_use( $now ) !== self::without_use( $meta )
				|| ! self::delete_option_if( self::PUBLIC_KEY_META_OPTION, maybe_serialize( $now ) ) ) {
				return 'key_changed';
			}
		}

		self::record_event(
			'public_key_removed',
			array(
				'user_id' => get_current_user_id(),
				'key_id'  => $meta['key_id'],
				'blog_id' => $key_blog_id,
			)
		);
		return '';
	}

	/**
	 * Metadata without its last use time, to compare two reads of it.
	 *
	 * @param array $meta The metadata.
	 * @return array
	 */
	private static function without_use( array $meta ) {
		unset( $meta['last_used_at'] );
		return $meta;
	}

	/**
	 * Whether the public key expired unused and no key was stored since.
	 *
	 * @return bool
	 */
	public static function public_key_expired() {
		return (bool) get_option( self::PUBLIC_KEY_EXPIRED_OPTION );
	}

	/**
	 * Validates a pasted public key, stores it in place of any other and
	 * records the enrollment.
	 *
	 * Does not check Utils::key_auth_required(). Callers do. A key that is
	 * not usable throws PublicKeyServer's InvalidArgumentException.
	 *
	 * @param string $pasted_key The sanitized pasted key text.
	 * @return bool True when the key is new, false when it was already enrolled.
	 * @throws Credential_Storage_Exception When the key could not be stored.
	 */
	public static function enroll_public_key( $pasted_key ): bool {
		$public_key = PublicKeyServer::assert_valid_public_key( $pasted_key );
		$unchanged  = self::stored_public_key() === $public_key;

		// Stored even when unchanged, which restarts its clock.
		if ( ! self::store_public_key( $public_key, 'pasted' ) ) {
			throw new Credential_Storage_Exception( 'The public key could not be stored.' );
		}

		if ( $unchanged ) {
			return false;
		}

		self::record_event(
			'public_key_installed',
			array(
				'user_id' => get_current_user_id(),
				'key_id'  => Utils::public_key_fingerprint( $public_key ),
			)
		);

		return true;
	}

	/**
	 * The state the screens render.
	 *
	 * The credential is the one this host verifies: the public key where
	 * Reprint requires keys, the secret elsewhere. The other one, if stored,
	 * counts for nothing.
	 *
	 * @return array {
	 *     @type bool $has_secret     Whether a secret is stored.
	 *     @type bool $has_public_key Whether a public key is stored.
	 *     @type bool $has_credential Whether the credential is stored, which
	 *                                turns the exporter on.
	 * }
	 */
	public static function get_state() {
		// On a network, a site off the list has no credential that counts.
		if ( is_multisite() && ! Network_Sites::has_current() ) {
			return array(
				'has_secret'     => false,
				'has_public_key' => false,
				'has_credential' => false,
			);
		}

		self::upgrade_meta();

		$has_secret     = '' !== self::live_credential( self::SECRET_OPTION );
		$has_public_key = '' !== self::live_credential( self::PUBLIC_KEY_OPTION );

		return array(
			'has_secret'     => $has_secret,
			'has_public_key' => $has_public_key,
			'has_credential' => Utils::key_auth_required() ? $has_public_key : $has_secret,
		);
	}

	/**
	 * The credential stored in an option, or '' for none.
	 *
	 * Its metadata decides: a credential is live only while its own metadata
	 * is there and it was stored or used within UNUSED_TTL. Expiry deletes
	 * just that metadata, here where every read goes, so no cron is needed.
	 * The credential's row stays, unread, until a store or discard replaces it.
	 *
	 * @param string $option The credential's option.
	 * @return string
	 */
	private static function live_credential( $option ) {
		$value = get_option( $option, '' );
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}

		// No metadata of its own: expired, or a store of another value is
		// under way.
		$meta = self::credential_meta( $option, $value );
		if ( null === $meta ) {
			return '';
		}

		if ( time() < max( (int) $meta['stored_at'], (int) ( $meta['last_used_at'] ?? 0 ) ) + self::UNUSED_TTL ) {
			return $value;
		}

		// Deletes only the row judged, so a store or use since the read makes
		// it miss, and only the request whose delete hit reports the expiry.
		if ( ! self::delete_option_if( self::META_OPTIONS[ $option ], maybe_serialize( $meta ) ) ) {
			return '';
		}

		if ( self::PUBLIC_KEY_OPTION === $option ) {
			update_option( self::PUBLIC_KEY_EXPIRED_OPTION, time(), false );
		}
		self::record_event(
			self::PUBLIC_KEY_OPTION === $option ? 'public_key_expired' : 'secret_expired',
			array(
				'key_id'       => $meta['key_id'],
				'stored_at'    => (int) $meta['stored_at'],
				'last_used_at' => (int) ( $meta['last_used_at'] ?? 0 ),
			)
		);
		return '';
	}

	/**
	 * Deletes an option only while it still holds the given stored value, so
	 * a value written meanwhile survives.
	 *
	 * @param string $option The option.
	 * @param string $value  The value as stored in the database.
	 * @return bool Whether the option was deleted.
	 */
	private static function delete_option_if( $option, $value ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- delete_option() can't make the delete conditional.
		$deleted = $wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => $option,
				'option_value' => $value,
			)
		);
		self::clear_option_cache( $option );

		return (bool) $deleted;
	}

	/**
	 * Records that a credential verified a request, at most once per
	 * LAST_USE_INTERVAL.
	 *
	 * Writes only over the metadata it read, and only when that is the
	 * verified credential's, so it can't undo a store made meanwhile.
	 *
	 * @param string $option The credential's option.
	 * @param string $key_id The verified credential's id. See credential_id().
	 */
	private static function record_use( $option, $key_id ) {
		$meta_option = self::META_OPTIONS[ $option ];
		$meta        = get_option( $meta_option );
		if ( ! is_array( $meta ) || ( $meta['key_id'] ?? null ) !== $key_id ) {
			return;
		}

		$now = time();
		if ( $now - (int) ( $meta['last_used_at'] ?? 0 ) < self::LAST_USE_INTERVAL ) {
			return;
		}

		$used                 = $meta;
		$used['last_used_at'] = $now;

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- update_option() can't make the update conditional.
		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $used ) ),
			array(
				'option_name'  => $meta_option,
				'option_value' => maybe_serialize( $meta ),
			)
		);
		self::clear_option_cache( $meta_option );
	}

	/**
	 * Handles the ?reprint-api-wpcom-migration request.
	 *
	 * Runs on plugins_loaded at the lowest priority, before caching and other
	 * plugins touch output. A request that ends here never reaches WordPress.
	 */
	public function handle_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}

		// Any origin: the client may run in a browser (Playground) from
		// deployments we cannot know ahead of time, and origin is no boundary
		// when every request must be signed anyway. Preflights come before
		// the signature check because browsers send them without credentials.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( $_SERVER['REQUEST_METHOD'] ) : '';
		if ( 'OPTIONS' === $request_method ) {
			$this->send_cors_headers();
			if ( ! headers_sent() ) {
				header( 'Allow: GET, POST, OPTIONS' );
			}
			$this->terminate();
			return;
		}

		$state       = self::get_state();
		$secret      = null;
		$public_keys = array();
		if ( $state['has_credential'] ) {
			$secret = $state['has_secret'] ? get_option( self::SECRET_OPTION ) : null;
			if ( $state['has_public_key'] ) {
				$public_key = get_option( self::PUBLIC_KEY_OPTION );

				$public_keys[ Utils::public_key_fingerprint( $public_key ) ] = $public_key;
			}

			$auth_failure = $this->verify_signature( $secret, $public_keys );
		} else {
			$auth_failure = self::not_set_up();
		}
		if ( null !== $auth_failure ) {
			// Reprint's client maps the reason to its message, and reads the
			// two not-set-up reasons as an answer only from a 503.
			$unconfigured = array( RequestAuthenticator::REASON_NOT_CONFIGURED, RequestAuthenticator::REASON_NO_KEYS_ENROLLED );
			$status       = in_array( $auth_failure['reason'], $unconfigured, true ) ? 503 : 403;
			$this->error( $status, $auth_failure['message'], $auth_failure['reason'] );
			return;
		}

		if ( Utils::key_auth_required() ) {
			self::record_use( self::PUBLIC_KEY_OPTION, (string) array_key_first( $public_keys ) );
		} else {
			self::record_use( self::SECRET_OPTION, self::credential_id( self::SECRET_OPTION, (string) $secret ) );
		}

		try {
			$options = $this->server_options();
		} catch ( RuntimeException $exception ) {
			$this->error( 400, $exception->getMessage(), 'multisite_unsupported' );
			return;
		}

		try {
			$this->serve_export( $options );
		} catch ( \InvalidArgumentException $exception ) {
			$this->error( 400, $exception->getMessage() );
			return;
		}

		self::record_event( 'export_served', array( 'endpoint' => $this->requested_endpoint() ) );
		$this->terminate();
	}

	/**
	 * The failure Reprint reports when no credential is stored, so a missing
	 * or expired one reads to the client as "not set up".
	 *
	 * @return array {
	 *     @type string $message Error description.
	 *     @type string $reason  Reprint's reason code.
	 * }
	 */
	private static function not_set_up() {
		if ( Utils::key_auth_required() ) {
			return array(
				'message' => 'Export not configured: this host requires key authentication and no keys are enrolled',
				'reason'  => RequestAuthenticator::REASON_NO_KEYS_ENROLLED,
			);
		}

		return array(
			'message' => 'Export not configured: no connection token is stored',
			'reason'  => RequestAuthenticator::REASON_NOT_CONFIGURED,
		);
	}

	/**
	 * The endpoint the client asked for, or 'unknown'.
	 *
	 * Matched against the set the export server accepts so an unexpected value
	 * cannot travel into a consumer's log.
	 *
	 * @return string
	 */
	protected function requested_endpoint() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$endpoint = isset( $_GET['endpoint'] ) ? sanitize_key( wp_unslash( $_GET['endpoint'] ) ) : '';

		$known = array( 'preflight', 'db_index', 'sql_chunk', 'file_index', 'file_fetch' );

		return in_array( $endpoint, $known, true ) ? $endpoint : 'unknown';
	}

	/**
	 * Verifies the current request's signature against the stored secret or
	 * public key. Reprint decides which scheme this host accepts.
	 *
	 * Seam so a test double can skip the real authenticator.
	 *
	 * @param string|null          $secret      The valid shared secret, or null.
	 * @param array<string,string> $public_keys Valid public keys by key id.
	 * @return array|null {
	 *     Null on success, otherwise the failure.
	 *
	 *     @type string $message Error description.
	 *     @type string $reason  Reprint's reason code, e.g. unknown_key or not_configured.
	 * }
	 */
	protected function verify_signature( $secret, array $public_keys ) {
		$authenticator = new RequestAuthenticator( $secret, $public_keys, self::CLOCK_SKEW );
		$error         = $authenticator->verify_globals();
		if ( null === $error ) {
			return null;
		}

		return array(
			'message' => $error,
			'reason'  => $authenticator->last_error_reason() ?? RequestAuthenticator::REASON_AUTH_FAILED,
		);
	}

	/**
	 * The options for HTTPServer. On a network, they limit the export to the
	 * site this request's URL belongs to; without them, Reprint would export
	 * the whole network.
	 *
	 * Built after the signature check: it runs SHOW TABLES, and its refusals
	 * describe the network's layout.
	 *
	 * @return array
	 * @throws RuntimeException When the network can't be exported one site at a time.
	 */
	protected function server_options() {
		$options = array( 'default_directory' => ABSPATH );
		if ( is_multisite() ) {
			$options['multisite'] = Multisite_Context::build();
		}
		return $options;
	}

	/**
	 * Streams the export response.
	 *
	 * Seam so a test double can skip a real export.
	 *
	 * @param array $options HTTPServer options, from server_options().
	 */
	protected function serve_export( array $options ) {
		$this->send_cors_headers();
		HTTPServer::serve( $options );
	}

	/**
	 * Emits no-cache and CORS headers the export client needs.
	 *
	 * Sent only with responses we produce, so a request that falls through to
	 * WordPress does not pick them up.
	 */
	protected function send_cors_headers() {
		if ( headers_sent() ) {
			return;
		}

		nocache_headers();

		header( 'Access-Control-Allow-Origin: *' );
		header( 'Access-Control-Allow-Methods: GET, POST, OPTIONS' );
		header( 'Access-Control-Allow-Headers: *' );
	}

	/**
	 * Sends a JSON error response and terminates.
	 *
	 * The body carries Reprint's auth_version, without which its client
	 * reports the plugin as outdated.
	 *
	 * @param int         $code    HTTP status code.
	 * @param string      $message Error description.
	 * @param string|null $reason  Machine-readable reason code, or null for none.
	 */
	protected function error( $code, $message, $reason = null ) {
		$context = array(
			'code'   => $code,
			'reason' => $message,
		);
		$body    = array(
			'error'        => $message,
			'code'         => $code,
			'auth_version' => Utils::AUTH_VERSION,
		);
		if ( null !== $reason ) {
			$context['reason_code'] = $reason;
			$body['reason']         = $reason;
		}

		self::record_event( 'export_refused', $context );

		$this->send_cors_headers();
		if ( ! headers_sent() ) {
			http_response_code( $code );
			header( 'Content-Type: application/json' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		echo json_encode( $body, JSON_FORCE_OBJECT );
		$this->terminate();
	}

	/**
	 * Terminates the request.
	 *
	 * Seam wrapping exit so a test double can record that the request ended.
	 */
	protected function terminate() {
		exit;
	}
}
