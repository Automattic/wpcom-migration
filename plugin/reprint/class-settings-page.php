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

		if ( self::draws_in_browser() ) {
			\Automattic\WPCOM_Migration\Migration_Screen::enqueue();
		}
	}

	/**
	 * Whether the browser script draws the screen; see Migration_Screen.
	 *
	 * @return bool
	 */
	private static function draws_in_browser() {
		return class_exists( \Automattic\WPCOM_Migration\Migration_Screen::class )
			&& \Automattic\WPCOM_Migration\Migration_Screen::is_active();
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

		// Chosen first: asking WordPress.com may find this site's clock wrong,
		// which the notices say.
		$view = Screen_State::current( null !== $this->connection_section );

		if ( null !== $this->connection_section ) {
			// Where wp-admin puts notices: above the page, not inside the column.
			echo '<div class="wpcom-migration-notices">';
			$this->connection_section->render_result_notice();
			if ( \Automattic\WPCOM_Migration\Migration_Start::is_enabled() ) {
				\Automattic\WPCOM_Migration\Migration_Start::render_result_notice();
			}
			\Automattic\WPCOM_Migration\Migration_Start::render_clock_notice();
			echo '</div>';
		}
		?>
		<div class="wpcom-migration-container">
			<main class="wpcom-migration-content">
				<h1><?php esc_html_e( 'Migrate your site to WordPress.com', 'wpcom-migration' ); ?></h1>
				<?php $this->render_body( $view ); ?>
			</main>
		</div>
		<?php
	}

	/**
	 * Renders what goes under the heading: the screen Screen_State chooses,
	 * after the network note and before the account or the terms. Where the
	 * browser draws the screen, only the screen goes in its container.
	 *
	 * @param array $view Screen_State::current().
	 */
	private function render_body( array $view ) {
		if ( 'refused' === $view['screen'] ) {
			self::render_sentence( Access::refusal() );
			return;
		}

		if ( is_multisite() ) {
			self::render_sentence(
				/* translators: %s: the site's address, such as example.com/shop. */
				__( 'This moves only this site of the network, %s. To move another site, open its dashboard and choose Migrate to WordPress.com there.', 'wpcom-migration' ),
				'<strong>' . esc_html( untrailingslashit( preg_replace( '#^https?://#', '', home_url() ) ) ) . '</strong>',
				'This moves only this site of the network, %s. To move another site, open its dashboard and choose Migrate to WordPress.com there.'
			);
		}

		$in_browser = self::draws_in_browser();
		if ( $in_browser ) {
			\Automattic\WPCOM_Migration\Migration_Screen::open_container();
		}
		$this->render_screen( $view );
		if ( $in_browser ) {
			\Automattic\WPCOM_Migration\Migration_Screen::close_container();
		}

		$section = $this->connection_section;
		if ( null === $section ) {
			return;
		}
		if ( in_array( $view['screen'], array( 'key_added', 'connect' ), true ) ) {
			\Automattic\WPCOM_Migration\Connect_Page::render_terms();
		} else {
			$section->render_account();
		}
	}

	/**
	 * Renders one screen of Screen_State::current(). Before a migration, a
	 * connected user starts it here (start) or is sent on to WordPress.com
	 * (set_up, continue); anyone else is asked to connect, with the key as
	 * the fallback (connect), or sent on with the key they added (key_added).
	 * Where a start could follow, connecting reads "Connect and migrate".
	 * Without the script, a start after connecting waits for the Migrate
	 * button.
	 *
	 * @param array $view The view.
	 */
	private function render_screen( array $view ) {
		switch ( $view['screen'] ) {
			case 'source_mismatch':
				$this->render_source_mismatch();
				return;
			case 'assisted':
				$this->render_assisted( $view );
				return;
			case 'started':
			case 'progress':
				$this->render_progress( $view );
				return;
			case 'ready':
			case 'attention':
			case 'expired':
			case 'preview':
			case 'kept':
			case 'completed':
				$this->render_status( $view );
				return;
		}

		$section = $this->connection_section;
		$screen  = $view['screen'];

		if ( 'start' === $screen ) {
			self::render_sentence( __( 'WordPress.com copies your posts, pages, media, themes, plugins, and settings into a free preview site. This site will stay online while we copy it.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Look over the preview, then choose a plan to keep it.', 'wpcom-migration' ) );
		} elseif ( 'set_up' === $screen ) {
			self::render_sentence( __( 'Your site is connected. To migrate it, set up your new site on WordPress.com first.', 'wpcom-migration' ) );
		} elseif ( 'continue' === $screen ) {
			self::render_sentence( __( 'Your site is ready to migrate. Head over to WordPress.com to start and manage the migration. This site will stay online while it\'s copied.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' ) );
		} elseif ( 'key_added' === $screen ) {
			// The key is stored, not known to be the right one, so this doesn't claim the site is ready.
			self::render_sentence(
				/* translators: %s: a link reading "WordPress.com". */
				__( 'Migration key added. Head over to %s to start and manage the migration. This site will stay online while it\'s copied.', 'wpcom-migration' ),
				self::wordpress_com_link(),
				'Migration key added. Head over to %s to start and manage the migration. This site will stay online while it\'s copied.'
			);
			self::render_sentence( __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' ) );
		} elseif ( $view['connect_start'] ) {
			self::render_sentence( __( 'WordPress.com copies your posts, pages, media, themes, plugins, and settings into a free preview site. This site will stay online while we copy it.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Connect this site to your WordPress.com account to set up your migration. Can\'t connect? Copy over the migration key instead.', 'wpcom-migration' ) );
		} else {
			self::render_sentence( __( 'WordPress.com copies your posts, pages, media, themes, plugins, and settings. This site will stay online while we copy it.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Connect this site to your WordPress.com account, then start the migration on WordPress.com. Can\'t connect? Copy over the migration key instead.', 'wpcom-migration' ) );
		}

		echo '<div class="wpcom-migration-actions">';
		if ( null !== $section ) {
			if ( 'start' === $screen ) {
				\Automattic\WPCOM_Migration\Migration_Start::render_start_button();
			} elseif ( 'set_up' === $screen ) {
				$section->render_start_button();
			} elseif ( 'continue' === $screen ) {
				$section->render_continue_button();
			} elseif ( 'key_added' === $screen ) {
				$section->render_continue_button();
				$section->render_connect_button( true );
			} else {
				$section->render_connect_button( false, $view['connect_start'] );
			}
		}
		echo '<a class="wpcom-migration-button wpcom-migration-button--secondary" href="' . esc_url( $view['key']['url'] ) . '">'
			. esc_html( self::key_button_label( $view['key']['button'] ) )
			. '</a>';
		echo '</div>';
	}

	/**
	 * What the key button reads.
	 *
	 * @param string $button add, manage or instead.
	 * @return string
	 */
	private static function key_button_label( $button ) {
		if ( 'manage' === $button ) {
			return __( 'Manage Migration Key', 'wpcom-migration' );
		}
		if ( 'instead' === $button ) {
			// Beside the connect button, the key reads as the fallback it is.
			return __( 'Use Migration Key Instead', 'wpcom-migration' );
		}
		return __( 'Add Migration Key', 'wpcom-migration' );
	}

	/**
	 * Renders the migration WordPress.com reports, by its screen, with the
	 * buttons that lead on from it:
	 *
	 * - ready: set up and waiting to start, and Continue on WordPress.com.
	 *   When can_start() allows a start here, Start migration leads, with
	 *   Continue second and a quiet link to the key.
	 * - attention, paused or failed: what stopped it, and Continue on
	 *   WordPress.com, where the user resolves it. When WordPress.com couldn't
	 *   connect to this site, Add Migration Key too: the key is the way around
	 *   it. Failed for another reason, a quiet link to the key.
	 * - preview: Preview your site, and when the preview runs out. Keeping it
	 *   is offered on the preview site itself.
	 * - expired: Continue on WordPress.com.
	 * - kept, with the old domain to connect: Connect it.
	 * - completed: Continue on WordPress.com.
	 *
	 * While the state can change on its own, the screen says to reload to
	 * see it. A stored key keeps its button; none is offered unless
	 * WordPress.com couldn't connect, since the migration otherwise doesn't
	 * need one from here.
	 *
	 * @param array $view The view.
	 */
	private function render_status( array $view ) {
		$screen   = $view['screen'];
		$continue = $view['links']['continue'];
		$buttons  = array();

		$start_here = 'ready' === $screen && $view['can_start'];

		if ( $start_here ) {
			// Set up into a live preview but not copying, as when WordPress.com
			// couldn't queue a start: starting again here queues it.
			self::render_sentence( __( 'Your site is set up on WordPress.com but hasn\'t started copying yet. Start the migration here, or manage it on WordPress.com.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' ) );
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
		} elseif ( 'ready' === $screen ) {
			// Set up, and waiting to start: on WordPress.com for a site set up
			// there, or in a moment for one started here.
			self::render_sentence( __( 'Your site is ready to migrate. Head over to WordPress.com to start and manage the migration. This site will stay online while it\'s copied.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' ) );
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
		} elseif ( 'attention' === $screen ) {
			self::render_sentence( __( 'Your migration has stopped and needs your attention. Head over to WordPress.com to see what happened and carry on.', 'wpcom-migration' ) );
			if ( '' !== $view['error'] ) {
				echo '<p class="wpcom-migration-guidance">' . esc_html( $view['error'] ) . '</p>';
			}
			if ( array() !== $view['findings'] ) {
				echo '<ul class="wpcom-migration-findings">';
				foreach ( $view['findings'] as $finding ) {
					echo '<li>' . esc_html( $finding ) . '</li>';
				}
				echo '</ul>';
			}
			if ( $view['connection_failed'] && $view['key']['stored'] ) {
				self::render_sentence( __( 'WordPress.com couldn\'t connect to this site to copy it. Copy the current migration key from WordPress.com and replace the one stored here, then continue on WordPress.com.', 'wpcom-migration' ) );
			} elseif ( $view['connection_failed'] ) {
				self::render_sentence( __( 'WordPress.com couldn\'t connect to this site to copy it. Copy over the migration key instead, then continue on WordPress.com.', 'wpcom-migration' ) );
			}
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
		} elseif ( 'expired' === $screen ) {
			// No start here: can_start() refuses while a completed migration
			// is reported.
			self::render_sentence( __( 'Your free preview site on WordPress.com has expired.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Head over to WordPress.com to see your options.', 'wpcom-migration' ) );
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
		} elseif ( 'preview' === $screen ) {
			self::render_sentence( __( 'Your site has been copied into a free preview site on WordPress.com.', 'wpcom-migration' ) );
			if ( '' !== $view['expires'] ) {
				self::render_sentence(
					/* translators: %s: a date, such as January 31, 2027. */
					__( 'Look it over, then keep it by choosing a plan on the preview site. The preview is available until %s.', 'wpcom-migration' ),
					'<strong>' . esc_html( $view['expires'] ) . '</strong>',
					'Look it over, then keep it by choosing a plan on the preview site. The preview is available until %s.'
				);
			} else {
				self::render_sentence( __( 'Look it over, then keep it by choosing a plan on the preview site.', 'wpcom-migration' ) );
			}
			$buttons[] = array( $view['links']['preview'], __( 'Preview your site', 'wpcom-migration' ) );
		} elseif ( 'kept' === $screen ) {
			self::render_sentence( __( 'Your site is on WordPress.com.', 'wpcom-migration' ) );
			self::render_sentence(
				/* translators: %s: the site's domain, such as example.com. */
				__( 'Connect %s to it, so visitors reach your new site. Keep this plugin active until your domain points to WordPress.com.', 'wpcom-migration' ),
				'<strong>' . esc_html( $view['domain'] ) . '</strong>',
				'Connect %s to it, so visitors reach your new site. Keep this plugin active until your domain points to WordPress.com.'
			);
			// checked_format() keeps a bad translation from throwing.
			/* translators: %s: the site's domain, such as example.com. */
			$buttons[] = array( $view['links']['connect'], sprintf( self::checked_format( __( 'Connect %s', 'wpcom-migration' ), 'Connect %s', 1 ), $view['domain'] ) );
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
		} else {
			self::render_sentence( __( 'Your migration is complete. Your site is on WordPress.com.', 'wpcom-migration' ) );
			$buttons[] = array( $continue, __( 'Continue on WordPress.com', 'wpcom-migration' ) );
		}

		if ( $view['poll'] ) {
			self::render_reload_hint();
		}

		echo '<div class="wpcom-migration-actions">';
		if ( $start_here ) {
			\Automattic\WPCOM_Migration\Migration_Start::render_start_button( __( 'Start migration', 'wpcom-migration' ) );
		}
		foreach ( $buttons as $index => $button ) {
			\Automattic\WPCOM_Migration\Connect_Page::render_wpcom_button( $button[0], $button[1], $start_here || 0 !== $index );
		}
		if ( 'attention' === $screen && $view['can_retry'] ) {
			\Automattic\WPCOM_Migration\Migration_Start::render_start_button( __( 'Try again', 'wpcom-migration' ), 'retry', true );
		}
		if ( '' !== $view['key']['button'] ) {
			echo '<a class="wpcom-migration-button wpcom-migration-button--secondary" href="' . esc_url( $view['key']['url'] ) . '">'
				. esc_html( self::key_button_label( $view['key']['button'] ) )
				. '</a>';
		}
		echo '</div>';

		// With a try left, Try again is the way on, not the key.
		if ( $view['key']['link'] && ! $view['can_retry'] ) {
			echo '<p class="wpcom-migration-description">' . self::key_link() . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- key_link() escapes.
		}
	}

	/**
	 * Renders a migration on its way: a start from here not yet running
	 * (started), or one WordPress.com reports being prepared or copied
	 * (progress). There is nothing for the user to do on WordPress.com
	 * meanwhile, so no button: a progress bar, the plugin's own steps, and a
	 * link to follow it there. For a start not yet
	 * running, a quiet link to the migration key too: the way on if
	 * WordPress.com can't install the key itself.
	 *
	 * The bar fills to the percent WordPress.com gives. Without one, it fills
	 * to the middle of the current step and pulses there, and screen readers
	 * get the step, not a number.
	 *
	 * @param array $view The view.
	 */
	private function render_progress( array $view ) {
		$steps   = $view['steps'];
		$step    = $view['step'];
		$percent = $view['percent'];
		$formats = self::progress_formats();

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
		echo '</div>';

		self::render_sentence(
			$view['into_preview']
				? __( 'Keep this plugin active until the migration is done. We\'ll email you when your site is ready to preview.', 'wpcom-migration' )
				: __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' )
		);
		self::render_reload_hint();

		self::render_external_link( $view['links']['follow'], __( 'Follow on WordPress.com', 'wpcom-migration' ) );

		if ( $view['key']['link'] ) {
			echo '<p class="wpcom-migration-description">' . self::key_link() . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- key_link() escapes.
		}
	}

	/**
	 * Renders a migration WordPress.com's team is still working on. Offers
	 * no start, key or retry, only a link to the site when there is one.
	 *
	 * @param array $view The view.
	 */
	private function render_assisted( array $view ) {
		self::render_sentence( __( 'WordPress.com\'s migration team is taking care of moving your site. There\'s nothing you need to do here; they\'ll email you with any news.', 'wpcom-migration' ) );
		self::render_sentence( __( 'Keep this plugin active until the migration is done.', 'wpcom-migration' ) );
		self::render_reload_hint();

		if ( '' !== $view['links']['site'] ) {
			self::render_external_link( $view['links']['site'], __( 'Open your site on WordPress.com', 'wpcom-migration' ) );
		}
	}

	/**
	 * How the progress bar's text reads: step, with the step's number, the
	 * count and its label; percent, with the percent and that text.
	 *
	 * @return array{step: string, percent: string}
	 */
	private static function progress_formats() {
		return array(
			/* translators: 1: the current step's number, 2: how many steps there are, 3: the current step, such as "Copying your site". */
			'step'    => self::checked_format( __( 'Step %1$d of %2$d: %3$s', 'wpcom-migration' ), 'Step %1$d of %2$d: %3$s', 3, 'ds' ),
			/* translators: 1: how far along the migration is, as a percent, 2: the current step, such as "Step 2 of 4: Checking your site". */
			'percent' => self::checked_format( __( '%1$d%% · %2$s', 'wpcom-migration' ), '%1$d%% · %2$s', 2, 'ds' ),
		);
	}

	/**
	 * Renders the line that says to reload for news, on the screens whose
	 * state can change on their own. In the browser script's container it
	 * is hidden while the script loads, and shown again if the script
	 * leaves the server's screen in place.
	 */
	private static function render_reload_hint() {
		echo '<p class="wpcom-migration-guidance wpcom-migration-reload-hint">'
			. esc_html__( 'Reload this page to see the latest on your migration.', 'wpcom-migration' )
			. '</p>';
	}

	/**
	 * Renders the old-address notice: WordPress.com has an outdated address
	 * for this site, as after a domain change. Reconnecting doesn't fix it,
	 * so it offers the migration key. Shown only while no key is stored.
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
	 * With a link, a translation whose placeholders don't fit falls back to
	 * $original (see checked_format()); with no $original, the link is
	 * appended after the text.
	 *
	 * @param string $text     Plain text, with %s where $link goes when given one.
	 * @param string $link     Escaped HTML for the %s, or '' for none.
	 * @param string $original The msgid of $text, needed with a link.
	 */
	public static function render_sentence( $text, $link = '', $original = '' ) {
		if ( '' === $link ) {
			$html = esc_html( wptexturize( $text ) );
		} else {
			$format = self::checked_format( $text, $original, 1 );
			$html   = '' !== $format
				? sprintf( esc_html( wptexturize( $format ) ), $link )
				: esc_html( wptexturize( $text ) ) . ' ' . $link;
		}

		echo '<p class="wpcom-migration-guidance">' . $html . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	}

	/**
	 * The translated format if its placeholders fit the values, else the
	 * original. A bad placeholder makes sprintf() throw on PHP 8.
	 *
	 * Placeholders fit when each is %%, %N$s with N up to $count, or %s (at
	 * most $count of these), where s is any of $conversions.
	 *
	 * @param string $translated  The translated format.
	 * @param string $original    The msgid of $translated.
	 * @param int    $count       How many values it gets, up to 9.
	 * @param string $conversions Allowed conversions; 'ds' for an int.
	 * @return string
	 */
	public static function checked_format( $translated, $original, $count, $conversions = 's' ) {
		$unnumbered = 0;
		$fits       = true;
		$rest       = preg_replace_callback(
			'/%%|%(?:([1-9])\$)?[' . preg_quote( $conversions, '/' ) . ']/',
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
	 * A quiet link to the migration key screen.
	 *
	 * @return string Escaped HTML.
	 */
	public static function key_link() {
		return '<a class="wpcom-migration-text-link" href="' . esc_url( Key_Page::page_url() ) . '">'
			. esc_html__( 'Add Migration Key', 'wpcom-migration' )
			. '</a>';
	}

	/**
	 * Renders a paragraph with a link to WordPress.com that opens in a new tab.
	 *
	 * @param string $url   Where it leads.
	 * @param string $label What it reads.
	 */
	private static function render_external_link( $url, $label ) {
		echo '<p class="wpcom-migration-description">'
			. '<a class="wpcom-migration-external-link" href="' . esc_url( $url ) . '" target="_blank" rel="noreferrer">'
			. '<span class="wpcom-migration-external-link__contents">' . esc_html( $label ) . '</span>'
			. self::new_tab_marker() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- new_tab_marker() escapes.
			. '</a></p>';
	}

	/**
	 * What follows a link's words to say it opens in a new tab: hidden text
	 * for screen readers, and an arrow for everyone else.
	 *
	 * @return string Escaped HTML.
	 */
	private static function new_tab_marker() {
		return '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'wpcom-migration' ) . '</span>'
			. '<span class="wpcom-migration-external-link__icon" aria-hidden="true">' . ( is_rtl() ? '&#8598;' : '&#8599;' ) . '</span>';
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
			. self::new_tab_marker()
			. '</a>';
	}
}
