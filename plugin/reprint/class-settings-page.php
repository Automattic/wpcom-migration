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
	 * Renders what goes under the heading. A user connected to WordPress.com
	 * with no site waiting there starts the migration here where
	 * Migration_Start is on, and is sent on to WordPress.com once it has
	 * started; elsewhere they are sent on to it,
	 * or, without a key, to where a migration begins when no
	 * site of theirs is waiting there; with a key stored, the primary button sends them on
	 * too, while a secondary one still offers the connection; anyone else is
	 * asked to connect, with the migration key as the fallback. Either way the
	 * key button is there, adding one or managing the one stored.
	 */
	private function render_body() {
		if ( ! Access::can_migrate() ) {
			self::render_sentence( Access::refusal() );
			return;
		}

		if ( is_multisite() ) {
			self::render_sentence(
				/* translators: %s: the site's address, such as example.com/shop. */
				__( 'This moves only this site of the network, %s. To move another site, open its dashboard and choose Migrate to WordPress.com there.', 'wpcom-migration' ),
				'<strong>' . esc_html( untrailingslashit( preg_replace( '#^https?://#', '', home_url() ) ) ) . '</strong>'
			);
		}

		$section        = $this->connection_section;
		$user_connected = null !== $section && \Automattic\WPCOM_Migration\Connection::is_user_connected();
		$has_key        = '' !== Key_Page::stored_key();
		$can_start      = $user_connected && \Automattic\WPCOM_Migration\Migration_Start::is_enabled();
		$started        = $can_start && null !== \Automattic\WPCOM_Migration\Migration_Start::stored_status();
		$unmatched      = ! $started && $user_connected && ! $has_key && \Automattic\WPCOM_Migration\Continue_Url::is_unmatched();
		// Only where WordPress.com answered that no site of theirs is waiting:
		// a user who set one up there, or pasted its key, migrates to it, and
		// one WordPress.com didn't answer for is sent there as before.
		$starts_here = $can_start && $unmatched;

		if ( $started ) {
			self::render_sentence( __( 'Your migration has started. Follow it on WordPress.com. This site will stay online while it\'s copied.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Keep this plugin active until the migration is done. We\'ll email you when your site is ready to preview.', 'wpcom-migration' ) );
		} elseif ( $starts_here ) {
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
				__( 'Migration key added. Head over to %s to start and manage the migration. This site will stay online while it\'s copied.', 'wpcom-migration' ),
				self::wordpress_com_link()
			);
			self::render_sentence( __( 'Keep this plugin active until the migration is done. We\'ll email you when it\'s finished.', 'wpcom-migration' ) );
		} else {
			self::render_sentence( __( 'WordPress.com copies your posts, pages, media, themes, plugins, and settings. This site will stay online while we copy it.', 'wpcom-migration' ) );
			self::render_sentence( __( 'Connect this site to your WordPress.com account, then start the migration on WordPress.com. Can\'t connect? Copy over the migration key instead.', 'wpcom-migration' ) );
		}

		echo '<div class="wpcom-migration-actions">';
		if ( null !== $section ) {
			if ( $started ) {
				$section->render_continue_button();
			} elseif ( $starts_here ) {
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
	 * Renders one paragraph. The key screen shares it.
	 *
	 * @param string $text Plain text, with %s where $link goes when given one.
	 * @param string $link Escaped HTML for the %s, or '' for none.
	 */
	public static function render_sentence( $text, $link = '' ) {
		$html = esc_html( wptexturize( $text ) );
		if ( '' !== $link ) {
			$html = sprintf( $html, $link );
		}

		echo '<p class="wpcom-migration-guidance">' . $html . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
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
