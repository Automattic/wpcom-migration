<?php
/**
 * The Reprint migration screen: connect to WordPress.com or add the
 * migration key, then continue on WordPress.com.
 *
 * Modeled on reprint-server-wp's SettingsPage.
 *
 * @package wpcom-migration
 */

namespace Automattic\WPCOM_Migration\Reprint;

/**
 * Renders wp-admin/admin.php?page=wpcom-migration-status and places the
 * WordPress.com connection controls, and owns the plugin's sidebar row.
 */
class Settings_Page {

	/**
	 * Page slug; the screen lives at admin.php?page=<slug>.
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'wpcom-migration-status';

	/**
	 * Style handle for settings-page.css.
	 *
	 * @var string
	 */
	const STYLE_HANDLE = 'wpcom-migration-reprint-screen';

	/**
	 * Absolute path of the plugin's main file.
	 *
	 * @var string
	 */
	private $plugin_file;

	/**
	 * Hook suffix returned by add_menu_page().
	 *
	 * @var string|false
	 */
	private $page_hook = false;

	/**
	 * The WordPress.com connection section, when the connection bootstrap
	 * has loaded.
	 *
	 * @var \Automattic\WPCOM_Migration\Connect_Page|null
	 */
	private $connection_section = null;

	/**
	 * Registers the screen, its styles and its notice suppression.
	 *
	 * @param string $plugin_file Absolute path of the plugin's main file.
	 */
	public function __construct( $plugin_file ) {
		$this->plugin_file = $plugin_file;

		add_action( 'admin_menu', array( $this, 'add_admin_menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_head', array( $this, 'remove_admin_notices' ), 3 );
	}

	/**
	 * The screen's URL.
	 *
	 * @param int|null $site_id A site of the network, or null for the current site.
	 * @return string
	 */
	public static function page_url( $site_id = null ) {
		return get_admin_url( $site_id, 'admin.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * Attaches the WordPress.com connection section.
	 *
	 * @param \Automattic\WPCOM_Migration\Connect_Page $section The section.
	 */
	public function set_connection_section( \Automattic\WPCOM_Migration\Connect_Page $section ) {
		$this->connection_section = $section;
	}

	/**
	 * Registers the screen as the plugin's one sidebar entry, with Connection
	 * as its first flyout row, unless owns_menu() says otherwise. The screen
	 * stays reachable at its URL either way.
	 */
	public function add_admin_menu() {
		$this->page_hook = add_menu_page(
			__( 'Migrate to WordPress.com', 'wpcom-migration' ),
			__( 'Migrate to WordPress.com', 'wpcom-migration' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' ),
			'dashicons-wordpress-alt'
		);

		if ( self::owns_menu() ) {
			add_submenu_page(
				self::PAGE_SLUG,
				__( 'Migrate to WordPress.com', 'wpcom-migration' ),
				__( 'Connection', 'wpcom-migration' ),
				'manage_options',
				self::PAGE_SLUG
			);
			return;
		}

		// Gone from $menu, the screen gets no flyout row of its own when the
		// key and manual screens attach to it.
		remove_menu_page( self::PAGE_SLUG );
		add_action( 'load-' . $this->page_hook, array( $this, 'set_title' ) );
	}

	/**
	 * Whether the screen gets the plugin's sidebar row, with Connection and
	 * Migration Key under it: on a single site, and on every site of a
	 * network for super admins, who alone may migrate one. The network
	 * admin has no row.
	 *
	 * Every super admin, not only those Access lets migrate this site: one
	 * with no administrator role here finds the row, and the screen tells
	 * them how to get the role.
	 *
	 * @return bool
	 */
	public static function owns_menu() {
		return ! is_multisite() || is_super_admin();
	}

	/**
	 * Sets the screen's <title>, which core otherwise looks up in the
	 * sidebar rows.
	 */
	public function set_title() {
		global $title;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- admin-header.php prints this global.
		$title = __( 'Migrate to WordPress.com', 'wpcom-migration' );
	}

	/**
	 * Enqueues the screen's styles on the screen only.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( false === $this->page_hook || $hook_suffix !== $this->page_hook ) {
			return;
		}

		self::enqueue_styles( $this->plugin_file );
	}

	/**
	 * Enqueues the screen stylesheets, which Key_Page shares.
	 *
	 * @param string $plugin_file Absolute path of the plugin's main file.
	 */
	public static function enqueue_styles( $plugin_file ) {
		$plugin_data = get_file_data( $plugin_file, array( 'Version' => 'Version' ) );
		$version     = '' !== $plugin_data['Version'] ? $plugin_data['Version'] : false;

		wp_enqueue_style(
			'wpcom-migration-variables',
			plugins_url( 'assets/css/variables.css', $plugin_file ),
			array(),
			$version
		);
		wp_enqueue_style(
			'wpcom-migration-fonts',
			plugins_url( 'assets/css/fonts.css', $plugin_file ),
			array(),
			$version
		);
		wp_enqueue_style(
			self::STYLE_HANDLE,
			plugins_url( 'reprint/settings-page.css', $plugin_file ),
			array( 'wpcom-migration-variables', 'wpcom-migration-fonts' ),
			$version
		);
	}

	/**
	 * Drops other plugins' notices on this screen, as the old main screen
	 * does: the layout has nowhere to put them.
	 */
	public function remove_admin_notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Comparing the page slug selects a display behaviour.
		if ( self::PAGE_SLUG !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) {
			return;
		}

		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
	}

	/**
	 * Renders the screen: one centred column.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( null !== $this->connection_section ) {
			// Where wp-admin puts notices: above the page, not inside the column.
			echo '<div class="wpcom-migration-notices">';
			$this->connection_section->render_result_notice();
			\Automattic\WPCOM_Migration\Migration_Start::render_result_notice();
			echo '</div>';
		}
		?>
		<div class="wpcom-migration-container">
			<main class="wpcom-migration-content">
				<h1><?php esc_html_e( 'Migrate your site to WordPress.com', 'wpcom-migration' ); ?></h1>
				<?php $this->render_body(); ?>
			</main>
		</div>
		<?php
	}

	/**
	 * Renders what goes under the heading. Where WordPress.com's address for
	 * this site isn't this site's, and a start could otherwise be offered,
	 * the screen says so; see render_source_mismatch(). Where WordPress.com's
	 * team has a migration not yet completed, the screen says that; see
	 * render_assisted(). While a migration is on its way,
	 * a start from here or one WordPress.com reports being prepared or
	 * copied, the screen shows its progress; see render_progress(). Where
	 * WordPress.com reports a migration in any other state to a connected
	 * user, however it was started, the screen shows that; see
	 * render_status(). Where Migration_Start::can_start() says so, a user
	 * connected to WordPress.com starts the migration here.
	 * Otherwise a connected user is sent on to it, or,
	 * without a key, to where a migration begins when no site of theirs is
	 * waiting there; with a key stored, the primary button sends them on too,
	 * while a secondary one still offers the connection; anyone else is asked
	 * to connect, with the migration key as the fallback. Either way the key
	 * button is there, adding one or managing the one stored.
	 */
	private function render_body() {
		if ( ! Access::can_migrate() ) {
			self::render_sentence( Access::refusal() );
			return;
		}

		if ( is_multisite() ) {
			self::render_sentence(
				/* translators: %s: the site's address, such as example.com/shop. */
				static fn() => __( 'This moves only this site of the network, %s. To move another site, open its dashboard and choose Migrate to WordPress.com there.', 'wpcom-migration' ),
				'<strong>' . esc_html( untrailingslashit( preg_replace( '#^https?://#', '', home_url() ) ) ) . '</strong>'
			);
		}

		$section        = $this->connection_section;
		$user_connected = null !== $section && \Automattic\WPCOM_Migration\Connection::is_user_connected();
		$has_key        = '' !== Key_Page::stored_key();

		// Before all else, a start under way here included: WordPress.com
		// can't report this site's migration, nor take a start, until it has
		// this site's address. Only where a start could otherwise be
		// offered; elsewhere, the screen is the one it was before. The screen
		// has no script, so nothing asks again over and over.
		if ( null !== $section && \Automattic\WPCOM_Migration\Migration_Start::shows_source_mismatch() ) {
			$this->render_source_mismatch();
			$section->render_account();
			return;
		}

		// WordPress.com's team has the migration and hasn't completed it,
		// even a start under way here: nothing to start, retry or key.
		$current = $user_connected ? \Automattic\WPCOM_Migration\Migration_Status::current() : null;
		if ( null !== $current && \Automattic\WPCOM_Migration\Migration_Status::is_assisted( $current ) ) {
			$this->render_assisted( $current );
			$section->render_account();
			return;
		}

		// A start from here is set up on WordPress.com before it runs: until
		// it runs, the screen still says it started, not to start it there.
		$reported      = $user_connected && \Automattic\WPCOM_Migration\Migration_Status::reports_migration() ? \Automattic\WPCOM_Migration\Migration_Status::current() : null;
		$started_ready = null !== $reported && 'ready' === $reported['state'] && \Automattic\WPCOM_Migration\Migration_Start::owns( $reported );
		$started       = $user_connected && \Automattic\WPCOM_Migration\Migration_Start::is_enabled() && \Automattic\WPCOM_Migration\Migration_Start::is_started();

		if ( $started && ( null === $reported || $started_ready ) ) {
			// Started here, and not yet running: the script asks again. It
			// knows the state this screen stands for: none, a call-off of
			// another migration, or this one set up and waiting. So only a
			// change reloads it, or the start ending: the key installed, the
			// start lapsed or called off. Only this start's own status is
			// shown, never another migration's. Until it runs, the key is
			// how to go on if WordPress.com can't install it. A stored key
			// ends the start, so there is none to manage here.
			$this->render_progress( \Automattic\WPCOM_Migration\Migration_Status::shown(), null === $current ? 'none' : $current['state'], true, true, true );
			$section->render_account();
			return;
		}

		if ( null !== $reported && in_array( $reported['state'], \Automattic\WPCOM_Migration\Migration_Status::UNDER_WAY_STATES, true ) ) {
			$this->render_progress( $reported, $reported['state'], false, \Automattic\WPCOM_Migration\Migration_Start::owns( $reported ) );
			$section->render_account();
			return;
		}

		if ( null !== $reported ) {
			$this->render_status( $reported, $has_key );
			$section->render_account();
			return;
		}

		$starts_here = null !== $section && \Automattic\WPCOM_Migration\Migration_Start::can_start();
		$unmatched   = ! $starts_here && $user_connected && ! $has_key && \Automattic\WPCOM_Migration\Continue_Url::is_unmatched();

		if ( $starts_here ) {
			self::render_sentence( __( 'WordPress.com copies your posts, pages, media, themes, plugins, and settings into a free preview site. This site will stay online while we copy it.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Look over the preview, then choose a plan to keep it.', 'wpcom-migration' ) );
		} elseif ( $unmatched ) {
			self::render_sentence( __( 'Your site is connected. To migrate it, set up your new site on WordPress.com first.', 'wpcom-migration' ) );
		} elseif ( $user_connected ) {
			self::render_sentence( __( 'Your site is ready to migrate. Head over to WordPress.com to start and manage the migration. This site will stay online while it\'s copied.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' ) );
		} elseif ( $has_key ) {
			// The key is stored, not known to be the right one, so this doesn't claim the site is ready.
			self::render_sentence(
				/* translators: %s: a link reading "WordPress.com". */
				static fn() => __( 'Migration key added. Head over to %s to start and manage the migration. This site will stay online while it\'s copied.', 'wpcom-migration' ),
				self::wordpress_com_link()
			);
			self::render_sentence( __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' ) );
		} else {
			self::render_sentence( __( 'WordPress.com copies your posts, pages, media, themes, plugins, and settings. This site will stay online while we copy it.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Connect this site to your WordPress.com account, then start the migration on WordPress.com. Can\'t connect? Copy over the migration key instead.', 'wpcom-migration' ) );
		}

		echo '<div class="wpcom-migration-actions">';
		if ( null !== $section ) {
			if ( $starts_here ) {
				\Automattic\WPCOM_Migration\Migration_Start::render_start_button();
			} elseif ( $unmatched ) {
				$section->render_start_button();
			} elseif ( $user_connected ) {
				$section->render_continue_button();
			} elseif ( $has_key ) {
				$section->render_continue_button();
				$section->render_connect_button( true );
			} else {
				$section->render_connect_button();
			}
		}
		if ( $has_key ) {
			$key_button = __( 'Manage Migration Key', 'wpcom-migration' );
		} elseif ( null !== $section && ! $user_connected ) {
			// Beside the connect button, the key reads as the fallback it is.
			$key_button = __( 'Use Migration Key Instead', 'wpcom-migration' );
		} else {
			$key_button = __( 'Add Migration Key', 'wpcom-migration' );
		}
		echo '<a class="wpcom-migration-button wpcom-migration-button--secondary" href="' . esc_url( Key_Page::page_url() ) . '">'
			. esc_html( $key_button )
			. '</a>';
		echo '</div>';

		if ( null === $section ) {
			return;
		}

		if ( $user_connected ) {
			$section->render_account();
		} else {
			\Automattic\WPCOM_Migration\Connect_Page::render_terms();
		}
	}

	/**
	 * Renders the migration WordPress.com reports, by its state, with the
	 * buttons that lead on from it:
	 *
	 * - Ready: set up and waiting to start, and Continue on WordPress.com.
	 * - Paused or failed: what stopped it, and Continue on WordPress.com,
	 *   where the user resolves it. When WordPress.com couldn't connect to
	 *   this site, Add Migration Key too: the key is the way around it.
	 *   Failed for another reason, a quiet link to the key.
	 * - Completed into a preview site: Preview your site, and when the
	 *   preview runs out. Keeping it is offered on the preview site itself.
	 * - Completed into a preview site that has expired: Continue on
	 *   WordPress.com.
	 * - Completed and kept, with the old domain to connect: Connect it.
	 * - Completed otherwise: Continue on WordPress.com.
	 *
	 * While the state can change on its own, the script asks again and
	 * reloads the screen when it does. A stored key keeps its button; none is
	 * offered unless WordPress.com couldn't connect, since the migration
	 * otherwise doesn't need one from here.
	 *
	 * @param array $status  The status, as Migration_Status::current() gives it.
	 * @param bool  $has_key Whether a migration key is stored.
	 */
	private function render_status( array $status, $has_key ) {
		$state     = $status['state'];
		$continue  = '' !== $status['manage_url'] ? $status['manage_url'] : \Automattic\WPCOM_Migration\Connect_Page::continue_url();
		$preview   = $status['preview'];
		$domain    = $status['domain'];
		$buttons   = array();
		$offer_key = false;
		$quiet_key = false;

		if ( 'ready' === $state ) {
			// Set up, and waiting to start: on WordPress.com for a site set up
			// there, or in a moment for one started here.
			\Automattic\WPCOM_Migration\Migration_Status::enqueue_script( $state );
			self::render_sentence( __( 'Your site is ready to migrate. Head over to WordPress.com to start and manage the migration. This site will stay online while it\'s copied.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' ) );
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
			// Until it runs, the key is how to go on if WordPress.com can't
			// install it, as on the screen before it reported anything.
			$offer_key = true;
		} elseif ( in_array( $state, \Automattic\WPCOM_Migration\Migration_Status::ATTENTION_STATES, true ) ) {
			\Automattic\WPCOM_Migration\Migration_Status::enqueue_script( $state );
			self::render_sentence( __( 'Your migration has stopped and needs your attention. Head over to WordPress.com to see what happened and carry on.', 'wpcom-migration' ) );
			if ( '' !== $status['error'] ) {
				echo '<p class="wpcom-migration-guidance">' . esc_html( $status['error'] ) . '</p>';
			}
			if ( array() !== $status['findings'] ) {
				echo '<ul class="wpcom-migration-findings">';
				foreach ( $status['findings'] as $finding ) {
					echo '<li>' . esc_html( $finding ) . '</li>';
				}
				echo '</ul>';
			}
			$offer_key = $status['connection_failed'];
			if ( $offer_key && $has_key ) {
				self::render_sentence( __( 'WordPress.com couldn\'t connect to this site to copy it. Copy the current migration key from WordPress.com and replace the one stored here, then continue on WordPress.com.', 'wpcom-migration' ) );
			} elseif ( $offer_key ) {
				self::render_sentence( __( 'WordPress.com couldn\'t connect to this site to copy it. Copy over the migration key instead, then continue on WordPress.com.', 'wpcom-migration' ) );
			}
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
			// Any failed migration may go on with the key, quietly offered;
			// WordPress.com's team doesn't have it, or this screen wouldn't
			// show. A paused one waits for the user on WordPress.com.
			$quiet_key = 'failed' === $state && ! $offer_key && ! $has_key;
		} elseif ( null !== $preview && null !== $preview['expires_at'] && $preview['expires_at'] <= time() ) {
			// Starting a new migration from here would suit this case better,
			// but can_start() refuses while a completed one is reported. Left
			// for later, with starting over in general.
			self::render_sentence( __( 'Your free preview site on WordPress.com has expired.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Head over to WordPress.com to see your options.', 'wpcom-migration' ) );
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
		} elseif ( null !== $preview && '' !== $preview['share_url'] ) {
			self::render_sentence( __( 'Your site has been copied into a free preview site on WordPress.com.', 'wpcom-migration' ) );
			if ( null !== $preview['expires_at'] ) {
				self::render_sentence(
					/* translators: %s: a date, such as January 31, 2027. */
					static fn() => __( 'Look it over, then keep it by choosing a plan on the preview site. The preview is available until %s.', 'wpcom-migration' ),
					'<strong>' . esc_html( wp_date( get_option( 'date_format' ), $preview['expires_at'] ) ) . '</strong>'
				);
			} else {
				self::render_sentence( __( 'Look it over, then keep it by choosing a plan on the preview site.', 'wpcom-migration' ) );
			}
			$buttons[] = array( $preview['share_url'], __( 'Preview your site', 'wpcom-migration' ) );
		} elseif ( null === $preview && null !== $domain && '' !== $domain['source_domain'] && '' !== $domain['connect_url'] ) {
			self::render_sentence( __( 'Your site is on WordPress.com.', 'wpcom-migration' ) );
			self::render_sentence(
				/* translators: %s: the site's domain, such as example.com. */
				static fn() => __( 'Connect %s to it, so visitors reach your new site. Keep this plugin active until your domain points to WordPress.com.', 'wpcom-migration' ),
				'<strong>' . esc_html( $domain['source_domain'] ) . '</strong>'
			);
			// A translation with other placeholders gives way to the
			// untranslated label, so this can't throw.
			/* translators: %s: the site's domain, such as example.com. */
			$buttons[] = array( $domain['connect_url'], sprintf( self::format( static fn() => __( 'Connect %s', 'wpcom-migration' ), 1 ), $domain['source_domain'] ) );
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
		} else {
			self::render_sentence( __( 'Your migration is complete. Your site is on WordPress.com.', 'wpcom-migration' ) );
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
		}

		echo '<div class="wpcom-migration-actions">';
		foreach ( $buttons as $index => $button ) {
			\Automattic\WPCOM_Migration\Connect_Page::render_wpcom_button( $button[0], $button[1], 0 !== $index );
		}
		if ( $has_key || $offer_key ) {
			echo '<a class="wpcom-migration-button wpcom-migration-button--secondary" href="' . esc_url( Key_Page::page_url() ) . '">'
				. ( $has_key ? esc_html__( 'Manage Migration Key', 'wpcom-migration' ) : esc_html__( 'Add Migration Key', 'wpcom-migration' ) )
				. '</a>';
		}
		echo '</div>';

		if ( $quiet_key ) {
			echo '<p class="wpcom-migration-description">' . self::key_link() . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- key_link() escapes.
		}
	}

	/**
	 * Renders a migration on its way: a start from here not yet running, or
	 * a migration WordPress.com reports being prepared or copied. There is
	 * nothing for the user to do on WordPress.com meanwhile, so no button:
	 * a progress bar, the steps, WordPress.com's progress message, and a
	 * link to follow it there. For a start from here not yet running, a
	 * quiet link to the migration key too: the way on if WordPress.com can't
	 * install the key itself. Once the site is prepared or copied, the key
	 * isn't for changing.
	 *
	 * The bar fills to the percent WordPress.com gives. Without one, it fills
	 * to the middle of the current step and pulses there, and screen readers
	 * get the step, not a number.
	 *
	 * The script asks again while it shows, updates the message, steps and
	 * bar in place, and reloads the screen when the state changes, or, for a
	 * start from here, once the start is over.
	 *
	 * @param array|null $status    The status shown, or null for a start's
	 *                              first step; see Migration_Status::shown().
	 * @param string     $state     The state the screen stands for, which the
	 *                              script compares: one of STATES.
	 * @param bool       $started   Whether this is a start from here that
	 *                              WordPress.com doesn't report running yet.
	 * @param bool       $preview   Whether it is a start from here, into a
	 *                              preview site, rather than one set up on
	 *                              WordPress.com.
	 * @param bool       $offer_key Whether to link to the migration key.
	 */
	private function render_progress( $status, $state, $started, $preview, $offer_key = false ) {
		$progress = \Automattic\WPCOM_Migration\Migration_Status::progress( $status );
		$steps    = $progress['steps'];
		$step     = $progress['step'];
		$percent  = $progress['percent'];
		$message  = null === $status ? '' : $status['message'];
		$follow   = null !== $status && '' !== $status['manage_url'] ? $status['manage_url'] : \Automattic\WPCOM_Migration\Connect_Page::continue_url();
		$formats  = \Automattic\WPCOM_Migration\Migration_Status::progress_formats();

		\Automattic\WPCOM_Migration\Migration_Status::enqueue_script( $state, $started ? true : null );

		self::render_sentence( __( 'Your migration is under way. This site will stay online while it\'s copied.', 'wpcom-migration' ) );

		// The formats are checked: a translation with other placeholders gives
		// way to the untranslated one, so these can't throw.
		$step_text = sprintf( $formats['step'], $step, count( $steps ), $steps[ $step - 1 ] );
		$fill      = null !== $percent ? $percent : (int) round( ( $step - 0.5 ) / count( $steps ) * 100 );

		echo '<div class="wpcom-migration-progress-panel">';
		echo '<div class="wpcom-migration-progress-bar' . ( null === $percent ? ' is-estimated' : '' ) . '" role="progressbar" aria-label="' . esc_attr__( 'Migration progress', 'wpcom-migration' ) . '"'
			. ' aria-valuemin="0" aria-valuemax="100"' . ( null !== $percent ? ' aria-valuenow="' . esc_attr( (string) $percent ) . '"' : '' )
			. ' aria-valuetext="' . esc_attr( null !== $percent ? sprintf( $formats['percent'], $percent, $step_text ) : $step_text ) . '">'
			. '<div class="wpcom-migration-progress-bar__fill" style="width: ' . esc_attr( (string) $fill ) . '%"></div>'
			. '</div>';

		// The script redraws the steps in the same markup as they change.
		echo '<ol class="wpcom-migration-steps">';
		foreach ( $steps as $index => $label ) {
			$number = $index + 1;
			if ( $number < $step ) {
				echo '<li class="wpcom-migration-steps__step is-done">';
			} elseif ( $number === $step ) {
				echo '<li class="wpcom-migration-steps__step is-current" aria-current="step">';
			} else {
				echo '<li class="wpcom-migration-steps__step">';
			}
			echo esc_html( $label ) . '</li>';
		}
		echo '</ol>';

		echo '<p class="wpcom-migration-progress" aria-live="polite"' . ( '' === $message ? ' hidden' : '' ) . '>'
			. esc_html( $message )
			. '</p>';
		echo '</div>';

		self::render_sentence(
			$preview
				? __( 'Keep this plugin active until the migration is done. We\'ll email you when your site is ready to preview.', 'wpcom-migration' )
				: __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' )
		);

		self::render_external_link( $follow, __( 'Follow on WordPress.com', 'wpcom-migration' ) );

		if ( $offer_key ) {
			echo '<p class="wpcom-migration-description">' . self::key_link() . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- key_link() escapes.
		}
	}

	/**
	 * Renders a migration WordPress.com's team has and hasn't completed,
	 * whatever its other state: they take care of it, so nothing is offered here,
	 * no start, no key and no retry, only a link to the site on WordPress.com
	 * when WordPress.com names it.
	 *
	 * The script asks again, as WordPress.com says, and reloads the screen
	 * once the state changes or the team no longer has it, as once it's done.
	 *
	 * @param array $status The status, as Migration_Status::current() gives it.
	 */
	private function render_assisted( array $status ) {
		\Automattic\WPCOM_Migration\Migration_Status::enqueue_script( $status['state'], null, true );

		self::render_sentence( __( 'WordPress.com\'s migration team is taking care of moving your site. There\'s nothing you need to do here; they\'ll email you with any news.', 'wpcom-migration' ) );
		self::render_sentence( __( 'Keep this plugin active until the migration is done.', 'wpcom-migration' ) );

		if ( '' !== $status['manage_url'] ) {
			self::render_external_link( $status['manage_url'], __( 'Open your site on WordPress.com', 'wpcom-migration' ) );
		}
	}

	/**
	 * Renders WordPress.com's refusal to report the migration because its
	 * address for this site isn't this site's, as after a change of domain
	 * it hasn't heard of. Connecting again doesn't change it, so the
	 * migration key is the way on. Nothing asks again on its own.
	 *
	 * Shown only where no key is stored, so the button adds one; see
	 * Migration_Start::shows_source_mismatch().
	 */
	private function render_source_mismatch() {
		self::render_sentence( __( 'WordPress.com has an old address for this site, so it can\'t start or show your migration from here.', 'wpcom-migration' ) );
		self::render_sentence( __( 'You can still migrate by copying over the migration key. If you changed this site\'s address recently, WordPress.com may catch up on its own later.', 'wpcom-migration' ) );

		echo '<div class="wpcom-migration-actions">';
		echo '<a class="wpcom-migration-button" href="' . esc_url( Key_Page::page_url() ) . '">'
			. esc_html__( 'Add Migration Key', 'wpcom-migration' )
			. '</a>';
		echo '</div>';
	}

	/**
	 * Renders one paragraph. The key screen shares it.
	 *
	 * @param string|\Closure $text Plain text; or, given a link, a closure
	 *                              returning the text through __(), with %s
	 *                              where the link goes: see format().
	 * @param string          $link Escaped HTML for the %s, or '' for none.
	 */
	public static function render_sentence( $text, $link = '' ) {
		$html = $text instanceof \Closure
			? sprintf( esc_html( wptexturize( self::format( $text, 1 ) ) ), $link )
			: esc_html( wptexturize( $text ) );

		echo '<p class="wpcom-migration-guidance">' . $html . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	}

	/**
	 * A translated format, checked: see checked_format(). The closure returns
	 * it through __() or esc_html__() and does nothing else. It is called
	 * again with the plugin's strings untranslated, for the untranslated
	 * format, so each format is written once, in the call wp i18n make-pot
	 * reads.
	 *
	 * @param \Closure $translate     Returns the format.
	 * @param int      $count         How many values it gets, up to 9.
	 * @param bool     $numbered_only Whether only numbered placeholders fit.
	 * @return string
	 */
	public static function format( \Closure $translate, $count, $numbered_only = false ) {
		return self::checked_format( $translate(), self::untranslated( $translate ), $count, $numbered_only );
	}

	/**
	 * What a closure returns with the plugin's strings untranslated.
	 *
	 * @param \Closure $translate Returns a string through __() or esc_html__().
	 * @return string
	 */
	private static function untranslated( \Closure $translate ) {
		$original = static function ( $translation, $text, $domain = 'wpcom-migration' ) {
			return 'wpcom-migration' === $domain ? $text : $translation;
		};

		// Last, after any other filter: the domain's own filter runs after
		// the general one.
		add_filter( 'gettext', $original, PHP_INT_MAX, 3 );
		add_filter( 'gettext_wpcom-migration', $original, PHP_INT_MAX, 2 );
		try {
			return $translate();
		} finally {
			remove_filter( 'gettext', $original, PHP_INT_MAX );
			remove_filter( 'gettext_wpcom-migration', $original, PHP_INT_MAX );
		}
	}

	/**
	 * A translated format when its placeholders fit the values it gets, else
	 * the untranslated one. Unless $numbered_only, they fit when each is %%,
	 * or %1$s up to $count, or %s, at most $count of them: the values are
	 * strings. With $numbered_only, each must be %%, or %1$s or %1$d up to
	 * $count: the screen's script fills only numbered ones. Another
	 * placeholder would make sprintf() throw on PHP 8 and break the screen.
	 *
	 * @param string $translated    The translated format.
	 * @param string $original      The untranslated format.
	 * @param int    $count         How many values it gets, up to 9.
	 * @param bool   $numbered_only Whether only numbered placeholders fit.
	 * @return string
	 */
	public static function checked_format( $translated, $original, $count, $numbered_only = false ) {
		$unnumbered = 0;
		$fits       = true;
		$rest       = preg_replace_callback(
			$numbered_only ? '/%%|%([1-9])\$[ds]/' : '/%%|%(?:([1-9])\$)?s/',
			static function ( $placeholder ) use ( $count, &$unnumbered, &$fits ) {
				if ( '%%' === $placeholder[0] ) {
					return '';
				}
				if ( isset( $placeholder[1] ) && '' !== $placeholder[1] ) {
					$fits = $fits && (int) $placeholder[1] <= $count;
				} else {
					++$unnumbered;
				}
				return '';
			},
			$translated
		);

		return $fits && $unnumbered <= $count && is_string( $rest ) && false === strpos( $rest, '%' ) ? $translated : $original;
	}

	/**
	 * A quiet link to the migration key screen. Migration_Start's notices
	 * share it.
	 *
	 * @return string Escaped HTML.
	 */
	public static function key_link() {
		return '<a class="wpcom-migration-text-link" href="' . esc_url( Key_Page::page_url() ) . '">'
			. esc_html__( 'Add Migration Key', 'wpcom-migration' )
			. '</a>';
	}

	/**
	 * Renders a link to WordPress.com, in a new tab, as a paragraph of its
	 * own, for a screen with nothing for the user to do there.
	 *
	 * @param string $url   Where it leads.
	 * @param string $label What it reads.
	 */
	private static function render_external_link( $url, $label ) {
		echo '<p class="wpcom-migration-description">'
			. '<a class="wpcom-migration-external-link" href="' . esc_url( $url ) . '" target="_blank" rel="noreferrer">'
			. '<span class="wpcom-migration-external-link__contents">' . esc_html( $label ) . '</span>'
			. '<span class="wpcom-migration-external-link__icon" aria-label="' . esc_attr__( '(opens in a new tab)', 'wpcom-migration' ) . '">' . ( is_rtl() ? '&#8598;' : '&#8599;' ) . '</span>'
			. '</a></p>';
	}

	/**
	 * A link reading "WordPress.com" to the user's sites there, in a new tab,
	 * marked the way WordPress's ExternalLink component marks one, for a user
	 * with no button leading there, such as one who only pasted a key. It
	 * asks WordPress.com nothing. The key screen shares it.
	 *
	 * @return string Escaped HTML.
	 */
	public static function wordpress_com_link() {
		return '<a class="wpcom-migration-external-link" href="' . esc_url( \Automattic\WPCOM_Migration\Connect_Page::SITES_URL ) . '" target="_blank" rel="noreferrer">'
			. '<span class="wpcom-migration-external-link__contents">WordPress.com</span>'
			. '<span class="wpcom-migration-external-link__icon" aria-label="' . esc_attr__( '(opens in a new tab)', 'wpcom-migration' ) . '">' . ( is_rtl() ? '&#8598;' : '&#8599;' ) . '</span>'
			. '</a>';
	}
}
