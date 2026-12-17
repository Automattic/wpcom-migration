<?php
/**
 * Drives the expiry of an unused export credential inside Playground, one
 * step per runPHP call. Export requests are signed for real and handed to
 * the exporter in process, which records its answer instead of sending it.
 *
 * @package wpcom-migration
 */

use Automattic\WPCOM_Migration\Connect_Page;
use Automattic\WPCOM_Migration\Reprint\Exporter;
use Automattic\WPCOM_Migration\Reprint\Key_Page;
use Automattic\WPCOM_Migration\Reprint\Manual_Page;
use Automattic\WPCOM_Migration\Reprint\REST_Controller;
use Automattic\WPCOM_Migration\Reprint\Settings_Page;
use WordPress\Reprint\Server\PublicKeyClient;
use WordPress\Reprint\Server\RequestAuthenticator;
use WordPress\Reprint\Server\Utils;

require_once __DIR__ . '/screen-steps.php';

// WordPress's fatal handler would swallow the message; print it to the log.
set_exception_handler(
	function ( $exception ) {
		file_put_contents( 'php://stderr', get_class( $exception ) . ': ' . $exception->getMessage() . "\n" );
		exit( 1 );
	}
);

/**
 * Plain option holding the private key the steps sign with.
 *
 * @var string
 */
const WPCOM_MIGRATION_E2E_PRIVATE_KEY = 'wpcom_migration_e2e_private_key';

/**
 * Runs one key expiry step.
 *
 * @param string $step Step name.
 * @throws RuntimeException When an expectation fails.
 */
function wpcom_migration_e2e_key_expiry_step( $step ) {
	require_once ABSPATH . 'wp-admin/includes/template.php';
	wp_set_current_user( 1 );
	$key_page = new Key_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' );

	switch ( $step ) {
		case 'paste-records-meta':
			list( , $public_key ) = PublicKeyClient::generate_keypair();
			wpcom_migration_e2e_post( Key_Page::CONNECT_ACTION, array( Key_Page::KEY_FIELD => Utils::public_key_to_pem( $public_key ) ) );
			wpcom_migration_e2e_expect_redirect( $key_page, Settings_Page::page_url(), $step );
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, Utils::public_key_fingerprint( $public_key ), 'pasted', 1, $step );
			if ( false !== get_option( Exporter::PUBLIC_KEY_SOURCE_OPTION ) ) {
				throw new RuntimeException( "Step '$step': the source belongs in the metadata now." );
			}
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_key( $key_page ), 'This key was installed by pasting it into wp-admin.', $step );
			break;

		case 'rest-install-records-meta':
			list( $private_key, $public_key ) = PublicKeyClient::generate_keypair();
			update_option( WPCOM_MIGRATION_E2E_PRIVATE_KEY, $private_key, false );
			$request = new WP_REST_Request( 'POST', '/wpcom-migration/v1/reprint/install-public-key' );
			$request->set_param( 'public_key', $public_key );
			$response = ( new REST_Controller() )->install_public_key( $request );
			if ( is_wp_error( $response ) ) {
				throw new RuntimeException( "Step '$step': " . $response->get_error_message() );
			}
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, Utils::public_key_fingerprint( $public_key ), 'api', 1, $step );
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render_key( $key_page ), 'This key was installed for you after connecting to WordPress.com.', $step );
			break;

		case 'export-records-use':
			$exporter = wpcom_migration_e2e_signed_export( wpcom_migration_e2e_key_client() );
			wpcom_migration_e2e_expect_served( $exporter, $step );
			$used = wpcom_migration_e2e_meta( Exporter::PUBLIC_KEY_OPTION )['last_used_at'];
			if ( abs( time() - $used ) > 5 ) {
				throw new RuntimeException( "Step '$step': a signed export should set last_used_at, got $used." );
			}

			// Within ten minutes of the last write: nothing is written.
			$recent = time() - 300;
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'last_used_at' => $recent ) );
			wpcom_migration_e2e_expect_served( wpcom_migration_e2e_signed_export( wpcom_migration_e2e_key_client() ), $step );
			if ( wpcom_migration_e2e_meta( Exporter::PUBLIC_KEY_OPTION )['last_used_at'] !== $recent ) {
				throw new RuntimeException( "Step '$step': an export within ten minutes should not write last_used_at." );
			}

			// Past them: written again.
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'last_used_at' => time() - 601 ) );
			wpcom_migration_e2e_expect_served( wpcom_migration_e2e_signed_export( wpcom_migration_e2e_key_client() ), $step );
			if ( abs( time() - wpcom_migration_e2e_meta( Exporter::PUBLIC_KEY_OPTION )['last_used_at'] ) > 5 ) {
				throw new RuntimeException( "Step '$step': an export after ten minutes should write last_used_at." );
			}
			break;

		case 'unauthenticated-no-write':
			// Only a verified request may keep the key alive.
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'last_used_at' => time() - Exporter::LAST_USE_INTERVAL - 1 ) );
			$before                = wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION );
			list( $other_private ) = PublicKeyClient::generate_keypair();
			$attempts              = array(
				'unsigned'      => static function () {
					return wpcom_migration_e2e_signed_export( null );
				},
				'unknown key'   => static function () use ( $other_private ) {
					return wpcom_migration_e2e_signed_export( new PublicKeyClient( $other_private ) );
				},
				'bad signature' => static function () {
					return wpcom_migration_e2e_signed_export( wpcom_migration_e2e_key_client(), true );
				},
			);
			foreach ( $attempts as $label => $attempt ) {
				$exporter = $attempt();
				if ( null !== $exporter->served || array() === $exporter->errors ) {
					throw new RuntimeException( "Step '$step': the $label request should be refused." );
				}
				if ( wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION ) !== $before ) {
					throw new RuntimeException( "Step '$step': the $label request changed the metadata." );
				}
			}
			break;

		case 'record-use-checks-key':
			// record_use() writes only over the verified key's own metadata.
			$record = new ReflectionMethod( Exporter::class, 'record_use' );
			$record->setAccessible( true );
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'last_used_at' => time() - Exporter::LAST_USE_INTERVAL - 1 ) );
			$before = wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION );
			$record->invoke( null, Exporter::PUBLIC_KEY_OPTION, 'another-key-id' );
			if ( wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION ) !== $before ) {
				throw new RuntimeException( "Step '$step': another key's use should not write this key's metadata." );
			}
			$record->invoke( null, Exporter::PUBLIC_KEY_OPTION, wpcom_migration_e2e_meta( Exporter::PUBLIC_KEY_OPTION )['key_id'] );
			if ( abs( time() - wpcom_migration_e2e_meta( Exporter::PUBLIC_KEY_OPTION )['last_used_at'] ) > 5 ) {
				throw new RuntimeException( "Step '$step': the key's own use should write last_used_at." );
			}
			break;

		case 'kept-under-ttl':
			$age = Exporter::UNUSED_TTL - 60;
			wpcom_migration_e2e_set_meta(
				Exporter::PUBLIC_KEY_OPTION,
				array(
					'stored_at'    => time() - $age,
					'last_used_at' => time() - $age,
				)
			);
			if ( ! Exporter::get_state()['has_public_key'] ) {
				throw new RuntimeException( "Step '$step': a key used just under UNUSED_TTL ago should be kept." );
			}
			wpcom_migration_e2e_expect_served( wpcom_migration_e2e_signed_export( wpcom_migration_e2e_key_client() ), $step );
			break;

		case 'expires-after-ttl':
			$age = Exporter::UNUSED_TTL + 1;
			wpcom_migration_e2e_set_meta(
				Exporter::PUBLIC_KEY_OPTION,
				array(
					'stored_at'    => time() - $age,
					'last_used_at' => time() - $age,
				)
			);
			$events   = wpcom_migration_e2e_count_events();
			$exporter = wpcom_migration_e2e_signed_export( wpcom_migration_e2e_key_client() );
			if ( null !== $exporter->served || ! isset( $exporter->errors[0] ) || 503 !== $exporter->errors[0]['code'] || RequestAuthenticator::REASON_NO_KEYS_ENROLLED !== $exporter->errors[0]['reason'] ) {
				throw new RuntimeException( "Step '$step': an expired key should answer 503 no_keys_enrolled, got: " . wp_json_encode( $exporter->errors ) );
			}
			if ( 1 !== ( $events->counts['public_key_expired'] ?? 0 ) ) {
				throw new RuntimeException( "Step '$step': expected one public_key_expired event, got: " . wp_json_encode( $events->counts ) );
			}
			wpcom_migration_e2e_expect_key_gone( $step );
			$page = new Settings_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' );
			$page->set_connection_section( new Connect_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' ) );
			wpcom_migration_e2e_expect_contains( wpcom_migration_e2e_render( $page ), 'Use Migration Key Instead</a>', $step );
			break;

		case 'key-page-after-expiry':
			wpcom_migration_e2e_expect_key_gone( $step );
			$html = wpcom_migration_e2e_render_key( $key_page );
			wpcom_migration_e2e_expect_contains( $html, '<h1>Add Migration Key</h1>', $step );
			wpcom_migration_e2e_expect_contains( $html, 'The migration key was removed after ' . ( Exporter::UNUSED_TTL / DAY_IN_SECONDS ) . ' days without use. To migrate again, copy a new one from WordPress.com.', $step );
			wpcom_migration_e2e_expect_not_contains( $html, Key_Page::DELETE_ACTION, $step );
			wpcom_migration_e2e_expect_plain_language( $html, $step );

			// Storing a key clears the sentence.
			list( , $public_key ) = PublicKeyClient::generate_keypair();
			wpcom_migration_e2e_post( Key_Page::CONNECT_ACTION, array( Key_Page::KEY_FIELD => Utils::public_key_to_pem( $public_key ) ) );
			wpcom_migration_e2e_expect_redirect( $key_page, Settings_Page::page_url(), $step );
			wpcom_migration_e2e_expect_not_contains( wpcom_migration_e2e_render_key( $key_page ), 'without use', $step );

			// So does Delete.
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'stored_at' => time() - Exporter::UNUSED_TTL ) );
			wpcom_migration_e2e_expect_key_gone( $step );
			wpcom_migration_e2e_post( Key_Page::DELETE_ACTION, array() );
			wpcom_migration_e2e_expect_redirect( $key_page, add_query_arg( Key_Page::NOTICE_QUERY_ARG, 'deleted', Key_Page::page_url() ), $step, 'handle_delete' );
			if ( Exporter::public_key_expired() ) {
				throw new RuntimeException( "Step '$step': Delete should clear the expiry sentence." );
			}
			break;

		case 'legacy-key':
			// A key stored before metadata was kept, with its old source option.
			list( , $public_key ) = PublicKeyClient::generate_keypair();
			if ( ! Exporter::store_public_key( $public_key, 'pasted' ) ) {
				throw new RuntimeException( "Step '$step': could not store a key." );
			}
			delete_option( Exporter::PUBLIC_KEY_META_OPTION );
			delete_option( Exporter::META_UPGRADED_OPTION );
			update_option( Exporter::PUBLIC_KEY_SOURCE_OPTION, 'api', false );

			if ( Exporter::stored_public_key() !== $public_key ) {
				throw new RuntimeException( "Step '$step': a key without metadata should be kept." );
			}
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, Utils::public_key_fingerprint( $public_key ), 'api', 0, $step );

			// The upgrade only adds missing metadata, so running it again,
			// as after a crash or in a second request, can't extend the grace.
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'stored_at' => time() - Exporter::UNUSED_TTL - 1 ) );
			delete_option( Exporter::META_UPGRADED_OPTION );
			$events = wpcom_migration_e2e_count_events();
			if ( '' !== Exporter::stored_public_key() || 1 !== ( $events->counts['public_key_expired'] ?? 0 ) ) {
				throw new RuntimeException( "Step '$step': a second upgrade should not restart the grace." );
			}

			// Once the marker is set, a key without metadata gets none.
			if ( ! get_option( Exporter::META_UPGRADED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': the upgrade should set its marker." );
			}
			wpcom_migration_e2e_expect_refused( Exporter::PUBLIC_KEY_OPTION, $step );
			Exporter::discard_public_key();
			break;

		case 'same-key-restored-during-expiry':
			// The key is judged expired, then WordPress.com installs the same
			// key again before the expiry's delete runs. The key must survive.
			list( , $public_key ) = PublicKeyClient::generate_keypair();
			if ( ! Exporter::store_public_key( $public_key, 'api' ) ) {
				throw new RuntimeException( "Step '$step': could not store a key." );
			}
			wpcom_migration_e2e_set_meta(
				Exporter::PUBLIC_KEY_OPTION,
				array(
					'stored_at' => time() - Exporter::UNUSED_TTL - 1,
					'user_id'   => 0,
				)
			);

			$restored = null;
			$race     = static function ( $query ) use ( $public_key, &$race, &$restored ) {
				if ( ! preg_match( '/^\s*DELETE\b/i', $query ) || false === strpos( $query, Exporter::PUBLIC_KEY_OPTION ) ) {
					return $query;
				}
				remove_filter( 'query', $race );
				$restored = Exporter::store_public_key( $public_key, 'api' );
				return $query;
			};
			add_filter( 'query', $race );
			$events = wpcom_migration_e2e_count_events();
			$stored = Exporter::stored_public_key();
			remove_filter( 'query', $race );

			if ( true !== $restored ) {
				throw new RuntimeException( "Step '$step': the key should be stored again mid-expiry." );
			}
			// The racing read may refuse; the next one sees the key.
			if ( ! in_array( $stored, array( '', $public_key ), true ) || Exporter::stored_public_key() !== $public_key ) {
				throw new RuntimeException( "Step '$step': the key stored again should survive." );
			}
			if ( isset( $events->counts['public_key_expired'] ) || Exporter::public_key_expired() ) {
				throw new RuntimeException( "Step '$step': nothing expired, so nothing should say so." );
			}
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, Utils::public_key_fingerprint( $public_key ), 'api', 1, $step );
			Exporter::discard_public_key();
			break;

		case 'same-key-saved-after-expiry':
			// The expiry's delete lands, then the same key is installed again
			// before the expiring request ends. The key must stay live.
			list( , $public_key ) = PublicKeyClient::generate_keypair();
			if ( ! Exporter::store_public_key( $public_key, 'api' ) ) {
				throw new RuntimeException( "Step '$step': could not store a key." );
			}
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'stored_at' => time() - Exporter::UNUSED_TTL - 1 ) );

			// Stores on the first query after the metadata's delete.
			$restored = null;
			$deleted  = false;
			$resave   = static function ( $query ) use ( $public_key, &$resave, &$restored, &$deleted ) {
				if ( $deleted ) {
					remove_filter( 'query', $resave );
					$restored = Exporter::store_public_key( $public_key, 'api' );
				} elseif ( preg_match( '/^\s*DELETE\b/i', $query ) && false !== strpos( $query, Exporter::PUBLIC_KEY_META_OPTION ) ) {
					$deleted = true;
				}
				return $query;
			};
			add_filter( 'query', $resave );
			Exporter::stored_public_key();
			remove_filter( 'query', $resave );

			if ( true !== $restored ) {
				throw new RuntimeException( "Step '$step': the key should be stored again after the expiry." );
			}
			if ( Exporter::stored_public_key() !== $public_key ) {
				throw new RuntimeException( "Step '$step': the key stored again should be live." );
			}
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, Utils::public_key_fingerprint( $public_key ), 'api', 1, $step );
			Exporter::discard_public_key();
			break;

		case 'mismatch-records-nothing':
			// A store of K2 has written its metadata but not yet the key, so
			// K1 still sits beside K2's metadata. K1 isn't live, and nothing
			// expires.
			list( , $first_key )  = PublicKeyClient::generate_keypair();
			list( , $second_key ) = PublicKeyClient::generate_keypair();
			if ( ! Exporter::store_public_key( $first_key, 'api' ) ) {
				throw new RuntimeException( "Step '$step': could not store a key." );
			}
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'key_id' => Utils::public_key_fingerprint( $second_key ) ) );
			$meta_before = wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION );
			wpcom_migration_e2e_expect_refused( Exporter::PUBLIC_KEY_OPTION, $step );
			if ( wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_OPTION ) !== $first_key || wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION ) !== $meta_before || Exporter::public_key_expired() ) {
				throw new RuntimeException( "Step '$step': a mismatch should change nothing." );
			}
			Exporter::discard_public_key();
			break;

		case 'paste-same-key-restarts':
			// Pasting the stored key again restarts its clock, as an install does.
			list( , $public_key ) = PublicKeyClient::generate_keypair();
			$pem                  = Utils::public_key_to_pem( $public_key );
			wpcom_migration_e2e_post( Key_Page::CONNECT_ACTION, array( Key_Page::KEY_FIELD => $pem ) );
			wpcom_migration_e2e_expect_redirect( $key_page, Settings_Page::page_url(), $step );
			wpcom_migration_e2e_set_meta(
				Exporter::PUBLIC_KEY_OPTION,
				array(
					'source'       => 'api',
					'user_id'      => 0,
					'stored_at'    => time() - DAY_IN_SECONDS,
					'last_used_at' => time() - HOUR_IN_SECONDS,
				)
			);
			wpcom_migration_e2e_post( Key_Page::CONNECT_ACTION, array( Key_Page::KEY_FIELD => $pem ) );
			wpcom_migration_e2e_expect_redirect( $key_page, Settings_Page::page_url(), $step );
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, Utils::public_key_fingerprint( $public_key ), 'pasted', 1, $step );
			Exporter::discard_public_key();

			// Saving the stored secret again on the Manual screen does the same.
			Utils::override_key_auth_required_for_tests( false );
			$secret = 'restart-secret-0123456789abcdef0123456789abcdef';
			if ( ! Exporter::store_secret( $secret ) ) {
				throw new RuntimeException( "Step '$step': could not store the secret." );
			}
			wpcom_migration_e2e_set_meta(
				Exporter::SECRET_OPTION,
				array(
					'stored_at'    => time() - DAY_IN_SECONDS,
					'last_used_at' => time() - HOUR_IN_SECONDS,
				)
			);
			wpcom_migration_e2e_post( Manual_Page::SAVE_SECRET_ACTION, array( Manual_Page::SECRET_FIELD => $secret ) );
			wpcom_migration_e2e_expect_manual_redirect( add_query_arg( Manual_Page::NOTICE_QUERY_ARG, 'unchanged', Manual_Page::page_url() ), $step );
			wpcom_migration_e2e_expect_meta( Exporter::SECRET_OPTION, substr( hash( 'sha256', $secret ), 0, 16 ), '', 1, $step );
			Exporter::discard_secret();
			Utils::override_key_auth_required_for_tests( null );
			break;

		case 'legacy-secret':
			// An older secret, with no metadata and no upgrade marker.
			Utils::override_key_auth_required_for_tests( false );
			$secret = 'legacy-secret-0123456789abcdef0123456789abcdef';
			if ( ! Exporter::store_secret( $secret ) ) {
				throw new RuntimeException( "Step '$step': could not store the secret." );
			}
			delete_option( Exporter::SECRET_META_OPTION );
			delete_option( Exporter::META_UPGRADED_OPTION );
			if ( Exporter::stored_secret() !== $secret ) {
				throw new RuntimeException( "Step '$step': an older secret should be kept once." );
			}
			wpcom_migration_e2e_expect_meta( Exporter::SECRET_OPTION, substr( hash( 'sha256', $secret ), 0, 16 ), '', 0, $step );

			// Once only: without its metadata it's refused now.
			delete_option( Exporter::SECRET_META_OPTION );
			wpcom_migration_e2e_expect_refused( Exporter::SECRET_OPTION, $step );

			// So it is beside metadata for another secret.
			Exporter::store_secret( $secret );
			wpcom_migration_e2e_set_meta( Exporter::SECRET_OPTION, array( 'key_id' => 'another-secret' ) );
			wpcom_migration_e2e_expect_refused( Exporter::SECRET_OPTION, $step );

			// A discard keeps the marker, so it can't grant the grace again.
			Exporter::discard_site_credentials();
			if ( ! get_option( Exporter::META_UPGRADED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': discarding the credentials should keep the upgrade marker." );
			}
			Exporter::store_secret( $secret );
			delete_option( Exporter::SECRET_META_OPTION );
			wpcom_migration_e2e_expect_refused( Exporter::SECRET_OPTION, $step );
			Exporter::discard_secret();

			// Uninstalling clears it.
			do_action( 'uninstall_' . plugin_basename( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' ) );
			if ( false !== get_option( Exporter::META_UPGRADED_OPTION ) ) {
				throw new RuntimeException( "Step '$step': uninstalling should delete the upgrade marker." );
			}
			Utils::override_key_auth_required_for_tests( null );
			break;

		case 'discard-counts-credentials':
			// Metadata left without its credential isn't a credential discarded.
			list( , $public_key ) = PublicKeyClient::generate_keypair();
			Exporter::store_public_key( $public_key, 'api' );
			delete_option( Exporter::PUBLIC_KEY_OPTION );
			$events = wpcom_migration_e2e_count_events();
			Exporter::discard_site_credentials();
			if ( isset( $events->counts['credentials_discarded'] ) ) {
				throw new RuntimeException( "Step '$step': leftover metadata alone should not report credentials discarded." );
			}
			if ( false !== wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION ) ) {
				throw new RuntimeException( "Step '$step': the leftover metadata should still be deleted." );
			}
			break;

		case 'conditional-delete':
			// K1 expires, but another request stores K2 between the read and
			// the delete. K2 must survive.
			global $wpdb;
			list( , $first_key )  = PublicKeyClient::generate_keypair();
			list( , $second_key ) = PublicKeyClient::generate_keypair();
			if ( ! Exporter::store_public_key( $first_key, 'api' ) ) {
				throw new RuntimeException( "Step '$step': could not store a key." );
			}
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'stored_at' => time() - Exporter::UNUSED_TTL - 1 ) );

			$second_meta = array(
				'key_id'       => Utils::public_key_fingerprint( $second_key ),
				'source'       => 'api',
				'user_id'      => 1,
				'stored_at'    => time(),
				'last_used_at' => 0,
			);
			// Runs as the exporter reads K1's metadata, after it has read K1.
			$race = static function ( $value ) use ( $wpdb, $second_key, $second_meta, &$race ) {
				remove_filter( 'option_' . Exporter::PUBLIC_KEY_META_OPTION, $race );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Stands in for another request's writes.
				$wpdb->update( $wpdb->options, array( 'option_value' => $second_key ), array( 'option_name' => Exporter::PUBLIC_KEY_OPTION ) );
				$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $second_meta ) ), array( 'option_name' => Exporter::PUBLIC_KEY_META_OPTION ) );
				// phpcs:enable
				wp_cache_delete( Exporter::PUBLIC_KEY_OPTION, 'options' );
				wp_cache_delete( Exporter::PUBLIC_KEY_META_OPTION, 'options' );
				return $value;
			};
			add_filter( 'option_' . Exporter::PUBLIC_KEY_META_OPTION, $race );
			$events = wpcom_migration_e2e_count_events();
			$stored = Exporter::stored_public_key();
			remove_filter( 'option_' . Exporter::PUBLIC_KEY_META_OPTION, $race );

			// The racing read may refuse; the next one sees K2.
			if ( ! in_array( $stored, array( '', $second_key ), true ) || Exporter::stored_public_key() !== $second_key ) {
				throw new RuntimeException( "Step '$step': the key stored meanwhile should survive." );
			}
			if ( isset( $events->counts['public_key_expired'] ) || Exporter::public_key_expired() ) {
				throw new RuntimeException( "Step '$step': nothing expired, so nothing should say so." );
			}
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, $second_meta['key_id'], 'api', 1, $step );
			Exporter::discard_public_key();
			break;

		case 'secret-expiry':
			// A host without OpenSSL verifies the secret instead, by the same rule.
			Utils::override_key_auth_required_for_tests( false );
			$secret = 'expiry-secret-0123456789abcdef0123456789abcdef';
			if ( ! Exporter::store_secret( $secret ) ) {
				throw new RuntimeException( "Step '$step': could not store the secret." );
			}
			wpcom_migration_e2e_expect_meta( Exporter::SECRET_OPTION, substr( hash( 'sha256', $secret ), 0, 16 ), '', 1, $step );

			wpcom_migration_e2e_expect_served( wpcom_migration_e2e_signed_export( new Site_Export_HMAC_Client( $secret ) ), $step );
			if ( abs( time() - wpcom_migration_e2e_meta( Exporter::SECRET_OPTION )['last_used_at'] ) > 5 ) {
				throw new RuntimeException( "Step '$step': a signed export should set the secret's last_used_at." );
			}

			// A bad signature doesn't count as use.
			wpcom_migration_e2e_set_meta( Exporter::SECRET_OPTION, array( 'last_used_at' => time() - Exporter::LAST_USE_INTERVAL - 1 ) );
			$before   = wpcom_migration_e2e_raw_option( Exporter::SECRET_META_OPTION );
			$exporter = wpcom_migration_e2e_signed_export( new Site_Export_HMAC_Client( $secret ), true );
			if ( null !== $exporter->served || wpcom_migration_e2e_raw_option( Exporter::SECRET_META_OPTION ) !== $before ) {
				throw new RuntimeException( "Step '$step': a bad signature should be refused and leave the metadata alone." );
			}

			wpcom_migration_e2e_set_meta(
				Exporter::SECRET_OPTION,
				array(
					'stored_at'    => time() - Exporter::UNUSED_TTL - 1,
					'last_used_at' => time() - Exporter::UNUSED_TTL - 1,
				)
			);
			$events   = wpcom_migration_e2e_count_events();
			$exporter = wpcom_migration_e2e_signed_export( new Site_Export_HMAC_Client( $secret ) );
			if ( null !== $exporter->served || ! isset( $exporter->errors[0] ) || 503 !== $exporter->errors[0]['code'] || RequestAuthenticator::REASON_NOT_CONFIGURED !== $exporter->errors[0]['reason'] ) {
				throw new RuntimeException( "Step '$step': an expired secret should answer 503 not_configured, got: " . wp_json_encode( $exporter->errors ) );
			}
			if ( 1 !== ( $events->counts['secret_expired'] ?? 0 ) ) {
				throw new RuntimeException( "Step '$step': expected one secret_expired event, got: " . wp_json_encode( $events->counts ) );
			}
			if ( '' !== Exporter::stored_secret() || false !== wpcom_migration_e2e_raw_option( Exporter::SECRET_META_OPTION ) || Exporter::public_key_expired() ) {
				throw new RuntimeException( "Step '$step': the secret's metadata should be gone, and no key marked expired." );
			}

			// Saving the same secret again makes it live.
			wpcom_migration_e2e_post( Manual_Page::SAVE_SECRET_ACTION, array( Manual_Page::SECRET_FIELD => $secret ) );
			wpcom_migration_e2e_expect_manual_redirect( add_query_arg( Manual_Page::NOTICE_QUERY_ARG, 'saved', Manual_Page::page_url() ), $step );
			if ( Exporter::stored_secret() !== $secret ) {
				throw new RuntimeException( "Step '$step': the secret saved again should be live." );
			}
			wpcom_migration_e2e_expect_served( wpcom_migration_e2e_signed_export( new Site_Export_HMAC_Client( $secret ) ), $step );
			Exporter::discard_secret();
			Utils::override_key_auth_required_for_tests( null );
			break;

		case 'install-blog-id':
			// The blog_id sent with a key is kept with it.
			list( , $public_key ) = PublicKeyClient::generate_keypair();
			$response             = wpcom_migration_e2e_rest(
				'install-public-key',
				array(
					'public_key' => $public_key,
					'blog_id'    => 123456,
				)
			);
			wpcom_migration_e2e_expect_rest_answer( $response, 200, null, $step );
			wpcom_migration_e2e_expect_blog_id( 123456, $step );

			// Installing the same key again is a fresh install: a new clock,
			// and the request's blog_id, or none.
			$aged = array(
				'user_id'      => 0,
				'stored_at'    => time() - DAY_IN_SECONDS,
				'last_used_at' => time() - HOUR_IN_SECONDS,
			);
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, $aged );
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'install-public-key', array( 'public_key' => $public_key ) ), 200, null, $step );
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, Utils::public_key_fingerprint( $public_key ), 'api', 1, $step );
			wpcom_migration_e2e_expect_blog_id( 0, $step );

			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, $aged );
			$response = wpcom_migration_e2e_rest(
				'install-public-key',
				array(
					'public_key' => $public_key,
					'blog_id'    => 654321,
				)
			);
			wpcom_migration_e2e_expect_rest_answer( $response, 200, null, $step );
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, Utils::public_key_fingerprint( $public_key ), 'api', 1, $step );
			wpcom_migration_e2e_expect_blog_id( 654321, $step );

			// A blog_id that isn't a positive integer still installs, as none.
			foreach ( array( 0, -1, 'abc', 1.5, true, null, array( 1 ) ) as $junk ) {
				$response = wpcom_migration_e2e_rest(
					'install-public-key',
					array(
						'public_key' => $public_key,
						'blog_id'    => $junk,
					)
				);
				wpcom_migration_e2e_expect_rest_answer( $response, 200, null, $step );
				wpcom_migration_e2e_expect_blog_id( 0, $step );
			}

			// A numeric string is a blog_id.
			$response = wpcom_migration_e2e_rest(
				'install-public-key',
				array(
					'public_key' => $public_key,
					'blog_id'    => '777',
				)
			);
			wpcom_migration_e2e_expect_rest_answer( $response, 200, null, $step );
			wpcom_migration_e2e_expect_blog_id( 777, $step );
			Exporter::discard_public_key();
			break;

		case 'remove-public-key':
			list( , $public_key ) = PublicKeyClient::generate_keypair();
			list( , $other_key )  = PublicKeyClient::generate_keypair();
			$secret               = 'remove-secret-0123456789abcdef0123456789abcdef';
			Exporter::store_secret( $secret );
			$install = array(
				'public_key' => $public_key,
				'blog_id'    => 123456,
			);
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'install-public-key', $install ), 200, null, $step );

			// Unauthenticated: 401, and nothing removed.
			wp_set_current_user( 0 );
			wpcom_migration_e2e_expect_rest_answer( rest_do_request( wpcom_migration_e2e_rest_request( 'remove-public-key', $install ) ), 401, null, $step );
			if ( Exporter::stored_public_key() !== $public_key ) {
				throw new RuntimeException( "Step '$step': a refused remove should leave the key." );
			}

			// Another key, or another site: not removed.
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'remove-public-key', array_merge( $install, array( 'public_key' => $other_key ) ) ), 200, 'key_mismatch', $step );
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'remove-public-key', array_merge( $install, array( 'blog_id' => 999 ) ) ), 200, 'blog_mismatch', $step );
			if ( Exporter::stored_public_key() !== $public_key ) {
				throw new RuntimeException( "Step '$step': a mismatched remove should leave the key." );
			}

			// The key and site installed, sent as PEM: removed, the secret kept.
			$events   = wpcom_migration_e2e_count_events();
			$response = wpcom_migration_e2e_rest( 'remove-public-key', array_merge( $install, array( 'public_key' => Utils::public_key_to_pem( $public_key ) ) ) );
			wpcom_migration_e2e_expect_rest_answer( $response, 200, '', $step );
			// Only the metadata goes; the key's row stays, inert.
			if ( '' !== Exporter::stored_public_key() || false !== wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION ) ) {
				throw new RuntimeException( "Step '$step': the key should read as missing and its metadata be deleted." );
			}
			if ( 1 !== ( $events->counts['public_key_removed'] ?? 0 ) || Exporter::public_key_expired() ) {
				throw new RuntimeException( "Step '$step': expected one public_key_removed event and no expiry, got: " . wp_json_encode( $events->counts ) );
			}
			if ( wpcom_migration_e2e_raw_option( Exporter::SECRET_OPTION ) !== $secret || false === wpcom_migration_e2e_raw_option( Exporter::SECRET_META_OPTION ) ) {
				throw new RuntimeException( "Step '$step': removing the key should leave the secret." );
			}
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'remove-public-key', $install ), 200, 'no_key', $step );

			// Installed without a blog_id, as older WordPress.com does: the key alone matches.
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'install-public-key', array( 'public_key' => $public_key ) ), 200, null, $step );
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'remove-public-key', array_merge( $install, array( 'blog_id' => 999 ) ) ), 200, '', $step );

			// The same key installed again just before the delete, likely in
			// the same second and by the same user: the nonce keeps the new
			// metadata apart, so the delete misses and the key stays live.
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'install-public-key', $install ), 200, null, $step );
			$stored_again = null;
			$race         = static function ( $query ) use ( $public_key, &$race, &$stored_again ) {
				if ( ! preg_match( '/^\s*DELETE\b/i', $query ) || false === strpos( $query, Exporter::PUBLIC_KEY_META_OPTION ) ) {
					return $query;
				}
				remove_filter( 'query', $race );
				$stored_again = Exporter::store_public_key( $public_key, 'api', 123456 );
				return $query;
			};
			add_filter( 'query', $race );
			$response = wpcom_migration_e2e_rest( 'remove-public-key', $install );
			remove_filter( 'query', $race );
			wpcom_migration_e2e_expect_rest_answer( $response, 200, 'key_changed', $step );
			if ( true !== $stored_again || Exporter::stored_public_key() !== $public_key ) {
				throw new RuntimeException( "Step '$step': the key installed meanwhile should stay live." );
			}
			wpcom_migration_e2e_expect_meta( Exporter::PUBLIC_KEY_OPTION, Utils::public_key_fingerprint( $public_key ), 'api', 1, $step );

			// Installed again just after the delete: the remove touches nothing
			// more, so the new install stays live.
			$deleted      = false;
			$stored_again = null;
			$race         = static function ( $query ) use ( $public_key, &$race, &$deleted, &$stored_again ) {
				if ( ! $deleted ) {
					$deleted = preg_match( '/^\s*DELETE\b/i', $query ) && false !== strpos( $query, Exporter::PUBLIC_KEY_META_OPTION );
					return $query;
				}
				remove_filter( 'query', $race );
				$stored_again = Exporter::store_public_key( $public_key, 'api', 123456 );
				return $query;
			};
			add_filter( 'query', $race );
			$response = wpcom_migration_e2e_rest( 'remove-public-key', $install );
			remove_filter( 'query', $race );
			wpcom_migration_e2e_expect_rest_answer( $response, 200, '', $step );
			if ( null === $stored_again ) {
				// No query followed the delete; install now, as the next request would.
				$stored_again = Exporter::store_public_key( $public_key, 'api', 123456 );
			}
			if ( true !== $stored_again || Exporter::stored_public_key() !== $public_key ) {
				throw new RuntimeException( "Step '$step': the key installed after the remove should be live." );
			}

			// An export records a use between the read and the delete: the
			// remove retries once and still removes the key.
			$race = static function ( $query ) use ( &$race ) {
				if ( ! preg_match( '/^\s*DELETE\b/i', $query ) || false === strpos( $query, Exporter::PUBLIC_KEY_META_OPTION ) ) {
					return $query;
				}
				remove_filter( 'query', $race );
				wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'last_used_at' => time() ) );
				return $query;
			};
			add_filter( 'query', $race );
			$response = wpcom_migration_e2e_rest( 'remove-public-key', $install );
			remove_filter( 'query', $race );
			wpcom_migration_e2e_expect_rest_answer( $response, 200, '', $step );
			if ( '' !== Exporter::stored_public_key() || false !== wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION ) ) {
				throw new RuntimeException( "Step '$step': a use recorded meanwhile should not stop the remove." );
			}

			// Anything else changed in the metadata meanwhile: left alone.
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'install-public-key', $install ), 200, null, $step );
			$race = static function ( $query ) use ( &$race ) {
				if ( ! preg_match( '/^\s*DELETE\b/i', $query ) || false === strpos( $query, Exporter::PUBLIC_KEY_META_OPTION ) ) {
					return $query;
				}
				remove_filter( 'query', $race );
				wpcom_migration_e2e_set_meta(
					Exporter::PUBLIC_KEY_OPTION,
					array(
						'last_used_at' => time(),
						'nonce'        => 'another-store',
					)
				);
				return $query;
			};
			add_filter( 'query', $race );
			$response = wpcom_migration_e2e_rest( 'remove-public-key', $install );
			remove_filter( 'query', $race );
			wpcom_migration_e2e_expect_rest_answer( $response, 200, 'key_changed', $step );
			if ( Exporter::stored_public_key() !== $public_key ) {
				throw new RuntimeException( "Step '$step': metadata changed by a store should keep the key." );
			}

			// An expired key is already gone.
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'install-public-key', $install ), 200, null, $step );
			wpcom_migration_e2e_set_meta( Exporter::PUBLIC_KEY_OPTION, array( 'stored_at' => time() - Exporter::UNUSED_TTL - 1 ) );
			wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'remove-public-key', $install ), 200, 'no_key', $step );

			// Malformed bodies: 400.
			$malformed = array(
				array( 'public_key' => $public_key ),
				array( 'blog_id' => 123456 ),
				array_merge( $install, array( 'blog_id' => 0 ) ),
				array_merge( $install, array( 'public_key' => 'not a key' ) ),
			);
			foreach ( $malformed as $body ) {
				wpcom_migration_e2e_expect_rest_answer( wpcom_migration_e2e_rest( 'remove-public-key', $body ), 400, null, $step );
			}

			if ( wpcom_migration_e2e_raw_option( Exporter::SECRET_OPTION ) !== $secret ) {
				throw new RuntimeException( "Step '$step': the secret should still be stored." );
			}
			Exporter::discard_secret();
			break;

		default:
			throw new RuntimeException( 'Unknown key expiry step: ' . $step );
	}
}

/**
 * A POST to one of the plugin's REST routes, with a JSON body.
 *
 * @param string $route  Route under wpcom-migration/v1/reprint/.
 * @param array  $params Body parameters.
 * @return WP_REST_Request
 */
function wpcom_migration_e2e_rest_request( $route, array $params ) {
	$request = new WP_REST_Request( 'POST', '/wpcom-migration/v1/reprint/' . $route );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $params ) );
	return $request;
}

/**
 * Dispatches a POST to one of the plugin's REST routes as user 1, through
 * core's cookie-and-nonce lane.
 *
 * @param string $route  Route under wpcom-migration/v1/reprint/.
 * @param array  $params Body parameters.
 * @return WP_REST_Response
 */
function wpcom_migration_e2e_rest( $route, array $params ) {
	wp_set_current_user( 1 );
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'wp_rest' );
	try {
		return rest_do_request( wpcom_migration_e2e_rest_request( $route, $params ) );
	} finally {
		unset( $_REQUEST['_wpnonce'] );
	}
}

/**
 * Fails unless a REST response has the status and, for a remove, the answer.
 *
 * @param WP_REST_Response $response The response.
 * @param int              $status   Expected status.
 * @param string|null      $reason   Expected remove answer: '' for removed,
 *                                   a reason code, or null to skip.
 * @param string           $step     Step name.
 * @throws RuntimeException When it differs.
 */
function wpcom_migration_e2e_expect_rest_answer( $response, $status, $reason, $step ) {
	$data = $response->get_data();
	if ( $status !== $response->get_status() ) {
		throw new RuntimeException( "Step '$step': expected HTTP $status, got " . $response->get_status() . ': ' . wp_json_encode( $data ) );
	}
	if ( null === $reason ) {
		return;
	}
	$expected = '' === $reason ? array( 'removed' => true ) : array(
		'removed' => false,
		'reason'  => $reason,
	);
	if ( $expected !== $data ) {
		throw new RuntimeException( "Step '$step': expected " . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $data ) );
	}
}

/**
 * Fails unless the public key's metadata holds the blog_id.
 *
 * @param int    $blog_id Expected blog_id.
 * @param string $step    Step name.
 * @throws RuntimeException When it doesn't.
 */
function wpcom_migration_e2e_expect_blog_id( $blog_id, $step ) {
	$meta = wpcom_migration_e2e_meta( Exporter::PUBLIC_KEY_OPTION );
	if ( ( $meta['blog_id'] ?? null ) !== $blog_id ) {
		throw new RuntimeException( "Step '$step': expected blog_id $blog_id, got: " . wp_json_encode( $meta ) );
	}
}

/**
 * A client signing with the private key the steps saved.
 *
 * @return PublicKeyClient
 */
function wpcom_migration_e2e_key_client() {
	return new PublicKeyClient( get_option( WPCOM_MIGRATION_E2E_PRIVATE_KEY ) );
}

/**
 * A credential's metadata, read from the database.
 *
 * @param string $option The credential's option.
 * @return array
 * @throws RuntimeException When there is none.
 */
function wpcom_migration_e2e_meta( $option ) {
	$meta_option = Exporter::META_OPTIONS[ $option ];
	wp_cache_delete( $meta_option, 'options' );
	$meta = get_option( $meta_option );
	if ( ! is_array( $meta ) ) {
		throw new RuntimeException( "No metadata for $option." );
	}
	return $meta;
}

/**
 * Overwrites fields of a credential's metadata. The option is guarded, so
 * this writes the row directly.
 *
 * @param string $option The credential's option.
 * @param array  $fields Fields to set.
 */
function wpcom_migration_e2e_set_meta( $option, array $fields ) {
	global $wpdb;
	Exporter::get_state();
	$meta_option = Exporter::META_OPTIONS[ $option ];
	$meta        = array_merge( wpcom_migration_e2e_meta( $option ), $fields );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The guard vetoes update_option().
	$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $meta ) ), array( 'option_name' => $meta_option ) );
	wp_cache_delete( $meta_option, 'options' );
}

/**
 * Fails unless a credential's metadata has the given fields and was stored
 * just now.
 *
 * @param string $option  The credential's option.
 * @param string $key_id  Expected key_id.
 * @param string $source  Expected source.
 * @param int    $user_id Expected user_id.
 * @param string $step    Step name.
 * @throws RuntimeException When it doesn't.
 */
function wpcom_migration_e2e_expect_meta( $option, $key_id, $source, $user_id, $step ) {
	$meta = wpcom_migration_e2e_meta( $option );
	if ( $key_id !== $meta['key_id'] || $source !== $meta['source'] || $user_id !== $meta['user_id'] || abs( time() - $meta['stored_at'] ) > 5 || 0 !== $meta['last_used_at'] ) {
		throw new RuntimeException( "Step '$step': unexpected metadata for $option: " . wp_json_encode( $meta ) );
	}
}

/**
 * Fails unless the public key reads as missing, its metadata is gone, and
 * the key is marked expired. The key's own row may remain.
 *
 * @param string $step Step name.
 * @throws RuntimeException When they aren't.
 */
function wpcom_migration_e2e_expect_key_gone( $step ) {
	if ( '' !== Key_Page::stored_key() || Exporter::get_state()['has_public_key'] ) {
		throw new RuntimeException( "Step '$step': the expired key should read as missing." );
	}
	if ( false !== wpcom_migration_e2e_raw_option( Exporter::PUBLIC_KEY_META_OPTION ) ) {
		throw new RuntimeException( "Step '$step': the key's metadata should be deleted." );
	}
	if ( ! Exporter::public_key_expired() ) {
		throw new RuntimeException( "Step '$step': the key should be marked expired." );
	}
}

/**
 * Counts export events from now on.
 *
 * @return object With an array $counts by event name.
 */
function wpcom_migration_e2e_count_events() {
	$events         = new stdClass();
	$events->counts = array();
	add_action(
		Exporter::EVENT_ACTION,
		static function ( $event ) use ( $events ) {
			$events->counts[ $event ] = ( $events->counts[ $event ] ?? 0 ) + 1;
		}
	);
	return $events;
}

/**
 * Fails unless the exporter served the request.
 *
 * @param Exporter $exporter From wpcom_migration_e2e_signed_export().
 * @param string   $step     Step name.
 * @throws RuntimeException When it refused.
 */
function wpcom_migration_e2e_expect_served( $exporter, $step ) {
	if ( null === $exporter->served || array() !== $exporter->errors ) {
		throw new RuntimeException( "Step '$step': the export should be served, got: " . wp_json_encode( $exporter->errors ) );
	}
}

/**
 * An option's raw value in the database, bypassing every cache.
 *
 * @param string $option Option name.
 * @return string|false False when there is no row.
 */
function wpcom_migration_e2e_raw_option( $option ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The test checks the row itself.
	$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
	return null === $value ? false : $value;
}

/**
 * Fails unless a stored credential without metadata of its own reads as
 * missing, records no expiry, and keeps its row.
 *
 * @param string $option The credential's option.
 * @param string $step   Step name.
 * @throws RuntimeException When it doesn't.
 */
function wpcom_migration_e2e_expect_refused( $option, $step ) {
	wp_cache_delete( Exporter::META_OPTIONS[ $option ], 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	$events = wpcom_migration_e2e_count_events();
	$state  = Exporter::get_state();
	if ( $state[ Exporter::SECRET_OPTION === $option ? 'has_secret' : 'has_public_key' ] ) {
		throw new RuntimeException( "Step '$step': a credential without its own metadata should be refused." );
	}
	if ( array() !== $events->counts || false === wpcom_migration_e2e_raw_option( $option ) ) {
		throw new RuntimeException( "Step '$step': refusing it should record and delete nothing, got: " . wp_json_encode( $events->counts ) );
	}
}

/**
 * Fails unless the Manual screen's secret form redirects to the URL.
 *
 * @param string $expected The URL.
 * @param string $step     Step name.
 * @throws RuntimeException When it doesn't.
 */
function wpcom_migration_e2e_expect_manual_redirect( $expected, $step ) {
	$location = null;
	$filter   = static function ( $url ) use ( &$location ) {
		$location = $url;
		throw new RuntimeException( 'manual redirect' );
	};
	add_filter( 'wp_redirect', $filter );
	try {
		( new Manual_Page( WP_PLUGIN_DIR . '/wpcom-migration/wpcom_migration.php' ) )->handle_save_secret();
		throw new RuntimeException( "Step '$step': the handler returned without redirecting." );
	} catch ( RuntimeException $exception ) {
		if ( 'manual redirect' !== $exception->getMessage() ) {
			throw $exception;
		}
	} finally {
		remove_filter( 'wp_redirect', $filter );
	}

	if ( $expected !== $location ) {
		throw new RuntimeException( "Step '$step': expected a redirect to $expected, got $location." );
	}
}

/**
 * Sends the exporter a preflight request signed by the client, and records
 * what it would have served or refused.
 *
 * @param PublicKeyClient|Site_Export_HMAC_Client|null $client The signing client, or null for an unsigned request.
 * @param bool                                         $tamper Whether to replace the signature with junk.
 * @return Exporter With public $served and $errors.
 */
function wpcom_migration_e2e_signed_export( $client, $tamper = false ) {
	$url = home_url( '/?' . Exporter::QUERY_VAR . '&endpoint=preflight' );

	$_GET                      = array(
		Exporter::QUERY_VAR => '',
		'endpoint'          => 'preflight',
	);
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['REQUEST_URI']    = '/?' . Exporter::QUERY_VAR . '&endpoint=preflight';
	foreach ( array_keys( $_SERVER ) as $name ) {
		if ( 0 === strpos( $name, 'HTTP_X_AUTH_' ) ) {
			unset( $_SERVER[ $name ] );
		}
	}
	$headers = null === $client ? array() : $client->get_auth_headers( 'GET', $url );
	foreach ( $headers as $name => $value ) {
		$_SERVER[ 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) ) ] = $value;
	}
	if ( $tamper ) {
		$_SERVER['HTTP_X_AUTH_SIGNATURE'] = base64_encode( random_bytes( 32 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A junk signature.
	}

	$exporter = new class() extends Exporter {
		/**
		 * The options serve_export() received, or null.
		 *
		 * @var array|null
		 */
		public $served = null;

		/**
		 * The errors error() received.
		 *
		 * @var array[]
		 */
		public $errors = array();

		/**
		 * Records the options.
		 *
		 * @param array $options HTTPServer options.
		 */
		protected function serve_export( array $options ) {
			$this->served = $options;
		}

		/**
		 * Records the error.
		 *
		 * @param int         $code    HTTP status code.
		 * @param string      $message Error description.
		 * @param string|null $reason  Reason code.
		 */
		protected function error( $code, $message, $reason = null ) {
			$this->errors[] = array(
				'code'    => $code,
				'message' => $message,
				'reason'  => $reason,
			);
		}

		/**
		 * Lets the step carry on.
		 */
		protected function terminate() {}
	};
	$exporter->handle_request();
	return $exporter;
}
