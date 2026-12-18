<?php
/**
 * Plugin Name: Fake WordPress.com answers for Migrate to WordPress.com
 * Description: Testing only. Answers the plugin's migration requests to WordPress.com with canned replies, so every migration screen can be walked through on a test site. Never install it on a live site.
 *
 * A must-use plugin. It does nothing unless wp-config.php defines
 * WPCOM_MIGRATION_FAKE_WPCOM as true. See README.md beside it.
 *
 * @package wpcom-migration
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WPCOM_MIGRATION_FAKE_WPCOM' ) || true !== WPCOM_MIGRATION_FAKE_WPCOM ) {
	return;
}

// The option naming the scenario.
const WPCOM_MIGRATION_FAKE_OPTION = 'wpcom_migration_fake_scenario';

// The option holding when /start was last answered with a new run.
const WPCOM_MIGRATION_FAKE_STARTED_OPTION = 'wpcom_migration_fake_started_at';

// The admin-post action and nonce that switch scenario.
const WPCOM_MIGRATION_FAKE_ACTION = 'wpcom_migration_fake_scenario';

// Seconds a faked run takes, from /start to completed.
const WPCOM_MIGRATION_FAKE_RUN_SECONDS = 75;

// Seconds a faked run spends creating the site before it runs.
const WPCOM_MIGRATION_FAKE_CREATE_SECONDS = 10;

// The faked site on WordPress.com.
const WPCOM_MIGRATION_FAKE_BLOG_ID = 900001;
const WPCOM_MIGRATION_FAKE_SLUG    = 'fake-migration-preview.wordpress.com';

/**
 * Every scenario: its menu group and what it shows.
 *
 * @return array<string,array{group:string,label:string}>
 */
function wpcom_migration_fake_scenarios() {
	$refusals = array(
		'preview_site_limit_reached'         => '409: preview limit reached',
		'preview_site_unavailable'           => '403: previews unavailable',
		'preview_site_blocked'               => '403: previews blocked',
		'preview_site_rate_limited'          => '429: rate limited',
		'preview_site_busy'                  => '409: another preview being created',
		'migration_plugin_start_in_progress' => '409: start already in progress',
	);

	$scenarios = array(
		'none'                 => array( 'Before', 'No migration, no site waiting: Migrate is offered' ),
		'destination_waiting'  => array( 'Before', 'A site on WordPress.com is waiting: continue there' ),
		'destination_failed'   => array( 'Before', 'The destination lookup fails' ),
		'cancelled'            => array( 'Before', 'An earlier migration was cancelled: Migrate is offered' ),
		'flow'                 => array( 'Under way', 'Migrate, then creating, running and completed over about 75 seconds' ),
		'ready_live_preview'   => array( 'Ready', 'Set up in a live preview: Start migration is offered' ),
		'ready_no_preview'     => array( 'Ready', 'Set up elsewhere: continue on WordPress.com' ),
		'not_queued'           => array( 'Ready', 'Start migration answers 503 site_migration_not_queued' ),
		'failed_live_preview'  => array( 'Failed', 'Failed: Try again starts a new run' ),
		'failed_retry_spent'   => array( 'Failed', 'Failed: Try again is answered with the failure' ),
		'failed_retry_refails' => array( 'Failed', 'Failed: Try again runs, then fails again' ),
		'assisted_failed'      => array( 'Assisted', 'Failed, with the migration team' ),
		'assisted_ready'       => array( 'Assisted', 'Ready, with the migration team' ),
		'assisted_completed'   => array( 'Assisted', 'Completed by the migration team' ),
		'preview_expired'      => array( 'Done', 'Completed, preview expired' ),
		'kept'                 => array( 'Done', 'Completed and kept: connect the domain' ),
		'start_completed'      => array( 'Done', 'Migrate answers 200 with the migration already completed' ),
	);
	foreach ( $refusals as $code => $label ) {
		$scenarios[ $code ] = array( 'Migrate refused', $label );
	}
	$scenarios['start_timeout']      = array( 'Migrate refused', 'Migrate times out' );
	$scenarios['start_unauthorized'] = array( 'Migrate refused', '401 invalid_token on Migrate' );
	$scenarios['start_clock_wrong']  = array( 'Migrate refused', '401 on Migrate, its Date header an hour behind' );
	$scenarios['source_mismatch']    = array( 'Errors', '403 migration_plugin_source_mismatch on the status' );
	$scenarios['routes_disabled']    = array( 'Errors', '503 migration_plugin_routes_disabled on the status and Migrate' );
	$scenarios['routes_missing']     = array( 'Errors', '404 rest_no_route on the status and Migrate' );
	$scenarios['status_error']       = array( 'Errors', 'The status answers 500' );
	$scenarios['clock_wrong']        = array( 'Errors', '401 "The timestamp is too old." on every request, with no Date header' );

	$out = array();
	foreach ( $scenarios as $name => $scenario ) {
		$out[ $name ] = array(
			'group' => $scenario[0],
			'label' => $scenario[1],
		);
	}
	return $out;
}

/**
 * The /start refusals, by scenario: { http, code }.
 *
 * @return array<string,array{0:int,1:string}>
 */
function wpcom_migration_fake_refusals() {
	return array(
		'preview_site_limit_reached'         => array( 409, 'preview_site_limit_reached' ),
		'preview_site_unavailable'           => array( 403, 'preview_site_unavailable' ),
		'preview_site_blocked'               => array( 403, 'preview_site_blocked' ),
		'preview_site_rate_limited'          => array( 429, 'preview_site_rate_limited' ),
		'preview_site_busy'                  => array( 409, 'preview_site_busy' ),
		'migration_plugin_start_in_progress' => array( 409, 'migration_plugin_start_in_progress' ),
		'not_queued'                         => array( 503, 'site_migration_not_queued' ),
		'source_mismatch'                    => array( 409, 'migration_plugin_source_mismatch' ),
		'routes_disabled'                    => array( 503, 'migration_plugin_routes_disabled' ),
		'routes_missing'                     => array( 404, 'rest_no_route' ),
	);
}

/**
 * The chosen scenario, or none when the option names no scenario.
 *
 * @return string
 */
function wpcom_migration_fake_scenario() {
	$scenario = (string) get_option( WPCOM_MIGRATION_FAKE_OPTION, 'none' );
	return isset( wpcom_migration_fake_scenarios()[ $scenario ] ) ? $scenario : 'none';
}

/**
 * When /start began the faked run, or 0 before it did.
 *
 * @return int
 */
function wpcom_migration_fake_started_at() {
	return (int) get_option( WPCOM_MIGRATION_FAKE_STARTED_OPTION, 0 );
}

/**
 * Forgets the scenario's own state and the answers the plugin stored, so the
 * next screen asks again.
 */
function wpcom_migration_fake_reset() {
	delete_option( WPCOM_MIGRATION_FAKE_STARTED_OPTION );

	// forget() also reaches the current user's answer in an object cache.
	if ( class_exists( 'Automattic\WPCOM_Migration\Migration_Status' ) ) {
		Automattic\WPCOM_Migration\Migration_Status::forget();
		Automattic\WPCOM_Migration\Migration_Status::forget_all();
	}
	if ( class_exists( 'Automattic\WPCOM_Migration\Continue_Url' ) ) {
		Automattic\WPCOM_Migration\Continue_Url::forget();
		Automattic\WPCOM_Migration\Continue_Url::forget_all();
	}
	if ( class_exists( 'Automattic\WPCOM_Migration\Migration_Start' ) ) {
		Automattic\WPCOM_Migration\Migration_Start::forget_all();
	}
}

/**
 * Which faked endpoint a URL is, or null for any other request.
 *
 * @param string $url The requested URL.
 * @return string|null start, status or destination.
 */
function wpcom_migration_fake_endpoint( $url ) {
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || 'public-api.wordpress.com' !== ( $parts['host'] ?? '' ) ) {
		return null;
	}

	if ( 1 !== preg_match( '#^/wpcom/v2/migration-plugin/(start|status|destination)/?$#', $parts['path'] ?? '', $matches ) ) {
		return null;
	}
	return $matches[1];
}

/**
 * Answers the faked endpoints; lets every other request through.
 *
 * @param false|array|WP_Error $response A response so far.
 * @param array                $args     Request arguments.
 * @param string               $url      The requested URL.
 * @return false|array|WP_Error
 */
function wpcom_migration_fake_intercept( $response, $args, $url ) {
	$endpoint = wpcom_migration_fake_endpoint( $url );
	if ( null === $endpoint ) {
		return $response;
	}

	$scenario = wpcom_migration_fake_scenario();
	if ( 'start' === $endpoint ) {
		return wpcom_migration_fake_start( $scenario );
	}
	if ( 'status' === $endpoint ) {
		return wpcom_migration_fake_status( $scenario );
	}
	return wpcom_migration_fake_destination( $scenario );
}
add_filter( 'pre_http_request', 'wpcom_migration_fake_intercept', 100, 3 );

/**
 * The faked /start answer.
 *
 * @param string $scenario The scenario.
 * @return array|WP_Error
 */
function wpcom_migration_fake_start( $scenario ) {
	$refusals = wpcom_migration_fake_refusals();
	if ( isset( $refusals[ $scenario ] ) ) {
		return wpcom_migration_fake_error( $refusals[ $scenario ][0], $refusals[ $scenario ][1] );
	}

	if ( 'start_timeout' === $scenario ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 20001 milliseconds with 0 bytes received' );
	}

	if ( 'start_unauthorized' === $scenario ) {
		return wpcom_migration_fake_error( 401, 'invalid_token' );
	}

	if ( 'start_clock_wrong' === $scenario || 'clock_wrong' === $scenario ) {
		return wpcom_migration_fake_clock_error( 'start_clock_wrong' === $scenario );
	}

	if ( 'start_completed' === $scenario ) {
		// Nothing is created; the status reports the completed one from now.
		update_option( WPCOM_MIGRATION_FAKE_STARTED_OPTION, time(), false );
		return wpcom_migration_fake_json( 200, wpcom_migration_fake_status_body( $scenario ) );
	}

	if ( 'failed_retry_spent' === $scenario ) {
		// The one retry is used: answered with the failure as it is.
		return wpcom_migration_fake_json( 200, wpcom_migration_fake_status_body( $scenario ) );
	}

	if ( in_array( $scenario, array( 'assisted_failed', 'assisted_ready', 'assisted_completed' ), true ) ) {
		return wpcom_migration_fake_json( 200, wpcom_migration_fake_status_body( $scenario ) );
	}

	// A start already running answers with that run, unchanged.
	$created = 0 === wpcom_migration_fake_started_at();
	if ( $created ) {
		update_option( WPCOM_MIGRATION_FAKE_STARTED_OPTION, time(), false );
	}

	// A new preview answers 201; a retried or queued one, or a repeat, 200.
	$new_site = wpcom_migration_fake_creates_site( $scenario );
	$http     = $created && $new_site ? 201 : 200;
	$body     = wpcom_migration_fake_status_body( $scenario );
	if ( 'failed_retry_refails' === $scenario ) {
		// The answer is the new attempt; the status then reports it failed.
		$body = wpcom_migration_fake_run_body( 0, false );
	}

	return wpcom_migration_fake_json( $http, $body + array( 'created' => 201 === $http ) );
}

/**
 * Whether a scenario's start creates the preview site, rather than running
 * again in the one it has.
 *
 * @param string $scenario The scenario.
 * @return bool
 */
function wpcom_migration_fake_creates_site( $scenario ) {
	return in_array( $scenario, array( 'none', 'cancelled', 'flow' ), true );
}

/**
 * The faked /status answer.
 *
 * @param string $scenario The scenario.
 * @return array
 */
function wpcom_migration_fake_status( $scenario ) {
	if ( 'source_mismatch' === $scenario ) {
		return wpcom_migration_fake_error( 403, 'migration_plugin_source_mismatch' );
	}
	if ( 'routes_disabled' === $scenario ) {
		return wpcom_migration_fake_error( 503, 'migration_plugin_routes_disabled' );
	}
	if ( 'routes_missing' === $scenario ) {
		return wpcom_migration_fake_error( 404, 'rest_no_route' );
	}
	if ( 'status_error' === $scenario ) {
		return wpcom_migration_fake_error( 500, 'internal_server_error' );
	}
	if ( 'clock_wrong' === $scenario ) {
		return wpcom_migration_fake_clock_error( false );
	}

	return wpcom_migration_fake_json( 200, wpcom_migration_fake_status_body( $scenario ) );
}

/**
 * The faked /destination answer: the faked site once WordPress.com reports a
 * migration into it, else no site waiting.
 *
 * @param string $scenario The scenario.
 * @return array
 */
function wpcom_migration_fake_destination( $scenario ) {
	if ( 'destination_failed' === $scenario ) {
		return wpcom_migration_fake_error( 500, 'internal_server_error' );
	}
	if ( 'clock_wrong' === $scenario ) {
		return wpcom_migration_fake_clock_error( false );
	}

	$state   = 'destination_waiting' === $scenario ? 'ready' : wpcom_migration_fake_status_body( $scenario )['state'];
	$matched = ! in_array( $state, array( 'none', 'cancelled' ), true );

	return wpcom_migration_fake_json(
		200,
		array(
			'matched'   => $matched,
			'site_slug' => $matched ? WPCOM_MIGRATION_FAKE_SLUG : null,
			'url'       => $matched ? wpcom_migration_fake_manage_url() : 'https://wordpress.com/sites',
			'ttl'       => 60,
		)
	);
}

/**
 * The status body a scenario reports now.
 *
 * @param string $scenario The scenario.
 * @return array
 */
function wpcom_migration_fake_status_body( $scenario ) {
	$started = wpcom_migration_fake_started_at();
	$elapsed = $started > 0 ? time() - $started : null;

	// Scenarios whose Migrate, Start migration or Try again begins the run.
	$runs = array( 'none', 'cancelled', 'flow', 'ready_live_preview', 'failed_live_preview' );
	if ( null !== $elapsed && in_array( $scenario, $runs, true ) ) {
		return wpcom_migration_fake_run_body( $elapsed, wpcom_migration_fake_creates_site( $scenario ) );
	}

	$hour_ago = time() - HOUR_IN_SECONDS;
	$failed   = array(
		'phase'    => 'copy_site',
		'error'    => array(
			'code'    => 'fake_copy_failed',
			'message' => 'The copy stopped before it finished.',
		),
		'findings' => array(
			array(
				'code'  => 'fake_large_table',
				'label' => 'A database table is larger than expected.',
			),
		),
	);

	switch ( $scenario ) {
		case 'cancelled':
			return wpcom_migration_fake_body( 'cancelled', array( 'phase' => null ), $hour_ago );

		case 'ready_live_preview':
		case 'not_queued':
			return wpcom_migration_fake_body( 'ready', array( 'phase' => null ), $hour_ago );

		case 'ready_no_preview':
			return wpcom_migration_fake_body(
				'ready',
				array(
					'phase'   => null,
					'preview' => null,
				),
				$hour_ago
			);

		case 'failed_live_preview':
		case 'failed_retry_spent':
			return wpcom_migration_fake_body( 'failed', $failed, $hour_ago );

		case 'failed_retry_refails':
			// After Try again, failed again, in the newer attempt.
			return wpcom_migration_fake_body( 'failed', $failed, $started > 0 ? $started : $hour_ago );

		case 'assisted_failed':
			return wpcom_migration_fake_body( 'failed', $failed + array( 'assisted' => true ), $hour_ago );

		case 'assisted_ready':
			return wpcom_migration_fake_body(
				'ready',
				array(
					'phase'    => null,
					'preview'  => null,
					'assisted' => true,
				),
				$hour_ago
			);

		case 'assisted_completed':
			return wpcom_migration_fake_body( 'completed', array( 'assisted' => true ), $hour_ago );

		case 'start_completed':
			// None until Migrate, which finds it completed.
			if ( $started > 0 ) {
				return wpcom_migration_fake_body( 'completed', array(), $hour_ago );
			}
			break;

		case 'preview_expired':
			return wpcom_migration_fake_body(
				'completed',
				array( 'preview' => wpcom_migration_fake_preview( time() - DAY_IN_SECONDS ) ),
				time() - 8 * DAY_IN_SECONDS
			);

		case 'kept':
			return wpcom_migration_fake_body(
				'completed',
				array(
					'preview' => null,
					'domain'  => array(
						'source_domain' => wpcom_migration_fake_source_domain(),
						'connect_url'   => 'https://wordpress.com/setup/domain/use-my-domain?siteSlug=' . WPCOM_MIGRATION_FAKE_SLUG . '&initialQuery=' . rawurlencode( wpcom_migration_fake_source_domain() ) . '&step=transfer-or-connect',
					),
				),
				$hour_ago
			);
	}

	return array(
		'state'        => 'none',
		'phase'        => null,
		'progress'     => null,
		'findings'     => array(),
		'error'        => null,
		'started_at'   => null,
		'updated_at'   => null,
		'completed_at' => null,
		'site'         => null,
		'preview'      => null,
		'domain'       => null,
		'poll_after'   => null,
		'assisted'     => false,
	);
}

/**
 * A faked run's status, some seconds after /start: creating_site, then
 * running through the four steps, then completed. A run in a site that
 * exists already skips creating it.
 *
 * @param int  $elapsed  Seconds since /start.
 * @param bool $new_site Whether the run creates the site.
 * @return array
 */
function wpcom_migration_fake_run_body( $elapsed, $new_site = true ) {
	$started = time() - $elapsed;
	if ( ! $new_site ) {
		$elapsed += WPCOM_MIGRATION_FAKE_CREATE_SECONDS;
	}

	if ( $elapsed >= WPCOM_MIGRATION_FAKE_RUN_SECONDS ) {
		return wpcom_migration_fake_body( 'completed', array(), $started );
	}

	// Steps 2 to 4 share the running time: a quarter, a half, a quarter.
	$running = WPCOM_MIGRATION_FAKE_RUN_SECONDS - WPCOM_MIGRATION_FAKE_CREATE_SECONDS;
	$into    = $elapsed - WPCOM_MIGRATION_FAKE_CREATE_SECONDS;
	if ( $into < 0 ) {
		$step = 1;
	} elseif ( $into < $running / 4 ) {
		$step = 2;
	} elseif ( $into < $running * 3 / 4 ) {
		$step = 3;
	} else {
		$step = 4;
	}

	$phases   = array(
		1 => 'create_site',
		2 => 'check_source',
		3 => 'copy_site',
		4 => 'finish',
	);
	$messages = array(
		1 => 'Setting up your new site',
		2 => 'Checking your site',
		3 => 'Copying your files and database',
		4 => 'Finishing up',
	);
	$labels   = array( 'Creating your site', 'Checking your site', 'Copying your site', 'Finishing up' );

	return wpcom_migration_fake_body(
		1 === $step ? 'creating_site' : 'running',
		array(
			'phase'      => $phases[ $step ],
			'progress'   => array(
				'message' => $messages[ $step ],
				// Rises with time and never reaches 100.
				'percent' => min( 99, (int) floor( 100 * $elapsed / WPCOM_MIGRATION_FAKE_RUN_SECONDS ) ),
				'step'    => $step,
				'steps'   => array_map(
					static function ( $label ) {
						return array( 'label' => $label );
					},
					$labels
				),
			),
			'preview'    => wpcom_migration_fake_preview( time() + 7 * DAY_IN_SECONDS ),
			'poll_after' => 5,
		),
		$started
	);
}

/**
 * A status body about the faked site.
 *
 * @param string $state      The state.
 * @param array  $fields     Fields to add or replace.
 * @param int    $started_at When the attempt started.
 * @return array
 */
function wpcom_migration_fake_body( $state, array $fields, $started_at ) {
	$completed = 'completed' === $state;

	return array_merge(
		array(
			'state'        => $state,
			'phase'        => $completed ? 'done' : null,
			'progress'     => null,
			'findings'     => array(),
			'error'        => null,
			'started_at'   => gmdate( 'c', $started_at ),
			'updated_at'   => gmdate( 'c' ),
			'completed_at' => $completed ? gmdate( 'c', min( time(), $started_at + WPCOM_MIGRATION_FAKE_RUN_SECONDS ) ) : null,
			'site'         => array(
				'blog_id'    => WPCOM_MIGRATION_FAKE_BLOG_ID,
				'slug'       => WPCOM_MIGRATION_FAKE_SLUG,
				'manage_url' => wpcom_migration_fake_manage_url(),
			),
			'preview'      => wpcom_migration_fake_preview( time() + 7 * DAY_IN_SECONDS ),
			'domain'       => null,
			'poll_after'   => null,
			'assisted'     => false,
		),
		$fields
	);
}

/**
 * A preview that expires at a time.
 *
 * @param int $expires_at When it expires.
 * @return array
 */
function wpcom_migration_fake_preview( $expires_at ) {
	return array(
		'share_url'  => 'https://' . WPCOM_MIGRATION_FAKE_SLUG . '/?share=fake',
		'keep_url'   => 'https://wordpress.com/setup/preview-site/keep?siteSlug=' . WPCOM_MIGRATION_FAKE_SLUG,
		'expires_at' => gmdate( 'c', $expires_at ),
	);
}

/**
 * The faked site's page on WordPress.com.
 *
 * @return string
 */
function wpcom_migration_fake_manage_url() {
	return 'https://wordpress.com/sites/' . WPCOM_MIGRATION_FAKE_SLUG;
}

/**
 * This site's domain, as WordPress.com would name it.
 *
 * @return string
 */
function wpcom_migration_fake_source_domain() {
	return (string) wp_parse_url( home_url(), PHP_URL_HOST );
}

/**
 * A JSON response.
 *
 * @param int   $http The HTTP status.
 * @param array $body The body.
 * @return array
 */
function wpcom_migration_fake_json( $http, array $body ) {
	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => wp_json_encode( $body ),
		'response' => array(
			'code'    => $http,
			'message' => get_status_header_desc( $http ),
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

/**
 * A WordPress REST error response.
 *
 * @param int    $http The HTTP status.
 * @param string $code The error code.
 * @return array
 */
function wpcom_migration_fake_error( $http, $code ) {
	return wpcom_migration_fake_json(
		$http,
		array(
			'code'    => $code,
			'message' => 'Faked error: ' . $code,
			'data'    => array( 'status' => $http ),
		)
	);
}

/**
 * A 401 turning down the request's signature as too old, as for a site
 * whose clock is wrong.
 *
 * @param bool $with_date Whether to send a Date header an hour behind this
 *                        site's clock.
 * @return array
 */
function wpcom_migration_fake_clock_error( $with_date ) {
	$response = wpcom_migration_fake_json(
		401,
		array(
			'code'    => 'invalid_signature',
			'message' => 'The timestamp is too old.',
			'data'    => array( 'status' => 401 ),
		)
	);
	if ( $with_date ) {
		$response['headers']['date'] = gmdate( 'D, d M Y H:i:s', time() - HOUR_IN_SECONDS ) . ' GMT';
	}
	return $response;
}

// Any change to the option, from WP-CLI or the menu, starts the scenario afresh.
add_action( 'add_option_' . WPCOM_MIGRATION_FAKE_OPTION, 'wpcom_migration_fake_reset' );
add_action( 'update_option_' . WPCOM_MIGRATION_FAKE_OPTION, 'wpcom_migration_fake_reset' );
add_action( 'delete_option_' . WPCOM_MIGRATION_FAKE_OPTION, 'wpcom_migration_fake_reset' );

/**
 * Switches scenario from the admin-bar menu, or restarts the current one.
 */
function wpcom_migration_fake_switch() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Only administrators can switch the faked scenario.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( WPCOM_MIGRATION_FAKE_ACTION );

	$scenario = sanitize_key( wp_unslash( $_GET['scenario'] ?? '' ) );
	if ( ! isset( wpcom_migration_fake_scenarios()[ $scenario ] ) ) {
		wp_die( 'Unknown scenario.', '', array( 'response' => 400 ) );
	}

	update_option( WPCOM_MIGRATION_FAKE_OPTION, $scenario, false );
	// Also when it was already chosen: that restarts it.
	wpcom_migration_fake_reset();

	wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
	exit;
}
add_action( 'admin_post_' . WPCOM_MIGRATION_FAKE_ACTION, 'wpcom_migration_fake_switch' );

/**
 * Adds the scenario menu to the admin bar, for administrators.
 *
 * @param WP_Admin_Bar $bar The admin bar.
 */
function wpcom_migration_fake_admin_bar( $bar ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$current = wpcom_migration_fake_scenario();
	$bar->add_node(
		array(
			'id'    => 'wpcom-migration-fake',
			'title' => 'Fake WP.com: ' . esc_html( $current ),
		)
	);

	$link = static function ( $scenario ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => WPCOM_MIGRATION_FAKE_ACTION,
					'scenario' => $scenario,
				),
				admin_url( 'admin-post.php' )
			),
			WPCOM_MIGRATION_FAKE_ACTION
		);
	};

	$bar->add_node(
		array(
			'id'     => 'wpcom-migration-fake-restart',
			'parent' => 'wpcom-migration-fake',
			'title'  => 'Restart ' . esc_html( $current ),
			'href'   => $link( $current ),
		)
	);
	if ( class_exists( 'Automattic\WPCOM_Migration\Reprint\Settings_Page' ) ) {
		$bar->add_node(
			array(
				'id'     => 'wpcom-migration-fake-screen',
				'parent' => 'wpcom-migration-fake',
				'title'  => 'Open the migration screen',
				'href'   => Automattic\WPCOM_Migration\Reprint\Settings_Page::page_url(),
			)
		);
	}

	foreach ( wpcom_migration_fake_scenarios() as $scenario => $about ) {
		$group = 'wpcom-migration-fake-' . sanitize_title( $about['group'] );
		if ( ! $bar->get_node( $group ) ) {
			$bar->add_node(
				array(
					'id'     => $group,
					'parent' => 'wpcom-migration-fake',
					'title'  => esc_html( $about['group'] ),
				)
			);
		}
		$bar->add_node(
			array(
				'id'     => 'wpcom-migration-fake-' . $scenario,
				'parent' => $group,
				'title'  => ( $scenario === $current ? '&#10003; ' : '' ) . esc_html( $scenario . ': ' . $about['label'] ),
				'href'   => $link( $scenario ),
			)
		);
	}
}
add_action( 'admin_bar_menu', 'wpcom_migration_fake_admin_bar', 100 );

/**
 * Whether this request is the plugin's migration screen.
 *
 * @return bool
 */
function wpcom_migration_fake_on_screen() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads the page slug only.
	return 'wpcom-migration-status' === sanitize_key( wp_unslash( $_GET['page'] ?? '' ) );
}

/**
 * Prints the notice that the answers are faked.
 */
function wpcom_migration_fake_notice() {
	$scenario = wpcom_migration_fake_scenario();
	printf(
		'<div class="notice notice-warning wpcom-migration-fake-notice"><p><strong>Fake WordPress.com answers: %s</strong> (%s)</p></div>',
		esc_html( $scenario ),
		esc_html( wpcom_migration_fake_scenarios()[ $scenario ]['label'] )
	);
}

// The screen drops other notices in admin_head, so this one is added after.
add_action(
	'admin_head',
	static function () {
		if ( wpcom_migration_fake_on_screen() ) {
			add_action( 'admin_notices', 'wpcom_migration_fake_notice' );
		}
	},
	PHP_INT_MAX
);
