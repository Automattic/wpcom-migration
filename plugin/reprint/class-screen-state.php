<?php
/**
 * Which migration screen shows, and what it shows.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration\Reprint;

use Automattic\WPCOM_Migration\Connection;
use Automattic\WPCOM_Migration\Continue_Url;
use Automattic\WPCOM_Migration\Migration_Start;
use Automattic\WPCOM_Migration\Migration_Status;
use Automattic\WPCOM_Migration\Start_After_Connect;

/**
 * The one place the screen is chosen. Settings_Page renders from it, and the
 * status route answers with it, so the browser draws the same screen the
 * server would.
 */
class Screen_State {

	/**
	 * Screens the browser script draws. Mirrored in the client's status.ts.
	 *
	 * @var string[]
	 */
	const DRAWN_IN_BROWSER = array( 'start', 'started', 'progress', 'ready', 'attention', 'preview', 'expired', 'kept', 'completed', 'assisted', 'source_mismatch' );

	/**
	 * Screens that ask again while they show.
	 *
	 * @var string[]
	 */
	const POLLING = array( 'started', 'progress', 'ready', 'attention', 'assisted' );

	/**
	 * The current screen and its data.
	 *
	 * Screens: refused (may not migrate), source_mismatch, assisted, started
	 * (a start from here not yet running), progress, ready, attention
	 * (paused or failed), preview, expired, kept (completed, with a domain to
	 * connect), completed, start (Migrate here), set_up (start on
	 * WordPress.com), continue (go on there), key_added and connect.
	 *
	 * Links are WordPress.com's, already checked by Migration_Status, or this
	 * site's own. Text is plain.
	 *
	 * @param bool $with_connection Whether the connection section is loaded.
	 * @return array
	 */
	public static function current( $with_connection = true ) {
		$view = array(
			'state'               => null,
			'started'             => false,
			'assisted'            => null,
			'source_mismatch'     => false,
			'steps'               => array(),
			'step'                => 1,
			'percent'             => null,
			'poll_after'          => Migration_Status::RETRY_AFTER,
			'screen'              => 'refused',
			// Whether WordPress.com's status was had; a poll without it keeps
			// the screen it has.
			'known'               => true,
			'poll'                => false,
			'can_start'           => false,
			'can_retry'           => false,
			'start_form'          => null,
			// The connect screen's button reads "Connect and migrate".
			'connect_start'       => false,
			// Start at once: the user pressed "Connect and migrate" and has
			// just come back connected. Only on the start screen, and only
			// in the page load that consumed the request.
			'start_after_connect' => false,
			'key'                 => array(
				'url'    => Key_Page::page_url(),
				// '', add, manage or instead.
				'button' => '',
				'link'   => false,
				'stored' => '' !== Key_Page::stored_key(),
			),
			'links'               => array(
				'continue' => '',
				'follow'   => '',
				'preview'  => '',
				'connect'  => '',
				'site'     => '',
			),
			'error'               => '',
			'findings'            => array(),
			'connection_failed'   => false,
			'expires'             => '',
			'domain'              => '',
			'into_preview'        => false,
		);

		if ( ! Access::can_migrate() ) {
			return $view;
		}

		$user_connected = $with_connection && Connection::is_user_connected();
		$current        = $user_connected ? Migration_Status::current() : null;
		if ( $user_connected ) {
			Migration_Start::note_status( $current );
		}

		if ( $with_connection ) {
			$shown    = Migration_Status::shown();
			$progress = Migration_Status::progress( $shown );

			$view['state']           = null === $current ? null : $current['state'];
			$view['started']         = $user_connected && Migration_Start::is_available() && Migration_Start::is_started();
			$view['assisted']        = null === $current ? null : Migration_Status::is_assisted( $current );
			$view['source_mismatch'] = Migration_Start::shows_source_mismatch();
			$view['steps']           = $progress['steps'];
			$view['step']            = $progress['step'];
			$view['percent']         = $progress['percent'];
			$view['poll_after']      = Migration_Status::poll_after( $current );
			$view['known']           = ! $user_connected || ! Migration_Start::is_available() || null !== $current || $view['source_mismatch'];
		}

		$view['screen'] = self::choose( $view, $current, $user_connected, $with_connection );
		$view['poll']   = in_array( $view['screen'], self::POLLING, true );

		return self::describe( $view, $current, $user_connected, $with_connection );
	}

	/**
	 * Picks the screen, in the order the screen has always gone by.
	 *
	 * @param array      $view            The view so far.
	 * @param array|null $current         The user's status, or null.
	 * @param bool       $user_connected  Whether the user is connected.
	 * @param bool       $with_connection Whether the connection is loaded.
	 * @return string
	 */
	private static function choose( array $view, $current, $user_connected, $with_connection ) {
		// Before anything else: WordPress.com can't report or start the
		// migration until it has the current address.
		if ( $view['source_mismatch'] ) {
			return 'source_mismatch';
		}

		// The team has it, even over a start under way.
		if ( null !== $current && Migration_Status::is_assisted( $current ) ) {
			return 'assisted';
		}

		// A start from here is set up on WordPress.com before it runs: until
		// it runs, the screen still says it started. A retry's status stays
		// failed until it runs.
		$reported = $user_connected && Migration_Status::reports_migration() ? $current : null;
		$not_run  = null !== $reported && Migration_Start::holds_for( $reported );
		$started  = $user_connected && Migration_Start::is_available() && Migration_Start::is_started();

		if ( $started && ( null === $reported || $not_run ) ) {
			return 'started';
		}

		if ( null !== $reported ) {
			return self::reported_screen( $reported );
		}

		// A start from here is under way but the start is now off, as when
		// WordPress.com switched it off since: send the user on to it, never
		// to set up a second one.
		if ( $user_connected && ! Migration_Start::is_available() && Migration_Start::is_started() ) {
			return 'continue';
		}

		$has_key = '' !== Key_Page::stored_key();

		if ( $with_connection && Migration_Start::can_start() ) {
			return 'start';
		}
		if ( $user_connected && ! $has_key && Continue_Url::is_unmatched() ) {
			return 'set_up';
		}
		if ( $user_connected ) {
			return 'continue';
		}

		return $has_key ? 'key_added' : 'connect';
	}

	/**
	 * The screen for a migration WordPress.com reports.
	 *
	 * @param array $status The status.
	 * @return string
	 */
	private static function reported_screen( array $status ) {
		$state   = $status['state'];
		$preview = $status['preview'];
		$domain  = $status['domain'];

		if ( in_array( $state, Migration_Status::UNDER_WAY_STATES, true ) ) {
			return 'progress';
		}
		if ( 'ready' === $state ) {
			return 'ready';
		}
		if ( in_array( $state, Migration_Status::ATTENTION_STATES, true ) ) {
			return 'attention';
		}
		if ( null !== $preview && null !== $preview['expires_at'] && $preview['expires_at'] <= time() ) {
			return 'expired';
		}
		if ( null !== $preview && '' !== $preview['share_url'] ) {
			return 'preview';
		}
		if ( null === $preview && null !== $domain && '' !== $domain['source_domain'] && '' !== $domain['connect_url'] ) {
			return 'kept';
		}

		return 'completed';
	}

	/**
	 * Adds what the chosen screen shows: its links, key button and texts.
	 *
	 * @param array      $view            The view, with its screen.
	 * @param array|null $current         The user's status, or null.
	 * @param bool       $user_connected  Whether the user is connected.
	 * @param bool       $with_connection Whether the connection is loaded.
	 * @return array
	 */
	private static function describe( array $view, $current, $user_connected, $with_connection ) {
		$has_key = $view['key']['stored'];
		$screen  = $view['screen'];

		if ( 'source_mismatch' === $screen ) {
			$view['key']['button'] = 'add';
			return $view;
		}

		if ( 'assisted' === $screen ) {
			$view['links']['site'] = $current['manage_url'];
			return $view;
		}

		if ( 'started' === $screen || 'progress' === $screen ) {
			$shown                   = 'started' === $screen ? Migration_Status::shown() : $current;
			$view['links']['follow'] = null !== $shown && '' !== $shown['manage_url'] ? $shown['manage_url'] : esc_url_raw( Migration_Start::continue_url() );
			$view['into_preview']    = 'started' === $screen || Migration_Start::owns( $current ) || null !== $current['preview'];
			// Until it runs, the key is how to go on if WordPress.com can't
			// install it.
			$view['key']['link'] = 'started' === $screen;
			return $view;
		}

		if ( null !== $current && in_array( $screen, array( 'ready', 'attention', 'expired', 'preview', 'kept', 'completed' ), true ) ) {
			$view['links']['continue'] = '' !== $current['manage_url'] ? $current['manage_url'] : esc_url_raw( Migration_Start::continue_url() );
			$offer_key                 = 'ready' === $screen;

			if ( 'ready' === $screen ) {
				// Set up but not copying, as when WordPress.com couldn't
				// queue a start: starting again queues it.
				// The key is linked quietly beside the start.
				$view['can_start'] = Migration_Start::can_start();
				if ( $view['can_start'] ) {
					$view['start_form']  = self::start_form( 'start' );
					$view['key']['link'] = true;
					$offer_key           = false;
				}
			} elseif ( 'attention' === $screen ) {
				$view['error']             = self::error_text( $current );
				$view['findings']          = self::finding_texts( $current );
				$view['connection_failed'] = $current['connection_failed'];
				$offer_key                 = $current['connection_failed'];
				// A failed migration can go on with the key, so link it
				// quietly. A paused one waits for the user on WordPress.com.
				$view['key']['link'] = 'failed' === $current['state'] && ! $offer_key && ! $has_key;
				$view['can_retry']   = Migration_Start::can_retry();
				if ( $view['can_retry'] ) {
					$view['start_form'] = self::start_form( 'retry' );
				}
			} elseif ( 'preview' === $screen ) {
				$view['links']['preview'] = $current['preview']['share_url'];
				$view['expires']          = null === $current['preview']['expires_at'] ? '' : wp_date( get_option( 'date_format' ), $current['preview']['expires_at'] );
			} elseif ( 'kept' === $screen ) {
				$view['links']['connect'] = $current['domain']['connect_url'];
				$view['domain']           = $current['domain']['source_domain'];
			}

			if ( $has_key ) {
				$view['key']['button'] = 'manage';
			} elseif ( $offer_key ) {
				$view['key']['button'] = 'add';
			}
			return $view;
		}

		// The screens before a migration: the key button leads to adding one
		// or managing the one stored, and reads as the fallback beside the
		// connect button.
		if ( $has_key ) {
			$view['key']['button'] = 'manage';
		} elseif ( $with_connection && ! $user_connected ) {
			$view['key']['button'] = 'instead';
		} else {
			$view['key']['button'] = 'add';
		}

		if ( 'start' === $screen ) {
			$view['can_start']           = true;
			$view['start_form']          = self::start_form( 'start' );
			$view['start_after_connect'] = Start_After_Connect::is_due();
		}

		if ( 'connect' === $screen && $with_connection ) {
			$view['connect_start'] = Migration_Start::may_offer_before_connecting();
		}

		return $view;
	}

	/**
	 * The plugin's words for the error a status reports, by its code, or ''
	 * for none. WordPress.com's own message is English only, so it isn't
	 * shown. A connection failure has its own sentence on the screen.
	 *
	 * @param array $status The status.
	 * @return string Plain text.
	 */
	private static function error_text( array $status ) {
		// A status stored before codes were kept has none.
		$code = $status['error_code'] ?? null;
		if ( null === $code || Migration_Status::CONNECTION_FAILED_FINDING === $code ) {
			return '';
		}

		$text = 'paused' === $status['state']
			? __( 'WordPress.com paused the migration.', 'wpcom-migration' )
			: __( 'WordPress.com couldn\'t finish the migration.', 'wpcom-migration' );
		if ( '' === $code ) {
			return $text;
		}

		/* translators: %s: error code. */
		return $text . ' ' . sprintf( Settings_Page::checked_format( __( 'Error code: %s.', 'wpcom-migration' ), 'Error code: %s.', 1 ), $code );
	}

	/**
	 * The plugin's words for each finding a status reports, by its code. The
	 * connection failure is left out: the screen explains it on its own.
	 *
	 * @param array $status The status.
	 * @return string[] Plain text.
	 */
	private static function finding_texts( array $status ) {
		$texts = array();
		foreach ( $status['finding_codes'] ?? array() as $code ) {
			if ( Migration_Status::CONNECTION_FAILED_FINDING === $code ) {
				continue;
			}
			if ( '' === $code ) {
				$texts[] = __( 'WordPress.com found a problem.', 'wpcom-migration' );
				continue;
			}
			/* translators: %s: a code WordPress.com gives the problem. */
			$texts[] = sprintf( Settings_Page::checked_format( __( 'WordPress.com found a problem. Code: %s.', 'wpcom-migration' ), 'WordPress.com found a problem. Code: %s.', 1 ), $code );
		}

		return array_values( array_unique( $texts ) );
	}

	/**
	 * What the Migrate form posts, for a browser that can't use the start
	 * route: { url, action, nonce, kind }.
	 *
	 * @param string $kind start or retry.
	 * @return array
	 */
	private static function start_form( $kind ) {
		return array(
			'url'    => admin_url( 'admin-post.php' ),
			'action' => Migration_Start::START_ACTION,
			'nonce'  => wp_create_nonce( Migration_Start::START_ACTION ),
			'kind'   => $kind,
		);
	}
}
